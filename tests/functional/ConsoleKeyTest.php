<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\functional;

use PHPUnit\Framework\Attributes\{DataProviderExternal, Group};
use PHPUnit\Framework\TestCase;
use Yii;
use yii\console\{Application, ExitCode};
use yii\helpers\FileHelper;
use yii2\extensions\user\console\AccountController;
use yii2\extensions\user\tests\provider\ConsoleKeyProvider;
use yii2\extensions\user\tests\support\{ConsoleRun, FullDevice};

use function bin2hex;
use function chmod;
use function file_get_contents;
use function file_put_contents;
use function fileperms;
use function mkdir;
use function random_bytes;
use function strlen;
use function sys_get_temp_dir;
use function umask;

use const DIRECTORY_SEPARATOR;

/**
 * Functional tests for the authenticator key command of {@see AccountController}.
 *
 * {@see ConsoleKeyProvider} for test case data providers.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
final class ConsoleKeyTest extends TestCase
{
    private AccountController $controller;
    private string $root;

    #[DataProviderExternal(ConsoleKeyProvider::class, 'locations')]
    public function testCreateAKeyOfThirtyTwoRandomBytes(string $file, string $path): void
    {
        $run = $this->key($file);

        self::assertSame(
            [ExitCode::OK, "Created the key file '{$this->root}/{$path}'. Keep a backup of it.\n", ''],
            [$run->code, $run->output, $run->errors],
            'The command must report the created file.',
        );

        $key = (string) file_get_contents("{$this->root}/{$path}");

        self::assertSame(
            32,
            strlen($key),
            'The key ring accepts only keys of 32 bytes.',
        );

        $this->key('another/totp.key');

        self::assertNotSame(
            $key,
            file_get_contents("{$this->root}/another/totp.key"),
            'Each key must be random.',
        );
    }

    #[DataProviderExternal(ConsoleKeyProvider::class, 'existingContents')]
    public function testKeepAnExistingFile(string $content): void
    {
        file_put_contents("{$this->root}/existing/totp.key", $content);

        $run = $this->key('existing/totp.key');

        self::assertSame(
            [
                ExitCode::OK,
                "The key file '{$this->root}/existing/totp.key' already exists and was not changed.\n",
                '',
            ],
            [$run->code, $run->output, $run->errors],
            'A repeated run must succeed and name the existing file.',
        );
        self::assertSame(
            $content,
            file_get_contents("{$this->root}/existing/totp.key"),
            'The content must be untouched.',
        );
    }

    public function testRemoveAnIncompleteKey(): void
    {
        FullDevice::mount();

        try {
            $run = ConsoleRun::of($this->controller, 'key', [FullDevice::PATH]);
        } finally {
            $operations = FullDevice::unmount();
        }

        self::assertSame(
            [
                ExitCode::IOERR,
                '',
                "Unable to write the key file '" . FullDevice::PATH . "'.\n",
            ],
            [
                $run->code,
                $run->output,
                $run->errors,
            ],
            'A short write must be a failure.',
        );
        self::assertSame(
            [
                'open',
                'close',
                'unlink',
            ],
            $operations,
            'The closed file must be removed, so the next run does not keep it.',
        );
    }

    #[DataProviderExternal(ConsoleKeyProvider::class, 'unavailableLocations')]
    public function testReportALocationThatCannotHoldTheKey(string $file): void
    {
        file_put_contents("{$this->root}/plain-file", 'content');

        $run = $this->key($file);

        self::assertSame(
            [
                ExitCode::CANTCREAT,
                '',
                "Unable to create the key file '{$this->root}/{$file}'. Check the permissions of its directory.\n",
            ],
            [$run->code, $run->output, $run->errors],
            'The failure must name the file.',
        );
        self::assertSame(
            'content',
            file_get_contents("{$this->root}/plain-file"),
            'Other files must be untouched.',
        );
    }

    #[DataProviderExternal(ConsoleKeyProvider::class, 'modes')]
    public function testRestrictTheKeyAndItsNewDirectoryToTheOwner(string $file, int $parent, int $directory): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('Windows has no POSIX file modes.');
        }

        $umask = umask(0o022);

        try {
            $run = $this->key($file);

            self::assertSame(
                0o022,
                umask(),
                'The mask of the process must be restored.',
            );
        } finally {
            umask($umask);
        }

        self::assertSame(
            ExitCode::OK,
            $run->code,
            'The key must be created.',
        );

        $path = "{$this->root}/{$file}";

        self::assertSame(
            [
                0o600,
                $directory,
                $parent,
            ],
            [
                fileperms($path) & 0o777,
                fileperms(dirname($path)) & 0o777,
                fileperms(dirname($path, 2)) & 0o777,
            ],
            'Only the file and a new last directory must be private.',
        );
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = FileHelper::normalizePath(sys_get_temp_dir(), '/') . '/user-key-' . bin2hex(random_bytes(12));

        mkdir("{$this->root}/existing", recursive: true);
        chmod($this->root, 0o750);
        chmod("{$this->root}/existing", 0o755);

        $this->controller = new AccountController(
            'account',
            new Application(['id' => 'console-key', 'basePath' => $this->root]),
        );

        $this->controller->color = false;

        Yii::setAlias('@keys', "{$this->root}/aliased");
    }

    protected function tearDown(): void
    {
        FileHelper::removeDirectory($this->root);

        Yii::setAlias('@keys', null);
        Yii::$app = null;

        parent::tearDown();
    }

    /**
     * Runs the command for a file of the test directory, or for an alias.
     *
     * @param string $file Path relative to the test directory, or a Yii alias.
     */
    private function key(string $file): ConsoleRun
    {
        return ConsoleRun::of(
            $this->controller,
            'key',
            [
                $file[0] === '@' ? $file : "{$this->root}/{$file}",
            ],
        );
    }
}
