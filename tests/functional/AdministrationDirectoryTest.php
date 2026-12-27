<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\functional;

use PHPUnit\Framework\Attributes\{DataProviderExternal, Group, PreserveGlobalState, RunTestsInSeparateProcesses};
use yii2\extensions\user\admin\{AccountSearch, Administration};
use yii2\extensions\user\session\AccountGrid;
use yii2\extensions\user\session\action\AdminAction;
use yii2\extensions\user\tests\provider\AdministrationDirectoryProvider;
use yii2\extensions\user\tests\support\{StaffAccounts, StaffWebTestCase, ViewContract};

/**
 * Functional tests for the directory page of {@see AdminAction} and the variables of every administration view.
 *
 * {@see AdministrationDirectoryProvider} for test case data providers.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AdministrationDirectoryTest extends StaffWebTestCase
{
    public function testEncodeFiltersAndKeepOrderAndPageSizeInEveryLink(): void
    {
        $hostile = '"><i>';

        $markup = $this->page(
            'admin',
            query: [
                'username' => $hostile,
                'email' => $hostile,
                'role' => $hostile,
            ],
        );

        self::assertStringNotContainsString(
            '<i>',
            $markup,
            'A filter must be encoded.',
        );
        self::assertStringContainsString(
            'value="&quot;&gt;&lt;i&gt;"',
            $markup,
            'The filter must be displayed again.',
        );

        $markup = $this->page(
            'admin',
            query: [
                'username' => 'e',
                'sort' => '-email',
                'per-page' => '1',
                'page' => '1',
            ],
        );

        self::assertSame(
            [
                'sort' => '-email',
                'per-page' => '1',
            ],
            [
                'sort' => self::attribute($markup, '//form//input[@name="sort"]/@value'),
                'per-page' => self::attribute($markup, '//form//input[@name="per-page"]/@value'),
            ],
            'A new search must keep the order and the page size.',
        );
        self::assertSame(
            '/people/admin?username=e&sort=-email&per-page=1&page=2',
            self::attribute($markup, '//ul[@class="ua-pager"]/li[@class="next"]/a/@href'),
            'The next page must keep the filters.',
        );
        self::assertSame(
            '/people/admin?username=e&sort=email&per-page=1&page=1',
            self::attribute($markup, '//th[@aria-sort="descending"]/a/@href'),
            'The active header must reverse the order.',
        );
        self::assertSame(
            ['Clear filters'],
            self::texts($markup, '//a[@href="/people/admin"]'),
            'An active filter must be removable.',
        );

        $markup = $this->page('admin');

        self::assertSame(
            [[], []],
            [
                self::texts($markup, '//form//input[@type="hidden"]'),
                self::texts($markup, '//a[@href="/people/admin"]'),
            ],
            'The default page must carry neither hidden settings nor a reset link.',
        );
    }

    public function testHideRoleFilterWithoutAnAuthorizationManager(): void
    {
        self::assertSame(
            [
                'Any',
                'administrator',
                'editor', 'manager',
                'support',
            ],
            self::texts($this->page('admin'), '//select[@name="role"]/option'),
            'Every role must be selectable.',
        );
        self::assertSame(
            ['operator'],
            self::texts($this->page('admin', query: ['role' => 'administrator']), '//tbody/tr/td[1]'),
            'The integer IDs of the file manager must be compared too.',
        );

        $this->withoutManager();

        self::assertSame(
            [],
            self::texts($this->page('admin'), '//select[@name="role"]'),
            'Without a manager there is no role to select.',
        );

        $markup = $this->page(
            'admin',
            query: ['role' => 'editor'],
        );

        self::assertSame(
            ['Unknown role.'],
            self::texts($markup, '//*[@role="alert"]'),
            'A role filter that cannot apply must be reported.',
        );
        self::assertStringContainsString(
            'No accounts on this page.',
            $markup,
            'A filter that cannot apply must not list every account.',
        );
    }

    public function testKeepTheEntriesOfTheFirstRelease(): void
    {
        $this->module->views = ['admin' => '@app/support/views/entries.php'];

        $states = [
            'active' => [false, false],
            'pending' => [false, true],
            'blocked' => [true, false],
        ];

        foreach ($states as $status => [$blocked, $pending]) {
            $this->mark($this->member, ['confirmed_at' => $pending ? 0 : 1, 'blocked_at' => $blocked ? 1 : 0]);

            self::assertSame(
                [json_encode(['member', $status, $blocked, $pending], JSON_THROW_ON_ERROR)],
                self::texts($this->page('admin'), '//li[1]'),
                'Both flags must agree with the status.',
            );
        }
    }

    public function testLinkBackFromAPagePastTheEnd(): void
    {
        $markup = $this->page(
            'admin',
            query: ['page' => '3'],
        );

        self::assertSame(
            ['No accounts on this page.'],
            self::texts($markup, '//tbody//td'),
            'The empty page must say so.',
        );
        self::assertSame(
            ['/people/admin?page=2'],
            self::texts($markup, '//a[.="Previous"]/@href'),
            'The previous page must be linked.',
        );
        self::assertSame(
            [],
            self::texts($this->page('admin', query: ['username' => 'nobody']), '//a[.="Previous"]'),
            'An empty first page has no predecessor.',
        );
    }

    public function testListEveryColumnAndLink(): void
    {
        $this->mark($this->member, ['registered_at' => 1_700_000_000, 'last_login_at' => 1_700_086_400]);

        $markup = $this->page('admin');

        $id = $this->member->getId();

        self::assertSame(
            [
                'Username',
                'Email address',
                'Status',
                'Registered',
                'Last sign-in',
                'Actions',
            ],
            self::texts($markup, '//thead//th'),
            'Every column must be labeled.',
        );
        self::assertSame(
            [
                'member',
                'member@example.test',
                'Active',
            ],
            self::texts($markup, '//tbody/tr[1]/td[position() < 4]'),
            'The first row must describe the member.',
        );
        self::assertSame(
            [
                '2023-11-14T22:13:20Z',
                '2023-11-15T22:13:20Z',
            ],
            self::texts($markup, '//tbody/tr[1]//time/@datetime'),
            'Both dates must be machine-readable.',
        );
        self::assertSame(
            [
                'Unknown',
                'Not recorded',
            ],
            self::texts($markup, '//tbody/tr[2]/td[position() > 3 and position() < 6]'),
            'Missing dates must be named, not invented.',
        );
        self::assertSame(
            "/people/admin-view?id={$id}",
            self::attribute($markup, '//tbody/tr[1]/td[1]/a/@href'),
            'The username must link to the details.',
        );
        self::assertSame(
            ['Accounts: 2'],
            self::texts($markup, '//div[@class="ua-tools"]/span'),
            'The total must be displayed.',
        );
        self::assertSame(
            ['Create account'],
            self::texts($markup, '//a[@href="/people/admin-create"]'),
            'A permitted operator must reach the creation form.',
        );

        $this->grant($this->operator, 'support');

        self::assertSame(
            [],
            self::texts($this->page('admin'), '//a[@href="/people/admin-create"]'),
            'The creation form must be hidden without its grant.',
        );
    }

    public function testListWithoutClientScript(): void
    {
        $cell = AccountGrid::cell(
            ['entry'],
            static fn(string $entry): string => $entry,
        );

        self::assertSame(
            'entry',
            $cell([], 1, 0),
            'A cell must read the entry at the position of its row.',
        );
        self::assertSame(
            '',
            $cell([], 2, 1),
            'A row without an entry must stay empty.',
        );

        $id = (string) $this->member->getId();

        self::assertSame(
            [
                'Account pages',
                '0',
                'ascending',
                'col',
            ],
            [
                self::attribute($this->page('admin'), '//div[@role="region"]/@aria-label'),
                self::attribute($this->page('admin'), '//div[@role="region"]/@tabindex'),
                self::attribute($this->page('admin'), '//th[@scope="col"]/@aria-sort'),
                self::attribute($this->page('admin'), '//th[last()]/@scope'),
            ],
            'The scrollable table and its order must be accessible.',
        );

        $markup = $this->page(
            'admin',
            query: ['per-page' => '1'],
        );

        self::assertSame(
            [
                'ua-table',
                'ua-wide',
                'ua-pager',
                'Account pages',
            ],
            [
                self::attribute($markup, '//div[contains(@class, "ua-grid")]/div[1]/table/@class'),
                self::attribute($markup, '//div[contains(@class, "ua-grid")]/div[1]/@class'),
                self::attribute($markup, '//div[contains(@class, "ua-grid")]/div/following-sibling::ul/@class'),
                self::attribute($markup, '//ul/@aria-label'),
            ],
            'The package stylesheet must find the table and the pages.',
        );
        self::assertSame(
            ['Next'],
            self::texts($markup, '//li[@class="next"]'),
            'The link to the next page must be labeled.',
        );
        self::assertSame(
            ['No accounts on this page.'],
            self::texts($this->page('admin', query: ['username' => 'nobody']), '//tbody//*[@class="ua-hint"]'),
            'The empty text must be styled.',
        );

        $pages = [
            $this->page('admin'),
            $this->page('admin-view', query: ['id' => $id]),
        ];

        foreach ($pages as $markup) {
            self::assertSame(
                [],
                self::texts($markup, '//script'),
                'No page may need a script.',
            );
            self::assertCount(
                1,
                self::texts($markup, '//link/@href'),
                'Only the package stylesheet may be published.',
            );
            self::assertStringNotContainsStringIgnoringCase(
                'jquery',
                $markup,
                'jQuery must not be registered.',
            );
        }
    }

    /**
     * @param array<string, string> $query Parameters besides the member ID.
     */
    #[DataProviderExternal(AdministrationDirectoryProvider::class, 'pages')]
    public function testPassTheContractOfTheViewToAHostTemplate(string $page, array $query): void
    {
        $this->module->views = [$page => '@app/support/views/variables.php'];

        $this->grant($this->member, 'support');

        $query = ['id' => (string) $this->member->getId(), ...$query];

        self::assertSame(
            ViewContract::variables($page),
            self::texts($this->page($page, query: $query), '//li'),
            'The guide must list what the page receives.',
        );
    }

    public function testPassTheNeighbouringPagesToAHostTemplate(): void
    {
        $this->module->views = ['admin' => '@app/support/views/pages.php'];

        StaffAccounts::enroll($this->db, 'third', self::PASSWORD);

        $pages = [
            '1' => [
                null,
                '/people/admin?per-page=1&page=2',
            ],
            '2' => [
                '/people/admin?per-page=1&page=1',
                '/people/admin?per-page=1&page=3',
            ],
            '3' => [
                '/people/admin?per-page=1&page=2',
                null,
            ],
        ];

        foreach ($pages as $page => $expected) {
            self::assertSame(
                [json_encode($expected, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)],
                self::texts($this->page('admin', query: ['per-page' => '1', 'page' => (string) $page]), '//li'),
                "Page {$page} must link to its neighbours.",
            );
        }
    }

    public function testThrowForbiddenHttpExceptionWithoutTheDirectoryGrant(): void
    {
        $this->grant($this->operator, 'editor');

        $service = $this->service();

        self::assertDenied(
            static fn(): mixed => $service->search(new AccountSearch()),
            'The search must require the directory grant.',
        );
        self::assertDenied(
            static fn(): mixed => $service->roleNames(),
            'The role names must require the directory grant.',
        );
        self::assertDenied(
            static fn(): mixed => $service->page(1),
            'The original page must require the directory grant.',
        );
        self::assertDenied(
            fn(): mixed => $this->dispatch('admin'),
            'The route must require the directory grant.',
        );
    }

    /**
     * Returns the first value that an expression selects.
     */
    private static function attribute(string $markup, string $expression): string
    {
        return self::texts($markup, $expression)[0] ?? '';
    }

    /**
     * Builds the service for the signed-in operator.
     */
    private function service(): Administration
    {
        return new Administration($this->db, $this->app->getUser(), null, $this->auth);
    }

    /**
     * Keeps the operator's grants but removes the application's `authManager` component.
     */
    private function withoutManager(): void
    {
        $this
            ->app
            ->getUser()
            ->accessChecker = $this->auth;

        $this->app->clear('authManager');
    }
}
