<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\integration;

use PDO;
use PHPUnit\Framework\Attributes\{DataProviderExternal, Group};
use Yii;
use yii\data\{ActiveDataProvider, Sort};
use yii\db\{Connection, Query};
use yii\web\Request;
use yii2\extensions\user\admin\{AccountSearch, Administration};
use yii2\extensions\user\session\AccountIdentity;
use yii2\extensions\user\tests\provider\AccountSearchProvider;
use yii2\extensions\user\tests\support\{RoleTestCase, StaffAccounts};

use function array_chunk;
use function array_column;
use function array_diff;
use function array_keys;
use function array_values;
use function count;
use function explode;
use function preg_match_all;
use function range;

/**
 * Integration tests for {@see Administration::search()} and {@see AccountSearch} on the configured engine.
 *
 * {@see AccountSearchProvider} for test case data providers.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
final class AccountSearchTest extends RoleTestCase
{
    private AccountIdentity $member;
    private AccountIdentity $operator;

    #[DataProviderExternal(AccountSearchProvider::class, 'pageSizes')]
    public function testBoundTheRequestedPageSize(string $requested, int $expected): void
    {
        $pagination = $this->search(['per-page' => $requested])->getPagination();

        self::assertNotFalse(
            $pagination,
            'The directory must be paged.',
        );
        self::assertSame(
            $expected,
            $pagination->getPageSize(),
            'The page size must stay within its limits.',
        );
    }

    public function testFilterByARoleWithMoreHoldersThanOneListAccepts(): void
    {
        // More numeric IDs than SQL Server binds or Oracle lists, and IDs of another user store.
        $holders = [
            ...range(100_000, 102_200),
            'guest',
            '01',
            "1' OR '1'='1",
        ];
        $rows = [];

        foreach ($holders as $holder) {
            $rows[] = ['editor', (string) $holder, 1];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            $this
                ->db
                ->createCommand()
                ->batchInsert($this->auth->assignmentTable, ['item_name', 'user_id', 'created_at'], $chunk)
                ->execute();
        }

        $this->assign($this->member, 'editor');

        self::assertSame(
            ['member'],
            $this->usernames(['role' => 'editor']),
            'Every holder must be compared, and only canonical IDs.',
        );

        $query = $this->search(['role' => 'editor'])->query;

        self::assertInstanceOf(
            Query::class,
            $query,
            'The provider must hold a query.',
        );

        preg_match_all('/ IN \(([^)]*)\)/', $query->createCommand($this->db)->getRawSql(), $lists);

        $sizes = [];

        foreach ($lists[1] as $list) {
            $sizes[] = count(explode(',', $list));
        }

        self::assertSame(
            [1000, 1000, 203],
            $sizes,
            'No list may exceed the limit of Oracle.',
        );
    }

    /**
     * @param array<string, mixed> $query Query parameters.
     * @param list<string> $expected Usernames in order.
     */
    #[DataProviderExternal(AccountSearchProvider::class, 'filters')]
    public function testFilterByEveryCriterion(array $query, array $expected): void
    {
        $this->population();

        self::assertSame(
            $expected,
            $this->usernames($query),
            'Only the matching accounts must be listed.',
        );
    }

    public function testKeepAPagePastTheEndEmpty(): void
    {
        $default = $this->search([])->getPagination();

        self::assertNotFalse(
            $default,
            'The directory must be paged.',
        );
        self::assertSame(
            Administration::PAGE_SIZE,
            $default->getPageSize(),
            'The default size must match the public constant.',
        );
        self::assertSame(
            [],
            $this->search(['page' => '9'])->getModels(),
            'A page past the end must not repeat the last one.',
        );
    }

    public function testLoadOnlyTextFromTheRequest(): void
    {
        $filter = new AccountSearch();

        self::assertTrue(
            $filter->load(['username' => ' Mem ', 'email' => ['x'], 'page' => '2']),
            'Text parameters must be loaded.',
        );
        self::assertTrue(
            $filter->validate(),
            'The filters must be valid.',
        );
        self::assertSame(
            ['email' => '', 'role' => '', 'status' => '', 'username' => 'mem'],
            $filter->getAttributes(),
            'The filters must be canonical, and other types ignored.',
        );
        self::assertTrue(
            $filter->load(['Filter' => ['username' => 'other']], 'Filter'),
            'A host may group the filters.',
        );
        self::assertSame(
            'other',
            $filter->username,
            'The grouped filter must be loaded.',
        );
        self::assertFalse(
            $filter->load(['Filter' => 'text'], 'Filter'),
            'A group must be an array.',
        );
        self::assertFalse(
            $filter->load([]),
            'An empty request loads nothing.',
        );
    }

    public function testOrderTheOriginalPageByUsername(): void
    {
        $alpha = StaffAccounts::enroll($this->db, 'alpha', self::PASSWORD);

        self::assertSame(
            ['alpha', 'member', 'operator'],
            array_column($this->service()->page(1), 'username'),
            'The page must not follow the account IDs, which some engines assign at random.',
        );
        self::assertSame(
            (string) $alpha->getId(),
            (string) ($this->service()->page(1)[0]['id'] ?? ''),
            'Every entry must name its account.',
        );

        for ($i = 0; $i < Administration::PAGE_SIZE; ++$i) {
            StaffAccounts::enroll($this->db, "extra{$i}", self::PASSWORD);
        }

        self::assertSame(
            [Administration::PAGE_SIZE + 1, 3],
            [count($this->service()->page(1)), count($this->service()->page(2))],
            'An extra entry must reveal the next page.',
        );
    }

    #[DataProviderExternal(AccountSearchProvider::class, 'dateOrders')]
    public function testPlaceUnknownDatesLastInBothDirections(string $order): void
    {
        $sort = $this->search(['sort' => $order])->getSort();

        self::assertInstanceOf(
            Sort::class,
            $sort,
            'The directory must be sortable.',
        );
        self::assertCount(
            3,
            $sort->getOrders(),
            'The order must place unknown dates and break ties.',
        );
    }

    public function testReadOnlyAllowlistedColumns(): void
    {
        $provider = $this->search([]);

        $row = $provider->getModels()[0] ?? null;

        self::assertIsArray(
            $row,
            'The rows must be arrays.',
        );
        self::assertSame(
            [
                'id',
                'username',
                'email',
                'confirmed_at',
                'blocked_at',
                'registered_at',
                'last_login_at',
                'factor_enabled_at',
            ],
            // Yii 2.0 adds the row number of its Oracle pagination.
            array_values(array_diff(array_keys($row), ['ROWNUMID'])),
            'No credential or secret may be selected.',
        );
        self::assertEquals(
            [$this->member->getId(), $this->operator->getId()],
            $provider->getKeys(),
            'The keys must be the account IDs.',
        );
    }

    public function testReadTheConnectionOfTheService(): void
    {
        Yii::$app->set('db', new Connection(['dsn' => 'sqlite::memory:']));

        self::assertSame(
            ['member', 'operator'],
            $this->usernames([]),
            'The search must not depend on the application database.',
        );
    }

    public function testReadTheRowsFromADriverThatReturnsNumericText(): void
    {
        $this->mark($this->member, ['registered_at' => 1_700_000_000, 'factor_enabled_at' => 1_700_000_001]);

        $this
            ->db
            ->getMasterPdo()
            ->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);

        $row = $this->search([])->getModels()[0] ?? null;

        self::assertIsArray(
            $row,
            'The rows must be arrays.',
        );

        $summary = Administration::summary($row);

        self::assertSame(
            ['active', null, 1_700_000_000, null, true],
            [
                $summary['status'],
                $summary['blockedAt'],
                $summary['registeredAt'],
                $summary['lastLoginAt'],
                $summary['twoFactor'],
            ],
            'Textual numbers must become integers and flags.',
        );
    }

    /**
     * @param array<string, mixed> $query Query parameters.
     * @param string $error Reported error.
     */
    #[DataProviderExternal(AccountSearchProvider::class, 'rejectedFilters')]
    public function testReportARejectedFilterWithoutListingAccounts(array $query, string $error): void
    {
        $filter = new AccountSearch();

        $filter->load($query);

        $provider = $this->service()->search($filter);

        self::assertSame(
            [[$error], [], 0],
            [array_values($filter->getFirstErrors()), $provider->getModels(), $provider->getTotalCount()],
            'A rejected filter must be named and must not list the whole directory.',
        );
    }

    /**
     * @param array<string, mixed> $query Query parameters.
     * @param list<string> $expected Usernames in order.
     */
    #[DataProviderExternal(AccountSearchProvider::class, 'orders')]
    public function testSortOnlyByAllowlistedColumns(array $query, array $expected): void
    {
        $this->population();

        self::assertSame(
            $expected,
            $this->usernames($query),
            'The requested order must apply on every engine.',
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
     * Writes account columns directly.
     *
     * @param array<string, int|string|null> $columns New column values.
     */
    private function mark(AccountIdentity $account, array $columns): void
    {
        $this
            ->db
            ->createCommand()
            ->update('{{%account}}', $columns, ['id' => $account->getId()])
            ->execute();
    }

    /**
     * Adds accounts in every state, with dates that do not follow the usernames.
     */
    private function population(): void
    {
        $this->mark($this->operator, ['confirmed_at' => 1, 'registered_at' => 300, 'last_login_at' => 900]);
        $this->mark($this->member, ['registered_at' => 100]);

        $states = [
            'under_score' => [
                'confirmed_at' => 0,
                'registered_at' => 200,
                'last_login_at' => 800,
            ],
            'underxscore' => [
                'blocked_at' => 1,
                'email' => 'aaa@other.test',
            ],
            'waiting' => [
                'confirmed_at' => 0,
                'blocked_at' => 5,
                'registered_at' => 100,
            ],
        ];

        foreach ($states as $name => $columns) {
            $this->mark(StaffAccounts::enroll($this->db, $name, self::PASSWORD), $columns);
        }

        $this->assign($this->member, 'editor');
        $this->assign($this->member, 'support');
    }

    /**
     * Searches as the action does, with the query parameters of one request.
     *
     * @param array<string, mixed> $query Query parameters.
     */
    private function search(array $query): ActiveDataProvider
    {
        $request = Yii::$app->getRequest();

        self::assertInstanceOf(
            Request::class,
            $request,
            'The directory reads a web request.',
        );

        $request->setQueryParams($query);

        $filter = new AccountSearch();

        $filter->load($query);

        return $this->service()->search($filter);
    }

    /**
     * Returns the usernames of one page.
     *
     * @param array<string, mixed> $query Query parameters.
     *
     * @return array<mixed> Usernames in order.
     */
    private function usernames(array $query): array
    {
        return array_column($this->search($query)->getModels(), 'username');
    }
}
