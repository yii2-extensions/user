<?php

declare(strict_types=1);

namespace yii2\extensions\user\console;

use Closure;
use RuntimeException;
use Yii;
use yii\base\InvalidConfigException;
use yii\console\{Controller, ExitCode};
use yii\db\Connection;
use yii\di\Instance;
use yii\rbac\{DbManager, ManagerInterface};
use yii2\extensions\user\admin\StaffPermission;
use yii2\extensions\user\registration\{AccountRecord, Credentials, Registration};
use yii2\extensions\user\storage\{AccountStorage, RoleStore};

use function array_filter;
use function bin2hex;
use function dirname;
use function escapeshellarg;
use function fclose;
use function fgets;
use function fopen;
use function fwrite;
use function is_callable;
use function is_file;
use function is_string;
use function mkdir;
use function preg_replace;
use function random_bytes;
use function trim;
use function umask;
use function unlink;

use const DIRECTORY_SEPARATOR;
use const STDIN;

/**
 * Creates accounts, the administration role and the authenticator key from the command line, on the application's `db`
 * and `authManager` components.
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
        $code = $this->check($username, $email);

        if ($code !== ExitCode::OK) {
            return $code;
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

        $this->stdout(
            "Created account {$id}.\n",
        );

        return ExitCode::OK;
    }

    /**
     * Creates the first administrator with a random password, which is printed once and stored nowhere else.
     *
     * Nothing changes when the username or the email is taken, so the command can run on every deployment.
     *
     * @param string $username 3 to 32 lowercase ASCII letters, digits or underscores.
     * @param string $email Mailbox of the account, stored as confirmed.
     * @param string|null $role Existing RBAC role to assign through the `authManager` component.
     *
     * @throws RuntimeException if the account cannot be stored safely.
     *
     * @return int Exit code.
     */
    public function actionCreateAdmin(string $username, string $email, string|null $role = null): int
    {
        $code = $this->check($username, $email);

        if ($code !== ExitCode::OK) {
            return $code;
        }

        $auth = Yii::$app->getAuthManager();

        $grant = $role === null ? null : $auth?->getRole($role);

        if ($role !== null && $grant === null) {
            return $this->fail(
                $auth === null
                    ? "The role '{$role}' needs an 'authManager' component."
                    : "The 'authManager' component has no role '{$role}'.",
                ExitCode::CONFIG,
            );
        }

        $password = bin2hex(random_bytes(16));

        try {
            $id = (new Registration(Yii::$app->getDb()))->createConfirmed($username, $email, $password);
        } catch (InvalidConfigException $failure) {
            return $this->fail(
                $failure->getMessage(),
                ExitCode::CONFIG,
            );
        }

        if ($id === null) {
            $this->stdout(
                "The username or email is already taken; nothing changed.\n",
            );

            return ExitCode::OK;
        }

        // Printed before the role is assigned, so a failure there does not lose the password.
        $this->stdout(
            "Created account {$id}. Its password is shown only once:\n"
            . "  Username: {$username}\n"
            . "  Password: {$password}\n",
        );

        // An assignment left by a deleted database may already name this ID.
        if ($grant !== null) {
            $db = Yii::$app->getDb();

            RoleStore::prepare($db, $auth);

            (new AccountStorage($db))->transaction(
                static function () use ($auth, $grant, $id): bool {
                    if (!RoleStore::lock($auth)) {
                        return false;
                    }

                    RoleStore::forget($auth);

                    if ($auth->getAssignment($grant->name, $id) === null) {
                        $auth->assign($grant, $id);
                    }

                    return true;
                },
            );
        }

        return ExitCode::OK;
    }

    /**
     * Creates the permissions of the staff directory and a role that holds them, through the `authManager` component.
     *
     * The command only adds what is missing, so it can run on every deployment. Existing items keep their descriptions
     * and rules, and no account receives the role.
     *
     * @param string $role Role that receives the permissions. An existing one gains only those it does not hold.
     *
     * @return int Exit code.
     */
    public function actionCreateAdminRole(string $role = 'administrator'): int
    {
        $auth = Yii::$app->getAuthManager();

        if ($auth === null) {
            return $this->fail(
                "The role '{$role}' needs an 'authManager' component.",
                ExitCode::CONFIG,
            );
        }

        if ($role === '') {
            return $this->fail(
                'The role name must not be empty.',
                ExitCode::DATAERR,
            );
        }

        // Every name is checked before the first write, so a conflict changes nothing.
        if (StaffPermission::tryFrom($role) !== null || $auth->getPermission($role) !== null) {
            return $this->fail(
                "The name '{$role}' belongs to a permission and cannot be used for the role.",
                ExitCode::CONFIG,
            );
        }

        foreach (StaffPermission::cases() as $case) {
            if ($auth->getRole($case->value) !== null) {
                return $this->fail(
                    "The 'authManager' component has a role '{$case->value}' where a permission is required.",
                    ExitCode::CONFIG,
                );
            }
        }

        $parent = $auth->getRole($role);

        if ($parent === null) {
            $parent = $auth->createRole($role);

            $parent->description = 'Administer accounts';
            $parent->data = self::emptyData($auth);

            $auth->add($parent);

            $this->stdout(
                "Created the role '{$role}'.\n",
            );
        }

        // Includes the permissions inherited from other roles.
        $held = $auth->getPermissionsByRole($role);
        $missing = array_filter(
            StaffPermission::cases(),
            static fn(StaffPermission $case): bool => !isset($held[$case->value]),
        );

        if ($missing === []) {
            $this->stdout(
                "The role '{$role}' already holds every staff permission; nothing changed.\n",
            );
        }

        foreach ($missing as $case) {
            $permission = $auth->getPermission($case->value);

            if ($permission === null) {
                $permission = $auth->createPermission($case->value);
                $permission->description = $case->description();
                $permission->data = self::emptyData($auth);

                $auth->add($permission);

                $this->stdout(
                    "Created the permission '{$case->value}'.\n",
                );
            }

            $auth->addChild($parent, $permission);

            $this->stdout(
                "Added the permission '{$case->value}' to the role '{$role}'.\n",
            );
        }

        return ExitCode::OK;
    }

    /**
     * Creates the file with the random 32-byte key that encrypts the authenticator secrets.
     *
     * An existing file is never changed. Keep a backup of it: without the key, accounts with two-step verification
     * cannot sign in. Only the current system user can read the file, and enter its directory when the command creates
     * it.
     *
     * @param string $file Path or Yii alias of the key file, outside the web root and version control.
     *
     * @return int Exit code.
     */
    public function actionKey(string $file): int
    {
        $file = Yii::getAlias($file);

        if (is_file($file)) {
            $this->stdout(
                "The key file '{$file}' already exists and was not changed.\n",
            );

            return ExitCode::OK;
        }

        $directory = dirname($file);

        // Any failure here surfaces when the file is opened. Only the last directory is private, as with `mkdir -p -m`.
        @mkdir(dirname($directory), recursive: true);

        $umask = umask(0o077);

        @mkdir($directory);

        // Mode `x` refuses a file that another process has created in the meantime.
        $handle = @fopen($file, 'x');

        umask($umask);

        if ($handle === false) {
            return $this->fail(
                "Unable to create the key file '{$file}'. Check the permissions of its directory.",
                ExitCode::CANTCREAT,
            );
        }

        $written = @fwrite($handle, random_bytes(32));

        fclose($handle);

        if ($written !== 32) {
            // The next run must not take an incomplete key for an existing one.
            unlink($file);

            return $this->fail(
                "Unable to write the key file '{$file}'.",
                ExitCode::IOERR,
            );
        }

        $this->stdout(
            "Created the key file '{$file}'. Keep a backup of it.\n",
        );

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
     * Verifies the identifiers and the schema before the command creates anything, and reports the first problem.
     *
     * @param string $username Username argument.
     * @param string $email Email argument.
     *
     * @return int Exit code, {@see ExitCode::OK} when an account can be created.
     */
    private function check(string $username, string $email): int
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

        return ExitCode::OK;
    }

    /**
     * Returns the data of a new RBAC item that carries none.
     *
     * @param ManagerInterface $auth Authorization manager that stores the item.
     *
     * @return string|null `null`, or an empty text on SQL Server, where Yii 2.0 cannot store a `null`.
     */
    private static function emptyData(ManagerInterface $auth): string|null
    {
        return $auth instanceof DbManager
            && Instance::ensure($auth->db, Connection::class)->getDriverName() === 'sqlsrv'
                ? ''
                : null;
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
