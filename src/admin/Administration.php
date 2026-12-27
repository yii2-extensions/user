<?php

declare(strict_types=1);

namespace yii2\extensions\user\admin;

use SensitiveParameter;
use Yii;
use yii\data\{ActiveDataProvider, Sort};
use yii\db\{ActiveQuery, Connection, Expression};
use yii\rbac\{DbManager, ManagerInterface};
use yii\web\{ForbiddenHttpException, User};
use yii2\extensions\user\confirmation\ConfirmationRecord;
use yii2\extensions\user\link\{AccountLinks, LinkSender};
use yii2\extensions\user\profile\Profile;
use yii2\extensions\user\registration\{AccountRecord, Credentials, IdentityRecord, Registration, RegistrationCommand};
use yii2\extensions\user\session\{AccountIdentity, PasswordAuthentication};
use yii2\extensions\user\storage\{AccountEvent, AccountStorage, Attempt, RoleStore, Row};

use function array_chunk;
use function array_column;
use function array_intersect_key;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function ksort;
use function preg_match;
use function time;

/**
 * Applies per-target host authorization, serializes staff changes and records their actor in the account audit log.
 */
final readonly class Administration
{
    /**
     * Highest page size that a visitor can request with the `per-page` parameter.
     */
    public const int MAX_PAGE_SIZE = 100;
    /**
     * Default number of directory entries and audit events per page.
     */
    public const int PAGE_SIZE = 20;

    /**
     * Columns of the directory and the detail page. Credentials and secrets must never be added.
     */
    private const array DIRECTORY = [
        'id',
        'username',
        'email',
        'confirmed_at',
        'blocked_at',
        'registered_at',
        'last_login_at',
        'factor_enabled_at',
    ];
    private const array FIELDS = [
        'id',
        'username',
        'confirmed_at',
        'blocked_at',
    ];

    /**
     * Uses the current Yii user to authorize each operation against its target.
     *
     * @param Connection $db Current application's account writer.
     * @param User $user Current Yii session user with a host-supplied RBAC checker.
     * @param LinkSender|null $reset Optional reset sender configured by the host.
     * @param ManagerInterface|null $auth Host's authorization manager, or `null` to disable every role feature.
     */
    public function __construct(
        private Connection $db,
        private User $user,
        private LinkSender|null $reset,
        private ManagerInterface|null $auth = null,
    ) {}

    /**
     * Reads the profile and state of one account, including the operator's own.
     *
     * @param int|string $id Canonical account ID.
     *
     * @throws ForbiddenHttpException if the host denies directory access or access to this account.
     *
     * @return array{
     *   id: int|string,
     *   username: string,
     *   email: string,
     *   status: 'active'|'blocked'|'pending',
     *   confirmedAt: int|null,
     *   blockedAt: int|null,
     *   registeredAt: int|null,
     *   lastLoginAt: int|null,
     *   twoFactor: bool,
     *   profile: array<string, string|null>,
     *   roles: list<string>|null,
     * }|null Account data, or `null` for an unknown account. `roles` is `null` without an authorization manager.
     */
    public function account(int|string $id): array|null
    {
        $this->requireView($id);

        $row = AccountRecord::find()
            ->select(self::DIRECTORY)
            ->where(['id' => $id])
            ->asArray()
            ->one(RegistrationCommand::connectionFor($this->db));

        if ($row === null) {
            return null;
        }

        return [
            ...self::summary($row),
            'profile' => Profile::forAccount($this->db, $id),
            'roles' => $this->auth === null ? null : self::assigned($this->auth, $id),
        ];
    }

    /**
     * Requires a specific permission for a different account. Only a full administrator may block another account.
     *
     * @param Operation $operation Staff operation requested by the route.
     * @param int|string $id Canonical target account ID.
     */
    public function allows(Operation $operation, int|string $id): bool
    {
        $id = (string) $id;

        return $this->reaches($id)
            && ($operation !== Operation::RESET || $this->reset !== null)
            && ($operation !== Operation::BLOCK || $this->user->can(StaffPermission::ADMINISTRATOR->value, [], false))
            && $this->user->can($operation->value, ['accountId' => $id]);
    }

    /**
     * Checks whether the operator may create accounts.
     */
    public function allowsCreation(): bool
    {
        return self::canView($this->user) && $this->user->can(StaffPermission::CREATE->value, [], false);
    }

    /**
     * Requires the role permission for a different account. Only a full administrator may change a role that carries
     * staff permissions.
     *
     * The host's rule receives `['accountId' => string, 'role' => string]`.
     *
     * @param int|string $id Canonical target account ID.
     * @param string $role Name of an existing role.
     */
    public function allowsRole(int|string $id, string $role): bool
    {
        return $this->auth !== null
            && $this->auth->getRole($role) !== null
            && $this->maySetRole((string) $id, $role, self::isStaffRole($this->auth, $role));
    }

    /**
     * Checks whether the operator may open the roles of a different account.
     *
     * @param int|string $id Canonical target account ID.
     */
    public function allowsRoles(int|string $id): bool
    {
        $id = (string) $id;

        return $this->auth !== null
            && $this->reaches($id)
            && $this->user->can(StaffPermission::ROLES->value, ['accountId' => $id]);
    }

    /**
     * Checks whether the operator may open the details of an account. The host's rule receives `['accountId' => string]`.
     *
     * @param int|string $id Canonical account ID.
     */
    public function allowsView(int|string $id): bool
    {
        return self::canonical((string) $id)
            && self::canView($this->user)
            && $this->user->can(StaffPermission::VIEW->value, ['accountId' => (string) $id]);
    }

    /**
     * Requires an authenticated staff member with the host's directory grant.
     *
     * @param User $user Current Yii user with the host authorization checker.
     */
    public static function canView(User $user): bool
    {
        return $user->getIdentity() instanceof AccountIdentity && $user->can(StaffPermission::VIEW->value, [], false);
    }

    /**
     * Executes a password-authorized transition. Never accepts replacement credentials or a recipient from staff.
     *
     * @param Operation $operation Permission and operation fixed by the account action.
     * @param int|string $id Target account ID.
     * @param mixed $password Current operator password.
     *
     * @throws ForbiddenHttpException if the session lacks a required grant.
     *
     * @return bool Whether the operation and its audit entry were committed.
     */
    public function change(Operation $operation, int|string $id, #[SensitiveParameter] mixed $password): bool
    {
        $actor = $this->user->getIdentity();

        if (!$actor instanceof AccountIdentity || !$this->allows($operation, $id)) {
            throw new ForbiddenHttpException();
        }

        if (!$this->reauthenticate($actor, $password)) {
            return false;
        }

        $result = (new AccountStorage($this->db))->transaction(function () use ($actor, $operation, $id): array|bool {
            if (!$this->lockPair($actor, $id)) {
                return false;
            }

            if (!$this->allows($operation, $id)) {
                throw new ForbiddenHttpException();
            }

            $row = AccountRecord::find()
                ->select(
                    [
                        'email',
                        'confirmed_at',
                        'blocked_at',
                    ],
                )
                ->where(['id' => $id])
                ->asArray()
                ->one();

            if ($row === null || !$operation->applies(self::state($row))) {
                return false;
            }

            if ($operation === Operation::RESET) {
                $email = Row::string($row, 'email');

                if ($this->reset === null || ($token = AccountLinks::prepareReset($id, $email)) === null) {
                    return false;
                }

                AccountEvent::record(
                    'admin-reset',
                    $id,
                    $actor->getId(),
                );

                return [
                    $this->reset,
                    $email,
                    $token,
                ];
            }

            $blocking = $operation === Operation::BLOCK;

            // The pair lock holds this row until commit, so the reviewed status cannot change before the write.
            AccountRecord::updateAll(['blocked_at' => $blocking ? time() : 0], ['id' => $id]);
            IdentityRecord::revoke($id);
            ConfirmationRecord::deleteAll(['account_id' => $id]);
            AccountEvent::record(
                $blocking ? 'admin-block' : 'admin-unblock',
                $id,
                $actor->getId(),
            );

            return true;
        });

        if (is_array($result)) {
            [$sender, $email, $token] = $result;

            $sender->deliver($email, $token);
        }

        return $result !== false;
    }

    /**
     * Assigns or revokes one role after checking the operator's password.
     *
     * Revoking a role that carries {@see StaffPermission::ADMINISTRATOR} requires another active account that keeps it
     * through a role. The audit entry and the assignment commit together when the manager stores its data through the
     * account connection, as {@see DbManager} does by default.
     *
     * @param RoleChange $change Change fixed by the account action.
     * @param int|string $id Target account ID.
     * @param string $role Name of an existing role.
     * @param mixed $password Current operator password.
     *
     * @throws ForbiddenHttpException if the session lacks a required grant.
     *
     * @return bool Whether the change and its audit entry were stored.
     */
    public function changeRole(
        RoleChange $change,
        int|string $id,
        string $role,
        #[SensitiveParameter]
        mixed $password,
    ): bool {
        $actor = $this->user->getIdentity();

        $auth = $this->allowsRole($id, $role)
            ? $this->auth
            : null;

        if (!$actor instanceof AccountIdentity || $auth === null) {
            throw new ForbiddenHttpException();
        }

        if (!$this->reauthenticate($actor, $password)) {
            return false;
        }

        // Read before the transaction: with Yii 2.0, Oracle refuses a commit after a query that lists several items.
        $staff = self::isStaffRole($auth, $role);
        $administrators = self::administratorRoles($auth);

        RoleStore::prepare($this->db, $auth);

        return (new AccountStorage($this->db))->transaction(
            function () use ($actor, $administrators, $auth, $change, $id, $role, $staff): bool {
                if (!RoleStore::lock($auth) || !$this->lockPair($actor, $id)) {
                    return false;
                }

                $item = $auth->getRole($role);

                if ($item === null || !$this->maySetRole((string) $id, $role, $staff)) {
                    throw new ForbiddenHttpException();
                }

                if (
                    !$change->applies($auth->getAssignment($role, $id) !== null)
                    || ($change === RoleChange::REVOKE && self::isLastAdministrator($auth, $administrators, $id, $role))
                ) {
                    return false;
                }

                // Recorded first: a failed assignment undoes the entry even when the manager has its own storage.
                AccountEvent::record($change->value, $id, $actor->getId(), $role);

                if ($change === RoleChange::ASSIGN) {
                    $auth->assign($item, $id);

                    return true;
                }

                return $auth->revoke($item, $id);
            }
        );
    }

    /**
     * Creates a confirmed account, as the `account/create` command does: the operator vouches for the mailbox and
     * chooses the first password.
     *
     * @param mixed $username Username of the new account.
     * @param mixed $email Mailbox of the new account, stored as confirmed.
     * @param mixed $initial First password of the new account.
     * @param mixed $password Current operator password.
     *
     * @throws ForbiddenHttpException if the session lacks a required grant.
     *
     * @return CreationFailure|int|string New account ID, or the reason why nothing was stored.
     */
    public function create(
        mixed $username,
        mixed $email,
        #[SensitiveParameter]
        mixed $initial,
        #[SensitiveParameter]
        mixed $password,
    ): CreationFailure|int|string {
        $actor = $this->user->getIdentity();

        if (!$actor instanceof AccountIdentity || !$this->allowsCreation()) {
            throw new ForbiddenHttpException();
        }

        $email = Credentials::email($email);

        if ($email === null || !Credentials::validUsername($username) || !Credentials::validPassword($initial)) {
            return CreationFailure::INVALID;
        }

        if (!$this->reauthenticate($actor, $password)) {
            return CreationFailure::DENIED;
        }

        $authorize = function (): void {
            RoleStore::forget($this->auth);

            if (!$this->allowsCreation()) {
                throw new ForbiddenHttpException();
            }
        };

        return (new Registration($this->db))->createConfirmed($username, $email, $initial, $actor, $authorize)
            ?? CreationFailure::TAKEN;
    }

    /**
     * Reads only the fields required to review a permitted operation.
     *
     * @param Operation $operation Staff change under review.
     * @param int|string $id Canonical target account ID.
     *
     * @throws ForbiddenHttpException if staff cannot access this action for the target.
     *
     * @return array{id: int|string, username: string, confirmed_at: int|string, blocked_at: int|string}|null Current
     * entry, or `null` if the state has changed.
     */
    public function entry(Operation $operation, int|string $id): array|null
    {
        if (!$this->allows($operation, $id)) {
            throw new ForbiddenHttpException();
        }

        $row = AccountRecord::find()
            ->select(self::FIELDS)
            ->where(['id' => $id])
            ->asArray()
            ->one(RegistrationCommand::connectionFor($this->db));

        if ($row === null) {
            return null;
        }

        $entry = self::listed($row);

        return $operation->applies($entry) ? $entry : null;
    }

    /**
     * Lists the audit events of an account, newest first, paged by the `page` query parameter.
     *
     * Each row holds `id`, `operation`, `subject`, `actor_id`, `occurred_at` and `actor`, the username of the actor or
     * `null` when that account no longer exists.
     *
     * @param int|string $id Canonical account ID.
     *
     * @throws ForbiddenHttpException if the host denies directory access or access to this account.
     *
     * @return ActiveDataProvider Provider of array rows without sorting.
     */
    public function history(int|string $id): ActiveDataProvider
    {
        $this->requireView($id);

        return $this->provider(
            AccountEvent::find()
                ->alias('e')
                ->select(['e.id', 'e.operation', 'e.subject', 'e.actor_id', 'e.occurred_at', 'actor' => 'a.username'])
                ->leftJoin(
                    ['a' => AccountRecord::tableName()],
                    <<<SQL
                    [[a.id]] = [[e.actor_id]]
                    SQL,
                )
                ->where(['e.account_id' => $id])
                ->orderBy(['e.occurred_at' => SORT_DESC, 'e.id' => SORT_DESC]),
            ['pageSizeLimit' => []],
            false,
        );
    }

    /**
     * Reads an ordered page and one extra entry for detecting a next page.
     *
     * @param int $page One-based page number.
     *
     * @throws ForbiddenHttpException if the host denies directory access.
     *
     * @return list<array{id: int|string, username: string, confirmed_at: int|string, blocked_at: int|string}> Account
     * IDs, names and status timestamps.
     */
    public function page(int $page): array
    {
        if (!self::canView($this->user)) {
            throw new ForbiddenHttpException();
        }

        $rows = AccountRecord::find()
            ->select(self::FIELDS)
            ->orderBy(['username' => SORT_ASC])
            ->offset(($page - 1) * self::PAGE_SIZE)
            ->limit(self::PAGE_SIZE + 1)
            ->asArray()
            ->all(RegistrationCommand::connectionFor($this->db));

        $entries = [];

        foreach ($rows as $row) {
            $entries[] = self::listed($row);
        }

        return $entries;
    }

    /**
     * Returns the roles that the directory can filter by.
     *
     * @throws ForbiddenHttpException if the host denies directory access.
     *
     * @return list<string> Role names, empty without an authorization manager.
     */
    public function roleNames(): array
    {
        if (!self::canView($this->user)) {
            throw new ForbiddenHttpException();
        }

        if ($this->auth === null) {
            return [];
        }

        $names = [];

        foreach ($this->auth->getRoles() as $role) {
            $names[] = $role->name;
        }

        return $names;
    }

    /**
     * Lists the roles of the authorization manager with their state for one account.
     *
     * @param int|string $id Canonical target account ID.
     *
     * @throws ForbiddenHttpException if the session cannot manage the roles of this account.
     *
     * @return array{
     *   id: int|string,
     *   username: string,
     *   roles: list<array{name: string, description: string, assigned: bool, changeable: bool}>,
     * }|null Target and roles, or `null` for an unknown account.
     */
    public function roles(int|string $id): array|null
    {
        if ($this->auth === null || !$this->allowsRoles($id)) {
            throw new ForbiddenHttpException();
        }

        $username = AccountRecord::find()
            ->select('username')
            ->where(['id' => $id])
            ->scalar(RegistrationCommand::connectionFor($this->db));

        if (!is_string($username)) {
            return null;
        }

        $assignments = $this->auth->getAssignments($id);

        $roles = [];

        foreach ($this->roleNames() as $name) {
            // Read one by one: Yii 2.0 lists the roles of Oracle with the description of the last one.
            $role = $this->auth->getRole($name);

            if ($role === null) {
                continue;
            }

            $roles[] = [
                'name' => $name,
                'description' => Row::text($role->description),
                'assigned' => isset($assignments[$name]),
                'changeable' => $this->allowsRole($id, $name),
            ];
        }

        return ['id' => $id, 'username' => $username, 'roles' => $roles];
    }

    /**
     * Lists the accounts that match every filter, ordered by username unless the `sort` query parameter names another
     * column.
     *
     * The rows are arrays with the columns `id`, `username`, `email`, `confirmed_at`, `blocked_at`, `registered_at`,
     * `last_login_at` and `factor_enabled_at`; {@see summary()} normalizes them. The query parameters `page` and
     * `per-page` select the page. A rejected filter adds its error to the model and matches no account.
     *
     * @param AccountSearch $filter Filters loaded from the request.
     *
     * @throws ForbiddenHttpException if the host denies directory access.
     *
     * @return ActiveDataProvider Provider that `GridView` and pagers can use directly.
     */
    public function search(AccountSearch $filter): ActiveDataProvider
    {
        if (!self::canView($this->user)) {
            throw new ForbiddenHttpException();
        }

        $query = AccountRecord::find()->select(self::DIRECTORY);

        if ($filter->validate() && $filter->role !== '' && $this->auth?->getRole($filter->role) === null) {
            $filter->addError('role', Yii::t('app', 'Unknown role.'));
        }

        if ($filter->hasErrors()) {
            $query->where('0 = 1');
        } else {
            $query
                ->filterWhere(['like', 'username', $filter->username])
                ->andFilterWhere(['like', 'email', $filter->email]);

            if ($filter->status !== '') {
                $query->andWhere(AccountStatus::from($filter->status)->condition());
            }

            if ($this->auth !== null && $filter->role !== '') {
                $query->andWhere(self::holders($this->auth, $filter->role));
            }
        }

        $attributes = [
            'username',
            'email',
        ];
        $dates = [
            'registered_at',
            'last_login_at',
        ];

        foreach ($dates as $column) {
            // Engines disagree on the position of `null`, and the username makes the page boundaries stable.
            $unknown = new Expression(
                <<<SQL
                CASE WHEN [[$column]] IS NULL THEN 1 ELSE 0 END
                SQL,
            );

            $attributes[$column] = [
                'asc' => [$unknown, $column => SORT_ASC, 'username' => SORT_ASC],
                'desc' => [$unknown, $column => SORT_DESC, 'username' => SORT_ASC],
                'default' => SORT_DESC,
            ];
        }

        $sort = new Sort(['attributes' => $attributes, 'defaultOrder' => ['username' => SORT_ASC]]);

        // Yii applies no order at all when the parameter names an unknown column.
        if ($sort->getAttributeOrders() === []) {
            $sort->setAttributeOrders($sort->defaultOrder);
        }

        return $this->provider($query, ['pageSizeLimit' => [1, self::MAX_PAGE_SIZE]], $sort);
    }

    /**
     * Converts a directory row to the values that the pages show, whatever type the driver returns.
     *
     * @param array<array-key, mixed> $row Row of {@see search()}.
     *
     * @return array{
     *   id: int|string,
     *   username: string,
     *   email: string,
     *   status: 'active'|'blocked'|'pending',
     *   confirmedAt: int|null,
     *   blockedAt: int|null,
     *   registeredAt: int|null,
     *   lastLoginAt: int|null,
     *   twoFactor: bool,
     * } Account values. Times are Unix times, and `null` means never or unknown.
     */
    public static function summary(array $row): array
    {
        $confirmedAt = Row::time($row, 'confirmed_at');
        $blockedAt = Row::time($row, 'blocked_at');

        return [
            'id' => Row::id($row, 'id'),
            'username' => Row::string($row, 'username'),
            'email' => Row::string($row, 'email'),
            'status' => AccountStatus::of($confirmedAt, $blockedAt)->value,
            'confirmedAt' => $confirmedAt,
            'blockedAt' => $blockedAt,
            'registeredAt' => Row::time($row, 'registered_at'),
            'lastLoginAt' => Row::time($row, 'last_login_at'),
            'twoFactor' => Row::time($row, 'factor_enabled_at') !== null,
        ];
    }

    /**
     * Returns the names of the roles that carry the full administrator permission.
     *
     * @param ManagerInterface $auth Host's authorization manager.
     *
     * @return list<string> Role names.
     */
    private static function administratorRoles(ManagerInterface $auth): array
    {
        $names = [];

        foreach ($auth->getRoles() as $role) {
            if (isset($auth->getPermissionsByRole($role->name)[StaffPermission::ADMINISTRATOR->value])) {
                $names[] = $role->name;
            }
        }

        return $names;
    }

    /**
     * Returns the names of the roles assigned directly to an account.
     *
     * @param ManagerInterface $auth Host's authorization manager.
     * @param int|string $id Account ID.
     *
     * @return list<string> Role names in the order of the manager.
     */
    private static function assigned(ManagerInterface $auth, int|string $id): array
    {
        $assignments = $auth->getAssignments($id);

        $names = [];

        foreach ($auth->getRoles() as $role) {
            if (isset($assignments[$role->name])) {
                $names[] = $role->name;
            }
        }

        return $names;
    }

    /**
     * Checks the decimal form that the account tables use for IDs.
     *
     * @param string $id Submitted or stored ID.
     */
    private static function canonical(string $id): bool
    {
        return preg_match('/\A[1-9][0-9]{0,17}\z/', $id) === 1;
    }

    /**
     * Selects the accounts that hold a role directly.
     *
     * @param ManagerInterface $auth Host's authorization manager.
     * @param string $role Name of an existing role.
     *
     * @return array<array-key, Expression|string> Query condition.
     */
    private static function holders(ManagerInterface $auth, string $role): array
    {
        $ids = ['0'];

        // The manager can also hold IDs of other user stores.
        foreach ($auth->getUserIdsByRole($role) as $id) {
            if (is_string($id) && self::canonical($id)) {
                $ids[] = $id;
            }
        }

        // Written as literals, which the pattern makes safe: SQL Server accepts at most 2,100 bound parameters, and
        // Oracle at most 1,000 items per list. The zero keeps an empty list valid; no account has that ID.
        $condition = ['or'];

        foreach (array_chunk($ids, 1000) as $chunk) {
            $list = implode(', ', $chunk);

            $condition[] = new Expression(
                <<<SQL
                [[id]] IN ($list)
                SQL,
            );
        }

        return $condition;
    }

    /**
     * Checks whether revoking a role would leave no active account with the full administrator permission.
     *
     * @param ManagerInterface $auth Host's authorization manager, already refreshed.
     * @param list<string> $administrators Roles that carry the permission.
     * @param int|string $id Account that would lose the role.
     * @param string $role Role to revoke.
     */
    private static function isLastAdministrator(
        ManagerInterface $auth,
        array $administrators,
        int|string $id,
        string $role,
    ): bool {
        if (!in_array($role, $administrators, true)) {
            return false;
        }

        foreach ($administrators as $name) {
            $others = [
                'and',
                AccountStatus::ACTIVE->condition(),
                self::holders($auth, $name),
            ];

            if ($name === $role) {
                $others[] = ['<>', 'id', $id];
            }

            if (AccountRecord::find()->where($others)->exists()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Checks whether a role carries any staff permission.
     *
     * @param ManagerInterface $auth Host's authorization manager.
     * @param string $role Name of an existing role.
     */
    private static function isStaffRole(ManagerInterface $auth, string $role): bool
    {
        $staff = array_intersect_key(
            $auth->getPermissionsByRole($role),
            array_column(StaffPermission::cases(), 'name', 'value'),
        );

        return $staff !== [];
    }

    /**
     * Narrows a directory row to the public fields of {@see FIELDS}.
     *
     * @param array<array-key, mixed> $row Row selected with the directory fields.
     *
     * @return array{id: int|string, username: string, confirmed_at: int|string, blocked_at: int|string}
     */
    private static function listed(array $row): array
    {
        return [
            'id' => Row::id($row, 'id'),
            'username' => Row::string($row, 'username'),
            ...self::state($row),
        ];
    }

    /**
     * Locks both rows in primary-key order. A concurrent suspension must leave a distinct active administrator.
     *
     * @param AccountIdentity $actor Signed-in operator with an independent session key.
     * @param int|string $target Different account being changed.
     */
    private function lockPair(AccountIdentity $actor, int|string $target): bool
    {
        $id = $actor->getId();

        // PHP stores canonical decimal IDs as integer keys, so the lower ID is locked first.
        $locks = [
            $id => static fn(): bool => AccountRecord::lockActive($id),
            $target => static fn(): bool => AccountRecord::updateAll(
                ['revision' => new Expression('[[revision]] + 1')],
                ['id' => $target],
            ) === 1,
        ];

        ksort($locks);

        foreach ($locks as $lock) {
            if (!$lock()) {
                return false;
            }
        }

        // The caller checks the grants again, and both managers of Yii remember them.
        RoleStore::forget($this->auth);

        return $actor->validateAuthKey(
            IdentityRecord::find()
                ->select('auth_key')
                ->where(['id' => $id])
                ->scalar(),
        );
    }

    /**
     * Checks the operator's grants for changing one role.
     *
     * @param string $id Submitted target account ID.
     * @param string $role Name of an existing role.
     * @param bool $staff Whether the role carries a staff permission.
     */
    private function maySetRole(string $id, string $role, bool $staff): bool
    {
        return $this->reaches($id)
            && (!$staff || $this->user->can(StaffPermission::ADMINISTRATOR->value, [], false))
            && $this->user->can(StaffPermission::ROLES->value, ['accountId' => $id, 'role' => $role]);
    }

    /**
     * Builds a provider of array rows on the account connection. A page past the end is empty.
     *
     * @param ActiveQuery<AccountEvent>|ActiveQuery<AccountRecord> $query Query with an allowlisted selection.
     * @param array<string, mixed> $pagination Additional pagination settings.
     * @param false|Sort $sort Sort definition, or `false` to keep the order of the query.
     */
    private function provider(ActiveQuery $query, array $pagination, Sort|false $sort): ActiveDataProvider
    {
        return new ActiveDataProvider(
            [
                'db' => RegistrationCommand::connectionFor($this->db),
                'key' => 'id',
                'pagination' => ['validatePage' => false, ...$pagination],
                'query' => $query->asArray(),
                'sort' => $sort,
            ],
        );
    }

    /**
     * Checks that the operator can see the directory and that the target is a different account.
     *
     * @param string $id Submitted target account ID.
     */
    private function reaches(string $id): bool
    {
        return self::canonical($id) && self::canView($this->user) && $id !== (string) $this->user->getId();
    }

    /**
     * Charges the shared attempt window and checks the operator's current password.
     *
     * @param AccountIdentity $actor Signed-in operator.
     * @param mixed $password Submitted password.
     */
    private function reauthenticate(AccountIdentity $actor, #[SensitiveParameter] mixed $password): bool
    {
        return Attempt::take($this->db, 'reauth:' . $actor->getId())
            && (new PasswordAuthentication())->reauthenticate($this->db, $actor, $password);
    }

    /**
     * Requires {@see allowsView()} for one account.
     *
     * @param int|string $id Submitted account ID.
     *
     * @throws ForbiddenHttpException if the ID is malformed or the host denies the access.
     */
    private function requireView(int|string $id): void
    {
        if (!$this->allowsView($id)) {
            throw new ForbiddenHttpException();
        }
    }

    /**
     * Narrows the status timestamps that decide which operations apply.
     *
     * @param array<array-key, mixed> $row Row that selects both status columns.
     *
     * @return array{confirmed_at: int|string, blocked_at: int|string}
     */
    private static function state(array $row): array
    {
        return [
            'confirmed_at' => Row::id($row, 'confirmed_at'),
            'blocked_at' => Row::id($row, 'blocked_at'),
        ];
    }
}
