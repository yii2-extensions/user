<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\support;

use RuntimeException;
use SensitiveParameter;
use Throwable;
use yii\base\Event;
use yii\db\Connection;
use yii\rbac\{DbManager, PhpManager};
use yii\web\{ForbiddenHttpException, User};
use yii2\extensions\user\admin\{Administration, Operation, RoleChange};
use yii2\extensions\user\confirmation\Confirmation;
use yii2\extensions\user\factor\{AccountFactors, Authenticator};
use yii2\extensions\user\link\AccountLinks;
use yii2\extensions\user\registration\Registration;
use yii2\extensions\user\session\AccountIdentity;
use yii2\extensions\user\storage\AccountEvent;

use function count;
use function in_array;

/**
 * Synchronizes two independent PHP processes immediately before a single-use operation.
 */
final class ConcurrentProof
{
    /**
     * Seconds the parent process waits for both workers before it stops them.
     */
    private const int TIMEOUT = 90;

    /**
     * Sends fixture data over private pipes and returns only the two decisions.
     *
     * @param Connection $db Test database with an isolated prefix.
     * @param array<string, int|string> $input Synthetic proof and scenario.
     *
     * @return list<string> Sorted outcomes from the two independent connections.
     */
    public static function race(Connection $db, #[SensitiveParameter] array $input): array
    {
        $command = [
            PHP_BINARY,
            '-d',
            'zend.exception_ignore_args=1',
            '-r',
            <<<'PHP'
            require 'vendor/autoload.php';
            class_exists('Yii') || require 'vendor/yiisoft/yii2/Yii.php';
            yii2\extensions\user\tests\support\ConcurrentProof::worker();
            PHP,
        ];
        $workers = [];
        $files = [];
        $results = [];
        $finished = false;
        $deadline = microtime(true) + self::TIMEOUT;

        try {
            for ($i = 0; $i < 2; ++$i) {
                // Windows cannot poll a pipe from `proc_open()`, so each worker reports through a temporary file.
                $file = tempnam(sys_get_temp_dir(), 'yii-user-');
                $output = $file === false ? false : fopen($file, 'r');

                if ($file === false || $output === false) {
                    if ($file !== false) {
                        unlink($file);
                    }

                    throw new RuntimeException(
                        'The concurrent fixture requires a writable temporary directory.',
                    );
                }

                $files[] = [
                    $file,
                    $output,
                ];

                $descriptor = [
                    ['pipe', 'r'],
                    ['file', $file, 'w'],
                    ['pipe', 'w'],
                ];
                $process = proc_open($command, $descriptor, $pipes, dirname(__DIR__, 2));

                $stdin = $pipes[0] ?? null;

                if (!is_resource($process) || $stdin === null) {
                    throw new RuntimeException(
                        'The concurrent fixture requires PHP CLI subprocesses.',
                    );
                }

                $workers[] = [
                    $process,
                    $pipes,
                    $output,
                    $stdin,
                ];
                if (($input['operation'] ?? null) === 'file-role' && $i === 1 && isset($input['id2'], $input['other2'])) {
                    $input['id'] = $input['id2'];
                    $input['other'] = $input['other2'];
                }

                $options = [
                    'dsn' => $db->dsn,
                    'tablePrefix' => $db->tablePrefix,
                ];

                if (in_array($input['operation'] ?? null, ['block', 'demote'], true) && $i === 1 && isset($input['id'], $input['other'])) {
                    [$input['id'], $input['other']] = [$input['other'], $input['id']];
                }

                fwrite($stdin, json_encode([$options, $input], JSON_THROW_ON_ERROR) . "\n");
            }

            foreach ($workers as [$process, , $output]) {
                if (self::line($output, $process, $deadline) !== "ready\n") {
                    throw new RuntimeException(
                        'A test connection could not reach the synchronization point.',
                    );
                }
            }

            foreach ($workers as [, , , $stdin]) {
                fwrite($stdin, "start\n");
            }

            foreach ($workers as [$process, , $output]) {
                $results[] = trim(self::line($output, $process, $deadline));
            }

            $finished = true;
        } finally {
            foreach ($workers as [$process, $pipes]) {
                foreach ($pipes as $pipe) {
                    fclose($pipe);
                }

                // Reaping waits for the worker to exit. Give a worker that reported its outcome the rest of the
                // deadline to shut down, then stop whichever is still running.
                while ($finished && proc_get_status($process)['running'] && microtime(true) < $deadline) {
                    usleep(1000);
                }

                if (proc_get_status($process)['running']) {
                    proc_terminate($process, 9);
                }

                proc_close($process);
            }

            foreach ($files as [$file, $output]) {
                fclose($output);
                unlink($file);
            }
        }

        sort($results);

        return $results;
    }

    /**
     * Opens an independent connection before announcing readiness. Never writes the input to a diagnostic stream.
     */
    public static function worker(): void
    {
        try {
            $payload = json_decode(
                (string) fgets(STDIN),
                true,
                flags: JSON_THROW_ON_ERROR,
            );
            $options = is_array($payload) ? ($payload[0] ?? null) : null;
            $input = is_array($payload) ? ($payload[1] ?? null) : null;

            if (!is_array($options) || !is_array($input)) {
                throw new RuntimeException('The worker received an invalid fixture.');
            }

            $db = new Connection(
                [
                    'dsn' => $options['dsn'] ?? null,
                    'tablePrefix' => $options['tablePrefix'] ?? '',
                    'username' => DatabaseTestCase::environment('YII_USER_TEST_USERNAME'),
                    'password' => DatabaseTestCase::environment('YII_USER_TEST_PASSWORD'),
                    'schemaCache' => false,
                ],
            );

            $db->open();

            if ($db->getDriverName() === 'sqlite') {
                $db
                    ->createCommand()
                    ->checkIntegrity(true)
                    ->execute();
            }

            $id = $input['id'] ?? null;
            $owner = is_int($id) || is_string($id) ? AccountIdentity::load($db, $id) : null;
            $operation = $input['operation'] ?? null;

            if ($operation === 'file-role') {
                // Widens the gap between reading and writing the assignments file; both requests always reach it.
                Event::on(
                    AccountEvent::class,
                    AccountEvent::EVENT_BEFORE_INSERT,
                    static function (): void {
                        usleep(500_000);
                    },
                );
            }

            $clock = new FactorClock();

            $clock->timestamp += 30;

            fwrite(STDOUT, "ready\n");

            if (fgets(STDIN) !== "start\n") {
                return;
            }

            $result = match ($operation) {
                'block' => self::block(
                    $db,
                    self::account($owner),
                    self::key($input, 'other'),
                    self::text($input, 'password'),
                ),
                'demote' => self::demote(
                    $db,
                    self::account($owner),
                    self::key($input, 'other'),
                    self::text($input, 'password'),
                ),
                'file-role' => self::changeFileRole($db, self::account($owner), $input),
                'confirmation' => (new Confirmation(
                    $db,
                    new Mailbox(),
                    'https://accounts.example.test/people/confirm',
                ))->confirm($input['code'] ?? null),
                'register', 'resend' => self::issue($db, $operation),
                'password' => (new AccountLinks($db))->resetPassword($input['code'] ?? null, 'new concurrent password'),
                'device', 'recovery' => (new AccountFactors(
                    $db,
                    new Authenticator('Example', 'key', ['key' => hex2bin(self::text($input, 'key'))], $clock),
                ))->verify(self::account($owner), $input['code'] ?? null, $operation === 'recovery') !== false,
                default => throw new RuntimeException('The worker received an unknown operation.'),
            };

            fwrite(STDOUT, $result ? "accepted\n" : "spent\n");
        } catch (Throwable $exception) {
            fwrite(STDOUT, 'failed ' . $exception::class . ' in ' . basename($exception->getFile()) . ' at ' . $exception->getLine() . "\n");
        }
    }

    /**
     * Requires the account that the fixture named for this worker.
     *
     * @param AccountIdentity|null $owner Identity loaded from the fixture ID.
     *
     * @throws RuntimeException if the fixture named no active account.
     */
    private static function account(AccountIdentity|null $owner): AccountIdentity
    {
        return $owner ?? throw new RuntimeException('The worker needs an active account.');
    }

    /**
     * Simulates one administrator reviewing another account on an independent session.
     *
     * @param Connection $db Worker connection to the isolated database.
     * @param AccountIdentity $owner Administrator making the request.
     * @param int|string $target Account reviewed by this worker.
     * @param string $password Synthetic password for operator reauthentication.
     */
    private static function block(
        Connection $db,
        AccountIdentity $owner,
        int|string $target,
        #[SensitiveParameter]
        string $password,
    ): bool {
        $user = new User(
            [
                'identityClass' => AccountIdentity::class,
                'enableSession' => false,
                'accessChecker' => new StaffAccess(
                    $owner->getId(),
                    $target,
                    [
                        'accounts.view',
                        'accounts.administrator',
                        'accounts.block',
                        'accounts.unblock',
                    ],
                ),
            ],
        );

        $user->setIdentity($owner);

        return (new Administration($db, $user, null))->change(Operation::BLOCK, $target, $password);
    }

    /**
     * Revokes the `support` role of an account in the files of {@see PhpManager}.
     *
     * @param Connection $db Worker connection to the isolated database.
     * @param AccountIdentity $owner Administrator making the request.
     * @param array<array-key, mixed> $input Decoded worker fixture with the target, password and directory.
     */
    private static function changeFileRole(
        Connection $db,
        AccountIdentity $owner,
        #[SensitiveParameter]
        array $input,
    ): bool {
        $auth = StaffRoles::files(self::text($input, 'directory'));
        $user = new User(
            [
                'identityClass' => AccountIdentity::class,
                'enableSession' => false,
                'accessChecker' => $auth,
            ],
        );

        $user->setIdentity($owner);

        return (new Administration($db, $user, null, $auth))
            ->changeRole(RoleChange::REVOKE, self::key($input, 'other'), 'support', self::text($input, 'password'));
    }

    /**
     * Simulates one administrator revoking the administrator role of another one.
     *
     * @param Connection $db Worker connection to the isolated database.
     * @param AccountIdentity $owner Administrator making the request.
     * @param int|string $target Account that would lose the role.
     * @param string $password Synthetic password for operator reauthentication.
     */
    private static function demote(
        Connection $db,
        AccountIdentity $owner,
        int|string $target,
        #[SensitiveParameter]
        string $password,
    ): bool {
        $auth = new DbManager(['db' => $db]);
        $user = new User(
            [
                'identityClass' => AccountIdentity::class,
                'enableSession' => false,
                'accessChecker' => $auth,
            ],
        );

        $user->setIdentity($owner);

        try {
            return (new Administration($db, $user, null, $auth))
                ->changeRole(RoleChange::REVOKE, $target, 'administrator', $password);
        } catch (ForbiddenHttpException) {
            // The winner has revoked the role of this operator.
            return false;
        }
    }

    /**
     * Distinguishes a delivery from a neutral receipt without returning the synthetic token.
     *
     * @param Connection $db Worker connection to the isolated database.
     * @param string $operation Registration or resend request selected by the parent process.
     *
     * @throws RuntimeException if a valid registration fails to produce a neutral receipt.
     */
    private static function issue(Connection $db, string $operation): bool
    {
        $mail = new Mailbox();
        $confirmation = new Confirmation($db, $mail, 'https://accounts.example.test/people/confirm');

        $email = 'parallel@example.test';

        if ($operation === 'resend') {
            $confirmation->resend($email);
        } elseif (!(new Registration($db, $confirmation))->accept('parallel', $email, 'synthetic registration phrase')) {
            throw new RuntimeException(
                'Both valid requests must receive the same receipt.',
            );
        }

        return count($mail->messages) === 1;
    }

    /**
     * Reads an account ID from the fixture.
     *
     * @param array<array-key, mixed> $input Decoded worker fixture.
     * @param string $name Fixture field that holds the ID.
     *
     * @throws RuntimeException if the field holds neither an integer nor a string.
     */
    private static function key(array $input, string $name): int|string
    {
        $value = $input[$name] ?? null;

        return is_int($value) || is_string($value)
            ? $value
            : throw new RuntimeException("The worker fixture needs '{$name}'.");
    }

    /**
     * Reads one protocol line from a worker's output file. Neither stream timeouts nor `stream_select()` work on
     * `proc_open()` pipes on every platform, so the parent polls the file against its own deadline.
     *
     * @param resource $output Read handle on the file that receives the worker's standard output.
     * @param resource $process Worker process that writes the file.
     * @param float $deadline Unix time at which the parent stops waiting.
     *
     * @throws RuntimeException if the worker neither writes nor exits before the deadline.
     *
     * @return string Line including its terminator, or the unterminated remainder once the worker exited.
     */
    private static function line($output, $process, float $deadline): string
    {
        $line = '';

        while (true) {
            $running = proc_get_status($process)['running'];

            // Seeking to the current offset clears the end-of-file state left by the previous read.
            fseek($output, 0, SEEK_CUR);

            $line .= (string) fgets($output);

            if (str_ends_with($line, "\n") || !$running) {
                return $line;
            }

            if (microtime(true) >= $deadline) {
                throw new RuntimeException(
                    'A test connection stalled before reporting its outcome.',
                );
            }

            usleep(1000);
        }
    }

    /**
     * Reads a text field from the fixture.
     *
     * @param array<array-key, mixed> $input Decoded worker fixture.
     * @param string $name Fixture field that holds the text.
     *
     * @throws RuntimeException if the field does not hold a string.
     */
    private static function text(array $input, string $name): string
    {
        $value = $input[$name] ?? null;

        return is_string($value) ? $value : throw new RuntimeException("The worker fixture needs '{$name}'.");
    }
}
