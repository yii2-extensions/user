<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\integration;

use PDO;
use Pdo\Sqlite;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SensitiveParameter;
use SensitiveParameterValue;
use Yii;
use yii\base\{Event, InvalidConfigException, ModelEvent};
use yii\db\{Connection, Exception, Query};
use yii\log\Logger;
use yii2\extensions\user\registration\{AccountRecord, Registration, RegistrationCommand};

use function is_string;

/**
 * Integration tests for {@see Registration} with a disposable prefixed SQLite schema.
 */
final class RegistrationTest extends TestCase
{
    public function testAcceptDuplicateWithoutCreatingAnOrphan(): void
    {
        $db = $this->database();

        $registration = new Registration($db);

        $password = 'synthetic registration phrase';

        self::assertTrue(
            $registration->accept('test_person', 'person@example.test', $password),
            'The first account must be accepted.',
        );
        self::assertTrue(
            $registration->accept('test_person', 'different@example.test', $password),
            'The receipt must not distinguish a duplicate username.',
        );
        self::assertTrue(
            $registration->accept('different', 'PERSON@example.test', $password),
            'The receipt must not distinguish a duplicate email.',
        );
        self::assertSame(
            1,
            (int) (new Query())->from('{{%account}}')->count('*', $db),
            'Only the original account must remain.',
        );
        self::assertSame(
            1,
            (int) (new Query())->from('{{%identity}}')->count('*', $db),
            'A duplicate must not leave another identity.',
        );
    }

    #[TestWith([false], 'successful insert')]
    #[TestWith([true], 'failed account insert')]
    public function testProtectCredentialsInStorageDiagnostics(bool $rejectAccount): void
    {
        $db = $this->database();

        $password = 'synthetic registration phrase';

        $pdo = $db->getMasterPdo();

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
            <<<SQL
            CREATE TRIGGER capture_account BEFORE INSERT ON preview_account BEGIN
                SELECT capture_credentials(NEW.password_hash, (SELECT auth_key FROM preview_identity WHERE id = NEW.id));
                SELECT RAISE(ABORT, 'Synthetic storage failure') WHERE NEW.username = 'rejected';
            END
            SQL,
        );

        $previousLogger = Yii::getLogger();

        $logger = new Logger(['flushInterval' => 0]);

        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
        $maxLength = ini_set('zend.exception_string_param_max_len', '1024');

        Yii::setLogger($logger);

        try {
            $error = null;

            try {
                (new Registration($db))->accept(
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

            self::assertInsertDiagnostics($logger);
        } finally {
            Yii::setLogger($previousLogger);

            ini_set('zend.exception_ignore_args', $ignoreArgs);
            ini_set('zend.exception_string_param_max_len', $maxLength);
        }

        self::assertRowCounts($db, $rejectAccount ? 0 : 1);

        self::assertNull(
            $db->getTransaction(),
            'The registration transaction must be closed.',
        );
    }

    public function testProtectSqlInDatabaseExceptionsWithLoggingAndProfilingDisabled(): void
    {
        $db = $this->database();

        $db->enableLogging = false;
        $db->enableProfiling = false;

        $db->getMasterPdo()->exec(
            <<<SQL
            INSERT INTO preview_identity (id, auth_key) VALUES (1, 'fixture')
            SQL,
        );

        $key = bin2hex(random_bytes(16));

        $command = (new RegistrationCommand(['db' => $db]))->insert(
            '{{%identity}}',
            ['id' => 1, 'auth_key' => $key],
        );

        try {
            $command->execute();

            self::fail(
                'SQLite must reject the duplicate identity ID.',
            );
        } catch (Exception $error) {
            $sql = $command->getSql();

            self::assertMatchesRegularExpression(
                '/:\w+|\?/',
                $sql,
                'The failed insert must contain placeholders.',
            );
            self::assertStringContainsString(
                $sql,
                $error->getMessage(),
                'The database error must retain the SQL template.',
            );
            self::assertStringNotContainsString(
                $key,
                $error->getMessage(),
                'The bound key must stay out of the database error.',
            );
        }
    }

    public function testStorePendingAccountAndIdentity(): void
    {
        $db = $this->database();

        $password = 'synthetic registration phrase';

        self::assertTrue(
            (new Registration($db))->accept('test_person', 'Person@Example.test', $password),
            'The service must accept valid input.',
        );

        $row = (new Query())
            ->select(
                [
                    'a.username',
                    'a.email',
                    'a.password_hash',
                    'a.confirmed_at',
                    'a.blocked_at',
                    'i.auth_key',
                ],
            )
            ->from(['a' => '{{%account}}'])
            ->innerJoin(
                ['i' => '{{%identity}}'],
                <<<SQL
                [[i.id]] = [[a.id]]
                SQL,
            )
            ->one($db);

        self::assertIsArray(
            $row,
            'Both rows must share an identity.',
        );
        self::assertSame(
            'test_person',
            $row['username'],
            'The requested username must be stored.',
        );
        self::assertSame(
            'person@example.test',
            $row['email'],
            'The stored email must be canonical.',
        );
        self::assertSame(
            0,
            (int) $row['confirmed_at'],
            'The account must remain unconfirmed.',
        );
        self::assertSame(
            0,
            (int) $row['blocked_at'],
            'A pending account is not blocked.',
        );
        self::assertSame(
            32,
            strlen($row['auth_key']),
            'The authentication key must contain 32 hexadecimal digits.',
        );
        self::assertSame(
            'argon2id',
            password_get_info($row['password_hash'])['algoName'],
            'Use the configured hash algorithm.',
        );
        self::assertTrue(
            password_verify($password, $row['password_hash']),
            'The hash must verify the submitted password.',
        );
    }

    public function testThrowInvalidConfigExceptionWhenTheHostOwnsTheTransaction(): void
    {
        $db = $this->database();

        $transaction = $db->beginTransaction();

        try {
            $this->expectException(InvalidConfigException::class);

            (new Registration($db))->accept('test_person', 'person@example.test', 'synthetic registration phrase');
        } finally {
            self::assertTrue(
                $transaction->getIsActive(),
                'The host must retain its active transaction.',
            );
            self::assertSame(
                0,
                (int) (new Query())
                    ->from('{{%identity}}')
                    ->count('*', $db),
                'No identity may be added.',
            );

            $transaction->rollBack();
        }
    }

    public function testThrowRuntimeExceptionWhenAnAccountInsertIsVetoed(): void
    {
        $db = $this->database();

        $veto = static function (ModelEvent $event): void {
            $event->isValid = false;
        };

        Event::on(AccountRecord::class, AccountRecord::EVENT_BEFORE_INSERT, $veto);

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage(
                'Unable to store the new account.',
            );

            (new Registration($db))->accept('test_person', 'person@example.test', 'synthetic registration phrase');
        } finally {
            Event::off(AccountRecord::class, AccountRecord::EVENT_BEFORE_INSERT, $veto);

            self::assertRowCounts(
                $db,
                0,
            );
        }
    }

