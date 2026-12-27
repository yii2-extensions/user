<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\functional;

use PHPUnit\Framework\Attributes\{DataProviderExternal, Group, PreserveGlobalState, RunTestsInSeparateProcesses};
use yii\base\Event;
use yii\rbac\PhpManager;
use yii\web\{
    BadRequestHttpException,
    MethodNotAllowedHttpException,
    NotFoundHttpException,
    Response,
    User,
    UserEvent,
};
use yii2\extensions\user\admin\{Administration, CreationFailure};
use yii2\extensions\user\factor\AccountFactors;
use yii2\extensions\user\session\action\{AdminCreateAction, AdminRolesAction, AdminViewAction};
use yii2\extensions\user\session\{AccountIdentity, PasswordAuthentication};
use yii2\extensions\user\storage\Row;
use yii2\extensions\user\tests\provider\AdministrationAccountProvider;
use yii2\extensions\user\tests\support\{FactorClock, KnownAccountRule, StaffAccounts, StaffWebTestCase};

use function array_slice;
use function time;

/**
 * Functional tests for the pages of {@see AdminViewAction}, {@see AdminRolesAction} and {@see AdminCreateAction}, and
 * for the sign-in time that they show.
 *
 * {@see AdministrationAccountProvider} for test case data providers.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AdministrationAccountTest extends StaffWebTestCase
{
    private const array NEW_ACCOUNT = [
        'username' => 'created',
        'email' => 'created@example.test',
        'new_password' => 'first synthetic password',
        'password' => self::PASSWORD,
    ];

    public function testAssignAndRevokeARoleThroughItsReviewForms(): void
    {
        $id = (string) $this->member->getId();

        $target = [
            'id' => $id,
            'role' => 'editor',
        ];

        $roles = $this->page('admin-roles', query: ['id' => $id]);

        self::assertSame(
            [
                'administrator',
                'editor',
                'manager',
                'support',
            ],
            self::texts($roles, '//li//strong'),
            'Every role must be listed.',
        );
        self::assertSame(
            ["/people/admin-role-assign?id={$id}&role=editor"],
            self::texts($roles, '//li[2]/a/@href'),
            'A free role must link to its assignment.',
        );
        self::assertSame(
            ['Assign role editor'],
            self::texts($roles, '//li[2]/a/@aria-label'),
            'The link must have an accessible name.',
        );
        self::assertSame(
            [
                ["/people/admin-view?id={$id}"],
                ['Role editor'],
            ],
            [
                self::texts($roles, '//a[@class="ua-switch"]/@href'),
                self::texts($roles, '//li[2]/p'),
            ],
            'The page must describe the roles and link back to the account.',
        );

        $form = $this->page(
            'admin-role-assign',
            query: $target,
        );

        self::assertSame(
            [
                'Assign role',
                '/people/admin-role-assign',
                $id,
                'editor',
                "/people/admin-roles?id={$id}",
            ],
            [
                ...self::texts($form, '//h1'),
                ...self::texts($form, '//form/@action'),
                ...self::texts($form, '//input[@name="id"]/@value'),
                ...self::texts($form, '//input[@name="role"]/@value'),
                ...self::texts($form, '//a[@class="ua-switch"]/@href'),
            ],
            'The form must fix the target, the role and the change.',
        );
        self::assertStringContainsString(
            'This gives member every permission of the role editor.',
            $form,
            'The effect must be explained.',
        );
        self::assertSame(
            [],
            self::texts($form, '//*[@role="alert"]'),
            'A fresh form must not report an error.',
        );

        $rejected = $this->page(
            'admin-role-assign',
            [
                ...$target,
                'password' => 'incorrect',
            ],
        );

        self::assertSame(
            422,
            $this->app->getResponse()->getStatusCode(),
            'A rejected change must not look successful.',
        );
        self::assertCount(
            1,
            self::texts($rejected, '//*[@role="alert"]'),
            'A rejected change must report an error.',
        );

        $this->expectLocation(
            $this->dispatch('admin-role-assign', [...$target, 'password' => self::PASSWORD]),
            "/people/admin-roles?id={$id}",
        );

        $roles = $this->page(
            'admin-roles',
            query: ['id' => $id],
        );

        self::assertSame(
            ['Role assigned.'],
            self::texts($roles, '//*[@role="status"]'),
            'The operator must see a receipt.',
        );
        self::assertSame(
            ["/people/admin-role-revoke?id={$id}&role=editor"],
            self::texts($roles, '//li[2]/a/@href'),
            'A held role must link to its revocation.',
        );
        self::assertStringContainsString(
            'This removes the role editor from member.',
            $this->page('admin-role-revoke', query: $target),
            'The effect must be explained.',
        );

        $this->expectLocation(
            $this->dispatch('admin-role-revoke', [...$target, 'password' => self::PASSWORD]),
            "/people/admin-roles?id={$id}",
        );

        self::assertSame(
            ['Role revoked.'],
            self::texts($this->page('admin-roles', query: ['id' => $id]), '//*[@role="status"]'),
            'The operator must see a receipt.',
        );
        self::assertSame(
            [
                'Role revoked: editor',
                'Role assigned: editor',
            ],
            self::sorted(self::texts($this->page('admin-view', query: ['id' => $id]), '//tr[@data-key]/td[2]')),
            'The history must name the role.',
        );
    }

    public function testCreateAConfirmedAccountAndOpenIt(): void
    {
        $form = $this->page('admin-create');

        self::assertSame(
            [
                'email',
                'new_password',
                'password',
                'username',
            ],
            self::sorted(self::texts($form, '//form//input[not(@type="hidden")]/@name'), false),
            'The form must ask for the account and the operator password.',
        );

        $result = $this->dispatch('admin-create', self::NEW_ACCOUNT);
        $account = $this->account('created');

        $this->expectLocation($result, '/people/admin-view?id=' . $account['id']);

        self::assertNotNull(
            AccountIdentity::load($this->db, $account['id']),
            'The account must be confirmed.',
        );
        self::assertNotNull(
            (new PasswordAuthentication())->verify('created', 'first synthetic password'),
            'The owner must be able to sign in with the first password.',
        );

        $page = $this->page(
            'admin-view',
            query: ['id' => (string) $account['id']],
        );

        self::assertSame(
            [
                ['Account created. Its owner can sign in now.'],
                ['Created by staff', 'operator'],
            ],
            [
                self::texts($page, '//*[@role="status"]'),
                self::texts($page, '//tr[@data-key]/td[position() > 1]'),
            ],
            'The new account must open with a receipt and its creator.',
        );
        self::assertSame(
            [],
            $this->mail->messages,
            'A confirmed account needs no message.',
        );
    }

    public function testDescribeAnAccountWithItsProfileAndHistory(): void
    {
        $id = (string) $this->member->getId();

        $this->mark(
            $this->member,
            [
                'registered_at' => 1_700_000_000,
                'confirmed_at' => 1_700_000_060,
                'last_login_at' => 1_700_000_120,
            ],
        );
        $this
            ->db
            ->createCommand()
            ->insert('{{%profile}}', ['id' => $id, 'first_name' => '<b>Ann</b>', 'bio' => "One\nTwo"])
            ->execute();

        $operator = (string) $this->operator->getId();

        $this->event('3', $id, 'factor-enabled', $id, 100);
        $this->event('2', $id, 'custom-event', '999', 200);
        $this->event('1', $id, 'admin-unblock', $operator, 300);
        $this->event('4', $operator, 'admin-block', $id, 400);

        $page = $this->page(
            'admin-view',
            query: ['id' => $id],
        );

        self::assertSame(
            [
                'Username',
                'Email address',
                'Status',
                'Registered',
                'Confirmed',
                'Last sign-in',
                'Two-step verification',
                'Roles',
                'First name',
                'About',
            ],
            self::texts($page, '//table[contains(@class, "ua-details")]//th'),
            'Only known values must be listed.',
        );
        self::assertSame(
            [
                'member',
                'member@example.test',
                'Active',
                'Off',
                'None',
                '<b>Ann</b>',
                'One Two',
            ],
            self::texts($page, '//table[contains(@class, "ua-details")]//td[not(time)]'),
            'The values must be encoded text.',
        );
        self::assertSame(
            [
                '2023-11-14T22:13:20Z',
                '2023-11-14T22:14:20Z',
                '2023-11-14T22:15:20Z',
            ],
            self::texts($page, '//table[contains(@class, "ua-details")]//time/@datetime'),
            'Every date must be machine-readable.',
        );
        self::assertSame(
            [
                'Unblocked by staff', 'operator',
                'custom-event', 'Deleted account',
                'Two-step verification turned on', 'member',
            ],
            self::texts($page, '//tr[@data-key]/td[position() > 1]'),
            'The history must be the own one, newest first, with every actor.',
        );
        self::assertSame(
            [
                "/people/admin-block?id={$id}",
                "/people/admin-reset?id={$id}",
                "/people/admin-roles?id={$id}",
            ],
            self::texts($page, '//div[@class="ua-tools"]/a/@href'),
            'Every permitted action must be linked.',
        );

        $this->mark($this->member, ['blocked_at' => 1_700_000_180, 'factor_enabled_at' => 5]);
        $this->grant($this->member, 'editor', 'support');

        $page = $this->page(
            'admin-view',
            query: ['id' => $id],
        );

        self::assertSame(
            [
                'Blocked',
                'On',
                'editor, support',
            ],
            array_slice(self::texts($page, '//table[contains(@class, "ua-details")]//td[not(time)]'), 2, 3),
            'The state, the factor and the roles must be current.',
        );
        self::assertContains(
            '2023-11-14T22:16:20Z',
            self::texts($page, '//table[contains(@class, "ua-details")]//time/@datetime'),
            'The suspension date must be displayed.',
        );

        $this->app->getUser()->accessChecker = $this->auth;
        $this->app->clear('authManager');

        $page = $this->page(
            'admin-view',
            query: ['id' => $id],
        );

        self::assertNotContains(
            'Roles',
            self::texts($page, '//table[contains(@class, "ua-details")]//th'),
            'Without a manager the roles are unknown.',
        );
        self::assertSame(
            ["/people/admin-unblock?id={$id}"],
            self::texts($page, '//div[@class="ua-tools"]/a/@href'),
            'Without a manager the roles must not be linked.',
        );
    }

    public function testKeepARoleAssignedByAnotherProcess(): void
    {
        $id = (string) $this->member->getId();

        $other = new PhpManager(
            [
                'assignmentFile' => $this->auth->assignmentFile,
                'itemFile' => $this->auth->itemFile,
                'ruleFile' => $this->auth->ruleFile,
            ],
        );

        $support = $other->getRole('support');

        self::assertNotNull(
            $support,
            'Both managers must share the roles.',
        );

        $other->assign($support, $id);

        $this->expectLocation(
            $this->dispatch('admin-role-assign', ['id' => $id, 'role' => 'editor', 'password' => self::PASSWORD]),
            "/people/admin-roles?id={$id}",
        );

        $other->init();

        self::assertEqualsCanonicalizing(
            ['editor', 'support'],
            array_keys($other->getAssignments($id)),
            'The file must keep the assignment of the other process.',
        );
    }

    public function testPageTheHistory(): void
    {
        $id = (string) $this->member->getId();

        for ($i = 1; $i <= Administration::PAGE_SIZE + 1; ++$i) {
            $this->event((string) $i, $id, "event-{$i}", $id, $i);
        }

        $first = $this->page(
            'admin-view',
            query: [
                'id' => $id,
                'per-page' => '1',
            ],
        );

        self::assertCount(
            Administration::PAGE_SIZE,
            self::texts($first, '//tr[@data-key]'),
            'The size of the history page is fixed.',
        );
        self::assertSame(
            ["/people/admin-view?id={$id}&page=2"],
            self::texts($first, '//li[@class="next"]/a/@href'),
            'Older events must be linked.',
        );
        self::assertSame(
            ['event-1'],
            self::texts($this->page('admin-view', query: ['id' => $id, 'page' => '2']), '//tr[@data-key]/td[2]'),
            'The oldest event must be on the last page.',
        );

        $this->expectException(NotFoundHttpException::class);

        $this->dispatch('admin-view', query: ['id' => $id, 'page' => '0']);
    }

    public function testReceiveTheCreationInTheDirectoryWithoutAccessToTheNewAccount(): void
    {
        $rule = new KnownAccountRule();
        $view = $this->auth->getPermission('accounts.view');

        self::assertNotNull(
            $view,
            'The fixture permission must exist.',
        );

        $this->auth->add($rule);

        $view->ruleName = $rule->name;

        $this->auth->update('accounts.view', $view);

        $this->expectLocation(
            $this->dispatch('admin-create', self::NEW_ACCOUNT),
            '/people/admin',
        );

        self::assertSame(
            ['Account created. Its owner can sign in now.'],
            self::texts($this->page('admin'), '//*[@role="status"]'),
            'The operator must see the receipt on a page that the rule permits.',
        );
    }

    /**
     * @param array<string, mixed> $input Fields that replace the valid ones.
     */
    #[DataProviderExternal(AdministrationAccountProvider::class, 'rejectedAccounts')]
    public function testRejectAnAccountAndKeepTheSubmittedIdentifiers(
        array $input,
        string $message,
        string $username,
        string $email,
    ): void {
        $page = $this->page(
            'admin-create',
            [
                ...self::NEW_ACCOUNT,
                ...$input,
            ],
        );

        self::assertSame(
            422,
            $this->app->getResponse()->getStatusCode(),
            'A rejected account must not look successful.',
        );
        self::assertSame(
            [
                [$message],
                [$username],
                [$email],
            ],
            [
                self::texts($page, '//*[@role="alert"]'),
                self::texts($page, '//input[@name="username"]/@value') + [''],
                self::texts($page, '//input[@name="email"]/@value') + [''],
            ],
            'The reason must be reported next to the submitted identifiers.',
        );
        self::assertStringNotContainsString(
            'first synthetic password',
            $page,
            'A password must never be displayed again.',
        );
        self::assertSame(
            2,
            (int) $this->rows('account')->count('*', $this->db),
            'Nothing may be stored.',
        );
    }

    public function testRevealATakenIdentifierOnlyAfterThePassword(): void
    {
        $service = new Administration($this->db, $this->app->getUser(), null, $this->auth);

        self::assertSame(
            CreationFailure::DENIED,
            $service->create('member', 'other@example.test', 'first synthetic password', 'incorrect'),
            'A wrong password must hide who is registered.',
        );
        self::assertSame(
            CreationFailure::TAKEN,
            $service->create('member', 'other@example.test', 'first synthetic password', self::PASSWORD),
            'A verified operator must learn the reason.',
        );
    }

    public function testShowAReceiptOnlyForItsOwnAccount(): void
    {
        $id = (string) $this->member->getId();

        $other = StaffAccounts::enroll($this->db, 'other', self::PASSWORD);

        // The browser never follows the redirect, for example because its tab was closed.
        $this->dispatch(
            'admin-role-assign',
            [
                'id' => $id,
                'role' => 'editor',
                'password' => self::PASSWORD,
            ],
        );

        self::assertTrue(
            $this->app->getSession()->hasFlash("yii2-user.staff:people/admin-roles:{$id}"),
            'The receipt must name the module, the page and the account.',
        );
        self::assertSame(
            [],
            self::texts(
                $this->page('admin-roles', query: ['id' => (string) $other->getId()]),
                '//*[@role="status"]',
            ),
            'The roles of another account must not claim a change.',
        );
        self::assertSame(
            ['Role assigned.'],
            self::texts($this->page('admin-roles', query: ['id' => $id]), '//*[@role="status"]'),
            'The receipt must wait for its account.',
        );
    }

    public function testStoreTheTimeOfACompletedSignInOnly(): void
    {
        $clock = new FactorClock();

        $device = $clock->device();

        $this->module->authenticator = $device;

        $user = $this->app->getUser();

        $user->logout(false);

        $login = [
            'username' => 'member',
            'password' => self::PASSWORD,
        ];

        $before = time();

        $this->page(
            'login',
            [
                ...$login,
                'password' => 'incorrect',
            ],
        );

        self::assertNull(
            $this->account('member')['last_login_at'],
            'A failed sign-in must not count.',
        );

        $veto = static function (UserEvent $event): void {
            $event->isValid = false;
        };

        Event::on(
            User::class,
            User::EVENT_BEFORE_LOGIN,
            $veto,
        );

        $this->page('login', $login);

        Event::off(
            User::class,
            User::EVENT_BEFORE_LOGIN,
            $veto,
        );

        self::assertNull(
            $this->account('member')['last_login_at'],
            'A refused session must not count.',
        );

        $this->expectRoute($this->dispatch('login', $login), 'security');

        self::assertThat(
            Row::int($this->account('member'), 'last_login_at'),
            self::logicalAnd(self::greaterThanOrEqual($before), self::lessThanOrEqual(time())),
            'A completed sign-in must store its time.',
        );
        self::assertNull(
            $this->account('operator')['last_login_at'],
            'Other accounts must not change.',
        );

        $service = new AccountFactors($this->db, $device);

        $ticket = $service->begin($this->member, self::PASSWORD);
        $setup = $service->provisioning($this->member, $ticket);

        self::assertNotNull(
            $setup,
            'The setup key must be available.',
        );
        self::assertIsArray(
            $service->activate($this->member, $ticket, $clock->code($setup['secret'])),
            'The authenticator must be active.',
        );

        $this->mark($this->member, ['last_login_at' => null]);

        $user->logout(false);

        $this->expectRoute($this->dispatch('login', $login), 'challenge');

        self::assertNull(
            $this->account('member')['last_login_at'],
            'The password alone must not count for an enrolled account.',
        );

        $clock->timestamp += 30;

        $this->expectRoute($this->dispatch('challenge', ['code' => $clock->code($setup['secret'])]), 'security');

        self::assertNotNull(
            $this->account('member')['last_login_at'],
            'The second factor must complete the sign-in.',
        );
    }

    /**
     * @param list<string> $roles Roles of the operator.
     * @param array<string, string> $query Parameters besides the member ID.
     * @param bool $submits Whether the route accepts a submission.
     */
    #[DataProviderExternal(AdministrationAccountProvider::class, 'deniedRoutes')]
    public function testThrowForbiddenHttpExceptionWithoutTheGrantOfTheRoute(
        array $roles,
        string $route,
        array $query,
        bool $submits,
    ): void {
        $this->grant($this->operator, ...$roles);

        $query = ['id' => (string) $this->member->getId(), ...$query];

        self::assertDenied(
            fn(): mixed => $this->dispatch($route, query: $query),
            'Opening the route must require its grant.',
        );

        if ($submits) {
            self::assertDenied(
                fn(): mixed => $this->dispatch($route, [...self::NEW_ACCOUNT, ...$query]),
                'Submitting to the route must require its grant.',
            );
        }

        self::assertSame(
            [[], 2],
            [
                $this->auth->getAssignments($this->member->getId()),
                (int) $this->rows('account')->count('*', $this->db),
            ],
            'A denied request must store nothing.',
        );
    }

    /**
     * @param array<string, mixed> $query Query parameters.
     */
    #[DataProviderExternal(AdministrationAccountProvider::class, 'unknownTargets')]
    public function testThrowNotFoundHttpExceptionForAnUnknownTarget(string $route, array $query): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->dispatch($route, query: ['id' => (string) $this->member->getId(), ...$query]);
    }

    public function testThrowWhenARequestSkipsItsMethodOrToken(): void
    {
        $overviews = [
            'admin',
            'admin-roles',
            'admin-view',
        ];
        $forms = [
            'admin-create',
            'admin-role-assign',
            'admin-role-revoke',
        ];

        foreach ($overviews as $route) {
            try {
                $this->dispatch($route, ['id' => (string) $this->member->getId()]);

                self::fail(
                    'An overview must refuse a submission.',
                );
            } catch (MethodNotAllowedHttpException $e) {
                self::assertSame(
                    405,
                    $e->statusCode,
                    'An overview must accept GET only.',
                );
            }
        }

        $body = ['id' => (string) $this->member->getId(), 'role' => 'editor', ...self::NEW_ACCOUNT];

        foreach ($forms as $route) {
            try {
                $this->dispatch($route, $body, csrf: false);

                self::fail(
                    'A submission must carry the CSRF token.',
                );
            } catch (BadRequestHttpException $e) {
                self::assertSame(
                    400,
                    $e->statusCode,
                    'A submission without the token must be refused.',
                );
            }
        }
    }

    /**
     * Reads one stored account.
     *
     * @return array{id: int|string, last_login_at: mixed} Stored values.
     */
    private function account(string $username): array
    {
        $row = $this
            ->rows('account')
            ->where(['username' => $username])
            ->one($this->db);

        self::assertIsArray(
            $row,
            'The account must exist.',
        );

        return ['id' => Row::id($row, 'id'), 'last_login_at' => $row['last_login_at'] ?? null];
    }

    /**
     * Stores an audit event directly.
     */
    private function event(string $id, string $account, string $operation, string $actor, int $time): void
    {
        $this
            ->db
            ->createCommand()
            ->insert(
                '{{%account_event}}',
                [
                    'id' => $id,
                    'account_id' => $account,
                    'actor_id' => $actor,
                    'operation' => $operation,
                    'occurred_at' => $time,
                ],
            )
            ->execute();
    }

    /**
     * Checks the complete target of a redirect.
     */
    private function expectLocation(mixed $result, string $location): void
    {
        self::assertInstanceOf(
            Response::class,
            $result,
            'The form must redirect after success.',
        );
        self::assertSame(
            [303, "https://accounts.example.test{$location}"],
            [$result->getStatusCode(), $result->getHeaders()->get('Location')],
            'The redirect must open the affected page.',
        );
    }

    /**
     * Sorts texts whose order the test does not check.
     *
     * @param list<string> $texts Texts to sort.
     *
     * @return list<string> Sorted texts.
     */
    private static function sorted(array $texts, bool $descending = true): array
    {
        $descending ? rsort($texts) : sort($texts);

        return $texts;
    }
}
