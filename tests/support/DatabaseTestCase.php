<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\support;

use Closure;
use PHPUnit\Framework\TestCase;
use yii\db\{Connection, Migration, Query};
use yii\web\ForbiddenHttpException;
use yii2\extensions\user\migration\{M261214000001CreateAccounts, M261226000001AddAccountActivity};
use yii2\extensions\user\registration\Registration;
use yii2\extensions\user\session\AccountIdentity;

/**
 * Installs and removes each test's account schema on a disposable database.
 */
abstract class DatabaseTestCase extends TestCase
{
    protected const string PASSWORD = 'synthetic fixture password';

    protected Connection $db;
    /**
     * @var list<Migration> Applied migrations, the latest first.
     */
    private array $migrations = [];

    /**
     * Reads a test setting, treating an unset or empty variable as absent.
     *
     * @param string $name Environment variable that configures the test database.
     */
    final public static function environment(string $name): string|null
    {
        $value = getenv($name);

        return is_string($value) && $value !== '' && $value !== '0'
            ? $value
            : null;
    }

    /**
     * Checks that the host authorization refuses a request.
     *
     * @param Closure(): mixed $request Service call or dispatched route.
     * @param string $message Failure message that names the missing grant.
     */
    final protected static function assertDenied(Closure $request, string $message): void
    {
        try {
            $request();
        } catch (ForbiddenHttpException $e) {
            self::assertSame(
                403,
                $e->statusCode,
                $message,
            );

            return;
        }

        self::fail(
            $message,
        );
    }

    /**
     * Selects the configured service, or SQLite when no DSN is set. SQLite-only cases override it.
     *
     * @return array{dsn: string, ...} Connection options without the table prefix.
     */
    protected function connection(): array
    {
        return [
            'dsn' => self::environment('YII_USER_TEST_DSN') ?? $this->sqliteDsn(),
            'username' => self::environment('YII_USER_TEST_USERNAME'),
            'password' => self::environment('YII_USER_TEST_PASSWORD'),
        ];
    }

    /**
     * Installs a fresh schema and enables teardown only after the installation completes.
     */
    final protected function installSchema(): void
    {
        $classes = [
            M261214000001CreateAccounts::class,
            M261226000001AddAccountActivity::class,
        ];

        foreach ($classes as $class) {
            $migration = new $class(['db' => $this->db, 'compact' => true]);

            self::assertNotFalse(
                $migration->up(),
                'The new account schema must install on an unused prefix.',
            );

            $this->migrations = [
                $migration,
                ...$this->migrations,
            ];
        }
    }

    /**
     * Creates an active synthetic account on the selected engine.
     *
     * @param string $name Username and local part of the synthetic mailbox.
     */
    final protected function member(string $name = 'member'): AccountIdentity
    {
        self::assertTrue(
            (new Registration($this->db))->accept($name, $name . '@example.test', self::PASSWORD),
            'The test account must be registered.',
        );

        $this
            ->db
            ->createCommand()
            ->update('{{%account}}', ['confirmed_at' => time()], ['username' => $name])
            ->execute();

        $id = $this
            ->rows('account')
            ->select('id')
            ->where(['username' => $name])
            ->scalar($this->db);

        if (!is_int($id) && !is_string($id)) {
            self::fail('The fixture account must have an ID.');
        }

        $identity = AccountIdentity::load($this->db, $id);

        self::assertNotNull(
            $identity,
            'The confirmed fixture account must resolve to an identity.',
        );

        return $identity;
    }

    /**
     * Removes the fixture with the reverse migration, independently of transaction rollback.
     */
    final protected function removeSchema(): void
    {
        self::assertNull(
            $this->db->getTransaction(),
            'The account operation must release its transaction.',
        );

        foreach ($this->migrations as $migration) {
            self::assertNotFalse(
                $migration->down(),
                'The reverse migration must remove what it installed.',
            );
        }

        $this->migrations = [];

        self::assertNull(
            $this->db->getTableSchema('{{%identity}}', true),
            'The reverse migration must drop the identity table.',
        );
    }

    /**
     * Returns rows from the test's own table prefix.
     *
     * @param string $table Logical account table name.
     */
    final protected function rows(string $table): Query
    {
        return (new Query())->from('{{%' . $table . '}}');
    }

    /**
     * Creates a randomly prefixed schema. External services require explicit fixture configuration.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $options = $this->connection();

        if (self::environment('YII_USER_TEST_DSN') !== null && $options['dsn'] !== 'sqlite::memory:') {
            self::assertSame(
                '1',
                getenv('YII_USER_TEST_ISOLATED'),
                'External tests require an explicitly isolated database.',
            );
        }

        $this->db = new Connection(
            [
                ...$options,
                'tablePrefix' => 'u' . bin2hex(random_bytes(3)) . '_',
                'schemaCache' => false,
            ],
        );

        if ($this->db->getDriverName() === 'sqlite') {
            $this
                ->db
                ->createCommand()
                ->checkIntegrity(true)
                ->execute();
        }

        $this->installSchema();
    }

    /**
     * Uses private in-memory storage unless a concurrency test needs a shared, temporary file.
     */
    protected function sqliteDsn(): string
    {
        return 'sqlite::memory:';
    }

    /**
     * Removes only a schema that this test successfully installed.
     */
    protected function tearDown(): void
    {
        try {
            if ($this->migrations !== []) {
                $this->removeSchema();
            }
        } finally {
            if (isset($this->db)) {
                $this->db->close();
            }

            parent::tearDown();
        }
    }
}
