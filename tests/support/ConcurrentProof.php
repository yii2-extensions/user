<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\support;

use RuntimeException;
use SensitiveParameter;
use Throwable;
use yii\db\Connection;
use yii\web\User;
use yii2\extensions\user\admin\{Administration, Operation};
use yii2\extensions\user\confirmation\Confirmation;
use yii2\extensions\user\factor\{AccountFactors, Authenticator};
use yii2\extensions\user\link\AccountLinks;
use yii2\extensions\user\registration\Registration;
use yii2\extensions\user\session\AccountIdentity;

use function count;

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

                if (!is_resource($process)) {
                    throw new RuntimeException(
                        'The concurrent fixture requires PHP CLI subprocesses.',
                    );
                }

                $workers[] = [
                    $process,
                    $pipes,
                    $output,
                ];
                $options = [
                    'dsn' => $db->dsn,
                    'tablePrefix' => $db->tablePrefix,
                ];

                if ($input['operation'] === 'block' && $i === 1) {
                    [$input['id'], $input['other']] = [$input['other'], $input['id']];
                }

                fwrite($pipes[0], json_encode([$options, $input], JSON_THROW_ON_ERROR) . "\n");
            }

            foreach ($workers as [$process, , $output]) {
                if (self::line($output, $process, $deadline) !== "ready\n") {
                    throw new RuntimeException(
                        'A test connection could not reach the synchronization point.',
                    );
                }
            }

            foreach ($workers as [, $pipes]) {
                fwrite($pipes[0], "start\n");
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
            [$options, $input] = json_decode(
                (string) fgets(STDIN),
                true,
                flags: JSON_THROW_ON_ERROR,
            );

            $db = new Connection(
                [
                    ...$options,
                    'username' => getenv('YII_USER_TEST_USERNAME') ?: null,
                    'password' => getenv('YII_USER_TEST_PASSWORD') ?: null,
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

            $owner = isset($input['id']) ? AccountIdentity::load($db, $input['id']) : null;

            $clock = new FactorClock();

            $clock->timestamp += 30;

            fwrite(STDOUT, "ready\n");

            if (fgets(STDIN) !== "start\n") {
                return;
            }

            $result = match ($input['operation']) {
                'block' => self::block($db, $owner, $input['other'], $input['password']),
                'confirmation' => (new Confirmation(
                    $db,
                    new Mailbox(),
                    'https://accounts.example.test/people/confirm',
                ))->confirm($input['code']),
                'register', 'resend' => self::issue($db, $input['operation']),
                'password' => (new AccountLinks($db))->resetPassword($input['code'], 'new concurrent password'),
                'device', 'recovery' => (new AccountFactors(
                    $db,
                    new Authenticator('Example', 'key', ['key' => hex2bin($input['key'])], $clock),
                ))->verify($owner, $input['code'], $input['operation'] === 'recovery') !== false,
            };

            fwrite(STDOUT, $result ? "accepted\n" : "spent\n");
        } catch (Throwable $exception) {
            fwrite(STDOUT, 'failed ' . $exception::class . ' in ' . basename($exception->getFile()) . ' at ' . $exception->getLine() . "\n");
        }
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
}
