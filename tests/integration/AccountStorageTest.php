<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\integration;

use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use SensitiveParameter;
use WeakReference;
use Yii;
use yii\base\{Event, InvalidConfigException, ModelEvent};
use yii\console\Application;
use yii\db\{AfterSaveEvent, Connection, Exception};
use yii\helpers\ArrayHelper;
use yii\log\Logger;
use yii2\extensions\user\confirmation\{Confirmation, ConfirmationDelivery, ConfirmationRecord};
use yii2\extensions\user\migration\M261214000001CreateAccounts;
use yii2\extensions\user\registration\{AccountRecord, IdentityRecord, Registration, RegistrationCommand};
use yii2\extensions\user\session\AccountIdentity;
use yii2\extensions\user\storage\{AccountStorage, Attempt};
use yii2\extensions\user\tests\support\DatabaseTestCase;

use function count;
use function in_array;

/**
 * Integration tests for {@see AccountStorage} and {@see M261214000001CreateAccounts} on the configured engine.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
final class AccountStorageTest extends DatabaseTestCase
{
    public function testBoundTheStatementsOfARepeatedAttempt(): void
    {
        $previous = Yii::getLogger();

        $odds = Attempt::$purgeOdds;

        $logger = new Logger(['flushInterval' => 0]);

        Attempt::$purgeOdds = 0;

        Yii::setLogger($logger);

        try {
            self::assertTrue(
                Attempt::take($this->db, 'fixture', 3),
                'The first attempt must pass.',
            );

            $logger->messages = [];

            self::assertTrue(
                Attempt::take($this->db, 'fixture', 3),
                'The second attempt must pass.',
            );
        } finally {
            Attempt::$purgeOdds = $odds;

            Yii::setLogger($previous);
        }

        $statements = array_filter(
            $logger->messages,
            static fn(array $message): bool => $message[1] === Logger::LEVEL_INFO
                && in_array($message[2], ['yii\db\Command::query', 'yii\db\Command::execute'], true),
        );

        self::assertLessThanOrEqual(
            5,
            count($statements),
            'Table metadata must not be loaded again.',
        );
    }

    public function testConstraintsAndRegistrationLifecycle(): void
    {
        $links = [];

        $delivery = self::createStub(ConfirmationDelivery::class);

        $delivery
            ->method('send')
            ->willReturnCallback(
                function (string $email, #[SensitiveParameter] string $url) use (
                    &$links,
                ): void {
                    self::assertFalse(
                        $this->db->getMasterPdo()->inTransaction(),
                        'Delivery must follow the commit.',
                    );

                    parse_str((string) parse_url($url, PHP_URL_QUERY), $params);

                    self::assertArrayHasKey(
                        'token',
                        $params,
                        'The confirmation link must carry a token.',
                    );
                    self::assertIsString(
                        $params['token'],
                        'The confirmation token must be text.',
                    );

                    $links[] = $params['token'];
                }
            );

        $confirmation = new Confirmation($this->db, $delivery, 'https://accounts.example.test/confirm');
        $registration = new Registration($this->db, $confirmation);

        $password = 'synthetic database test password';

        $previous = Yii::getLogger();

        $logger = new Logger(['flushInterval' => 0]);

        Yii::setLogger($logger);

        try {
            self::assertTrue(
                $registration->accept('test_one', 'One@Example.test', $password),
                'The new account must receive a registration receipt.',
            );
            self::assertTrue(
                $registration->accept('test_one', 'duplicate@example.test', $password),
                'The duplicate username must receive the same receipt.',
            );
            self::assertTrue(
                $registration->accept('test_two', 'one@example.test', $password),
                'The duplicate canonical email must receive the same receipt.',
            );
            self::assertSame(
                1,
                (int) $this->rows('identity')->count('*', $this->db),
                'Duplicates must roll back their IDs.',
            );
            // The delivery callback appends by reference, so each count reads a fresh copy of the links.
            $sent = $links;

            self::assertCount(
                1,
                $sent,
                'Duplicates must preserve a single link.',
            );

            $row = $this
                ->rows('account')
                ->one($this->db);
            $identity = $this
                ->rows('identity')
                ->one($this->db);

            self::assertIsArray(
                $row,
                'The account row must exist.',
            );
            self::assertIsArray(
                $identity,
                'The identity row must exist.',
            );
            self::assertArrayHasKey(
                'id',
                $identity,
                'The identity row must carry an ID.',
            );
            self::assertArrayHasKey(
                'auth_key',
                $identity,
                'The identity row must carry a session key.',
            );
            self::assertArrayHasKey(
                'id',
                $row,
                'The account row must carry an ID.',
            );
            self::assertArrayHasKey(
                'email',
                $row,
                'The account row must carry an email.',
            );
            self::assertArrayHasKey(
                'password_hash',
                $row,
                'The account row must carry a password hash.',
            );
            self::assertIsScalar(
                $identity['id'],
                'The identity ID must be a scalar.',
            );
            self::assertIsString(
                $identity['auth_key'],
                'The session key must be text.',
            );
            self::assertIsString(
                $row['email'],
                'The stored email must be text.',
            );
            self::assertIsString(
                $row['password_hash'],
                'The stored hash must be text.',
            );

            if (!is_int($row['id']) && !is_string($row['id'])) {
                self::fail(
                    'The account ID must be an integer or text.',
                );
            }

            self::assertSame(
                (string) $identity['id'],
                (string) $row['id'],
                'Account and identity IDs must match.',
            );

            $digest = $this
                ->rows('account_confirmation')
                ->select('digest')
                ->scalar($this->db);

            self::assertIsString(
                $digest,
                'The pending digest must be text.',
            );

            $confirmation->resend('one@example.test');

            $sent = $links;

            self::assertCount(
                1,
                $sent,
                'Immediate resends must observe the cooldown.',
            );

            $this
                ->db
                ->createCommand()
                ->update('{{%account_confirmation}}', ['issued_at' => time() - 61])
                ->execute();

            $confirmation->resend('one@example.test');

            $sent = $links;

            self::assertCount(
                2,
                $sent,
                'An eligible resend must rotate the pending link.',
            );

            $storage = new AccountStorage($this->db);

            self::assertFalse(
                $storage->transaction(
                    static fn(): bool => ConfirmationRecord::consume($row['id'], $row['email'], $digest),
                ),
                'A link replaced after the initial lookup must lose the race to the resend.',
            );
            self::assertSame(
                0,
                (int) $this->rows('account')->select('confirmed_at')->scalar($this->db),
                'Losing a race to a resend must roll back the provisional confirmation.',
            );
            self::assertFalse(
                $confirmation->confirm($sent[0]),
                'The replaced token must be unusable.',
            );
            self::assertTrue(
                $confirmation->confirm($sent[1]),
                'The fresh link must confirm the account.',
            );
            self::assertFalse(
                $confirmation->confirm($sent[1]),
                'The same link must be spent after commit.',
            );

            $diagnostics = print_r($logger->messages, true);

            self::assertStringContainsString(
                'INSERT INTO',
                $diagnostics,
                'The test must observe real Yii SQL logs.',
            );

            foreach ([$password, $row['password_hash'], $identity['auth_key'], $digest, ...$sent] as $secret) {
                self::assertStringNotContainsString(
                    $secret,
                    $diagnostics,
                    'Account diagnostics must redact every credential.',
                );
            }
        } finally {
            Yii::setLogger($previous);
        }

        $storage = new AccountStorage($this->db);

        try {
            $storage->transaction(
                static function (): bool {
                    if (AccountRecord::updateAll(['blocked_at' => time()]) === 1) {
                        throw new RuntimeException(
                            'Synthetic rollback.',
                        );
                    }

                    return true;
                }
            );

            self::fail(
                'An exception inside the transaction must reach the caller.',
            );
        } catch (RuntimeException $failure) {
            self::assertSame(
                'Synthetic rollback.',
                $failure->getMessage(),
                'The fixture must reach its rollback point.',
            );
        }

        self::assertSame(
            0,
            (int) $this->rows('account')->select('blocked_at')->scalar($this->db),
            'The failed write must roll back.',
        );

        $this
            ->db
            ->createCommand()
            ->delete('{{%identity}}')
            ->execute();

        self::assertSame(
            0,
            (int) $this->rows('account')->count('*', $this->db),
            'Deleting the owner must cascade.',
        );

        try {
            $this
                ->db
                ->createCommand()
                ->insert('{{%profile}}', ['id' => 77, 'first_name' => 'Test'])
                ->execute();

            self::fail(
                'An orphan profile violates its foreign key.',
            );
        } catch (Exception) {
            self::assertSame(
                0,
                (int) $this->rows('profile')->count('*', $this->db),
                'An orphan must leave no profile.',
            );
        }
    }

    public function testPurgeExpiredCountersAndKeepLiveOnes(): void
    {
        $now = time();

        $this
            ->db
            ->createCommand()
            ->batchInsert(
                '{{%account_attempt}}',
                [
                    'bucket',
                    'attempts',
                    'expires_at',
                ],
                [
                    [
                        str_repeat('a', 64),
                        3,
                        $now - 600,
                    ],
                    [
                        str_repeat('b', 64),
                        5,
                        $now - 1,
                    ],
                    [
                        str_repeat('c', 64),
                        2,
                        $now + 600,
                    ],
                ],
            )->execute();

        self::assertSame(
            2,
            Attempt::purge($this->db),
            'Both expired counters must be reported.',
        );

        $remaining = [];

        foreach ($this->rows('account_attempt')->select(['bucket', 'attempts'])->all($this->db) as $row) {
            self::assertIsArray(
                $row,
                'Each remaining counter must be a row.',
            );
            self::assertArrayHasKey(
                'bucket',
                $row,
                'Each remaining counter must carry its bucket.',
            );
            self::assertArrayHasKey(
                'attempts',
                $row,
                'Each remaining counter must carry its attempts.',
            );
            self::assertIsScalar(
                $row['attempts'],
                'The attempt count must be a scalar.',
            );

            $remaining[] = [$row['bucket'], (string) $row['attempts']];
        }

        self::assertSame(
            [
                [
                    str_repeat('c', 64),
                    '2',
                ],
            ],
            $remaining,
            'Only the live counter must remain with its attempts.',
        );
        self::assertNull(
            $this->db->getTransaction(),
            'The purge must release its transaction.',
        );
    }

    public function testPurgeExpiredCountersOpportunisticallyWhileTakingAnAttempt(): void
    {
        $odds = Attempt::$purgeOdds;

        $now = time();

        $counters = $this
            ->db->createCommand()
            ->batchInsert(
                '{{%account_attempt}}',
                [
                    'bucket',
                    'attempts',
                    'expires_at',
                ],
                [
                    [
                        str_repeat('a', 64),
                        1,
                        $now - 10,
                    ],
                    [
                        str_repeat('b', 64),
                        1,
                        $now + 60,
                    ],
                ],
            );

        $counters->execute();

        try {
            Attempt::$purgeOdds = 0;

            self::assertTrue(
                Attempt::take($this->db, 'fixture'),
                'The attempt must pass without a purge.',
            );
            self::assertSame(
                3,
                (int) $this->rows('account_attempt')->count('*', $this->db),
                'Odds 0 must keep rows.',
            );

            Attempt::$purgeOdds = 1;

            self::assertTrue(
                Attempt::take($this->db, 'fixture'),
                'The attempt must pass with a purge.',
            );
        } finally {
            Attempt::$purgeOdds = $odds;
        }

        self::assertEqualsCanonicalizing(
            [str_repeat('b', 64), hash('sha256', 'yii-user:fixture')],
            $this->rows('account_attempt')->select('bucket')->column($this->db),
            'Only the expired counter must be removed.',
        );
        self::assertSame(
            '2',
            (string) $this->rows('account_attempt')->select('attempts')->where(['bucket' => hash('sha256', 'yii-user:fixture')])->scalar($this->db),
            'The purge must preserve the live counter.',
        );
    }

    public function testQueryRecordsOutsideAnOperationThroughTheApplicationConnection(): void
    {
        $this->member();

        new Application(['id' => 'records', 'basePath' => dirname(__DIR__), 'components' => ['db' => $this->db]]);

        try {
            self::assertSame(
                RegistrationCommand::connectionFor($this->db),
                AccountRecord::getDb(),
                'Records must use the scoped application connection.',
            );
            self::assertSame(
                1,
                (int) AccountRecord::find()->where(['username' => 'member'])->count(),
                'Row count mismatch.',
            );
            self::assertSame(
                'member@example.test',
                AccountRecord::find()->select('email')->where(['username' => 'member'])->scalar(),
                'The record query must read the account row.',
            );
        } finally {
            Yii::$app = null;
        }
    }

    public function testReapplyTheMigrationOnTheSamePrefix(): void
    {
        $this->member();
        $this->removeSchema();

        $names = [
            'account',
            'account_confirmation',
            'account_link',
            'profile',
            'account_code',
            'account_attempt',
            'account_event',
        ];

        foreach ($names as $name) {
            self::assertNull(
                $this->db->getTableSchema('{{%' . $name . '}}', true),
                'The reverse migration must remove the ' . $name . ' table before reinstallation.',
            );
        }

        $this->installSchema();

        self::assertFalse(
            $this->rows('account')->exists($this->db),
            'The reinstalled schema must be empty.',
        );

        $this->member();

        self::assertSame(
            1,
            (int) $this->rows('account')->count('*', $this->db),
            'The prefix must be usable again.',
        );
    }

    public function testRefreshTheScopedMetadataWhenTheMigrationChangesTheTables(): void
    {
        $owner = $this->member();

        $scoped = RegistrationCommand::connectionFor($this->db);

        self::assertNotNull(
            $scoped->getTableSchema('{{%account}}'),
            'The account call must load the table metadata.',
        );

        $this->removeSchema();

        self::assertNull(
            $scoped->getTableSchema('{{%account}}'),
            'The reverse migration must discard stale metadata.',
        );

        $this->installSchema();

        self::assertSame(
            $scoped,
            RegistrationCommand::connectionFor($this->db),
            'The open host must keep its connection.',
        );
        self::assertNull(
            AccountIdentity::load($this->db, $owner->getId()),
            'The reinstalled schema must be empty.',
        );

        $this->member('second');

        self::assertSame(
            'second',
            AccountRecord::find()->select('username')->scalar($scoped),
            'The records must use the reinstalled tables.',
        );
    }

    public function testRefuseAnOccupiedPrefix(): void
    {
        try {
            (new M261214000001CreateAccounts(['db' => $this->db, 'compact' => true]))->safeUp();

            self::fail(
                'A second install on an existing account schema must stop.',
            );
        } catch (InvalidConfigException) {
            self::assertNotNull(
                $this->db->getTableSchema('{{%account}}', true),
                'A rejected installation must preserve the existing account table.',
            );
        }
    }

    public function testRegistrationReusesTheInsertedIdentityKeyForTheAccount(): void
    {
        $explicit = null;
        $inserted = null;

        $before = static function (ModelEvent $event) use (&$explicit): void {
            if ($event->sender instanceof IdentityRecord) {
                $explicit = array_key_exists('id', $event->sender->getDirtyAttributes());
            }
        };
        $after = static function (AfterSaveEvent $event) use (&$inserted): void {
            if ($event->sender instanceof IdentityRecord) {
                $inserted = $event->sender->getPrimaryKey();
            }
        };

        Event::on(
            IdentityRecord::class,
            IdentityRecord::EVENT_BEFORE_INSERT,
            $before,
        );
        Event::on(
            IdentityRecord::class,
            IdentityRecord::EVENT_AFTER_INSERT,
            $after,
        );

        try {
            $this->member();
        } finally {
            Event::off(
                IdentityRecord::class,
                IdentityRecord::EVENT_BEFORE_INSERT,
                $before,
            );
            Event::off(
                IdentityRecord::class,
                IdentityRecord::EVENT_AFTER_INSERT,
                $after,
            );
        }

        if (in_array($this->db->getDriverName(), ['sqlite', 'oci'], true)) {
            self::assertFalse(
                $explicit,
                'The identity insert must let the database generate its primary key.',
            );
        }

        if (!is_int($inserted) && !is_string($inserted)) {
            self::fail(
                'The inserted identity key must be an integer or text.',
            );
        }

        self::assertGreaterThan(
            0,
            (int) $inserted,
            'ActiveRecord must receive the new identity key after insert.',
        );
        self::assertSame(
            (string) $inserted,
            (string) $this->rows('account')->select('id')->scalar($this->db),
            'The account foreign key must reuse the primary key returned to the identity record.',
        );
    }

    public function testRejectAnUnrelatedUniqueConflictAndRollBackTheNewIdentity(): void
    {
        $this
            ->db
            ->createCommand()
            ->createIndex('{{%uq_fixture_status}}', '{{%account}}', 'blocked_at', true)
            ->execute();

        $service = new Registration($this->db);

        self::assertTrue(
            $service->accept('first', 'first@example.test', self::PASSWORD),
            'The first account must satisfy the extra fixture constraint.',
        );

        try {
            $service->accept('second', 'second@example.test', self::PASSWORD);

            self::fail(
                'An unrelated unique conflict must never yield a successful duplicate receipt.',
            );
        } catch (RuntimeException $failure) {
            self::assertSame(
                'Unable to store the new account.',
                $failure->getMessage(),
                'The conflicting status must cause a generic storage failure.',
            );
            self::assertNull(
                $failure->getPrevious(),
                'The native driver exception must remain private.',
            );
        }

        self::assertSame(
            1,
            (int) $this->rows('identity')->count('*', $this->db),
            'The rejected identity must roll back.',
        );
        self::assertSame(
            1,
            (int) $this->rows('account')->count('*', $this->db),
            'Only the initial account may remain.',
        );
    }

    public function testReuseTheScopedConnectionUntilTheHostReconnects(): void
    {
        $host = new Connection(['dsn' => 'sqlite::memory:', 'tablePrefix' => 'x_']);

        $first = RegistrationCommand::connectionFor($host);

        self::assertNotNull(
            $first->pdo,
            'The scoped connection must be open.',
        );

        $released = WeakReference::create($first->pdo);

        self::assertSame(
            $first,
            RegistrationCommand::connectionFor($host),
            'The same host must reuse its connection.',
        );
        self::assertSame(
            $host->getMasterPdo(),
            $first->pdo,
            'The scoped connection must share the host PDO.',
        );
        self::assertFalse(
            ArrayHelper::getValue($first, 'schemaCache'),
            'The host schema cache component must stay unused.',
        );

        $host->close();

        unset($first);
        gc_collect_cycles();

        self::assertNull(
            $released->get(),
            'Closing the host must release the shared PDO.',
        );

        $second = RegistrationCommand::connectionFor($host);

        self::assertSame(
            $host->getMasterPdo(),
            $second->pdo,
            'The rebuilt connection must share the new PDO.',
        );
        self::assertSame(
            'x_',
            $second->tablePrefix,
            'The rebuilt connection must keep the host prefix.',
        );
    }
}
