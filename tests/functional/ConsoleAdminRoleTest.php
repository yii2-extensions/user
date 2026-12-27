<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\functional;

use PHPUnit\Framework\Attributes\{DataProviderExternal, Group, TestWith};
use Yii;
use yii\console\{Application, ExitCode};
use yii\helpers\FileHelper;
use yii\rbac\{DbManager, Item, PhpManager};
use yii2\extensions\user\console\AccountController;
use yii2\extensions\user\tests\provider\ConsoleAdminRoleProvider;
use yii2\extensions\user\tests\support\{ConsoleRun, DatabaseTestCase, RbacTables, TargetRule};

use function array_intersect_key;
use function array_keys;
use function array_map;
use function array_values;
use function bin2hex;
use function implode;
use function random_bytes;
use function sys_get_temp_dir;

/**
 * Functional tests for the administration role command of {@see AccountController}.
 *
 * {@see ConsoleAdminRoleProvider} for test case data providers.
 */
#[Group('sqlite')]
final class ConsoleAdminRoleTest extends DatabaseTestCase
{
    private const array PERMISSIONS = [
        'accounts.administrator' => 'Act as a full account administrator',
        'accounts.block' => 'Block accounts',
        'accounts.create' => 'Create accounts',
        'accounts.reset' => 'Send password reset links to accounts',
        'accounts.roles' => 'Assign and revoke the roles of accounts',
        'accounts.unblock' => 'Unblock accounts',
        'accounts.view' => 'View the account directory',
    ];

    private AccountController $controller;
    private string $directory;

    /**
     * @param class-string<DbManager|PhpManager> $class Authorization manager under test.
     * @param list<array{string, string}> $children Parent and child names that the application already linked.
     * @param list<string> $lines Expected output.
     */
    #[DataProviderExternal(ConsoleAdminRoleProvider::class, 'existingItems')]
    public function testAddOnlyWhatIsMissingAndKeepExistingItems(string $class, array $children, array $lines): void
    {
        $manager = $this->manager($class);

        $rule = new TargetRule();

        $manager->add($rule);

        $view = $manager->createPermission('accounts.view');

        $view->description = 'Own description';

        $block = $manager->createPermission('accounts.block');

        $block->ruleName = $rule->name;

        $administrator = $manager->createRole('administrator');

        $administrator->description = 'Own role';

        $support = $manager->createRole('support');

        foreach ([$view, $block, $administrator, $support] as $item) {
            $manager->add($item);
        }

        foreach ($children as [$parent, $child]) {
            $manager->addChild(self::item($manager, $parent), self::item($manager, $child));
        }

        $manager->assign($support, '7');

        $before = self::items($this->manager($class));
        $run = $this->createAdminRole();
        $after = $this->manager($class);

        self::assertSame(
            [
                ExitCode::OK,
                implode("\n", $lines) . "\n",
                '',
            ],
            [
                $run->code,
                $run->output,
                $run->errors,
            ],
            'Only the missing items may be added.',
        );
        self::assertEquals(
            $before,
            array_intersect_key(self::items($after), $before),
            'Descriptions, rules and stored dates must be kept.',
        );
        self::assertEqualsCanonicalizing(
            array_keys(self::PERMISSIONS),
            array_keys($after->getPermissionsByRole('administrator')),
            'The role must hold every staff permission.',
        );

        foreach ($children as [$parent, $child]) {
            self::assertTrue(
                $after->hasChild(self::item($after, $parent), self::item($after, $child)),
                'Existing children must be kept.',
            );
        }

        self::assertSame(
            ['support'],
            array_keys($after->getAssignments('7')),
            'Assignments must be kept.',
        );
        self::assertSame(
            [],
            $after->getUserIdsByRole('administrator'),
            'No user may receive the role.',
        );
    }

