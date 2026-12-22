<?php

declare(strict_types=1);

namespace yii2\extensions\user\console;

use Closure;
use RuntimeException;
use Yii;
use yii\base\InvalidConfigException;
use yii\console\{Controller, ExitCode};
use yii2\extensions\user\registration\{AccountRecord, Credentials, Registration};

use function escapeshellarg;
use function fgets;
use function is_callable;
use function is_string;
use function preg_replace;
use function trim;

use const DIRECTORY_SEPARATOR;
use const STDIN;

/**
 * Creates accounts from the command line on the application's `db` component.
 *
 * Register it in the console application's `controllerMap`.
 */
final class AccountController extends Controller
{
    /**
     * @var resource Stream that supplies the password. An interactive terminal is prompted instead of read silently.
     */
    public $input = STDIN;
    /**
     * @var 'stream_isatty'|Closure(resource): bool Function that tells whether the input is a terminal.
     */
    public Closure|string $isTerminal = 'stream_isatty';
    /**
     * @var Closure(string): mixed|string|null Function that runs a shell command and returns its output. The password
     * stays visible when it is `null` or disabled in PHP. Windows has no `stty`.
     */
    public Closure|string|null $shell = DIRECTORY_SEPARATOR === '\\' ? null : 'shell_exec';

    /**
     * Creates a confirmed account that can sign in immediately.
     *
     * The command prompts for the password on an interactive terminal. Otherwise it reads the first line of standard
     * input.
     *
     * @param string $username 3 to 32 lowercase ASCII letters, digits or underscores.
     * @param string $email Mailbox of the account, stored as confirmed.
     *
     * @throws RuntimeException if the account cannot be stored safely.
     *
     * @return int Exit code.
     */
    public function actionCreate(string $username, string $email): int
    {
        if (!Credentials::validUsername($username)) {
            return $this->fail(
                'The username must contain 3 to 32 lowercase ASCII letters, digits or underscores.',
                ExitCode::DATAERR,
            );
        }

        if (Credentials::email($email) === null) {
            return $this->fail(
                'The email address is not valid.',
                ExitCode::DATAERR,
            );
        }

        if (AccountRecord::getDb()->getTableSchema(AccountRecord::tableName()) === null) {
            return $this->fail(
                'The account tables do not exist. Run the account migration first.',
                ExitCode::CONFIG,
            );
        }

        $password = $this->line('Password');

        if ($password === '') {
            return $this->fail(
                'No password was provided.',
                ExitCode::NOINPUT,
            );
        }

        if (!Credentials::validPassword($password)) {
            return $this->fail(
                'The password must contain 15 to 1024 bytes and no NUL byte.',
                ExitCode::DATAERR,
            );
        }

        if ($this->prompts() && $this->line('Repeat password') !== $password) {
            return $this->fail(
                'The passwords do not match.',
                ExitCode::DATAERR,
            );
        }

        try {
            $id = (new Registration(Yii::$app->getDb()))->createConfirmed($username, $email, $password);
        } catch (InvalidConfigException $failure) {
            return $this->fail(
                $failure->getMessage(),
                ExitCode::CONFIG,
            );
        }

        if ($id === null) {
            return $this->fail(
                'The username or email is already taken.',
                ExitCode::CANTCREAT,
            );
        }

        $this->stdout("Created account {$id}.\n");

        return ExitCode::OK;
    }

    /**
     * Prompts on standard error with the terminal echo turned off, so standard output carries only the result.
     *
     * @param string $label Text shown before the input.
     */
    private function ask(string $label): string
    {
        $mode = $this->stty('-g');

        if ($mode === '') {
            $this->stderr("{$label} (input is visible): ");

            return $this->read();
        }

        $this->stderr("{$label}: ");
        $this->stty('-echo');

        try {
            return $this->read();
        } finally {
            $this->stty($mode);
            $this->stderr("\n");
        }
    }

    /**
     * Reports a failure on standard error.
     *
     * @param string $message Reason, without the submitted password.
     * @param int $code Exit code of the command.
     */
    private function fail(string $message, int $code): int
    {
        $this->stderr("{$message}\n");

        return $code;
    }

    /**
     * Obtains one line from the prompt or from standard input.
     *
     * @param string $label Prompt text for an interactive terminal.
     */
    private function line(string $label): string
    {
        return $this->prompts()
            ? $this->ask($label)
            : $this->read();
    }

    /**
     * Returns whether an operator at a terminal supplies the password.
     */
    private function prompts(): bool
    {
        return $this->interactive && ($this->isTerminal)($this->input);
    }

    /**
     * Reads one line and removes only its terminator. The end of the input is an empty line.
     */
    private function read(): string
    {
        return (string) preg_replace('/\r?\n\z/', '', (string) fgets($this->input));
    }

    /**
     * Runs `stty` on the terminal that supplies the password.
     *
     * @param string $argument Single `stty` argument.
     *
     * @return string Trimmed output, empty when the terminal cannot be controlled.
     */
    private function stty(string $argument): string
    {
        if (!is_callable($this->shell)) {
            return '';
        }

        $argument = escapeshellarg($argument);
        $output = ($this->shell)("stty {$argument} 2>/dev/null");

        return is_string($output)
            ? trim($output)
            : '';
    }
}
