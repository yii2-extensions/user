<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\integration;

use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use SensitiveParameterValue;
use Yii;
use yii\base\InvalidConfigException;
use yii\db\Query;
use yii\log\Logger;
use yii2\extensions\user\confirmation\Confirmation;
use yii2\extensions\user\registration\RegistrationCommand;
use yii2\extensions\user\tests\support\ConfirmationTestCase;

/**
 * Integration tests for {@see Confirmation} storage failures that only SQLite triggers and deferred constraints can
 * simulate.
 *
 * The cases run on a private in-memory SQLite database whatever service the test DSN selects.
 */
#[Group('sqlite')]
final class ConfirmationSqliteTest extends ConfirmationTestCase
{
    public function testResendRollsBackWhenSqliteRejectsTheCommit(): void
    {
        $this->register();

        $original = $this->token();

        $this->ageIssue();

        $pdo = $this
            ->db
            ->getMasterPdo();

        $pdo->exec(
            $this->db->quoteSql(
                <<<SQL
                CREATE TABLE {{%rotation_audit}} (
                    account_id INTEGER REFERENCES {{%account}}(id) DEFERRABLE INITIALLY DEFERRED
                );
                CREATE TRIGGER reject_rotation_commit AFTER UPDATE OF digest ON {{%account_confirmation}} BEGIN
                    INSERT INTO {{%rotation_audit}} (account_id) VALUES (0);
                END
                SQL,
            ),
        );

        $this->resend(self::EMAIL);

        self::assertFalse(
            $pdo->inTransaction(),
            'SQLite must release the transaction after a failed rotation commit.',
        );
        self::assertCount(
            1,
            $this->deliveries,
            'A rejected commit must leave only the original delivery.',
        );
        self::assertSame(
            0,
            $this->rowCount('rotation_audit'),
            'The rollback must remove the deferred audit row.',
        );

        $digest = (new Query())
            ->select('digest')
            ->from('{{%account_confirmation}}')
            ->scalar($this->db);

        self::assertIsString(
            $digest,
            'The stored digest must be text.',
        );
        self::assertTrue(
            hash_equals(hash('sha256', "account-confirmation\0" . $original), $digest),
            'A rejected rotation commit must preserve the digest of the delivered link.',
        );

        $pdo->exec(
            <<<SQL
            DROP TRIGGER reject_rotation_commit
            SQL,
        );

        $this->resend(self::EMAIL);

        self::assertCount(
            2,
            $this->deliveries,
            'The next eligible resend must deliver a replacement after rollback.',
        );
        self::assertFalse(
            $this->confirmation->confirm($original),
            'A committed retry must rotate the original link.',
        );
        self::assertTrue(
            $this->confirmation->confirm($this->token(1)),
            'The committed replacement must work.',
        );
    }

    public function testResendStorageFailureKeepsTheOriginalLinkAndAllowsARetry(): void
    {
        $this->register();

        $original = $this->token();

        $this->ageIssue();

        $pdo = $this
            ->db
            ->getMasterPdo();

        $pdo->exec(
            $this->db->quoteSql(
                <<<SQL
                CREATE TRIGGER reject_rotation BEFORE UPDATE ON {{%account_confirmation}} BEGIN
                    SELECT RAISE(ABORT, 'Synthetic rotation failure');
                END
                SQL,
            ),
        );

        $this->resend(self::EMAIL);
        $this->resend('missing@example.test');

        self::assertCount(
            1,
            $this->deliveries,
            'Neither the failed rotation nor an unknown address may trigger delivery.',
        );

        $digest = (new Query())
            ->select('digest')
            ->from('{{%account_confirmation}}')
            ->scalar($this->db);

        self::assertIsString(
            $digest,
            'The stored digest must be text.',
        );
        self::assertTrue(
            hash_equals(hash('sha256', "account-confirmation\0" . $original), $digest),
            'A failed rotation must preserve the original token digest.',
        );
        self::assertSame(
            0,
            $this->confirmedAt(),
            'A failed rotation must keep the account pending.',
        );

        $pdo->exec(
            <<<SQL
            DROP TRIGGER reject_rotation
            SQL,
        );

        $this->resend(self::EMAIL);

        self::assertCount(
            2,
            $this->deliveries,
            'The eligible recipient must be able to retry immediately after recovery.',
        );
        self::assertFalse(
            $this->confirmation->confirm($original),
            'Successful recovery must rotate the old link.',
        );
        self::assertTrue(
            $this->confirmation->confirm($this->token(1)),
            'The recovered replacement link must work.',
        );
    }

