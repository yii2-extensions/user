<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\integration;

use Closure;
use PHPUnit\Framework\Attributes\{DataProviderExternal, Group, TestWith};
use RuntimeException;
use yii\base\{Event, ModelEvent};
use yii\db\Connection;
use yii\helpers\FileHelper;
use yii\web\ForbiddenHttpException;
use yii2\extensions\user\admin\{Administration, Operation, RoleChange, StaffPermission};
use yii2\extensions\user\session\AccountIdentity;
use yii2\extensions\user\storage\{AccountEvent, Attempt, Row};
use yii2\extensions\user\tests\provider\RoleChangeProvider;
use yii2\extensions\user\tests\support\{RoleTestCase, StaffAccounts, StaffRoles, ViewAccess};

use function array_keys;

/**
 * Integration tests for the role changes of {@see Administration} on the configured engine.
 *
 * {@see RoleChangeProvider} for test case data providers.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
final class RoleChangeTest extends RoleTestCase
{
    private AccountIdentity $member;
    private AccountIdentity $operator;

    public function testApplyOnlyTheChangeThatFitsTheAssignment(): void
    {
        self::assertSame(
            [
                true,
                false,
                false,
                true,
            ],
            [
                RoleChange::ASSIGN->applies(false),
                RoleChange::ASSIGN->applies(true),
                RoleChange::REVOKE->applies(false),
                RoleChange::REVOKE->applies(true),
            ],
            'A held role can only be revoked, and any other only assigned.',
        );
    }

    public function testAssignAndRevokeWithAnAuditedSubject(): void
    {
        $id = $this->member->getId();

        $service = $this->service();

        self::assertTrue(
            $service->changeRole(RoleChange::ASSIGN, $id, 'editor', self::PASSWORD),
            'A permitted role must be assigned.',
        );
        self::assertSame(
            ['editor'],
            array_keys($this->auth->getAssignments($id)),
            'The assignment must be stored.',
        );
        self::assertFalse(
            $service->changeRole(RoleChange::ASSIGN, $id, 'editor', self::PASSWORD),
            'A held role cannot be assigned twice.',
        );
        self::assertTrue(
            $service->changeRole(RoleChange::REVOKE, $id, 'editor', self::PASSWORD),
            'A held role must be revoked.',
        );
        self::assertFalse(
            $service->changeRole(RoleChange::REVOKE, $id, 'editor', self::PASSWORD),
            'A role that is not held cannot be revoked.',
        );
        self::assertSame(
            [],
            $this->auth->getAssignments($id),
            'The assignment must be removed.',
        );

        $actor = (string) $this->operator->getId();

        self::assertSame(
            [
                [
                    'admin-role-assign',
                    'editor',
                    $actor,
                ],
                [
                    'admin-role-revoke',
                    'editor',
                    $actor,
                ],
            ],
            $this->events($this->member),
            'Only completed changes must be audited, with the role and the operator.',
        );
    }

    /**
     * @param list<string> $roles Roles of the operator.
     * @param string $role Role to change.
     */
    #[DataProviderExternal(RoleChangeProvider::class, 'grants')]
    public function testCheckTheGrantsForEveryRole(array $roles, string $role, bool $expected): void
    {
        $this->auth->revokeAll($this->operator->getId());

        foreach ($roles as $name) {
            $this->assign($this->operator, $name);
        }

        self::assertSame(
            $expected,
            $this->service()->allowsRole($this->member->getId(), $role),
            'A role with staff permissions must need a full administrator.',
        );
    }

    public function testDenyAnAccountWithoutBothDirectoryChecks(): void
    {
        $id = $this->member->getId();

        $service = $this->service();

        // Grants the account but not the directory.
        $this->user->accessChecker = new ViewAccess(static fn(array $params): bool => $params !== []);

        self::assertDenied(
            static fn(): mixed => $service->account($id),
            'The details must require the directory grant.',
        );
        self::assertDenied(
            static fn(): mixed => $service->history($id),
            'The history must require the directory grant.',
        );

        // Grants the directory but not the account.
        $this->user->accessChecker = new ViewAccess(static fn(array $params): bool => $params === []);

        self::assertDenied(
            static fn(): mixed => $service->account($id),
            'The details must require the grant for the account.',
        );
        self::assertDenied(
            static fn(): mixed => $service->history($id),
            'The history must require the grant for the account.',
        );

        $this->user->accessChecker = new ViewAccess(
            static fn(array $params): bool => $params === [] || $params === ['accountId' => (string) $id],
        );

        self::assertSame(
            'member',
            $service->account((int) $id)['username'] ?? null,
            'The rule must receive the ID as text.',
        );
    }

    public function testForgetRevokedGrantsWithinTheRequest(): void
    {
        $service = $this->service();

        $grants = fn(): array => [
            $service->allowsRole($this->member->getId(), 'administrator'),
            $service->allowsCreation(),
        ];

        self::assertSame(
            [
                true,
                true,
            ],
            $grants(),
            'An administrator must hold every grant.',
        );

        $this->auth->revokeAll($this->operator->getId());
        $this->assign($this->operator, 'manager');

        self::assertSame(
            [
                false,
                true,
            ],
            $grants(),
            'A manager must lose only the administrator grant.',
        );

        $this->auth->revokeAll($this->operator->getId());
        $this->assign($this->operator, 'support');

        self::assertSame(
            [false, false],
            $grants(),
            'A support member must lose both grants.',
        );

        $this->expectException(ForbiddenHttpException::class);

        // Denied before the password is checked or charged.
        $service->create('created', 'created@example.test', self::PASSWORD, 'incorrect');
    }

    public function testKeepOneActiveHolderOfTheAdministratorPermission(): void
    {
        // The operator holds the permissions directly, so no role protects the last administrator.
        $this->auth->revokeAll($this->operator->getId());

        foreach (StaffPermission::cases() as $case) {
            $permission = $this->auth->getPermission($case->value);

            self::assertNotNull(
                $permission,
                'The fixture permission must exist.',
            );

            $this->auth->assign($permission, $this->operator->getId());
        }

        $this->assign($this->member, 'administrator');
        $this->auth->assign($this->auth->getRole('administrator') ?? self::fail('The role must exist.'), '9999');

        $id = $this->member->getId();

        $blocked = StaffAccounts::enroll($this->db, 'blocked', self::PASSWORD);

        $this->assign($blocked, 'administrator');
        $this->mark($blocked, ['blocked_at' => 5]);

        $service = $this->service();

        self::assertFalse(
            $service->changeRole(RoleChange::REVOKE, $id, 'administrator', self::PASSWORD),
            'Unknown and blocked accounts must not count as administrators.',
        );
        self::assertSame(
            [],
            $this->events($this->member),
            'A refused change must not be audited.',
        );

        // Another role that inherits the permission keeps an administrator.
        $owner = $this->auth->createRole('owner');

        $owner->data = StaffRoles::emptyData($this->auth);

        $this->auth->add($owner);
        $this->auth->addChild($owner, $this->auth->getRole('administrator') ?? self::fail('The role must exist.'));
        $this->assign($this->member, 'owner');

        self::assertTrue(
            $service->changeRole(RoleChange::REVOKE, $id, 'administrator', self::PASSWORD),
            'The same account may keep the permission through another role.',
        );
        self::assertFalse(
            $service->changeRole(RoleChange::REVOKE, $id, 'owner', self::PASSWORD),
            'The inherited permission must be protected too.',
        );

        $this->mark($blocked, ['blocked_at' => 0]);

        self::assertTrue(
            $service->changeRole(RoleChange::REVOKE, $id, 'owner', self::PASSWORD),
            'Another active administrator must allow the change.',
        );
        self::assertFalse(
            $service->changeRole(RoleChange::REVOKE, $blocked->getId(), 'administrator', self::PASSWORD),
            'The remaining administrator must be protected.',
        );
    }

    public function testListRolesWithTheirStateForOneAccount(): void
    {
        $this->auth->revokeAll($this->operator->getId());
        $this->assign($this->operator, 'manager');
        $this->assign($this->member, 'editor');

        $id = $this->member->getId();

        self::assertEquals(
            [
                'id' => $id,
                'username' => 'member',
                'roles' => [
                    [
                        'name' => 'administrator',
                        'description' => 'Role administrator',
                        'assigned' => false,
                        'changeable' => false,
                    ],
                    [
                        'name' => 'editor',
                        'description' => 'Role editor',
                        'assigned' => true,
                        'changeable' => true,
                    ],
                    [
                        'name' => 'manager',
                        'description' => 'Role manager',
                        'assigned' => false,
                        'changeable' => false,
                    ],
                    [
                        'name' => 'support',
                        'description' => 'Role support',
                        'assigned' => false,
                        'changeable' => false,
                    ],
                ],
            ],
            $this->service()->roles($id),
            'Every role must report its assignment and whether the operator may change it.',
        );
        self::assertSame(
            ['editor'],
            $this->service()->account($id)['roles'] ?? null,
            'The details must list the assigned roles.',
        );
        self::assertNull(
            $this->service()->roles(9999),
            'An unknown account has no roles.',
        );
    }

    public function testPassTheTargetAndTheRoleToAHostRule(): void
    {
        $id = $this->member->getId();

        $seen = [];

        $this->user->accessChecker = new ViewAccess(
            static function (array $params) use (&$seen): bool {
                $seen[] = $params;

                return true;
            },
        );

        $this->service()->allowsRoles($id);
        $this->service()->allowsRole($id, 'editor');

        self::assertSame(
            [
                [],
                ['accountId' => (string) $id],
                [],
                ['accountId' => (string) $id, 'role' => 'editor'],
            ],
            $seen,
            'The rule of the permission must receive the target and the role.',
        );
    }

    public function testRefuseAnOperationWhenTheGrantIsRevokedBeforeTheLock(): void
    {
        $this->beforeLock($this->revokeOperator(...));

        self::assertDenied(
            fn(): mixed => $this->service()->change(Operation::BLOCK, $this->member->getId(), self::PASSWORD),
            'A revoked operator must not suspend an account.',
        );
        self::assertNotNull(
            AccountIdentity::load($this->db, $this->member->getId()),
            'The target must stay active.',
        );
    }

    public function testRefuseAnOperatorWhoIsSuspendedBeforeTheLock(): void
    {
        $this->beforeLock(fn() => $this->mark($this->operator, ['blocked_at' => 5]));

        self::assertFalse(
            $this->service()->changeRole(RoleChange::ASSIGN, $this->member->getId(), 'editor', self::PASSWORD),
            'A suspended operator must not complete a change.',
        );
        self::assertSame(
            [[], []],
            [$this->auth->getAssignments($this->member->getId()), $this->events($this->member)],
            'A refused change must store nothing.',
        );
    }

    public function testRefuseToCreateAnAccountWhenTheGrantIsRevokedBeforeTheLock(): void
    {
        $this->beforeLock($this->revokeOperator(...));

        self::assertDenied(
            fn(): mixed => $this->service()->create(
                'created',
                'created@example.test',
                'first synthetic password',
                self::PASSWORD,
            ),
            'A revoked operator must not create an account.',
        );
        self::assertFalse(
            $this->rows('account')->where(['username' => 'created'])->exists($this->db),
            'A refused creation must store nothing.',
        );
    }

    public function testRefuseWithoutTheOperatorPassword(): void
    {
        $id = $this->member->getId();

        self::assertFalse(
            $this->service()->changeRole(RoleChange::ASSIGN, $id, 'editor', 'incorrect'),
            'A wrong password must refuse the change.',
        );

        for ($i = 0; $i < 4; ++$i) {
            Attempt::take($this->db, 'reauth:' . $this->operator->getId());
        }

        self::assertFalse(
            $this->service()->changeRole(RoleChange::ASSIGN, $id, 'editor', self::PASSWORD),
            'The correct password must not bypass a spent budget.',
        );
        self::assertSame(
            [[], []],
            [$this->auth->getAssignments($id), $this->events($this->member)],
            'A refused change must store nothing.',
        );
    }

    public function testRevokeAnApplicationRoleWithoutAnAdministratorRole(): void
    {
        $this->auth->revokeAll($this->operator->getId());

        $direct = [
            'accounts.roles',
            'accounts.view',
        ];

        foreach ($direct as $name) {
            $this->auth->assign(
                $this->auth->getPermission($name) ?? self::fail('The permission must exist.'),
                $this->operator->getId(),
            );
        }

        $this->assign($this->member, 'editor');

        self::assertTrue(
            $this->service()->changeRole(RoleChange::REVOKE, (int) $this->member->getId(), 'editor', self::PASSWORD),
            'Only roles with the administrator permission need another holder.',
        );
    }

    public function testRollBackTheAuditEntryAndTheAssignmentTogether(): void
    {
        $veto = static function (ModelEvent $event): void {
            $event->isValid = false;
        };

        Event::on(
            AccountEvent::class,
            AccountEvent::EVENT_BEFORE_INSERT,
            $veto,
        );

        try {
            $this->service()->changeRole(RoleChange::ASSIGN, $this->member->getId(), 'editor', self::PASSWORD);

            self::fail(
                'A change that cannot be audited must stop.',
            );
        } catch (RuntimeException $failure) {
            self::assertSame(
                'Unable to record the account event.',
                $failure->getMessage(),
                'The failure must name the audit log.',
            );
        } finally {
            Event::off(
                AccountEvent::class,
                AccountEvent::EVENT_BEFORE_INSERT,
                $veto,
            );
        }

        self::assertSame(
            [],
            $this->auth->getAssignments($this->member->getId()),
            'An unrecorded change must not assign the role.',
        );
    }

    public function testTakeTurnsOnlyForTheAuthorizationFiles(): void
    {
        $id = $this->member->getId();

        $this->service()->changeRole(RoleChange::ASSIGN, $id, 'editor', self::PASSWORD);

        $turns = $this
            ->rows('account_attempt')
            ->select(['attempts', 'expires_at'])
            ->where(['bucket' => hash('sha256', 'yii-user:role-assignments')]);

        self::assertFalse(
            $turns->exists($this->db),
            'Rows of the RBAC tables need no turn.',
        );

        $directory = sys_get_temp_dir() . '/user-turns-' . bin2hex(random_bytes(12));

        FileHelper::createDirectory($directory, 0o700);

        try {
            $files = StaffRoles::files($directory);

            StaffRoles::install($files);

            $files->assign(
                $files->getRole('administrator') ?? self::fail('The role must exist.'),
                $this->operator->getId(),
            );

            $this->user->accessChecker = $files;

            $service = new Administration($this->db, $this->user, null, $files);

            $service->changeRole(RoleChange::ASSIGN, $id, 'editor', self::PASSWORD);
            $service->changeRole(RoleChange::REVOKE, $id, 'editor', self::PASSWORD);
        } finally {
            FileHelper::removeDirectory($directory);
        }

        $row = $turns->one($this->db);

        self::assertIsArray(
            $row,
            'The files need a shared turn.',
        );
        self::assertSame(
            [
                2,
                99_999_999_999,
            ],
            [
                Row::int($row, 'attempts'),
                Row::int($row, 'expires_at'),
            ],
            'Every change must hold the turn, and no purge may remove it.',
        );
    }

    /**
     * Revokes the operator's own role after the first permission check, as a concurrent request would.
     */
    public function testThrowForbiddenHttpExceptionWhenTheGrantIsRevokedBeforeTheLock(): void
    {
        $this->beforeLock($this->revokeOperator(...));

        try {
            $this->service()->changeRole(RoleChange::ASSIGN, $this->member->getId(), 'editor', self::PASSWORD);

            self::fail(
                'The change must use the grants that are stored when it holds the lock.',
            );
        } catch (ForbiddenHttpException $e) {
            self::assertSame(
                403,
                $e->statusCode,
                'The revoked grant must deny the change.',
            );
        }

        self::assertSame(
            [],
            $this->events($this->member),
            'A denied change must not be audited.',
        );
    }

    /**
     * @param 'guest'|'manager'|'self' $case Missing requirement.
     */
    #[TestWith(['guest'])]
    #[TestWith(['manager'])]
    #[TestWith(['self'])]
    public function testThrowForbiddenHttpExceptionWithoutARequirement(string $case): void
    {
        $service = $case === 'manager'
            ? new Administration($this->db, $this->user, null)
            : $this->service();

        if ($case === 'guest') {
            $this->user->setIdentity(null);
        }

        $id = $case === 'self' ? $this->operator->getId() : $this->member->getId();

        self::assertFalse(
            $service->allowsRoles($id),
            'The roles must not be offered.',
        );

        self::assertDenied(
            static fn(): mixed => $service->roles($id),
            'Reading the roles must be denied.',
        );
        self::assertDenied(
            static fn(): mixed => $service->changeRole(RoleChange::ASSIGN, $id, 'editor', self::PASSWORD),
            'Changing a role must be denied.',
        );

        self::assertFalse(
            $this->rows('account_attempt')->exists($this->db),
            'A denied change must not spend the password budget.',
        );
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->operator = StaffAccounts::enroll($this->db, 'operator', self::PASSWORD);
        $this->member = StaffAccounts::enroll($this->db, 'member', self::PASSWORD);

        $this->assign($this->operator, 'administrator');

        $this->user->setIdentity($this->operator);
    }

    /**
     * Runs a concurrent change once the password attempt is counted, immediately before the service locks the pair.
     *
     * @param Closure(): mixed $change Committed change from another request.
     */
    private function beforeLock(Closure $change): void
    {
        $interfered = false;

        $this->db->on(
            Connection::EVENT_BEGIN_TRANSACTION,
            function () use ($change, &$interfered): void {
                if (!$interfered && $this->rows('account_attempt')->exists($this->db)) {
                    $interfered = true;

                    $change();
                }
            },
        );
    }

    /**
     * Writes account columns directly.
     *
     * @param array<string, int> $columns New column values.
     */
    private function mark(AccountIdentity $account, array $columns): void
    {
        $this
            ->db
            ->createCommand()
            ->update(
                '{{%account}}',
                $columns,
                ['id' => $account->getId()],
            )
            ->execute();
    }

    /**
     * Revokes every role of the operator, as a committed change from another request would.
     */
    private function revokeOperator(): void
    {
        $this
            ->db
            ->createCommand()
            ->delete($this->auth->assignmentTable, ['user_id' => (string) $this->operator->getId()])
            ->execute();
    }
}