    public function testThrowRuntimeExceptionWhenEmailIsMissingItsUniqueConstraint(): void
    {
        $db = $this->database();

        $db->getMasterPdo()->exec(
            <<<SQL
            DROP INDEX preview_unique_email
            SQL,
        );

        try {
            $this->expectException(RuntimeException::class);

            (new Registration($db))->accept('test_person', 'person@example.test', 'synthetic registration phrase');
        } finally {
            self::assertRowCounts(
                $db,
                0,
            );
        }
    }

    public function testThrowRuntimeExceptionWhenSqliteRejectsTheCommit(): void
    {
        $db = $this->database();

        $pdo = $db->getMasterPdo();

        $pdo->exec(
            <<<SQL
            CREATE TABLE registration_audit (
                identity_id INTEGER REFERENCES preview_identity(id) DEFERRABLE INITIALLY DEFERRED
            );
            CREATE TRIGGER reject_commit AFTER INSERT ON preview_account WHEN NEW.username = 'rejected' BEGIN
                INSERT INTO registration_audit (identity_id) VALUES (0);
            END
            SQL,
        );

        $registration = new Registration($db);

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
            self::assertRowCounts(
                $db,
                0,
            );
            self::assertTrue(
                $registration->accept('accepted', 'person@example.test', 'synthetic registration phrase'),
                'A new registration must be able to commit after rollback.',
            );
            self::assertRowCounts(
                $db,
                1,
            );
        }
    }

    /**
     * Checks SQL from the logger and both ends of each profiling block.
     */
    private static function assertInsertDiagnostics(Logger $logger): void
    {
        $inserts = [];

        foreach ($logger->messages as [$sql, $level]) {
            if (
                !is_string($sql)
                || preg_match('/^INSERT INTO \W*(preview_identity|preview_account)\b/i', $sql, $table) !== 1
            ) {
                continue;
            }

            self::assertMatchesRegularExpression(
                '/:\w+|\?/',
                $sql,
                'Insert diagnostics must use placeholders.',
            );

            $inserts[$table[1]][$level] = true;
        }

        foreach (['preview_identity', 'preview_account'] as $table) {
            foreach ([Logger::LEVEL_INFO, Logger::LEVEL_PROFILE_BEGIN, Logger::LEVEL_PROFILE_END] as $level) {
                self::assertArrayHasKey(
                    $level,
                    $inserts[$table] ?? [],
                    "Missing SQL diagnostic for $table at level $level.",
                );
            }
        }
    }

    private static function assertRowCounts(Connection $db, int $expected): void
    {
        foreach (['{{%identity}}', '{{%account}}'] as $table) {
            self::assertSame(
                $expected,
                (int) (new Query())->from($table)->count('*', $db),
                "The transaction must leave the expected number of rows in $table.",
            );
        }
    }

    /**
     * @return Connection The isolated connection for one integration test.
     */
    private function database(): Connection
    {
        $db = new Connection([
            'dsn' => 'sqlite::memory:',
            'tablePrefix' => 'preview_',
            'pdoClass' => class_exists(Sqlite::class) ? Sqlite::class : PDO::class,
            'enableLogging' => true,
            'enableProfiling' => true,
        ]);

        $pdo = $db->getMasterPdo();

        $pdo->exec(
            <<<SQL
            PRAGMA foreign_keys = ON
            SQL,
        );
        $pdo->exec(
            <<<SQL
            CREATE TABLE preview_identity (id INTEGER PRIMARY KEY, auth_key TEXT NOT NULL);
            CREATE TABLE preview_account (
                id INTEGER PRIMARY KEY REFERENCES preview_identity(id),
                username TEXT NOT NULL UNIQUE,
                email TEXT NOT NULL,
                password_hash TEXT NOT NULL,
                confirmed_at INTEGER NOT NULL,
                blocked_at INTEGER NOT NULL
            );
            CREATE UNIQUE INDEX preview_unique_email ON preview_account(email);
            SQL,
        );

        return $db;
    }
}
