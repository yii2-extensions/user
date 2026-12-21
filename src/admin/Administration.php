<?php

declare(strict_types=1);

namespace yii2\extensions\user\admin;

use SensitiveParameter;
use yii\db\{Connection, Expression};
use yii\web\{ForbiddenHttpException, User};
use yii2\extensions\user\confirmation\ConfirmationRecord;
use yii2\extensions\user\link\{AccountLinks, LinkSender};
use yii2\extensions\user\registration\{AccountRecord, IdentityRecord, RegistrationCommand};
use yii2\extensions\user\session\{AccountIdentity, PasswordAuthentication};
use yii2\extensions\user\storage\{AccountEvent, AccountStorage, Attempt};

use function is_array;
use function preg_match;
use function time;

/**
 * Applies per-target host authorization, serializes staff changes and records their actor in the account audit log.
 */
final readonly class Administration
{
    /**
     * Maximum number of public directory entries displayed at once.
     */
    public const int PAGE_SIZE = 20;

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
     */
    public function __construct(private Connection $db, private User $user, private LinkSender|null $reset)
    {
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

        return preg_match('/\A[1-9][0-9]{0,17}\z/', $id) === 1
            && self::canView($this->user)
            && $id !== (string) $this->user->getId()
            && ($operation !== Operation::RESET || $this->reset !== null)
            && ($operation !== Operation::BLOCK || $this->user->can('accounts.administrator', [], false))
            && $this->user->can($operation->value, ['accountId' => $id], false);
    }

    /**
     * Requires an authenticated staff member with the host's directory grant.
     *
     * @param User $user Current Yii user with the host authorization checker.
     */
    public static function canView(User $user): bool
    {
        return $user->getIdentity() instanceof AccountIdentity && $user->can('accounts.view', [], false);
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

        if (
            !Attempt::take($this->db, 'reauth:' . $actor->getId())
            || !(new PasswordAuthentication())->reauthenticate($this->db, $actor, $password)
        ) {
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

            if ($row === null || !$operation->applies($row)) {
                return false;
            }

            if ($operation === Operation::RESET) {
                $token = AccountLinks::prepareReset(
                    $id,
                    $row['email'],
                );

                if ($token === null) {
                    return false;
                }

                AccountEvent::record(
                    'admin-reset',
                    $id,
                    $actor->getId(),
                );

                return [
                    'email' => $row['email'],
                    'token' => $token,
                ];
            }

            $blocking = $operation === Operation::BLOCK;

            $status = ['blocked_at' => $blocking ? time() : 0];

            if (AccountRecord::updateAll($status, ['id' => $id, 'blocked_at' => $row['blocked_at']]) !== 1) {
                return false;
            }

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
            $this->reset?->deliver($result['email'], $result['token']);
        }

        return $result !== false;
    }

    /**
     * Reads only the fields required to review a permitted operation.
     *
     * @param Operation $operation Staff change under review.
     * @param int|string $id Canonical target account ID.
     *
     * @throws ForbiddenHttpException if staff cannot access this action for the target.
     *
     * @return array<string, int|string>|null Current entry, or `null` if the state has changed.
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

        return $row !== null && $operation->applies($row)
            ? $row
            : null;
    }

    /**
     * Reads an ordered page and one extra entry for detecting a next page.
     *
     * @param int $page One-based page number.
     *
     * @throws ForbiddenHttpException if the host denies directory access.
     *
     * @return list<array<string, int|string>> Account IDs, names and status timestamps.
     */
    public function page(int $page): array
    {
        if (!self::canView($this->user)) {
            throw new ForbiddenHttpException();
        }

        return AccountRecord::find()
            ->select(self::FIELDS)
            ->orderBy(['id' => SORT_ASC])
            ->offset(($page - 1) * self::PAGE_SIZE)
            ->limit(self::PAGE_SIZE + 1)
            ->asArray()
            ->all(RegistrationCommand::connectionFor($this->db));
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

        $lockTarget = static fn(): bool => AccountRecord::updateAll(
            ['revision' => new Expression('[[revision]] + 1')],
            ['id' => $target],
        ) === 1;

        $locked = (int) $id < (int) $target
            ? AccountRecord::lockActive($id) && $lockTarget()
            : $lockTarget() && AccountRecord::lockActive($id);

        return $locked && $actor->validateAuthKey(
            IdentityRecord::find()
                ->select('auth_key')
                ->where(['id' => $id])
                ->scalar(),
        );
    }
}
