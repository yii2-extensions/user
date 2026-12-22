<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\integration;

use PHPUnit\Framework\Attributes\Group;
use yii2\extensions\user\link\AccountLinks;
use yii2\extensions\user\tests\support\{DatabaseTestCase, Mailbox};

/**
 * Integration tests for {@see AccountLinks} rechecks under the account lock, where SQLite triggers stand in for a
 * concurrent writer that commits between the first read and the lock.
 *
 * The cases run on a private in-memory SQLite database whatever service the test DSN selects.
 */
#[Group('sqlite')]
final class AccountLinksSqliteTest extends DatabaseTestCase
{
    public function testRollBackTheResetWhenTheLinkIsRotatedAfterTheAccountLock(): void
    {
        $this->member();

        $mail = new Mailbox();
        $links = new AccountLinks($this->db);

        $links->requestReset('member@example.test', $mail->sender('reset'));

        $token = $mail->message()['token'];

        $hash = $this
            ->rows('account')
            ->select('password_hash')
            ->scalar($this->db);

        $this->trigger(
            <<<SQL
            CREATE TRIGGER concurrent_writer AFTER UPDATE OF [[revision]] ON {{%account}} BEGIN
                UPDATE {{%account_link}} SET [[digest]] = 'rotated' WHERE [[account_id]] = NEW.[[id]];
            END
            SQL,
        );

        self::assertFalse(
            $links->resetPassword($token, 'replacement test password'),
            'A link rotated under the lock must not be redeemed.',
        );
        self::assertSame(
            $hash,
            $this->rows('account')->select('password_hash')->scalar($this->db),
            'The password must stay unchanged.',
        );

        $this->trigger(
            <<<SQL
            DROP TRIGGER concurrent_writer
            SQL,
        );

        self::assertTrue(
            $links->resetPassword($token, 'replacement test password'),
            'The refused attempt must roll back and leave the link usable.',
        );
    }

    public function testSendNoLinkWhenTheAccountStopsBeingEligibleBeforeTheLock(): void
    {
        $this->member();

        $mail = new Mailbox();

        // Skipping the row update reports no locked account, as after a concurrent block.
        $this->trigger(
            <<<SQL
            CREATE TRIGGER concurrent_writer BEFORE UPDATE OF [[revision]] ON {{%account}} BEGIN
                SELECT RAISE(IGNORE);
            END
            SQL,
        );

        (new AccountLinks($this->db))->requestReset('member@example.test', $mail->sender('reset'));

        self::assertSame(
            [],
            $mail->messages,
            'No link may be sent for an account that could not be locked.',
        );
        self::assertSame(
            0,
            (int) $this->rows('account_link')->count('*', $this->db),
            'No link may be stored.',
        );
    }

    public function testSendNoLinkWhenTheAddressChangesBeforeTheLock(): void
    {
        $this->member();

        $mail = new Mailbox();

        $this->trigger(
            <<<SQL
            CREATE TRIGGER concurrent_writer AFTER UPDATE OF [[revision]] ON {{%account}} BEGIN
                UPDATE {{%account}} SET [[email]] = 'moved@example.test' WHERE [[id]] = NEW.[[id]];
            END
            SQL,
        );

        (new AccountLinks($this->db))->requestReset('member@example.test', $mail->sender('reset'));

        self::assertSame(
            [],
            $mail->messages,
            'The previous address must not receive a link.',
        );
        self::assertSame(
            0,
            (int) $this->rows('account_link')->count('*', $this->db),
            'No link may be stored.',
        );
        self::assertSame(
            'member@example.test',
            $this->rows('account')->select('email')->scalar($this->db),
            'The refused request must roll back.',
        );
    }

    /**
     * Forces private in-memory SQLite storage for trigger-based interleavings.
     *
     * @return array{dsn: string} Connection options without the table prefix.
     */
    protected function connection(): array
    {
        return ['dsn' => 'sqlite::memory:'];
    }

    /**
     * Runs one trigger statement under the test's table prefix.
     *
     * @param string $sql Trigger DDL using Yii's table and column quoting.
     */
    private function trigger(string $sql): void
    {
        $this
            ->db
            ->getMasterPdo()
            ->exec($this->db->quoteSql($sql));
    }
}
