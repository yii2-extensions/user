<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\integration;

use Closure;
use PHPUnit\Framework\Attributes\{Group, TestWith};
use Yii;
use yii\db\Connection;
use yii\log\Logger;
use yii\web\{ForbiddenHttpException, User};
use yii2\extensions\user\admin\{Administration, Operation};
use yii2\extensions\user\session\AccountIdentity;
use yii2\extensions\user\storage\Attempt;
use yii2\extensions\user\tests\support\{DatabaseTestCase, Mailbox, StaffAccess, StaffAccounts};

/**
 * Integration tests for {@see Administration} authorization, reauthentication, locking and audit rules.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
final class AdministrationRulesTest extends DatabaseTestCase
{
    private const array GRANTS = [
        'accounts.view',
        'accounts.administrator',
        'accounts.block',
        'accounts.unblock',
        'accounts.reset',
    ];

    private bool $interfered = false;
    private Mailbox $mail;
    private User $user;

    public function testAllowOnlyCanonicalTargetsOtherThanTheOperator(): void
    {
        [$actor, $target, $access] = $this->staff();

        $service = $this->service();

        self::assertTrue(
            $service->allows(Operation::BLOCK, (string) $target->getId()),
            'A granted operator may block the target.',
        );
        self::assertTrue(
            $service->allows(Operation::BLOCK, (int) $target->getId()),
            'An integer ID must be checked like its decimal text.',
        );

        $access->grants = ['accounts.administrator', 'accounts.block'];

        self::assertFalse(
            $service->allows(Operation::BLOCK, (string) $target->getId()),
            'An operation grant without the directory grant must be denied.',
        );

        foreach (['0', '01', '1 ', '+1', '1234567890123456789'] as $id) {
            $this->user->accessChecker = new StaffAccess($actor->getId(), $id, self::GRANTS);

            self::assertFalse(
                $service->allows(Operation::BLOCK, $id),
                'A target ID that is not canonical must be denied.',
            );
        }

        $this->user->accessChecker = new StaffAccess($actor->getId(), $actor->getId(), self::GRANTS);

        self::assertFalse(
            $service->allows(Operation::BLOCK, (int) $actor->getId()),
            'An operator must not target their own account.',
        );

        $numeric = AccountIdentity::fromRow(['id' => (int) $actor->getId(), 'auth_key' => $actor->getAuthKey()]);

        self::assertNotNull(
            $numeric,
            'The fixture identity must carry an integer ID.',
        );

        $this->user->setIdentity($numeric);

        self::assertFalse(
            $service->allows(Operation::BLOCK, (string) $actor->getId()),
            'An integer session ID must still match its own target.',
        );
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testBlockTargetWhateverTheRegistrationOrder(bool $operatorFirst): void
    {
        [$actor, $target] = $this->staff($operatorFirst);

        self::assertSame(
            $operatorFirst,
            (int) $actor->getId() < (int) $target->getId(),
            'The fixture must control which account has the lower ID.',
        );
        Yii::getLogger()->flush();

        self::assertTrue(
            $this->service()->change(Operation::BLOCK, $target->getId(), self::PASSWORD),
            'An authorized suspension must be committed.',
        );

        $locks = [];

        foreach (Yii::getLogger()->messages as $message) {
            [$sql, $level] = $message;

            if (
                $level === Logger::LEVEL_INFO
                && is_string($sql)
                && str_starts_with($sql, 'UPDATE')
                && str_contains($sql, 'revision')
            ) {
                // Only the operator's lock also requires an active, confirmed account.
                $locks[] = str_contains($sql, 'confirmed_at') ? 'operator' : 'target';
            }
        }

        self::assertSame(
            $operatorFirst ? ['operator', 'target'] : ['target', 'operator'],
            $locks,
            'The row with the lower ID must be locked first.',
        );
        self::assertNull(
            AccountIdentity::load($this->db, $target->getId()),
            'The target must be suspended.',
        );
        self::assertNotNull(
            AccountIdentity::load($this->db, $actor->getId()),
            'The operator must remain active.',
        );
        self::assertSame(
            ['admin-block'],
            $this->events($target->getId()),
            'The audit log must name the suspension.',
        );
    }

    public function testCheckDirectoryGrantOnEveryCall(): void
    {
        [, , $access] = $this->staff();

        $user = $this->user;

        self::assertTrue(
            Administration::canView($user),
            'A signed-in operator with the grant must see the directory.',
        );

        $access->grants = [];

        self::assertFalse(
            Administration::canView($user),
            'A revoked grant must apply within the same request.',
        );

        $access->grants = self::GRANTS;

        $user->setIdentity(null);

        self::assertFalse(
            Administration::canView($user),
            'A guest must never see the directory.',
        );
    }

    public function testRefuseChangeAfterPasswordBudgetIsSpent(): void
    {
        [$actor, $target] = $this->staff();

        for ($i = 0; $i < 5; ++$i) {
            self::assertTrue(
                Attempt::take($this->db, 'reauth:' . $actor->getId()),
                'The shared budget must allow five password checks.',
            );
        }

        self::assertFalse(
            $this->service()->change(Operation::BLOCK, $target->getId(), self::PASSWORD),
            'The correct password must not bypass a spent budget.',
        );
        self::assertNotNull(
            AccountIdentity::load($this->db, $target->getId()),
            'The target must remain active.',
        );
        self::assertSame(
            [],
            $this->events($target->getId()),
            'A throttled request must not be audited as a change.',
        );
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testRefuseChangeWhenOperatorIsSuspendedBeforeTheLock(bool $operatorFirst): void
    {
        [$actor, $target] = $this->staff($operatorFirst);

        $this->beforeLock(fn() => $this->mark($actor->getId(), ['blocked_at' => time()]));

        self::assertFalse(
            $this->service()->change(Operation::BLOCK, $target->getId(), self::PASSWORD),
            'A suspended operator must not complete a change.',
        );
        self::assertTrue(
            $this->interfered,
            'The suspension must land before the lock.',
        );
        self::assertNotNull(
            AccountIdentity::load($this->db, $target->getId()),
            'The target must remain active.',
        );
        self::assertSame(
            [],
            $this->events($target->getId()),
            'A refused change must not be audited.',
        );
    }

    public function testRefuseChangeWhenOperatorSessionIsRevokedBeforeTheLock(): void
    {
        [$actor, $target] = $this->staff();

        $this->beforeLock(
            fn() => $this
                ->db
                ->createCommand()
                ->update('{{%identity}}', ['auth_key' => bin2hex(random_bytes(16))], ['id' => $actor->getId()])
                ->execute(),
        );

        self::assertFalse(
            $this->service()->change(Operation::BLOCK, $target->getId(), self::PASSWORD),
            'A revoked session must not complete a change.',
        );
        self::assertTrue(
            $this->interfered,
            'The revocation must land before the lock.',
        );
        self::assertNotNull(
            AccountIdentity::load($this->db, $target->getId()),
            'The target must remain active.',
        );
    }

    public function testRefuseTransitionThatNoLongerApplies(): void
    {
        [, $target] = $this->staff();

        $id = $target->getId();

        $service = $this->service();

        self::assertFalse(
            $service->change(Operation::UNBLOCK, $id, self::PASSWORD),
            'An active account cannot be unblocked.',
        );

        $this->mark($id, ['confirmed_at' => 0]);

        self::assertFalse(
            $service->change(Operation::RESET, $id, self::PASSWORD),
            'A pending account cannot receive a reset link.',
        );

        $this->mark($id, ['confirmed_at' => time(), 'blocked_at' => time()]);

        self::assertFalse(
            $service->change(Operation::BLOCK, $id, self::PASSWORD),
            'A blocked account cannot be blocked again.',
        );
        self::assertFalse(
            $service->change(Operation::RESET, $id, self::PASSWORD),
            'A blocked account cannot receive a reset link.',
        );
        self::assertSame(
            [],
            $this->events($id),
            'A refused transition must not be audited.',
        );
        self::assertSame(
            [],
            $this->mail->messages,
            'A refused transition must not send mail.',
        );
        self::assertFalse(
            $this->rows('account_link')->exists($this->db),
            'A refused transition must not store a link.',
        );
    }

    public function testRevokeTargetConfirmationsAndNameEachTransition(): void
    {
        [$actor, $target] = $this->staff();

        $id = $target->getId();

        $this->mark($id, ['confirmed_at' => 0]);

        foreach ([$id, $actor->getId()] as $owner) {
            $this
                ->db
                ->createCommand()
                ->insert(
                    '{{%account_confirmation}}',
                    [
                        'account_id' => $owner,
                        'email' => 'pending' . $owner . '@example.test',
                        'digest' => hash('sha256', 'pending' . $owner),
                        'issued_at' => time(),
                        'expires_at' => time() + 3600,
                    ],
                )
                ->execute();
        }

        $service = $this->service();

        self::assertTrue(
            $service->change(Operation::BLOCK, $id, self::PASSWORD),
            'A pending account can be suspended.',
        );
        self::assertFalse(
            $this->rows('account_confirmation')->where(['account_id' => $id])->exists($this->db),
            'The target confirmation link must be revoked.',
        );
        self::assertTrue(
            $this->rows('account_confirmation')->where(['account_id' => $actor->getId()])->exists($this->db),
            'Confirmation links of other accounts must survive.',
        );
        self::assertSame(
            ['admin-block'],
            $this->events($id),
            'The audit log must name the suspension.',
        );
        self::assertTrue(
            $service->change(Operation::UNBLOCK, $id, self::PASSWORD),
            'A suspended account can be restored.',
        );
        self::assertSame(
            ['admin-block', 'admin-unblock'],
            $this->events($id),
            'The audit log must name the restoration.',
        );
        self::assertSame(
            0,
            (int) $this->rows('account')->select('blocked_at')->where(['id' => $id])->scalar($this->db),
            'The restored account must carry no suspension time.',
        );
        self::assertSame(
            0,
            (int) $this->rows('account')->select('blocked_at')->where(['id' => $actor->getId()])->scalar($this->db),
            'The operator status must not change.',
        );
    }

    public function testThrottleRepeatedResetForTheSameAccount(): void
    {
        [, $target] = $this->staff();

        $service = $this->service();

        self::assertTrue(
            $service->change(Operation::RESET, $target->getId(), self::PASSWORD),
            'The first reset must be issued.',
        );
        self::assertFalse(
            $service->change(Operation::RESET, $target->getId(), self::PASSWORD),
            'A second reset inside the cooldown must be refused.',
        );
        self::assertCount(
            1,
            $this->mail->messages,
            'Only the first reset may send mail.',
        );
        self::assertSame(
            ['admin-reset'],
            $this->events($target->getId()),
            'Only the issued reset must be audited.',
        );
    }

    public function testThrowForbiddenHttpExceptionWhenDeniedChangeCarriesWrongPassword(): void
    {
        [, $target, $access] = $this->staff();

        $access->grants = ['accounts.view'];

        $service = $this->service();

        try {
            $service->change(Operation::BLOCK, $target->getId(), 'incorrect');

            self::fail(
                'A change without its grant must be denied before the password is checked.',
            );
        } catch (ForbiddenHttpException $e) {
            self::assertSame(
                403,
                $e->statusCode,
                'A missing grant must deny the change.',
            );
        }

        self::assertFalse(
            $this->rows('account_attempt')->exists($this->db),
            'A denied change must not spend the password budget.',
        );

        $access->grants = self::GRANTS;

        $this->user->setIdentity(null);

        $this->expectException(ForbiddenHttpException::class);

        $service->change(Operation::BLOCK, $target->getId(), self::PASSWORD);
    }

    public function testThrowForbiddenHttpExceptionWhenGrantIsRevokedBeforeTheLock(): void
    {
        [, $target, $access] = $this->staff();

        $this->beforeLock(
            static function () use ($access): void {
                $access->grants = ['accounts.view'];
            },
        );

        try {
            $this->service()->change(Operation::BLOCK, $target->getId(), self::PASSWORD);

            self::fail(
                'A grant revoked during the request must stop the change.',
            );
        } catch (ForbiddenHttpException $e) {
            self::assertSame(
                403,
                $e->statusCode,
                'The revoked grant must deny the change.',
            );
        }

        self::assertTrue(
            $this->interfered,
            'The revocation must land before the lock.',
        );
        self::assertNotNull(
            AccountIdentity::load($this->db, $target->getId()),
            'The target must remain active.',
        );
        self::assertSame(
            [],
            $this->events($target->getId()),
            'A denied change must not be audited.',
        );
    }

    /**
     * Prepares a sessionless Yii user and a mailbox that captures reset links.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->mail = new Mailbox();
        $this->user = new User(['identityClass' => AccountIdentity::class, 'enableSession' => false]);
    }

    /**
     * Runs a concurrent change once the password attempt is counted, immediately before the service locks the pair.
     *
     * @param Closure(): mixed $change Committed change from another request.
     */
    private function beforeLock(Closure $change): void
    {
        $this->db->on(
            Connection::EVENT_BEGIN_TRANSACTION,
            function () use ($change): void {
                if (!$this->interfered && $this->rows('account_attempt')->exists($this->db)) {
                    $this->interfered = true;

                    $change();
                }
            },
        );
    }

    /**
     * Reads the audited operations of one account in alphabetical order.
     *
     * @param int|string $id Account whose audit entries are read.
     *
     * @return array<mixed> Recorded operation names.
     */
    private function events(int|string $id): array
    {
        $events = $this
            ->rows('account_event')
            ->where(['account_id' => $id])
            ->select('operation')
            ->column($this->db);

        sort($events);

        return $events;
    }

    /**
     * Writes account columns directly, as a committed change from another request would.
     *
     * @param int|string $id Account to update.
     * @param array<string, int|string> $columns New column values.
     */
    private function mark(int|string $id, array $columns): void
    {
        $this
            ->db
            ->createCommand()
            ->update('{{%account}}', $columns, ['id' => $id])
            ->execute();
    }

    /**
     * Builds the service for the fixture operator, with the test mailbox as the reset sender.
     */
    private function service(): Administration
    {
        return new Administration($this->db, $this->user, $this->mail->sender('reset'));
    }

    /**
     * Signs in an operator with every staff grant for one distinct target.
     *
     * @param bool $operatorFirst Whether the operator is stored first and so receives the lower ID.
     *
     * @return array{AccountIdentity, AccountIdentity, StaffAccess} Operator, distinct target and host access checker.
     */
    private function staff(bool $operatorFirst = true): array
    {
        if ($operatorFirst) {
            $actor = StaffAccounts::enroll($this->db, 'operator', self::PASSWORD);
            $target = StaffAccounts::enroll($this->db, 'member', self::PASSWORD);
        } else {
            $target = StaffAccounts::enroll($this->db, 'member', self::PASSWORD);
            $actor = StaffAccounts::enroll($this->db, 'operator', self::PASSWORD);
        }

        $access = new StaffAccess($actor->getId(), $target->getId(), self::GRANTS);

        $this->user->accessChecker = $access;

        $this->user->setIdentity($actor);

        return [
            $actor,
            $target,
            $access,
        ];
    }
}
