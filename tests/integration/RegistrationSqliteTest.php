<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\integration;

use PDO;
use Pdo\Sqlite;
use PHPUnit\Framework\Attributes\{Group, TestWith};
use RuntimeException;
use SensitiveParameter;
use SensitiveParameterValue;
use Yii;
use yii\base\InvalidConfigException;
use yii\log\Logger;
use yii2\extensions\user\registration\{Registration, RegistrationCommand};
use yii2\extensions\user\tests\support\DatabaseTestCase;

use function is_string;

/**
 * Integration tests for {@see Registration} failures that only SQLite triggers and deferred constraints can simulate.
 *
 * The cases run on a private in-memory SQLite database whatever service the test DSN selects.
 */
#[Group('sqlite')]
final class RegistrationSqliteTest extends DatabaseTestCase
{
    /**
     * Checks credentials in logs, profiling records and the storage failure path.
     *
     * @param bool $rejectAccount Whether to reject the account insert after creating the identity.
     */
    #[TestWith([false], 'successful insert')]
    #[TestWith([true], 'failed account insert')]
    public function testProtectCredentialsInStorageDiagnostics(bool $rejectAccount): void
    {
        $password = 'synthetic registration phrase';

        $pdo = $this
            ->db
            ->getMasterPdo();

        $credentials = [];

        $capture = static function (
            #[SensitiveParameter]
            string $hash,
            #[SensitiveParameter]
            string $key,
        ) use (&$credentials): int {
            $credentials = [$hash, $key];

            return 1;
        };

        if ($pdo instanceof Sqlite) {
            $pdo->createFunction('capture_credentials', $capture, 2);
        } else {
            $pdo->sqliteCreateFunction('capture_credentials', $capture, 2);
        }

        $pdo->exec(
            $this->db->quoteSql(
                <<<SQL
                CREATE TRIGGER capture_account BEFORE INSERT ON {{%account}} BEGIN
                    SELECT capture_credentials(NEW.password_hash, (SELECT auth_key FROM {{%identity}} WHERE id = NEW.id));
                    SELECT RAISE(ABORT, 'Synthetic storage failure') WHERE NEW.username = 'rejected';
                END
                SQL,
            ),
        );

        $previousLogger = Yii::getLogger();

        $logger = new Logger(['flushInterval' => 0]);

        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
        $maxLength = ini_set('zend.exception_string_param_max_len', '1024');

        Yii::setLogger($logger);

        try {
            $error = null;

            try {
                (new Registration($this->db))->accept(
                    $rejectAccount ? 'rejected' : 'accepted',
                    'person@example.test',
                    $password,
                );
            } catch (RuntimeException $failure) {
                $error = $failure;
            }

            $diagnostics = print_r($logger->messages, true);

            if ($rejectAccount) {
                self::assertInstanceOf(
                    RuntimeException::class,
                    $error,
                    'A failed write must report a storage error.',
                );
                self::assertSame(
                    'Unable to store the new account.',
                    $error->getMessage(),
                    'The error must be generic.',
                );
                self::assertNull(
                    $error->getPrevious(),
                    'The database exception must stay private.',
                );

                $frames = array_column($error->getTrace(), null, 'function');

                self::assertInstanceOf(
                    SensitiveParameterValue::class,
                    $frames['accept']['args'][2] ?? null,
                    'The password argument must be masked in the trace.',
                );
                self::assertInstanceOf(
                    SensitiveParameterValue::class,
                    $frames['persist']['args'][2] ?? null,
                    'The password hash argument must be masked in the trace.',
                );
                $diagnostics .= (string) $error;
            } else {
                self::assertNull(
                    $error,
                    'Both rows must commit.',
                );
            }

            self::assertCount(
                2,
                $credentials,
                'The trigger must observe both generated credentials.',
            );
            self::assertTrue(
                password_verify($password, $credentials[0]),
                'The trigger must observe the actual hash.',
            );
            self::assertMatchesRegularExpression(
                '/\A[0-9a-f]{32}\z/',
                $credentials[1],
                'The trigger must see the auth key.',
            );

            foreach ([$password, ...$credentials] as $secret) {
                self::assertStringNotContainsString(
                    $secret,
                    $diagnostics,
                    'Credential values must stay out of diagnostics.',
                );
            }

            $this->assertInsertDiagnostics($logger);
        } finally {
            Yii::setLogger($previousLogger);

            ini_set('zend.exception_ignore_args', $ignoreArgs);
            ini_set('zend.exception_string_param_max_len', $maxLength);
        }

        $this->assertRowCounts($rejectAccount ? 0 : 1);

        self::assertNull(
            $this->db->getTransaction(),
            'The registration transaction must be closed.',
        );
    }

