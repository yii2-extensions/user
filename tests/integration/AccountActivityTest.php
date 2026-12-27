<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\integration;

use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use yii\base\InvalidConfigException;
use yii2\extensions\user\migration\M261226000001AddAccountActivity;
use yii2\extensions\user\registration\{AccountRecord, Registration, RegistrationCommand, RegistrationRecord};
use yii2\extensions\user\session\AccountIdentity;
use yii2\extensions\user\storage\{AccountEvent, AccountStorage, Row};
use yii2\extensions\user\tests\support\{DatabaseTestCase, StaffAccounts};

use function time;

/**
 * Integration tests for {@see M261226000001AddAccountActivity} on accounts of the first release, and for the values
 * that {@see Registration} stores in its columns.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
final class AccountActivityTest extends DatabaseTestCase
{
    public function testCreateAnAccountForAnActiveStaffMemberOnly(): void
    {
        $staff = StaffAccounts::enroll($this->db, 'operator', self::PASSWORD);

        $registration = new Registration($this->db);

        $id = $registration->createConfirmed('created', 'created@example.test', self::PASSWORD, $staff);

        self::assertNotNull(
            $id,
            'The account must be stored.',
        );

        $event = $this->rows('account_event')->one($this->db);

        self::assertIsArray(
            $event,
            'The creation must be audited.',
        );
        self::assertSame(
            ['admin-create', (string) $id, (string) $staff->getId(), null],
            [
                Row::string($event, 'operation'),
                (string) Row::id($event, 'account_id'),
                (string) Row::id($event, 'actor_id'),
                $event['subject'] ?? null,
            ],
            'The event must name the new account and its creator.',
        );
        self::assertNull(
            $registration->createConfirmed('created', 'other@example.test', self::PASSWORD, $staff),
            'A taken username must be reported.',
        );

        $this
            ->db
            ->createCommand()
            ->update('{{%account}}', ['blocked_at' => time()], ['id' => $staff->getId()])
            ->execute();

        try {
            $registration->createConfirmed('late', 'late@example.test', self::PASSWORD, $staff);

            self::fail(
                'A suspended staff member must not create accounts.',
            );
        } catch (RuntimeException $failure) {
            self::assertSame(
                'Unable to store the new account.',
                $failure->getMessage(),
                'The failure must stay generic.',
            );
        }

        self::assertSame(
            [
                2,
                1,
            ],
            [
                (int) $this->rows('account')->count('*', $this->db),
                (int) $this->rows('account_event')->count('*', $this->db),
            ],
            'Refused creations must store neither an account nor an event.',
        );
    }

    public function testKeepExistingRowsUnknownAcrossTheMigration(): void
    {
        $migration = new M261226000001AddAccountActivity(['db' => $this->db, 'compact' => true]);

        $owner = StaffAccounts::enroll($this->db, 'member', self::PASSWORD);

        AccountEvent::withConnection(
            RegistrationCommand::connectionFor($this->db),
            static fn() => AccountEvent::record('admin-block', $owner->getId()),
        );

        self::assertNotFalse(
            $migration->down(),
            'The migration must reverse on a schema with data.',
        );

        $this->assertColumnRemoved('account', 'registered_at');
        $this->assertColumnRemoved('account', 'last_login_at');
        $this->assertColumnRemoved('account_event', 'subject');

        self::assertNotNull(
            AccountIdentity::load($this->db, $owner->getId()),
            'Reversing must keep the accounts.',
        );

        $scoped = RegistrationCommand::connectionFor($this->db);

        try {
            new AccountStorage($this->db);

            self::fail(
                'The missing columns must be reported.',
            );
        } catch (InvalidConfigException $failure) {
            self::assertSame(
                'Run the pending account migrations.',
                $failure->getMessage(),
                'The failure must name the remedy.',
            );
        }

        // A page of the application reads an account, which caches the columns of the first release.
        self::assertNotNull(
            RegistrationRecord::withConnection($scoped, static fn() => AccountRecord::find()->one()),
            'The records must stay readable before the migration.',
        );

        // Another process migrates the database while this one keeps its connection.
        $other = clone $this->db;

        if ($this->db->getDriverName() === 'sqlite') {
            // A private in-memory database exists only on its own connection.
            $other->pdo = $this->db->getMasterPdo();
        }

        self::assertNotFalse(
            (new M261226000001AddAccountActivity(['db' => $other, 'compact' => true]))->up(),
            'The migration must apply to accounts of the first release.',
        );
        self::assertSame(
            $scoped,
            (new AccountStorage($this->db))->db,
            'A long-lived connection must see the new columns.',
        );
        self::assertSame(
            ['registered_at' => null, 'last_login_at' => null],
            AccountRecord::find()
                ->select(['registered_at', 'last_login_at'])
                ->asArray()
                ->one($scoped),
            'No date may be invented for an existing account.',
        );
    }

    public function testStoreTheRegistrationTimeOfPendingAndConfirmedAccounts(): void
    {
        $before = time();

        $registration = new Registration($this->db);

        $registration->accept('pending', 'pending@example.test', self::PASSWORD);
        $registration->createConfirmed('confirmed', 'confirmed@example.test', self::PASSWORD);

        $after = time();

        $rows = $this
            ->rows('account')
            ->select(['registered_at', 'last_login_at'])
            ->all($this->db);

        self::assertCount(
            2,
            $rows,
            'Both accounts must be stored.',
        );

        foreach ($rows as $row) {
            self::assertIsArray(
                $row,
                'The account must be readable.',
            );
            self::assertThat(
                Row::int($row, 'registered_at'),
                self::logicalAnd(self::greaterThanOrEqual($before), self::lessThanOrEqual($after)),
                'The registration time must be the current time.',
            );
            self::assertNull(
                $row['last_login_at'] ?? null,
                'A new account has not signed in.',
            );
        }

        self::assertFalse(
            $this->rows('account_event')->exists($this->db),
            'Registration and the console must not be audited as staff changes.',
        );
    }

    /**
     * Checks that the reverse migration dropped a column but kept its table.
     */
    private function assertColumnRemoved(string $table, string $column): void
    {
        $schema = $this->db->getTableSchema("{{%{$table}}}", true);

        self::assertNotNull(
            $schema,
            "The table '{$table}' must be kept.",
        );
        self::assertNull(
            $schema->getColumn($column),
            "The column '{$column}' must be removed.",
        );
    }
}
