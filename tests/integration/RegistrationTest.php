<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\integration;

use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use yii\base\{Event, InvalidConfigException, ModelEvent};
use yii\db\{Exception, Query};
use yii2\extensions\user\registration\{AccountRecord, Registration, RegistrationCommand};
use yii2\extensions\user\tests\support\DatabaseTestCase;

/**
 * Integration tests for {@see Registration} on the migrated schema of the selected engine.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
final class RegistrationTest extends DatabaseTestCase
{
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
