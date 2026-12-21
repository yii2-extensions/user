<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\functional;

use PHPUnit\Framework\Attributes\{Group, PreserveGlobalState, RunTestsInSeparateProcesses};
use RuntimeException;
use yii\base\{Event, ModelEvent};
use yii\web\{ForbiddenHttpException, NotFoundHttpException};
use yii2\extensions\user\admin\Administration;
use yii2\extensions\user\factor\AccountFactors;
use yii2\extensions\user\session\AccountIdentity;
use yii2\extensions\user\storage\AccountEvent;
use yii2\extensions\user\tests\support\{FactorClock, StaffAccess, WebTestCase};

/**
 * Functional tests for {@see Administration} with live host permission checks and transactional account changes.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AdministrationTest extends WebTestCase
{
    private const array GRANTS = [
        'accounts.view',
        'accounts.administrator',
        'accounts.block',
        'accounts.unblock',
        'accounts.reset',
    ];

    public function testEncodeHostileUsernamesInStaffPages(): void
    {
        [, $target] = $this->staff();

        $id = (string) $target->getId();

        $hostile = '<i>"x\'</i>';

        $this
            ->db
            ->createCommand()
            ->update('{{%account}}', ['username' => $hostile], ['id' => $id])
            ->execute();

        foreach ([$this->dispatch('admin'), $this->dispatch('admin-block', query: ['id' => $id])] as $markup) {
            self::assertStringNotContainsString(
                $hostile,
                $markup,
                'The stored username must be encoded.',
            );
            self::assertStringContainsString(
                '&lt;i&gt;&quot;x&#039;&lt;/i&gt;',
                $markup,
                'The username must remain visible.',
            );
        }
    }

    public function testIssueResetAndRevokeOnlyTargetSessionsAndLinks(): void
    {
        [$actor, $target] = $this->staff();

        $id = (string) $target->getId();

        $body = [
            'id' => $id,
            'password' => self::PASSWORD,
        ];

        $clock = new FactorClock();
        $service = new AccountFactors($this->db, $clock->device());

        $pending = $service->begin($target, self::PASSWORD);
        $seed = $service->provisioning($target, $pending)['secret'];
        $activated = $service->activate($target, $pending, $clock->code($seed));

        $target = $activated['identity'];

        $this->dispatch('admin-reset', ['id' => $id, 'password' => 'incorrect']);

        self::assertSame(
            422,
            $this->app->getResponse()->getStatusCode(),
            'An incorrect operator password must fail.',
        );
        self::assertSame(
            [],
            $this->mail->messages,
            'Reauthentication must precede mail.',
        );

        $this->expectRoute(
            $this->dispatch('admin-reset', $body + ['email' => 'alternate@example.test', 'blocked_at' => 1]),
            'admin',
        );

        self::assertCount(
            1,
            $this->mail->messages,
            'Only one reset link should be issued.',
        );
        self::assertSame(
            'member@example.test',
            $this->mail->messages[0]['email'],
            'The recipient must be the stored mailbox.',
        );
        self::assertTrue(
            $this->rows('account_link')->exists($this->db),
            'The reset link must be committed.',
        );
        self::assertNotNull(
            AccountIdentity::load($this->db, $id),
            'Issuing a link must not change status.',
        );

        $this->expectRoute(
            $this->dispatch('admin-block', $body),
            'admin',
        );

        self::assertNull(
            AccountIdentity::load($this->db, $id),
            'A blocked identity must leave active sessions.',
        );
        self::assertFalse(
            $this->rows('account_link')->exists($this->db),
            'Suspension must revoke outstanding links.',
        );
        self::assertStringContainsString(
            'Account blocked.',
            $this->dispatch('admin'),
            'The operator must see a receipt.',
        );

        $this->expectRoute(
            $this->dispatch('admin-unblock', $body),
            'admin',
        );

        $restored = AccountIdentity::load($this->db, $id);

        self::assertNotNull(
            $restored,
            'A confirmed owner must be eligible after restoration.',
        );
        self::assertFalse(
            $restored->validateAuthKey($target->getAuthKey()),
            'Restoring must not revive old sessions.',
        );
        self::assertTrue(
            AccountFactors::enrolled($this->db, $restored),
            'Enrolled devices must survive suspension.',
        );
        self::assertTrue(
            AccountIdentity::load($this->db, $actor->getId())->validateAuthKey($actor->getAuthKey()),
            'The operator session must survive.',
        );

        $events = $this
            ->rows('account_event')
            ->where(['account_id' => $id, 'actor_id' => $actor->getId()])
            ->select('operation')
            ->column($this->db);

        sort($events);

        self::assertSame(
            [
                'admin-block',
                'admin-reset',
                'admin-unblock',
            ],
            $events,
            'Only successful changes must name the staff actor.',
        );
    }

    public function testRejectSelfBlockAndRecheckPermissionsAfterReview(): void
    {
        [$actor, $target, $access] = $this->staff();

        $id = (string) $target->getId();

        $directory = $this->dispatch('admin');

        self::assertStringContainsString(
            'Block for member',
            $directory,
            'The authorized action needs an accessible name.',
        );
        self::assertStringNotContainsString(
            '@example.test',
            $directory,
            'The directory must omit mailboxes.',
        );
        self::assertStringNotContainsString(
            'Block for operator',
            $directory,
            'The directory must hide self-suspension.',
        );
        self::assertStringContainsString(
            'current-password',
            $this->dispatch('admin-block', query: ['id' => $id]),
            'The operator must reauthenticate.',
        );

        $access->grants = ['accounts.view', 'accounts.block'];

        try {
            $this->dispatch('admin-block', ['id' => $id, 'password' => self::PASSWORD]);

            self::fail(
                'A delegated grant alone must not allow blocking the last administrator.',
            );
        } catch (ForbiddenHttpException $e) {
            self::assertSame(
                403,
                $e->statusCode,
                'Revoked administrator rights must take effect immediately.',
            );
        }

        $this
            ->app
            ->getUser()
            ->accessChecker = new StaffAccess($actor->getId(), $actor->getId(), self::GRANTS);

        try {
            $this->dispatch('admin-block', ['id' => (string) $actor->getId(), 'password' => self::PASSWORD]);

            self::fail(
                'An operator must not suspend their own account.',
            );
        } catch (ForbiddenHttpException $e) {
            self::assertSame(
                403,
                $e->statusCode,
                'An explicit self-target grant must still fail.',
            );
        }

        self::assertFalse(
            $this->rows('account_event')->exists($this->db),
            'No denied change may produce a success event.',
        );
        self::assertNotNull(
            AccountIdentity::load($this->db, $id),
            'The target must remain active.',
        );
    }

    public function testRollBackResetWhenAuditIsUnavailable(): void
    {
        [, $target] = $this->staff();

        $veto = static function (ModelEvent $event): void {
            $event->isValid = false;
        };

        Event::on(
            AccountEvent::class,
            AccountEvent::EVENT_BEFORE_INSERT,
            $veto,
        );

        try {
            $this->dispatch('admin-reset', ['id' => (string) $target->getId(), 'password' => self::PASSWORD]);

            self::fail(
                'A rejected audit event must abort the reset request.',
            );
        } catch (RuntimeException $failure) {
            self::assertNull(
                $failure->getPrevious(),
                'The operator must see no raw database error chain.',
            );
        } finally {
            Event::off(
                AccountEvent::class,
                AccountEvent::EVENT_BEFORE_INSERT,
                $veto,
            );
        }

        self::assertFalse(
            $this->rows('account_link')->exists($this->db),
            'An unrecorded request cannot persist a link.',
        );
        self::assertSame(
            [],
            $this->mail->messages,
            'Delivery must wait for a successful commit.',
        );
    }

    public function testThrowForbiddenHttpExceptionWhenNoCheckerIsConfigured(): void
    {
        $this
            ->module
            ->enableAdministration = true;

        $this
            ->app
            ->getUser()
            ->switchIdentity($this->member());

        $this->expectException(ForbiddenHttpException::class);

        $this->dispatch('admin');
    }

    public function testThrowNotFoundHttpExceptionWhenStaffRoutesAreDisabled(): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->dispatch('admin');
    }

    /**
     * Enables staff routes and supplies a target distinct from the signed-in operator.
     *
     * @return array{AccountIdentity, AccountIdentity, StaffAccess} Operator, distinct target and host access checker.
     */
    private function staff(): array
    {
        $this
            ->module
            ->enableAdministration = true;

        $actor = $this->member('operator');
        $target = $this->member();

        $access = new StaffAccess($actor->getId(), $target->getId(), self::GRANTS);

        $this
            ->app
            ->getUser()->accessChecker = $access;
        $this
            ->app
            ->getUser()
            ->switchIdentity($actor);

        return [
            $actor,
            $target,
            $access,
        ];
    }
}