    /**
     * @param class-string<DbManager|PhpManager> $class Authorization manager under test.
     */
    #[TestWith([PhpManager::class])]
    #[TestWith([DbManager::class])]
    public function testCompleteTheRoleOfAnInstallationFromTheFirstRelease(string $class): void
    {
        $manager = $this->manager($class);

        $role = $manager->createRole('administrator');

        $manager->add($role);

        $released = [
            'accounts.administrator',
            'accounts.block',
            'accounts.reset',
            'accounts.unblock',
            'accounts.view',
        ];

        foreach ($released as $name) {
            $permission = $manager->createPermission($name);

            $manager->add($permission);
            $manager->addChild($role, $permission);
        }

        $manager->assign($role, '7');

        self::assertSame(
            "Created the permission 'accounts.create'.\n"
            . "Added the permission 'accounts.create' to the role 'administrator'.\n"
            . "Created the permission 'accounts.roles'.\n"
            . "Added the permission 'accounts.roles' to the role 'administrator'.\n",
            $this->createAdminRole()->output,
            'Only the new permissions may be added.',
        );

        self::assertTrue(
            $this->manager($class)->checkAccess('7', 'accounts.create'),
            'An existing administrator must be able to create accounts.',
        );
        self::assertTrue(
            $this->manager($class)->checkAccess('7', 'accounts.roles'),
            'An existing administrator must be able to change roles.',
        );
        self::assertTrue(
            $this->manager($class)->checkAccess('7', 'accounts.block'),
            'An existing administrator must keep the earlier grants.',
        );

        self::assertSame(
            "The role 'administrator' already holds every staff permission; nothing changed.\n",
            $this->createAdminRole()->output,
            'A second run must change nothing.',
        );
    }

    /**
     * @param class-string<DbManager|PhpManager> $class Authorization manager under test.
     * @param list<string> $arguments Role argument, when one is given.
     * @param string $role Role that the command creates.
     */
    #[DataProviderExternal(ConsoleAdminRoleProvider::class, 'roles')]
    public function testCreateARoleThatTheFirstAdministratorCanReceive(
        string $class,
        array $arguments,
        string $role,
    ): void {
        $this->manager($class);

        $run = $this->createAdminRole(...$arguments);

        $output = "Created the role '{$role}'.\n";

        foreach (array_keys(self::PERMISSIONS) as $name) {
            $output .= "Created the permission '{$name}'.\nAdded the permission '{$name}' to the role '{$role}'.\n";
        }

        self::assertSame(
            [
                ExitCode::OK,
                $output,
                '',
            ],
            [
                $run->code,
                $run->output,
                $run->errors,
            ],
            'Every created item must be named.',
        );

        $manager = $this->manager($class);
        $items = self::items($manager);

        self::assertEquals(
            [
                ...self::PERMISSIONS,
                $role => 'Administer accounts',
            ],
            array_map(static fn(Item $item): string => $item->description, $items),
            'The new items must be described.',
        );
        self::assertSame(
            ExitCode::OK,
            ConsoleRun::of($this->controller, 'create-admin', ['admin', 'admin@example.test', $role])->code,
            'The role must be assignable.',
        );

        $id = $this->rows('account')->select('id')->scalar($this->db);

        self::assertIsNumeric(
            $id,
            'The administrator must be stored.',
        );

        foreach (array_keys(self::PERMISSIONS) as $name) {
            self::assertTrue(
                $this->manager($class)->checkAccess($id, $name, ['accountId' => '7']),
                "The administrator must hold '{$name}'.",
            );
        }

        $repeated = $this->createAdminRole(...$arguments);

        self::assertSame(
            [
                ExitCode::OK,
                "The role '{$role}' already holds every staff permission; nothing changed.\n",
                '',
            ],
            [
                $repeated->code,
                $repeated->output,
                $repeated->errors,
            ],
            'A repeated run must report that nothing changed.',
        );
        self::assertEquals(
            $items,
            self::items($this->manager($class)),
            'A repeated run must keep every item.',
        );
    }