    public function testThrowInvalidConfigExceptionWhenTheAccountDoesNotReferenceItsIdentity(): void
    {
        // SQLite repoints the account's foreign key at the renamed table, leaving the identity table unreferenced.
        $this
            ->db
            ->createCommand()
            ->renameTable('{{%identity}}', '{{%identity_moved}}')
            ->execute();

        RegistrationCommand::connectionFor($this->db)->getSchema()->refresh();

        try {
            $this->expectException(InvalidConfigException::class);
            $this->expectExceptionMessage(
                'The account must reference its identity.',
            );

            (new Registration($this->db))->accept(
                'test_person',
                'person@example.test',
                'synthetic registration phrase',
            );
        } finally {
            self::assertSame(
                0,
                (int) $this->rows('identity_moved')->count('*', $this->db),
                'No identity may be stored.',
            );

            $this
                ->db
                ->createCommand()
                ->renameTable('{{%identity_moved}}', '{{%identity}}')
                ->execute();

            RegistrationCommand::connectionFor($this->db)->getSchema()->refresh();
        }
    }

    public function testThrowRuntimeExceptionWhenSqliteRejectsTheCommit(): void
    {
        $pdo = $this
            ->db
            ->getMasterPdo();

        $pdo->exec(
            $this->db->quoteSql(
                <<<SQL
                CREATE TABLE {{%registration_audit}} (
                    identity_id INTEGER REFERENCES {{%identity}}(id) DEFERRABLE INITIALLY DEFERRED
                );
                CREATE TRIGGER reject_commit AFTER INSERT ON {{%account}} WHEN NEW.username = 'rejected' BEGIN
                    INSERT INTO {{%registration_audit}} (identity_id) VALUES (0);
                END
                SQL,
            ),
        );

        $registration = new Registration($this->db);

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage(
                'Unable to store the new account.',
            );

            $registration->accept('rejected', 'person@example.test', 'synthetic registration phrase');
        } finally {
            self::assertFalse(
                $pdo->inTransaction(),
                'SQLite must release the failed transaction.',
            );

            $this->assertRowCounts(0);

            self::assertTrue(
                $registration->accept('accepted', 'person@example.test', 'synthetic registration phrase'),
                'A new registration must be able to commit after rollback.',
            );

            $this->assertRowCounts(1);
        }
    }

    /**
     * Forces private in-memory SQLite storage with the driver-specific PDO class where PHP provides it.
     *
     * @return array{dsn: string, pdoClass: class-string<PDO>} Connection options without the table prefix.
     */
    protected function connection(): array
    {
        return [
            'dsn' => 'sqlite::memory:',
            'pdoClass' => class_exists(Sqlite::class) ? Sqlite::class : PDO::class,
        ];
    }

    /**
     * Checks SQL from the logger and both ends of each profiling block.
     *
     * @param Logger $logger Captured Yii SQL and profiling messages for this registration.
     */
    private function assertInsertDiagnostics(Logger $logger): void
    {
        $inserts = [];

        $prefix = preg_quote($this->db->tablePrefix, '/');

        foreach ($logger->messages as [$sql, $level]) {
            // Yii 2.0.x builds the SQLite conflict-ignoring account insert as INSERT OR IGNORE.
            if (
                !is_string($sql)
                || preg_match("/^INSERT (?:OR IGNORE )?INTO \\W*{$prefix}(identity|account)\\b/i", $sql, $table) !== 1
            ) {
                continue;
            }

            self::assertMatchesRegularExpression(
                '/:\w+|\?/',
                $sql,
                'Insert diagnostics must use placeholders.',
            );

            self::assertArrayHasKey(
                1,
                $table,
                'The insert pattern must capture its table name.',
            );

            $inserts[$table[1]][$level] = true;
        }

        foreach (['identity', 'account'] as $table) {
            foreach ([Logger::LEVEL_INFO, Logger::LEVEL_PROFILE_BEGIN, Logger::LEVEL_PROFILE_END] as $level) {
                self::assertArrayHasKey(
                    $level,
                    $inserts[$table] ?? [],
                    "Missing SQL diagnostic for $table at level $level.",
                );
            }
        }
    }

    /**
     * Checks that identity and account rows commit or roll back together.
     *
     * @param int $expected Number of rows expected in each table.
     */
    private function assertRowCounts(int $expected): void
    {
        foreach (['identity', 'account'] as $table) {
            self::assertSame(
                $expected,
                (int) $this->rows($table)->count('*', $this->db),
                "The transaction must leave the expected number of rows in $table.",
            );
        }
    }
}
