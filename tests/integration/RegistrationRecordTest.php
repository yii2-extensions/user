<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\integration;

use DomainException;
use LogicException;
use PDO;
use WeakReference;
use PHPUnit\Framework\Attributes\{DataProviderExternal, Group};
use RuntimeException;
use Yii;
use yii\base\{Event, ModelEvent};
use yii\db\{AfterSaveEvent, Connection};
use yii2\extensions\user\registration\{AccountRecord, IdentityRecord, RegistrationCommand, RegistrationRecord};
use yii2\extensions\user\tests\provider\RegistrationRecordProvider;
use yii2\extensions\user\tests\support\DatabaseTestCase;

/**
 * Integration tests for {@see RegistrationRecord} connection binding, the {@see IdentityRecord} guards and the scoped
 * connection of {@see RegistrationCommand}.
 *
 * {@see RegistrationRecordProvider} for test case data providers.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
final class RegistrationRecordTest extends DatabaseTestCase
{
    public function testRebuildTheScopedConnectionWhenTheHostReplacesItsPdo(): void
    {
        $host = new Connection(['dsn' => 'sqlite::memory:', 'tablePrefix' => 'host_']);

        $host->open();

        try {
            $first = RegistrationCommand::connectionFor($host);

            self::assertSame(
                $host->pdo,
                $first->pdo,
                'The scoped connection must share the host PDO.',
            );

            $host->pdo = new PDO('sqlite::memory:');

            self::assertSame(
                $host->pdo,
                RegistrationCommand::connectionFor($host)->pdo,
                'The scoped connection must follow the replaced PDO.',
            );
        } finally {
            $host->close();
        }
    }

    public function testRebuildTheScopedConnectionWhenTheHostTablePrefixChanges(): void
    {
        $prefix = $this
            ->db
            ->tablePrefix;

        $original = RegistrationCommand::connectionFor($this->db);

        $this
            ->db
            ->tablePrefix = 'renamed_';

        try {
            $renamed = RegistrationCommand::connectionFor($this->db);
        } finally {
            $this
                ->db
                ->tablePrefix = $prefix;
        }

        self::assertNotSame(
            $original,
            $renamed,
            'A new prefix must not reuse the scoped connection.',
        );
        self::assertSame(
            'renamed_',
            $renamed->tablePrefix,
            'The scoped connection must use the new prefix.',
        );
        self::assertSame(
            $prefix,
            RegistrationCommand::connectionFor($this->db)->tablePrefix,
            'The scoped connection must follow the restored prefix.',
        );
    }

    public function testReleaseTheSharedPdoWhenTheHostCloses(): void
    {
        $host = new Connection(['dsn' => 'sqlite::memory:']);
        $scoped = RegistrationCommand::connectionFor($host);
        $pdo = WeakReference::create($host->getMasterPdo());

        // Loading metadata creates the schema that refers back to the scoped connection.
        $scoped->getSchema();
        unset($scoped);
        $host->close();

        self::assertNull(
            $pdo->get(),
            'Closing the host must release the PDO without waiting for the cycle collector.',
        );
    }

    public function testRestoreThePreviousConnectionAfterANestedOperation(): void
    {
        $outer = RegistrationCommand::connectionFor($this->db);
        $inner = new Connection(['dsn' => 'sqlite::memory:']);

        $bound = AccountRecord::withConnection(
            $outer,
            static fn(): array => [
                AccountRecord::getDb(),
                AccountRecord::withConnection($inner, static fn(): Connection => AccountRecord::getDb()),
                AccountRecord::getDb(),
            ],
        );

        self::assertSame(
            [$outer, $inner, $outer],
            $bound,
            'Each operation must see its own connection, then the previous one.',
        );
    }

    public function testRestoreThePreviousConnectionWhenTheOperationThrows(): void
    {
        $outer = RegistrationCommand::connectionFor($this->db);
        $inner = new Connection(['dsn' => 'sqlite::memory:']);

        $bound = AccountRecord::withConnection(
            $outer,
            static function () use ($inner): Connection {
                try {
                    AccountRecord::withConnection(
                        $inner,
                        static function (): never {
                            throw new DomainException('Synthetic operation failure.');
                        },
                    );
                } catch (DomainException) {
                    return AccountRecord::getDb();
                }
            },
        );

        self::assertSame(
            $outer,
            $bound,
            'A failed operation must restore the previous connection.',
        );
    }

    public function testThrowLogicExceptionWhenNoConnectionIsBoundAndNoApplicationRuns(): void
    {
        $application = Yii::$app;

        Yii::$app = null;

        try {
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage(
                'Account records require an active connection.',
            );

            AccountRecord::getDb();
        } finally {
            Yii::$app = $application;
        }
    }

    /**
     * @param mixed $key Value a host event handler leaves in the identity key after the insert.
     */
    #[DataProviderExternal(RegistrationRecordProvider::class, 'unusableKeys')]
    public function testThrowRuntimeExceptionWhenAnEventLeavesAnUnusableIdentityKey(mixed $key): void
    {
        $replace = static function (AfterSaveEvent $event) use ($key): void {
            if ($event->sender instanceof IdentityRecord) {
                $event->sender->setAttribute('id', $key);
            }
        };

        Event::on(
            IdentityRecord::class,
            IdentityRecord::EVENT_AFTER_INSERT,
            $replace,
        );

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage(
                'Unable to assign an identity to the new account.',
            );

            IdentityRecord::createIdentity(RegistrationCommand::connectionFor($this->db));
        } finally {
            Event::off(
                IdentityRecord::class,
                IdentityRecord::EVENT_AFTER_INSERT,
                $replace,
            );
        }
    }

    public function testThrowRuntimeExceptionWhenAnIdentityInsertIsVetoed(): void
    {
        $veto = static function (ModelEvent $event): void {
            $event->isValid = false;
        };

        Event::on(
            IdentityRecord::class,
            IdentityRecord::EVENT_BEFORE_INSERT,
            $veto,
        );

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage(
                'Unable to insert an identity.',
            );

            IdentityRecord::createIdentity(RegistrationCommand::connectionFor($this->db));
        } finally {
            Event::off(
                IdentityRecord::class,
                IdentityRecord::EVENT_BEFORE_INSERT,
                $veto,
            );

            self::assertSame(
                0,
                (int) $this->rows('identity')->count('*', $this->db),
                'A vetoed insert must not store an identity.',
            );
        }
    }

    public function testThrowRuntimeExceptionWhenRevokingAnUnknownIdentity(): void
    {
        $id = $this
            ->member()
            ->getId();

        $key = $this
            ->rows('identity')
            ->select('auth_key')
            ->where(['id' => $id])
            ->scalar($this->db);

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage(
                'Unable to rotate the account key.',
            );

            IdentityRecord::withConnection(
                RegistrationCommand::connectionFor($this->db),
                static function (): void {
                    IdentityRecord::revoke(0);
                },
            );
        } finally {
            self::assertSame(
                $key,
                $this->rows('identity')->select('auth_key')->where(['id' => $id])->scalar($this->db),
                'Another identity must keep its key.',
            );
        }
    }
}