    public function testReportAMissingManager(): void
    {
        $run = $this->createAdminRole();

        self::assertSame(
            [
                ExitCode::CONFIG,
                "The role 'administrator' needs an 'authManager' component.\n",
                '',
            ],
            [
                $run->code,
                $run->errors,
                $run->output,
            ],
            'The missing component must be named.',
        );
    }

    /**
     * @param class-string<DbManager|PhpManager> $class Authorization manager under test.
     * @param list<string> $roles Roles that the application already has.
     * @param list<string> $permissions Permissions that the application already has.
     */
    #[DataProviderExternal(ConsoleAdminRoleProvider::class, 'conflicts')]
    public function testReportANameThatCannotBeUsed(
        string $class,
        array $roles,
        array $permissions,
        string $role,
        int $code,
        string $message,
    ): void {
        $manager = $this->manager($class);

        foreach ($roles as $name) {
            $manager->add($manager->createRole($name));
        }

        foreach ($permissions as $name) {
            $manager->add($manager->createPermission($name));
        }

        $before = self::items($this->manager($class));

        $run = $this->createAdminRole($role);

        self::assertSame(
            [
                $code,
                "{$message}\n",
                '',
            ],
            [
                $run->code,
                $run->errors,
                $run->output,
            ],
            'The conflict must be explained on standard error only.',
        );
        self::assertEquals(
            $before,
            self::items($this->manager($class)),
            'A conflict must change nothing.',
        );
    }

    /**
     * Keeps the RBAC tables in private in-memory storage: the command has no SQL of its own.
     *
     * @return array{dsn: string} Connection options without the table prefix.
     */
    protected function connection(): array
    {
        return ['dsn' => 'sqlite::memory:'];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir() . '/user-admin-role-' . bin2hex(random_bytes(12));

        FileHelper::createDirectory($this->directory, 0o700);

        $application = new Application(
            [
                'id' => 'console-admin-role',
                'basePath' => $this->directory,
                'components' => ['db' => $this->db],
            ],
        );

        $this->controller = new AccountController('account', $application);
        $this->controller->color = false;
    }

    protected function tearDown(): void
    {
        FileHelper::removeDirectory($this->directory);

        Yii::$app = null;

        parent::tearDown();
    }

    /**
     * Runs the command.
     *
     * @param string ...$arguments Command arguments.
     */
    private function createAdminRole(string ...$arguments): ConsoleRun
    {
        return ConsoleRun::of($this->controller, 'create-admin-role', array_values($arguments));
    }

    /**
     * Returns the role or permission with a name.
     */
    private static function item(DbManager|PhpManager $manager, string $name): Item
    {
        return $manager->getRole($name) ?? $manager->getPermission($name) ?? self::fail("'{$name}' must exist.");
    }

    /**
     * Returns every role and permission by name.
     *
     * @param DbManager|PhpManager $manager Manager that has just read its storage.
     *
     * @return array<string, Item>
     */
    private static function items(DbManager|PhpManager $manager): array
    {
        $items = [];

        foreach ([...$manager->getRoles(), ...$manager->getPermissions()] as $item) {
            if ($manager instanceof PhpManager) {
                // the file manager stores no dates: it reports the time of its items file, which every write moves.
                $item = clone $item;
                $item->createdAt = 0;
                $item->updatedAt = 0;
            }

            $items[$item->name] = $item;
        }

        return $items;
    }

    /**
     * Gives the application a manager that reads the stored items again.
     *
     * @param class-string<DbManager|PhpManager> $class Authorization manager under test.
     */
    private function manager(string $class): DbManager|PhpManager
    {
        $manager = $class === DbManager::class
            ? new DbManager(['db' => $this->db])
            : new PhpManager(
                [
                    'assignmentFile' => "{$this->directory}/assignments.php",
                    'itemFile' => "{$this->directory}/items.php",
                    'ruleFile' => "{$this->directory}/rules.php",
                ],
            );

        Yii::$app->set('authManager', $manager);

        if ($manager instanceof DbManager && $this->db->getTableSchema($manager->itemTable, true) === null) {
            RbacTables::install($this->db);
        }

        return $manager;
    }
}
