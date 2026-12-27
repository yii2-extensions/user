<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\functional;

use ArrayObject;
use PHPUnit\Framework\Attributes\{DataProviderExternal, Group};
use RuntimeException;
use Yii;
use yii\base\Event;
use yii\console\{Application, ExitCode};
use yii\helpers\FileHelper;
use yii\rbac\{Assignment, ManagerInterface, PhpManager, Role};
use yii2\extensions\user\console\AccountController;
use yii2\extensions\user\registration\IdentityRecord;
use yii2\extensions\user\session\PasswordAuthentication;
use yii2\extensions\user\tests\provider\{ConsoleAccountProvider, ConsoleAdminProvider};
use yii2\extensions\user\tests\support\{ConsoleRun, DatabaseTestCase, StreamCapture};

use function array_keys;
use function array_values;
use function bin2hex;
use function count;
use function implode;
use function preg_match;
use function random_bytes;
use function stream_filter_remove;
use function substr;
use function sys_get_temp_dir;

use const STDOUT;

/**
 * Functional tests for the first administrator command of {@see AccountController}.
 *
 * {@see ConsoleAccountProvider} and {@see ConsoleAdminProvider} for test case data providers.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
final class ConsoleAdminTest extends DatabaseTestCase
{
    private AccountController $controller;
    private string $directory;

    /**
     * @param list<string> $arguments Role argument, when one is given.
     * @param list<string> $roles Roles expected on the new account.
     */
    #[DataProviderExternal(ConsoleAdminProvider::class, 'roles')]
    public function testCreateAnAccountThatSignsInWithThePrintedPassword(
        bool $authManager,
        array $arguments,
        array $roles,
    ): void {
        $manager = $authManager ? $this->manager() : null;

        $run = $this->createAdmin('admin', 'Admin@Example.test', ...$arguments);

        self::assertSame(
            [ExitCode::OK, ''],
            [$run->code, $run->errors],
            'The command must succeed without errors.',
        );

        $identity = (new PasswordAuthentication())->verify('admin', self::password($run));

        self::assertNotNull(
            $identity,
            'The printed password must open the account.',
        );
        self::assertStringStartsWith(
            "Created account {$identity->getId()}. Its password is shown only once:\n  Username: admin\n  Password: ",
            $run->output,
            'The output must name the account.',
        );
        self::assertSame(
            $roles,
            array_keys($manager?->getAssignments((string) $identity->getId()) ?? []),
            'Only the requested role may be assigned.',
        );
    }

    public function testKeepAChangeOfAnotherProcessToTheAuthorizationFiles(): void
    {
        $manager = $this->manager();

        $role = $manager->getRole('administrator');

        self::assertNotNull(
            $role,
            'The fixture role must exist.',
        );

        $manager->assign($role, '900');

        Event::on(
            IdentityRecord::class,
            IdentityRecord::EVENT_AFTER_INSERT,
            static function () use ($manager, $role): void {
                // Another process, with its own copy of the files, revokes a role while the command runs.
                $other = clone $manager;

                $other->revoke($role, '900');
            },
        );

        try {
            $run = $this->createAdmin('admin', 'admin@example.test', 'administrator');
        } finally {
            Event::off(
                IdentityRecord::class,
                IdentityRecord::EVENT_AFTER_INSERT,
            );
        }

        self::assertSame(
            ExitCode::OK,
            $run->code,
            'The command must succeed.',
        );

        $manager->init();

        self::assertSame(
            [
                [],
                1,
            ],
            [
                $manager->getAssignments('900'),
                count($manager->getUserIdsByRole('administrator')),
            ],
            'The command must not write back the revoked assignment.',
        );
    }

    public function testKeepAnAssignmentThatAlreadyNamesTheAccount(): void
    {
        $manager = $this->createMock(ManagerInterface::class);

        $manager
            ->method('getRole')
            ->willReturn(new Role(['name' => 'administrator']));
        $manager
            ->method('getAssignment')
            ->willReturn(new Assignment(['roleName' => 'administrator']));
        $manager
            ->expects(self::never())
            ->method('assign');

        Yii::$app->set('authManager', $manager);

        self::assertSame(
            ExitCode::OK,
            $this->createAdmin('admin', 'admin@example.test', 'administrator')->code,
            'A leftover assignment must not fail the command.',
        );
    }

    #[DataProviderExternal(ConsoleAdminProvider::class, 'repeatedRuns')]
    public function testLeaveEverythingUnchangedWhenAnIdentifierIsTaken(string $username, string $email): void
    {
        $manager = $this->manager();

        $first = $this->createAdmin('admin', 'admin@example.test');
        $second = $this->createAdmin($username, $email, 'administrator');

        self::assertSame(
            [ExitCode::OK, "The username or email is already taken; nothing changed.\n", ''],
            [$second->code, $second->output, $second->errors],
            'A repeated run must succeed without a password.',
        );
        self::assertSame(
            1,
            $this->accounts(),
            'No account may be added.',
        );
        self::assertSame(
            [],
            $manager->getUserIdsByRole('administrator'),
            'The existing account must not receive the role.',
        );
        self::assertNotNull(
            (new PasswordAuthentication())->verify('admin', self::password($first)),
            'The first password must remain valid.',
        );
    }

    public function testPrintThePasswordBeforeAFailedAssignment(): void
    {
        $manager = self::createStub(ManagerInterface::class);

        $manager
            ->method('getRole')
            ->willReturn(new Role(['name' => 'administrator']));
        $manager
            ->method('getAssignment')
            ->willReturn(null);
        $manager
            ->method('assign')
            ->willThrowException(new RuntimeException('Synthetic assignment failure.'));

        Yii::$app->set('authManager', $manager);

        /** @var ArrayObject<int, string> $output */
        $output = new ArrayObject();

        $filter = StreamCapture::start(STDOUT, $output);

        try {
            $this->controller->runAction('create-admin', ['admin', 'admin@example.test', 'administrator']);

            self::fail(
                'The assignment failure must reach the operator.',
            );
        } catch (RuntimeException $failure) {
            self::assertSame(
                'Synthetic assignment failure.',
                $failure->getMessage(),
                'The original failure must not be hidden.',
            );
        } finally {
            stream_filter_remove($filter);
        }

        self::assertMatchesRegularExpression(
            '/  Password: [0-9a-f]{32}\n\z/',
            implode('', $output->getArrayCopy()),
            'The password must not be lost with the failure.',
        );
    }

    #[DataProviderExternal(ConsoleAccountProvider::class, 'invalidIdentifiers')]
    public function testRejectInvalidIdentifiers(string $username, string $email, string $message): void
    {
        $this->assertFailure(
            $this->createAdmin($username, $email),
            ExitCode::DATAERR,
            "{$message}\n",
        );
    }

    #[DataProviderExternal(ConsoleAdminProvider::class, 'unavailableRoles')]
    public function testReportARoleThatCannotBeAssigned(bool $authManager, string $role, string $message): void
    {
        if ($authManager) {
            $this->manager();
        }

        $this->assertFailure(
            $this->createAdmin('admin', 'admin@example.test', $role),
            ExitCode::CONFIG,
            "{$message}\n",
        );
    }

    public function testReportMissingTables(): void
    {
        $this->db->tablePrefix = 'missing_' . $this->db->tablePrefix;

        try {
            $run = $this->createAdmin('admin', 'admin@example.test');
        } finally {
            $this->db->tablePrefix = substr($this->db->tablePrefix, 8);
        }

        $this->assertFailure(
            $run,
            ExitCode::CONFIG,
            "The account tables do not exist. Run the account migration first.\n",
        );
    }

    public function testReportStorageTheServiceCannotUse(): void
    {
        $transaction = $this->db->beginTransaction();

        try {
            $this->assertFailure(
                $this->createAdmin('admin', 'admin@example.test'),
                ExitCode::CONFIG,
                "Configure exception mode and let the account service own its transaction.\n",
            );
        } finally {
            $transaction->rollBack();
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir() . '/user-admin-' . bin2hex(random_bytes(12));

        FileHelper::createDirectory($this->directory, 0o700);

        $application = new Application(
            [
                'id' => 'console-admin',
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
     * Counts the stored accounts.
     */
    private function accounts(): int
    {
        return (int) $this->rows('account')->count('*', $this->db);
    }

    /**
     * Checks a failed command and that it printed no password and stored no account.
     *
     * @param ConsoleRun $run Finished command.
     * @param int $code Expected exit code.
     * @param string $message Expected text on standard error.
     */
    private function assertFailure(ConsoleRun $run, int $code, string $message): void
    {
        self::assertSame(
            [$code, $message, ''],
            [$run->code, $run->errors, $run->output],
            'The failure must be explained on standard error only.',
        );
        self::assertSame(
            0,
            $this->accounts(),
            'A failure must not store an account.',
        );
    }

    /**
     * Runs the command.
     *
     * @param string ...$arguments Command arguments.
     */
    private function createAdmin(string ...$arguments): ConsoleRun
    {
        return ConsoleRun::of($this->controller, 'create-admin', array_values($arguments));
    }

    /**
     * Gives the application an authorization manager with two roles and one permission.
     */
    private function manager(): PhpManager
    {
        $manager = new PhpManager(
            [
                'assignmentFile' => "{$this->directory}/assignments.php",
                'itemFile' => "{$this->directory}/items.php",
                'ruleFile' => "{$this->directory}/rules.php",
            ],
        );

        $manager->add($manager->createRole('administrator'));
        $manager->add($manager->createRole('support'));
        $manager->add($manager->createPermission('accounts.view'));

        Yii::$app->set('authManager', $manager);

        return $manager;
    }

    /**
     * Reads the password that a successful run printed.
     *
     * @param ConsoleRun $run Finished command.
     */
    private static function password(ConsoleRun $run): string
    {
        self::assertSame(
            1,
            preg_match('/\n  Password: ([0-9a-f]{32})\n\z/', $run->output, $matches),
            'The password must hold 128 random bits.',
        );

        return $matches[1];
    }
}
