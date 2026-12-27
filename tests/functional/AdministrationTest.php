<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\functional;

use PDO;
use PHPUnit\Framework\Attributes\{Group, PreserveGlobalState, RunTestsInSeparateProcesses};
use RuntimeException;
use Yii;
use yii\base\{Event, ModelEvent};
use yii\helpers\FileHelper;
use yii\web\{ForbiddenHttpException, NotFoundHttpException};
use yii2\extensions\user\admin\Administration;
use yii2\extensions\user\factor\AccountFactors;
use yii2\extensions\user\session\AccountIdentity;
use yii2\extensions\user\storage\AccountEvent;
use yii2\extensions\user\tests\support\{FactorClock, StaffAccess, StaffAccounts, WebTestCase};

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

        foreach ([$this->page('admin'), $this->page('admin-block', query: ['id' => $id])] as $markup) {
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

    public function testHideResetWhenNoSenderIsConfigured(): void
    {
        [, $target] = $this->staff();

        $this
            ->module
            ->passwordReset = null;

        $directory = $this->page('admin');

        self::assertStringContainsString(
            'Block for member',
            $directory,
            'Operations without mail must stay available.',
        );
        self::assertStringNotContainsString(
            'Send reset link for member',
            $directory,
            'A reset must not be offered without a sender.',
        );

        try {
            $this->dispatch('admin-reset', ['id' => (string) $target->getId(), 'password' => self::PASSWORD]);

            self::fail(
                'A reset without a configured sender must be denied.',
            );
        } catch (ForbiddenHttpException $e) {
            self::assertSame(
                403,
                $e->statusCode,
                'The missing sender must deny the operation.',
            );
        }

        self::assertFalse(
            $this->rows('account_link')->exists($this->db),
            'No link may be stored without a sender.',
        );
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

        self::assertNotNull(
            $pending,
            'The setup ticket must be issued.',
        );

        $setup = $service->provisioning($target, $pending);

        self::assertNotNull(
            $setup,
            'The setup key must be available.',
        );

        $seed = $setup['secret'];
        $activated = $service->activate($target, $pending, $clock->code($seed));

        self::assertIsArray(
            $activated,
            'The target authenticator must be active.',
        );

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
            $this->page('admin'),
            'The operator must see a receipt.',
        );
        self::assertStringNotContainsString(
            'Account blocked.',
            $this->page('admin'),
            'The receipt must be shown only once.',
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

        $operator = AccountIdentity::load($this->db, $actor->getId());

        self::assertNotNull(
            $operator,
            'The operator account must stay active.',
        );
        self::assertTrue(
            $operator->validateAuthKey($actor->getAuthKey()),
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

    public function testListStatusAndPermittedActionsForEachEntry(): void
    {
        [, $target] = $this->staff();

        $id = (string) $target->getId();

        $directory = $this->page('admin');

        self::assertSame(
            2,
            substr_count($directory, '>Active</span>'),
            'Both confirmed accounts must be listed as active.',
        );
        self::assertStringContainsString(
            'href="/people/admin-block?id=' . $id . '"',
            $directory,
            'The block link must carry the target ID.',
        );
        self::assertStringContainsString(
            'href="/people/admin-reset?id=' . $id . '"',
            $directory,
            'The reset link must carry the target ID.',
        );
        self::assertStringNotContainsString(
            'Unblock for member',
            $directory,
            'An active account cannot be unblocked.',
        );

        $this->mark($id, ['confirmed_at' => 0]);

        $directory = $this->page('admin');

        self::assertSame(
            1,
            substr_count($directory, '>Awaiting confirmation</span>'),
            'The unconfirmed account must be listed as pending.',
        );
        self::assertSame(
            1,
            substr_count($directory, '>Active</span>'),
            'Only the operator must remain listed as active.',
        );
        self::assertStringContainsString(
            'Block for member',
            $directory,
            'A pending account can still be blocked.',
        );
        self::assertStringNotContainsString(
            'Send reset link for member',
            $directory,
            'A pending account cannot receive a reset link.',
        );

        $this->mark($id, ['confirmed_at' => time(), 'blocked_at' => time()]);

        $directory = $this->page('admin');

        self::assertSame(
            1,
            substr_count($directory, '>Blocked</span>'),
            'The suspended account must be listed as blocked.',
        );
        self::assertStringContainsString(
            'href="/people/admin-unblock?id=' . $id . '"',
            $directory,
            'The unblock link must carry the target ID.',
        );
        self::assertStringNotContainsString(
            'Block for member',
            $directory,
            'A blocked account cannot be blocked again.',
        );
        self::assertStringNotContainsString(
            'Send reset link for member',
            $directory,
            'A blocked account cannot receive a reset link.',
        );
    }

    public function testPageDirectoryWithNeighbourLinks(): void
    {
        [, $target] = $this->staff();

        $this->crowd(38, (int) $target->getId());

        $first = $this->page('admin');

        self::assertStringContainsString(
            '>extra20<',
            $first,
            'The first page must end with the twentieth account.',
        );
        self::assertStringNotContainsString(
            '>extra21<',
            $first,
            'The lookahead entry must stay off the page.',
        );
        self::assertStringContainsString(
            'href="/people/admin?page=2"',
            $first,
            'A further page must be linked.',
        );
        self::assertStringNotContainsString(
            '>Previous</a>',
            $first,
            'The first page has no predecessor.',
        );

        $second = $this->page('admin', query: ['page' => '2']);

        self::assertStringContainsString(
            '>extra21<',
            $second,
            'The second page must start after the first.',
        );
        self::assertStringContainsString(
            '>operator<',
            $second,
            'The second page must hold twenty accounts.',
        );
        self::assertStringNotContainsString(
            '>extra20<',
            $second,
            'Pages must not overlap.',
        );
        self::assertStringNotContainsString(
            '>extra01<',
            $second,
            'The second page must not restart the list.',
        );
        self::assertStringContainsString(
            'href="/people/admin?page=1"',
            $second,
            'The previous page must be linked.',
        );
        self::assertStringNotContainsString(
            '>Next</a>',
            $second,
            'A full last page has no successor.',
        );
        self::assertStringContainsString(
            'No accounts on this page.',
            $this->page('admin', query: ['page' => '3']),
            'A page past the end must be empty.',
        );
    }

    public function testReadStatusFromDriverThatReturnsNumericText(): void
    {
        [, $target] = $this->staff();

        $id = (string) $target->getId();

        $this->mark($id, ['confirmed_at' => 0]);
        $this
            ->db
            ->getMasterPdo()
            ->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);

        $directory = $this->page('admin');

        self::assertSame(
            1,
            substr_count($directory, '>Awaiting confirmation</span>'),
            'A textual zero must still mean pending.',
        );
        self::assertStringNotContainsString(
            'Send reset link for member',
            $directory,
            'A textual zero must not allow a reset.',
        );
        self::assertStringNotContainsString(
            'Unblock for member',
            $directory,
            'A textual zero must not mean blocked.',
        );

        $this->expectRoute(
            $this->dispatch('admin-block', ['id' => $id, 'password' => self::PASSWORD]),
            'admin',
        );

        self::assertSame(
            1,
            substr_count($this->page('admin'), '>Blocked</span>'),
            'A textual timestamp must mean blocked.',
        );
    }

    public function testRejectSelfBlockAndRecheckPermissionsAfterReview(): void
    {
        [$actor, $target, $access] = $this->staff();

        $id = (string) $target->getId();

        $directory = $this->page('admin');

        self::assertStringContainsString(
            'Block for member',
            $directory,
            'The authorized action needs an accessible name.',
        );
        self::assertStringContainsString(
            '>member@example.test<',
            $directory,
            'The directory grant includes the mailboxes.',
        );
        self::assertStringNotContainsString(
            'Block for operator',
            $directory,
            'The directory must hide self-suspension.',
        );
        self::assertStringContainsString(
            'current-password',
            $this->page('admin-block', query: ['id' => $id]),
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

    public function testRenderHostViewForReviewForm(): void
    {
        [, $target] = $this->staff();

        $id = (string) $target->getId();

        $directory = sys_get_temp_dir() . '/user-staff-views-' . bin2hex(random_bytes(12));

        FileHelper::createDirectory($directory, 0o700);

        try {
            file_put_contents(
                $directory . '/review.php',
                '<p id="host-review"><?= implode("|", [$id, $username, $operation->value, $title, $actionUrl, '
                . '$adminUrl, $invalid ? "rejected" : "fresh"]) ?></p>',
            );

            Yii::setAlias('@staffViews', $directory);

            $this->module->views = ['admin-block' => '@staffViews/review.php'];

            $markup = $this->page('admin-block', query: ['id' => $id]);
            $packaged = $this->page('admin-reset', query: ['id' => $id]);
        } finally {
            FileHelper::removeDirectory($directory);
        }

        self::assertStringContainsString(
            '<p id="host-review">' . $id . '|member|accounts.block|Block account|/people/admin-block|/people/admin|fresh</p>',
            $markup,
            'The host view must receive every review value.',
        );
        self::assertStringNotContainsString(
            'class="ua-form"',
            $markup,
            'Packaged markup must not render.',
        );
        self::assertStringNotContainsString(
            'host-review',
            $packaged,
            'An override must apply only to its own action.',
        );
    }

    public function testRenderReviewFormForEachOperation(): void
    {
        [, $target] = $this->staff();

        $id = (string) $target->getId();

        $block = $this->page('admin-block', query: ['id' => $id]);

        self::assertStringContainsString(
            '<h1>Block account</h1>',
            $block,
            'The form must name the suspension.',
        );
        self::assertStringContainsString(
            'This signs member out',
            $block,
            'The hint must explain the suspension.',
        );
        self::assertStringContainsString(
            'action="/people/admin-block"',
            $block,
            'The form must post to its own operation.',
        );
        self::assertStringContainsString(
            'name="id" value="' . $id . '"',
            $block,
            'The form must carry the target ID.',
        );
        self::assertStringContainsString(
            'href="/people/admin"',
            $block,
            'The form must link back to the directory.',
        );
        self::assertStringNotContainsString(
            'Check your password',
            $block,
            'A fresh form must not report an error.',
        );

        $reset = $this->page('admin-reset', query: ['id' => $id]);

        self::assertStringContainsString(
            '<h1>Send reset link</h1>',
            $reset,
            'The form must name the reset.',
        );
        self::assertStringContainsString(
            'Only the registered email address for member',
            $reset,
            'The hint must explain the recipient.',
        );

        $rejected = $this->page('admin-reset', ['id' => $id, 'password' => 'incorrect']);

        self::assertStringContainsString(
            'Check your password',
            $rejected,
            'A rejected change must report an error.',
        );
        self::assertSame(
            422,
            $this->app->getResponse()->getStatusCode(),
            'A rejected change must not look successful.',
        );

        $this->mark($id, ['blocked_at' => time()]);

        $unblock = $this->page('admin-unblock', query: ['id' => $id]);

        self::assertStringContainsString(
            '<h1>Unblock account</h1>',
            $unblock,
            'The form must name the restoration.',
        );
        self::assertStringContainsString(
            'This restores access for member',
            $unblock,
            'The hint must explain the restoration.',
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

    public function testThrowForbiddenHttpExceptionWhenReviewLacksItsGrant(): void
    {
        [, $target, $access] = $this->staff();

        $access->grants = ['accounts.view', 'accounts.administrator'];

        $this->expectException(ForbiddenHttpException::class);

        $this->dispatch('admin-block', query: ['id' => (string) $target->getId()]);
    }

    public function testThrowNotFoundHttpExceptionForMalformedPageNumber(): void
    {
        $this->staff();

        foreach (['0', '01', '-1', '1234567', 'two', "2\n", ['2']] as $page) {
            try {
                $this->dispatch('admin', query: ['page' => $page]);

                self::fail(
                    'A malformed page number must not render a directory.',
                );
            } catch (NotFoundHttpException $e) {
                self::assertSame(
                    404,
                    $e->statusCode,
                    'A malformed page number must not be found.',
                );
            }
        }
    }

    public function testThrowNotFoundHttpExceptionWhenStaffRoutesAreDisabled(): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->dispatch('admin');
    }

    public function testThrowNotFoundHttpExceptionWhenTargetIsUnknownOrIneligible(): void
    {
        [$actor, $target] = $this->staff();

        $requests = [
            ['admin-unblock', null, ['id' => (string) $target->getId()]],
            ['admin-block', null, ['id' => [(string) $target->getId()]]],
            ['admin-block', null, []],
            ['admin-block', ['id' => [(string) $target->getId()], 'password' => self::PASSWORD], []],
        ];

        foreach ($requests as [$route, $body, $query]) {
            try {
                $this->dispatch($route, $body, $query);

                self::fail(
                    'An ineligible or malformed target must not render a review form.',
                );
            } catch (NotFoundHttpException $e) {
                self::assertSame(
                    404,
                    $e->statusCode,
                    'An ineligible or malformed target must not be found.',
                );
            }
        }

        $this
            ->app
            ->getUser()
            ->accessChecker = new StaffAccess($actor->getId(), 999, self::GRANTS);

        $this->expectException(NotFoundHttpException::class);

        $this->dispatch('admin-block', query: ['id' => '999']);
    }

    /**
     * Adds confirmed accounts named `extra01` onwards with IDs above the existing ones, storing the highest ID first.
     *
     * @param int $count Number of accounts to add.
     * @param int $last Highest account ID already in use.
     */
    private function crowd(int $count, int $last): void
    {
        for ($i = $count; $i >= 1; --$i) {
            $name = sprintf('extra%02d', $i);

            $this
                ->db
                ->createCommand()
                ->insert('{{%identity}}', ['id' => $last + $i, 'auth_key' => bin2hex(random_bytes(16))])
                ->execute();
            $this
                ->db
                ->createCommand()
                ->insert(
                    '{{%account}}',
                    [
                        'id' => $last + $i,
                        'username' => $name,
                        'email' => $name . '@example.test',
                        'password_hash' => 'unusable',
                        'confirmed_at' => time(),
                    ],
                )
                ->execute();
        }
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
     * Enables staff routes and supplies a target distinct from the signed-in operator.
     *
     * @return array{AccountIdentity, AccountIdentity, StaffAccess} Operator, distinct target and host access checker.
     */
    private function staff(): array
    {
        $this
            ->module
            ->enableAdministration = true;

        $actor = StaffAccounts::enroll($this->db, 'operator', self::PASSWORD);
        $target = StaffAccounts::enroll($this->db, 'member', self::PASSWORD);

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
