<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\integration;

use PHPUnit\Framework\Attributes\{DataProviderExternal, Group};
use RuntimeException;
use yii\base\{Event, InvalidArgumentException, InvalidConfigException, ModelEvent};
use yii\db\{Exception, Query};
use yii2\extensions\user\confirmation\Confirmation;
use yii2\extensions\user\registration\{AccountRecord, Registration, RegistrationCommand};
use yii2\extensions\user\storage\Row;
use yii2\extensions\user\tests\provider\RegistrationProvider;
use yii2\extensions\user\tests\support\{DatabaseTestCase, Mailbox};

/**
 * Integration tests for {@see Registration} on the migrated schema of the selected engine.
 *
 * {@see RegistrationProvider} for test case data providers.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
final class RegistrationTest extends DatabaseTestCase
{
    /**
     * @param list<int|string> $errorInfo Native error information reported for the rejected account insert.
     */
    #[DataProviderExternal(RegistrationProvider::class, 'duplicateKeyErrors')]
    public function testAcceptDuplicateReportedByTheDriverAndRollBackTheIdentity(string $driver, array $errorInfo): void
    {
        $registration = new Registration($this->db);

        $password = 'synthetic registration phrase';

        self::assertTrue(
            $registration->accept('test_person', 'person@example.test', $password),
            'The first account must be accepted.',
        );

        $restore = $this->reportAccountInsertFailure($driver, $errorInfo);

        try {
            self::assertTrue(
                $registration->accept('test_person', 'different@example.test', $password),
                'A native duplicate-key code must produce the neutral receipt.',
            );
        } finally {
            $restore();
        }

        $this->assertRowCounts(1);
    }

    public function testAcceptDuplicateWithoutCreatingAnOrphan(): void
    {
        $registration = new Registration($this->db);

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
            (int) $this->rows('account')->count('*', $this->db),
            'Only the original account must remain.',
        );
        self::assertSame(
            1,
            (int) $this->rows('identity')->count('*', $this->db),
            'A duplicate must not leave another identity.',
        );
    }

    public function testCreateConfirmedAccountWithoutIssuingALink(): void
    {
        $mail = new Mailbox();

        $registration = new Registration(
            $this->db,
            new Confirmation($this->db, $mail, 'https://accounts.example.test/people/confirm'),
        );

        $before = time();
        $id = $registration->createConfirmed('test_person', 'Person@Example.test', self::PASSWORD);

        self::assertNotNull(
            $id,
            'A new account must return its ID.',
        );

        $row = $this->rows('account')->where(['id' => $id])->one($this->db);

        self::assertIsArray(
            $row,
            'The returned ID must identify the stored account.',
        );
        self::assertSame(
            'person@example.test',
            Row::string($row, 'email'),
            'The stored email must be canonical.',
        );
        self::assertGreaterThanOrEqual(
            $before,
            Row::int($row, 'confirmed_at'),
            'The mailbox must be confirmed at creation.',
        );
        self::assertSame(
            [],
            $mail->messages,
            'A confirmed account must receive no link.',
        );
        self::assertSame(
            0,
            (int) $this->rows('account_confirmation')->count('*', $this->db),
            'A confirmed account must have no pending proof.',
        );
    }

    #[DataProviderExternal(RegistrationProvider::class, 'takenIdentifiers')]
    public function testCreateConfirmedReturnsNullForATakenIdentifier(string $username, string $email): void
    {
        $registration = new Registration($this->db);

        self::assertNotNull(
            $registration->createConfirmed('test_person', 'person@example.test', self::PASSWORD),
            'The first account must be created.',
        );
        self::assertNull(
            $registration->createConfirmed($username, $email, self::PASSWORD),
            'A taken identifier must not return an ID.',
        );

        $this->assertRowCounts(1);
    }

    public function testProtectSqlInDatabaseExceptionsWithLoggingAndProfilingDisabled(): void
    {
        $id = $this
            ->member()
            ->getId();

        $this
            ->db
            ->enableLogging = false;
        $this
            ->db
            ->enableProfiling = false;

        $key = bin2hex(random_bytes(16));

        $command = RegistrationCommand::connectionFor($this->db)
            ->createCommand()
            ->insert(
                '{{%identity}}',
                ['id' => $id, 'auth_key' => $key],
            );

        try {
            $command->execute();

            self::fail(
                'The database must reject the duplicate identity ID.',
            );
        } catch (Exception $error) {
            $sql = $command->getSql();

            self::assertNotNull(
                $sql,
                'The failed command must keep its SQL template.',
            );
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

    #[DataProviderExternal(RegistrationProvider::class, 'invalidSubmissions')]
    public function testRejectInvalidSubmissionWithoutStoringAnAccount(
        mixed $username,
        mixed $email,
        mixed $password,
    ): void {
        self::assertFalse(
            (new Registration($this->db))->accept($username, $email, $password),
            'An invalid field must reject the submission.',
        );

        $this->assertRowCounts(0);
    }

    public function testStorePendingAccountAndIdentity(): void
    {
        $password = 'synthetic registration phrase';

        self::assertTrue(
            (new Registration($this->db))->accept('test_person', 'Person@Example.test', $password),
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
            ->one($this->db);

        self::assertIsArray(
            $row,
            'Both rows must share an identity.',
        );
        self::assertArrayHasKey(
            'username',
            $row,
            'The row must include the username.',
        );
        self::assertSame(
            'test_person',
            $row['username'],
            'The requested username must be stored.',
        );
        self::assertArrayHasKey(
            'email',
            $row,
            'The row must include the email.',
        );
        self::assertSame(
            'person@example.test',
            $row['email'],
            'The stored email must be canonical.',
        );
        self::assertArrayHasKey(
            'confirmed_at',
            $row,
            'The row must include the confirmation time.',
        );
        self::assertIsNumeric(
            $row['confirmed_at'],
            'The confirmation time must be numeric.',
        );
        self::assertSame(
            0,
            (int) $row['confirmed_at'],
            'The account must remain unconfirmed.',
        );
        self::assertArrayHasKey(
            'blocked_at',
            $row,
            'The row must include the block time.',
        );
        self::assertIsNumeric(
            $row['blocked_at'],
            'The block time must be numeric.',
        );
        self::assertSame(
            0,
            (int) $row['blocked_at'],
            'A pending account is not blocked.',
        );
        self::assertArrayHasKey(
            'auth_key',
            $row,
            'The row must include the authentication key.',
        );
        self::assertIsString(
            $row['auth_key'],
            'The authentication key must be text.',
        );
        self::assertSame(
            32,
            strlen($row['auth_key']),
            'The authentication key must contain 32 hexadecimal digits.',
        );
        self::assertArrayHasKey(
            'password_hash',
            $row,
            'The row must include the password hash.',
        );
        self::assertIsString(
            $row['password_hash'],
            'The stored hash must be text.',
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

    #[DataProviderExternal(RegistrationProvider::class, 'invalidConfirmedAccounts')]
    public function testThrowInvalidArgumentExceptionForInvalidConfirmedAccount(
        string $username,
        string $email,
        string $password,
    ): void {
        try {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage(
                'Provide a valid username, email and password.',
            );

            (new Registration($this->db))->createConfirmed($username, $email, $password);
        } finally {
            $this->assertRowCounts(0);
        }
    }

    public function testThrowInvalidConfigExceptionWhenTheHostOwnsTheTransaction(): void
    {
        $transaction = $this->db->beginTransaction();

        try {
            $this->expectException(InvalidConfigException::class);

            (new Registration($this->db))->accept(
                'test_person',
                'person@example.test',
                'synthetic registration phrase',
            );
        } finally {
            self::assertTrue(
                $transaction->getIsActive(),
                'The host must retain its active transaction.',
            );
            self::assertSame(
                0,
                (int) $this->rows('identity')->count('*', $this->db),
                'No identity may be added.',
            );

            $transaction->rollBack();
        }
    }

    public function testThrowRuntimeExceptionWhenAnAccountInsertIsVetoed(): void
    {
        $veto = static function (ModelEvent $event): void {
            $event->isValid = false;
        };

        Event::on(
            AccountRecord::class,
            AccountRecord::EVENT_BEFORE_INSERT,
            $veto,
        );

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage(
                'Unable to store the new account.',
            );

            (new Registration($this->db))->accept(
                'test_person',
                'person@example.test',
                'synthetic registration phrase',
            );
        } finally {
            Event::off(
                AccountRecord::class,
                AccountRecord::EVENT_BEFORE_INSERT,
                $veto,
            );

            $this->assertRowCounts(0);
        }
    }

    public function testThrowRuntimeExceptionWhenEmailIsMissingItsUniqueConstraint(): void
    {
        $this
            ->db
            ->createCommand()
            ->dropIndex('{{%uq_account_mail}}', '{{%account}}')
            ->execute();

        RegistrationCommand::connectionFor($this->db)->getSchema()->refresh();

        try {
            $this->expectException(RuntimeException::class);

            (new Registration($this->db))->accept(
                'test_person',
                'person@example.test',
                'synthetic registration phrase',
            );
        } finally {
            $this->assertRowCounts(0);
        }
    }

    public function testThrowRuntimeExceptionWhenEmailUniqueIndexIsConditional(): void
    {
        if (!in_array($this->db->getDriverName(), ['sqlite', 'pgsql', 'sqlsrv'], true)) {
            self::markTestSkipped('The selected engine has no conditional unique indexes.');
        }

        $this
            ->db
            ->createCommand()
            ->dropIndex('{{%uq_account_mail}}', '{{%account}}')
            ->execute();
        $this
            ->db
            ->createCommand(
                <<<SQL
                CREATE UNIQUE INDEX {{%uq_account_mail}} ON {{%account}} ([[email]]) WHERE [[confirmed_at]] > 0
                SQL,
            )
            ->execute();

        RegistrationCommand::connectionFor($this->db)->getSchema()->refresh();

        try {
            $this->expectException(RuntimeException::class);

            (new Registration($this->db))->accept(
                'test_person',
                'person@example.test',
                'synthetic registration phrase',
            );
        } finally {
            $this->assertRowCounts(0);
        }
    }

    /**
     * @param list<int|string> $errorInfo Native error information reported for the rejected account insert.
     */
    #[DataProviderExternal(RegistrationProvider::class, 'otherDriverErrors')]
    public function testThrowRuntimeExceptionWhenTheDriverReportsAnotherFailureForATakenUsername(
        string $driver,
        array $errorInfo,
    ): void {
        $registration = new Registration($this->db);

        $password = 'synthetic registration phrase';

        self::assertTrue(
            $registration->accept('test_person', 'person@example.test', $password),
            'The first account must be accepted.',
        );

        $restore = $this->reportAccountInsertFailure($driver, $errorInfo);

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage(
                'Unable to store the new account.',
            );

            $registration->accept('test_person', 'different@example.test', $password);
        } finally {
            $restore();

            $this->assertRowCounts(1);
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

    /**
     * Makes the next account insert fail as the named driver would report it, without contacting that server.
     *
     * The handler renames the driver of the scoped connection only after the storage checks have run on the real
     * engine, so the registration under test classifies the synthetic failure by the native codes of that driver.
     *
     * @param string $driver Yii driver name whose error codes apply.
     * @param list<int|string> $errorInfo Native error information carried by the synthetic database exception.
     *
     * @return callable(): void Detaches the handler and restores the driver name of the scoped connection.
     */
    private function reportAccountInsertFailure(string $driver, array $errorInfo): callable
    {
        $scoped = RegistrationCommand::connectionFor($this->db);
        $actual = $scoped->getDriverName();

        self::assertIsString(
            $actual,
            'The fixture connection must know its driver.',
        );

        $reject = static function () use ($scoped, $driver, $errorInfo): never {
            $scoped->setDriverName($driver);

            throw new Exception('Synthetic account insert failure.', $errorInfo);
        };

        Event::on(
            AccountRecord::class,
            AccountRecord::EVENT_BEFORE_INSERT,
            $reject,
        );

        return static function () use ($scoped, $actual, $reject): void {
            Event::off(
                AccountRecord::class,
                AccountRecord::EVENT_BEFORE_INSERT,
                $reject,
            );

            $scoped->setDriverName($actual);
        };
    }
}
