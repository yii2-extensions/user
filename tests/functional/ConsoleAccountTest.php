<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\functional;

use ArrayObject;
use PHPUnit\Framework\Attributes\{DataProviderExternal, Group, TestWith};
use Yii;
use yii\console\{Application, ExitCode};
use yii2\extensions\user\console\AccountController;
use yii2\extensions\user\session\PasswordAuthentication;
use yii2\extensions\user\tests\provider\ConsoleAccountProvider;
use yii2\extensions\user\tests\support\{DatabaseTestCase, StreamCapture};

use function fclose;
use function fopen;
use function fwrite;
use function implode;
use function rewind;
use function str_repeat;
use function stream_filter_remove;
use function substr;
use function sys_get_temp_dir;

use const DIRECTORY_SEPARATOR;
use const STDERR;
use const STDOUT;

/**
 * Functional tests for {@see AccountController} in a Yii console application.
 *
 * {@see ConsoleAccountProvider} for test case data providers.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
final class ConsoleAccountTest extends DatabaseTestCase
{
    private AccountController $controller;
    private string $errors = '';
    private string $output = '';

    #[DataProviderExternal(ConsoleAccountProvider::class, 'passwordTerminators')]
    public function testCreateAccountThatCanSignInFromStandardInput(string $terminator): void
    {
        self::assertSame(
            ExitCode::OK,
            $this->create('test_person', 'Person@Example.test', self::PASSWORD . $terminator),
            'A valid account must report success.',
        );

        $identity = (new PasswordAuthentication())->verify('test_person', self::PASSWORD);

        self::assertNotNull(
            $identity,
            'The first input line must be the password of a confirmed account.',
        );
        self::assertSame(
            "Created account {$identity->getId()}.\n",
            $this->output,
            'Standard output must carry only the account ID line.',
        );
        self::assertSame(
            '',
            $this->errors,
            'A successful run must not report errors.',
        );
        self::assertSame(
            'person@example.test',
            $this->rows('account')->select('email')->scalar($this->db),
            'The stored email must be canonical.',
        );
    }

    /**
     * @param false|string|null $output Result of each shell command.
     * @param list<string> $commands Shell commands expected during the two prompts.
     */
    #[DataProviderExternal(ConsoleAccountProvider::class, 'terminals')]
    public function testPromptTwiceOnATerminal(string|false|null $output, string $prompts, array $commands): void
    {
        $executed = [];

        $this->controller->isTerminal = static fn(): bool => true;
        $this->controller->shell = static function (string $command) use (&$executed, $output): string|false|null {
            $executed[] = $command;

            return $output;
        };

        self::assertSame(
            ExitCode::OK,
            $this->create(input: self::PASSWORD . "\n" . self::PASSWORD . "\n"),
            'Matching answers must create the account.',
        );
        self::assertSame(
            $prompts,
            $this->errors,
            'The prompts must state whether the input is visible.',
        );
        self::assertSame(
            $commands,
            $executed,
            'The echo must be off only while the password is typed.',
        );
        self::assertSame(
            1,
            $this->accounts(),
            'The account must be stored.',
        );
    }

    #[TestWith([null])]
    #[TestWith(['disabled_shell_function'])]
    public function testPromptWithVisibleInputWhenTheShellIsUnavailable(string|null $shell): void
    {
        $this->controller->isTerminal = static fn(): bool => true;
        $this->controller->shell = $shell;

        self::assertSame(
            ExitCode::OK,
            $this->create(input: self::PASSWORD . "\n" . self::PASSWORD . "\n"),
            'The account must be created without a shell.',
        );
        self::assertSame(
            'Password (input is visible): Repeat password (input is visible): ',
            $this->errors,
            'The prompts must warn that the input is visible.',
        );
    }

    public function testReadStandardInputWithoutPromptWhenNotInteractive(): void
    {
        $this->controller->interactive = false;

        self::assertSame(
            ExitCode::OK,
            $this->create(),
            'The piped password must be accepted.',
        );
        self::assertSame(
            '',
            $this->errors,
            'No prompt may be shown.',
        );
    }

    public function testRejectAPasswordThatIsNotRepeated(): void
    {
        $this->controller->isTerminal = static fn(): bool => true;
        $this->controller->shell = null;

        $this->assertFailure(
            $this->create(input: self::PASSWORD . "\n" . self::PASSWORD . "!\n"),
            ExitCode::DATAERR,
            'Password (input is visible): Repeat password (input is visible): The passwords do not match.' . "\n",
        );
    }

    #[DataProviderExternal(ConsoleAccountProvider::class, 'takenIdentifiers')]
    public function testRejectATakenUsernameOrEmail(string $username, string $email): void
    {
        self::assertSame(
            ExitCode::OK,
            $this->create(),
            'The first account must be created.',
        );

        $this->assertFailure(
            $this->create($username, $email),
            ExitCode::CANTCREAT,
            "The username or email is already taken.\n",
            1,
        );
    }

    #[DataProviderExternal(ConsoleAccountProvider::class, 'invalidIdentifiers')]
    public function testRejectInvalidIdentifiersBeforeReadingThePassword(
        string $username,
        string $email,
        string $message,
    ): void {
        $this->controller->isTerminal = static fn(): bool => true;

        $this->assertFailure(
            $this->create($username, $email),
            ExitCode::DATAERR,
            "{$message}\n",
        );
    }

    #[DataProviderExternal(ConsoleAccountProvider::class, 'missingPasswords')]
    public function testRejectMissingPassword(string $input): void
    {
        $this->assertFailure(
            $this->create(input: $input),
            ExitCode::NOINPUT,
            "No password was provided.\n",
        );
    }

    public function testRejectPasswordOutsideThePackageRules(): void
    {
        foreach (['short phrase', str_repeat('a', 1025), self::PASSWORD . "\0"] as $password) {
            $this->assertFailure(
                $this->create(input: "{$password}\n"),
                ExitCode::DATAERR,
                "The password must contain 15 to 1024 bytes and no NUL byte.\n",
            );
        }
    }

    public function testReportMissingTables(): void
    {
        $this->db->tablePrefix = 'missing_' . $this->db->tablePrefix;

        try {
            self::assertSame(
                ExitCode::CONFIG,
                $this->create(),
                'A missing schema is a configuration failure.',
            );
            self::assertSame(
                "The account tables do not exist. Run the account migration first.\n",
                $this->errors,
                'The failure must name the missing step.',
            );
        } finally {
            $this->db->tablePrefix = substr($this->db->tablePrefix, 8);
        }
    }

    public function testReportStorageTheServiceCannotUse(): void
    {
        $transaction = $this->db->beginTransaction();

        try {
            $this->assertFailure(
                $this->create(),
                ExitCode::CONFIG,
                "Configure exception mode and let the account service own its transaction.\n",
            );
        } finally {
            $transaction->rollBack();
        }
    }

    public function testUseTheSystemFunctionsByDefault(): void
    {
        self::assertSame(
            'stream_isatty',
            $this->controller->isTerminal,
            'PHP must detect the terminal.',
        );
        self::assertSame(
            DIRECTORY_SEPARATOR === '\\' ? null : 'shell_exec',
            $this->controller->shell,
            'Only a platform with stty may run it.',
        );
    }

    protected function setUp(): void
    {
        parent::setUp();

        $application = new Application(
            [
                'id' => 'console-accounts',
                'basePath' => sys_get_temp_dir(),
                'components' => ['db' => $this->db],
            ],
        );

        $this->controller = new AccountController('account', $application);

        // A test run in a terminal must not add ANSI codes to the captured text.
        $this->controller->color = false;
    }

    protected function tearDown(): void
    {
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
     * Checks a failed command and that it left no output and no additional account.
     *
     * @param int $actual Exit code of the command.
     * @param int $expected Expected exit code.
     * @param string $message Expected text on standard error.
     * @param int $accounts Accounts stored before the command ran.
     */
    private function assertFailure(int $actual, int $expected, string $message, int $accounts = 0): void
    {
        self::assertSame(
            $expected,
            $actual,
            'The exit code must identify the failure.',
        );
        self::assertSame(
            $message,
            $this->errors,
            'Standard error must explain the failure.',
        );
        self::assertSame(
            '',
            $this->output,
            'A failure must not write to standard output.',
        );
        self::assertSame(
            $accounts,
            $this->accounts(),
            'A failure must not store an account.',
        );
    }

    /**
     * Runs the command with the given standard input.
     *
     * @param string $username Username argument.
     * @param string $email Email argument.
     * @param string $input Content of standard input, also used as the simulated terminal input.
     *
     * @return int Exit code.
     */
    private function create(
        string $username = 'test_person',
        string $email = 'person@example.test',
        string $input = self::PASSWORD . "\n",
    ): int {
        $stream = fopen('php://memory', 'w+');

        self::assertIsResource(
            $stream,
            'The input stream must open.',
        );

        fwrite($stream, $input);
        rewind($stream);

        $this->controller->input = $stream;

        /** @var ArrayObject<int, string> $output */
        $output = new ArrayObject();
        /** @var ArrayObject<int, string> $errors */
        $errors = new ArrayObject();

        $filters = [
            StreamCapture::start(STDOUT, $output),
            StreamCapture::start(STDERR, $errors),
        ];

        try {
            $code = $this->controller->runAction('create', [$username, $email]);
        } finally {
            foreach ($filters as $filter) {
                stream_filter_remove($filter);
            }

            fclose($stream);

            $this->output = implode('', $output->getArrayCopy());
            $this->errors = implode('', $errors->getArrayCopy());
        }

        self::assertIsInt(
            $code,
            'The command must return an exit code.',
        );

        return $code;
    }
}
