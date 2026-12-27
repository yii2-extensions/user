<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\integration;

use LogicException;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\{Group, TestWith};
use RuntimeException;
use Throwable;
use Yii;
use yii\base\InvalidConfigException;
use yii\db\Connection;
use yii\db\sqlite\Schema;
use yii\log\{Logger, Target};
use yii2\extensions\user\migration\M261214000001CreateAccounts;
use yii2\extensions\user\registration\AccountRecord;
use yii2\extensions\user\storage\AccountStorage;
use yii2\extensions\user\tests\support\{DatabaseTestCase, PlainSchema};

/**
 * Integration tests for the host checks of {@see AccountStorage} and {@see M261214000001CreateAccounts}.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
final class AccountStorageGuardTest extends DatabaseTestCase
{
    public function testCommitAnyResultExceptFalseAndRollBackFalse(): void
    {
        $storage = new AccountStorage($this->db);

        self::assertNull(
            $storage->transaction(fn(): mixed => $this->write('kept-null', null)),
            'The operation result must reach the caller.',
        );
        self::assertSame(
            0,
            $storage->transaction(fn(): mixed => $this->write('kept-zero', 0)),
            'A falsy result other than false must reach the caller.',
        );
        self::assertFalse(
            $storage->transaction(fn(): mixed => $this->write('discarded', false)),
            'A refused operation must report false.',
        );
        self::assertSame(
            ['kept-null', 'kept-zero'],
            $this->rows('account_attempt')->select('bucket')->orderBy('bucket')->column($this->db),
            'Only a literal false result may roll the operation back.',
        );
    }

    public function testPropagateANonDatabaseFailureAfterRollingBack(): void
    {
        $storage = new AccountStorage($this->db);
        $failure = new LogicException('Synthetic domain failure.');

        try {
            $storage->transaction(fn(): mixed => $this->write('discarded', true, $failure));

            self::fail(
                'A failure inside the operation must reach the caller.',
            );
        } catch (LogicException $caught) {
            self::assertSame(
                $failure,
                $caught,
                'A failure that carries no SQL must reach the caller unchanged.',
            );
        }

        self::assertFalse(
            $this->rows('account_attempt')->exists($this->db),
            'A failed operation must roll back its writes.',
        );
    }

    public function testReadRecordMetadataBeforeTheOperationStarts(): void
    {
        $storage = new AccountStorage($this->db);
        $previous = Yii::getLogger();
        $logger = new Logger(['flushInterval' => 0]);

        Yii::setLogger($logger);

        try {
            $known = $storage->transaction(
                static fn(): bool => (new AccountRecord())->hasAttribute('password_hash'),
            );
        } finally {
            Yii::setLogger($previous);
        }

        self::assertTrue(
            $known,
            'The record must know its columns inside the operation.',
        );
        self::assertSame(
            [],
            Target::filterMessages($logger->messages, 0, ['yii\\db\\Command::query']),
            'The operation must not read table metadata inside its transaction.',
        );
    }

    public function testRecognizeOnlyTheRequestedOwnershipRelationship(): void
    {
        $this
            ->db
            ->createCommand()
            ->createTable(
                '{{%fixture_note}}',
                [
                    'id' => 'bigint NOT NULL PRIMARY KEY',
                    'owner_id' => 'bigint NOT NULL',
                    'FOREIGN KEY ([[owner_id]]) REFERENCES {{%account}} ([[id]])',
                ],
            )
            ->execute();

        try {
            $storage = new AccountStorage($this->db);

            self::assertTrue(
                $storage->hasOwner('{{%profile}}', 'id', '{{%account}}'),
                'A cascading key to the parent must prove ownership.',
            );
            self::assertFalse(
                $storage->hasOwner('{{%fixture_note}}', 'owner_id', '{{%account}}'),
                'A key that does not cascade must not prove cascading ownership.',
            );
            self::assertTrue(
                $storage->hasOwner('{{%fixture_note}}', 'owner_id', '{{%account}}', false),
                'A key that does not cascade must prove plain ownership.',
            );
            self::assertFalse(
                $storage->hasOwner('{{%fixture_note}}', 'id', '{{%account}}', false),
                'A column without a foreign key must not prove ownership.',
            );
            self::assertFalse(
                $storage->hasOwner('{{%fixture_note}}', 'owner_id', '{{%identity}}', false),
                'A key to another parent must not prove ownership.',
            );
            self::assertFalse(
                $storage->hasOwner('{{%account_attempt}}', 'bucket', '{{%account}}', false),
                'A table without foreign keys must not prove ownership.',
            );
        } finally {
            $this
                ->db
                ->createCommand()
                ->dropTable('{{%fixture_note}}')
                ->execute();
        }
    }

    /**
     * Checks that a database failure reaches the caller without its statement, parameters or driver exception.
     *
     * @param bool $native Whether the operation raises the PDO exception instead of Yii's database exception.
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testReportADatabaseFailureWithoutItsStatement(bool $native): void
    {
        $storage = new AccountStorage($this->db);

        try {
            $storage->transaction(
                function () use ($native): bool {
                    $command = $this
                        ->db
                        ->createCommand()
                        ->insert('{{%account_attempt}}', ['bucket' => 'secret-bucket', 'attempts' => 0, 'expires_at' => 0]);

                    $command->execute();

                    if ($native) {
                        throw new PDOException('Synthetic driver failure for secret-bucket.');
                    }

                    // The second insert violates the primary key and raises Yii's database exception.
                    $command->execute();

                    return true;
                },
            );

            self::fail(
                'A database failure must reach the caller.',
            );
        } catch (Throwable $failure) {
            self::assertSame(
                RuntimeException::class,
                $failure::class,
                'A database failure must be replaced by a generic storage failure.',
            );
            self::assertSame(
                'Unable to store the account change.',
                $failure->getMessage(),
                'The storage failure must not include the statement or its values.',
            );
            self::assertNull(
                $failure->getPrevious(),
                'The driver exception must stay private.',
            );
        }

        self::assertFalse(
            $this->rows('account_attempt')->exists($this->db),
            'A failed operation must roll back its writes.',
        );
    }

    public function testReportNoOwnershipWhenTheHostSchemaExposesNoConstraints(): void
    {
        $host = new Connection(['dsn' => 'sqlite::memory:', 'schemaMap' => ['sqlite' => PlainSchema::class]]);

        try {
            $host->createCommand(
                <<<SQL
                PRAGMA foreign_keys = ON
                SQL
            )->execute();
            $host
                ->createCommand(
                    <<<SQL
                    CREATE TABLE account (id INTEGER PRIMARY KEY, last_login_at BIGINT)
                    SQL,
                )
                ->execute();
            $host
                ->createCommand(
                    <<<SQL
                    CREATE TABLE profile (id INTEGER PRIMARY KEY REFERENCES account (id) ON DELETE CASCADE)
                    SQL,
                )
                ->execute();

            self::assertFalse(
                (new AccountStorage($host))->hasOwner('{{%profile}}', 'id', '{{%account}}'),
                'Ownership must stay unproven without constraint metadata.',
            );
        } finally {
            $host->close();
        }
    }

    public function testThrowInvalidConfigExceptionForAnUnsupportedMigrationDriver(): void
    {
        $host = self::unsupported();

        $migration = new M261214000001CreateAccounts(['db' => $host, 'compact' => true]);

        try {
            $migration->safeUp();

            self::fail(
                'An unsupported driver must stop the installation.',
            );
        } catch (InvalidConfigException $failure) {
            self::assertSame(
                'The configured driver cannot install the account schema.',
                $failure->getMessage(),
                'The failure must name the unsupported driver as its cause.',
            );
            self::assertSame(
                [],
                $host->createCommand("SELECT name FROM sqlite_master WHERE type = 'table'")->queryColumn(),
                'A refused installation must create no tables.',
            );
        } finally {
            $host->close();
        }
    }

    public function testThrowInvalidConfigExceptionForAnUnsupportedStorageDriver(): void
    {
        $host = self::unsupported();

        try {
            $this->expectException(InvalidConfigException::class);
            $this->expectExceptionMessage(
                'Unsupported account storage driver.',
            );

            new AccountStorage($host);
        } finally {
            $host->close();
        }
    }

    /**
     * Checks that a transaction opened directly on the PDO writer is refused whether or not the caller is joining.
     *
     * @param bool $joining Whether the storage is asked to join a registration in progress.
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testThrowInvalidConfigExceptionForATransactionOutsideYii(bool $joining): void
    {
        $writer = $this->db->getMasterPdo();

        $writer->beginTransaction();

        try {
            new AccountStorage($this->db, $joining);

            self::fail(
                'A transaction that Yii does not track must stop the account storage.',
            );
        } catch (InvalidConfigException $failure) {
            self::assertSame(
                'Configure exception mode and let the account service own its transaction.',
                $failure->getMessage(),
                'The failure must name the transaction boundary as its cause.',
            );
        } finally {
            $writer->rollBack();
        }
    }

    public function testThrowInvalidConfigExceptionWhenJoiningWithoutAHostTransaction(): void
    {
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage(
            'Configure exception mode and let the account service own its transaction.',
        );

        new AccountStorage($this->db, true);
    }

    public function testThrowInvalidConfigExceptionWhenSqliteForeignKeysAreOffDuringMigration(): void
    {
        $host = self::unenforced();

        $migration = new M261214000001CreateAccounts(['db' => $host, 'compact' => true]);

        try {
            $migration->safeUp();

            self::fail(
                'Missing foreign key enforcement must stop the installation.',
            );
        } catch (InvalidConfigException $failure) {
            self::assertSame(
                'Enable SQLite foreign keys on the connection before migrating.',
                $failure->getMessage(),
                'The failure must name the missing enforcement as its cause.',
            );
            self::assertSame(
                [],
                $host->createCommand("SELECT name FROM sqlite_master WHERE type = 'table'")->queryColumn(),
                'A refused installation must create no tables.',
            );
        } finally {
            $host->close();
        }
    }

    public function testThrowInvalidConfigExceptionWhenSqliteForeignKeysAreOffForStorage(): void
    {
        $host = self::unenforced();

        try {
            $this->expectException(InvalidConfigException::class);
            $this->expectExceptionMessage(
                'Enable SQLite foreign keys on each account connection.',
            );

            new AccountStorage($host);
        } finally {
            $host->close();
        }
    }

    public function testThrowInvalidConfigExceptionWhenTheHostDisablesPdoExceptions(): void
    {
        $writer = $this->db->getMasterPdo();

        $writer->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);

        try {
            new AccountStorage($this->db);

            self::fail(
                'Silent PDO errors must stop the account storage.',
            );
        } catch (InvalidConfigException $failure) {
            self::assertSame(
                'Configure exception mode and let the account service own its transaction.',
                $failure->getMessage(),
                'The failure must name the error mode as its cause.',
            );
        } finally {
            $writer->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        }
    }

    public function testThrowInvalidConfigExceptionWhenTheHostOpensATransactionBeforeTheOperation(): void
    {
        $storage = new AccountStorage($this->db);

        $invoked = false;

        $transaction = $this->db->beginTransaction();

        try {
            $storage->transaction(
                static function () use (&$invoked): bool {
                    $invoked = true;

                    return true;
                },
            );

            self::fail(
                'A host transaction must stop the account operation.',
            );
        } catch (InvalidConfigException $failure) {
            self::assertSame(
                'The account service requires its own transaction.',
                $failure->getMessage(),
                'The failure must name the transaction boundary as its cause.',
            );
            self::assertFalse(
                $invoked,
                'The operation must not run inside a host transaction.',
            );
            self::assertTrue(
                $transaction->getIsActive(),
                'The host transaction must stay open for its owner.',
            );
        } finally {
            $transaction->rollBack();
        }
    }

    /**
     * Opens a private SQLite database that does not enforce foreign keys.
     */
    private static function unenforced(): Connection
    {
        $host = new Connection(['dsn' => 'sqlite::memory:', 'schemaCache' => false]);

        $host->createCommand('PRAGMA foreign_keys = OFF')->execute();

        return $host;
    }

    /**
     * Opens a private database whose driver name is outside the supported set while Yii can still read its schema.
     */
    private static function unsupported(): Connection
    {
        return new Connection(
            [
                'dsn' => 'sqlite::memory:',
                'driverName' => 'fixture',
                'schemaMap' => ['fixture' => Schema::class],
                'schemaCache' => false,
            ],
        );
    }

    /**
     * Inserts one attempt counter inside the current operation, then returns the given result or raises the failure.
     *
     * @param string $bucket Primary key of the counter.
     * @param mixed $result Value that the operation returns.
     * @param Throwable|null $failure Failure to raise after the write, or `null` to return the result.
     *
     * @throws Throwable if a failure is given.
     */
    private function write(string $bucket, mixed $result, Throwable|null $failure = null): mixed
    {
        $this
            ->db
            ->createCommand()
            ->insert(
                '{{%account_attempt}}',
                [
                    'bucket' => $bucket,
                    'attempts' => 0,
                    'expires_at' => 0,
                ],
            )
            ->execute();

        if ($failure !== null) {
            throw $failure;
        }

        return $result;
    }
}