    public function testRollBackAccountAndIdentityWhenTokenStorageFails(): void
    {
        $this
            ->db
            ->getMasterPdo()
            ->exec(
                $this->db->quoteSql(
                    <<<SQL
                    CREATE TRIGGER reject_issue BEFORE INSERT ON {{%account_confirmation}} BEGIN
                        SELECT RAISE(ABORT, 'Synthetic token storage failure');
                    END
                    SQL,
                ),
            );

        try {
            $this->expectException(RuntimeException::class);

            $this->register();
        } finally {
            self::assertSame(
                0,
                $this->rowCount('identity'),
                'A failed token insert must roll back the identity.',
            );
            self::assertSame(
                0,
                $this->rowCount('account'),
                'A failed token insert must roll back the account.',
            );
            self::assertSame(
                0,
                $this->rowCount('account_confirmation'),
                'A failed token insert must leave no link.',
            );
            self::assertCount(
                0,
                $this->deliveries,
                'A rolled-back registration must not send a message.',
            );
            self::assertFalse(
                $this->db->getMasterPdo()->inTransaction(),
                'Rollback must release the connection.',
            );
        }
    }

    public function testRollBackConfirmationWhenTokenConsumptionFails(): void
    {
        $this->register();

        $token = $this->token();

        $pdo = $this
            ->db
            ->getMasterPdo();

        $pdo->exec(
            $this->db->quoteSql(
                <<<SQL
                CREATE TRIGGER reject_consumption BEFORE DELETE ON {{%account_confirmation}} BEGIN
                    SELECT RAISE(ABORT, 'Synthetic consumption failure');
                END
                SQL,
            ),
        );

        $previousLogger = Yii::getLogger();

        $logger = new Logger(['flushInterval' => 0]);

        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');

        Yii::setLogger($logger);

        try {
            $failure = null;

            try {
                $this->confirmation->confirm($token);
            } catch (RuntimeException $error) {
                $failure = $error;
            }

            self::assertInstanceOf(
                RuntimeException::class,
                $failure,
                'A token deletion failure must abort confirmation.',
            );
            self::assertSame(
                'Unable to confirm the account.',
                $failure->getMessage(),
                'The storage failure must have a generic message.',
            );
            self::assertNull(
                $failure->getPrevious(),
                'The original driver exception must stay private.',
            );

            $frames = array_column($failure->getTrace(), null, 'function');

            self::assertInstanceOf(
                SensitiveParameterValue::class,
                $frames['confirm']['args'][0] ?? null,
                'PHP must redact the confirmation token argument in the exception trace.',
            );

            $diagnostics = print_r($logger->messages, true) . (string) $failure;

            self::assertStringContainsString(
                'DELETE FROM',
                $diagnostics,
                'The failing SQL must reach the Yii logger.',
            );

            foreach ([$token, hash('sha256', "account-confirmation\0{$token}")] as $secret) {
                self::assertStringNotContainsString(
                    $secret,
                    $diagnostics,
                    'A failed consumption must keep its token and digest out of SQL diagnostics and exceptions.',
                );
            }
        } finally {
            Yii::setLogger($previousLogger);

            ini_set('zend.exception_ignore_args', $ignoreArgs);
        }

        self::assertSame(
            0,
            $this->confirmedAt(),
            'A failed token deletion must roll back the account update.',
        );
        self::assertSame(
            1,
            $this->rowCount('account_confirmation'),
            'The unconsumed token must remain available.',
        );
        self::assertFalse(
            $pdo->inTransaction(),
            'A failed confirmation must release the transaction.',
        );

        $pdo->exec(
            <<<SQL
            DROP TRIGGER reject_consumption
            SQL,
        );

        self::assertTrue(
            $this->confirmation->confirm($token),
            'The same link must work after storage recovers.',
        );
    }

    public function testThrowInvalidConfigExceptionWhenTheLinkDoesNotCascadeFromItsAccount(): void
    {
        $this->register();
        $this->ageIssue();

        $pdo = $this
            ->db
            ->getMasterPdo();

        // SQLite repoints the confirmation's foreign key at the renamed table, so the stand-in account owns no link.
        $pdo->exec(
            $this->db->quoteSql(
                <<<SQL
                ALTER TABLE {{%account}} RENAME TO {{%account_moved}};
                CREATE TABLE {{%account}} ([[id]] INTEGER PRIMARY KEY, [[email]] VARCHAR(254) NOT NULL, [[last_login_at]] BIGINT);
                CREATE UNIQUE INDEX {{%uq_stand_in_mail}} ON {{%account}} ([[email]])
                SQL,
            ),
        );

        RegistrationCommand::connectionFor($this->db)->getSchema()->refresh();

        try {
            $this->expectException(InvalidConfigException::class);
            $this->expectExceptionMessage(
                'The confirmation table requires a cascading foreign key to its account.',
            );

            $this->resend(self::EMAIL);
        } finally {
            $pdo->exec(
                $this->db->quoteSql(
                    <<<SQL
                    DROP TABLE {{%account}};
                    ALTER TABLE {{%account_moved}} RENAME TO {{%account}}
                    SQL,
                ),
            );

            RegistrationCommand::connectionFor($this->db)->getSchema()->refresh();

            self::assertCount(
                1,
                $this->deliveries,
                'No replacement link may be sent.',
            );
        }
    }

    /**
     * Forces private in-memory SQLite storage for trigger-based failures.
     *
     * @return array{dsn: string} Connection options without the table prefix.
     */
    protected function connection(): array
    {
        return ['dsn' => 'sqlite::memory:'];
    }
}
