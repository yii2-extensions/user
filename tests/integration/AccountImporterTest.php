<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\integration;

use PHPUnit\Framework\Attributes\{Group, TestWith};
use RuntimeException;
use yii\base\{Event, ModelEvent};
use yii\db\Query;
use yii2\extensions\user\adoption\AccountImporter;
use yii2\extensions\user\profile\Profile;
use yii2\extensions\user\registration\AccountRecord;
use yii2\extensions\user\session\AccountIdentity;
use yii2\extensions\user\tests\support\{AccountSnapshot, DatabaseTestCase};

/**
 * Integration tests for {@see AccountImporter} with independent source and destination prefixes.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
final class AccountImporterTest extends DatabaseTestCase
{
    public function testPreserveAccountOwnershipAndDiscardPreviousSessionsAndTokens(): void
    {
        $source = AccountSnapshot::create();
        $service = new AccountImporter($source, $this->db);

        self::assertSame(3, $service->inspect(), 'Preflight must include blocked and unconfirmed accounts.');
        self::assertFalse($this->rows('identity')->exists($this->db), 'Preflight must leave the destination empty.');
        self::assertSame(3, $service->import(), 'Every compatible account must be committed.');
        $identity = AccountIdentity::load($this->db, 47);
        self::assertNotNull($identity, 'The original primary key must resolve the confirmed owner.');
        self::assertFalse($identity->validateAuthKey('old-session'), 'The previous session key must expire.');
        self::assertNull(AccountIdentity::load($this->db, 58), 'Blocked owners must remain blocked.');
        self::assertNull(AccountIdentity::load($this->db, 62), 'Pending owners must remain unconfirmed.');
        self::assertSame('Sam', Profile::forOwner($this->db, $identity)['first_name'], 'The profile must follow its owner.');

        $old = (new Query())->from('{{%account}}')->where(['id' => 47])->one($source);
        $new = $this->rows('account')->where(['id' => 47])->one($this->db);
        self::assertSame('Member', $old['username'], 'The frozen snapshot must retain its spelling.');
        self::assertSame('member', $new['username'], 'The new username must be canonical.');
        self::assertSame('member@example.test', $new['email'], 'The destination email must be canonical.');
        self::assertTrue(hash_equals($old['password_hash'], $new['password_hash']), 'The hash must survive migration.');
        self::assertTrue((new Query())->from('{{%token}}')->exists($source), 'The source token must remain intact.');
        self::assertFalse($this->rows('account_link')->exists($this->db), 'Links from the source must not transfer.');
        self::assertFalse($this->rows('account_confirmation')->exists($this->db), 'Confirmation needs a new request.');

        $owner = $this->member('after_import');
        self::assertNotContains(
            (int) $owner->getId(),
            [47, 58, 62],
            'Registration after adoption must allocate a new identity.',
        );

        if (in_array($this->db->getDriverName(), ['sqlite', 'oci'], true)) {
            self::assertGreaterThan(62, (int) $owner->getId(), 'The generator must advance past all adopted IDs.');
        }
    }

    public function testRollbackAllOwnersAfterAWriteVeto(): void
    {
        $service = new AccountImporter(AccountSnapshot::create(), $this->db);
        $veto = static function (ModelEvent $event): void {
            if ((int) $event->sender->getAttribute('id') === 58) {
                $event->isValid = false;
            }
        };
        Event::on(AccountRecord::class, AccountRecord::EVENT_BEFORE_INSERT, $veto);

        try {
            $service->import();
            self::fail('A veto on the second account must abort adoption.');
        } catch (RuntimeException $failure) {
            self::assertNull($failure->getPrevious(), 'Storage errors must not expose the source row.');
        } finally {
            Event::off(AccountRecord::class, AccountRecord::EVENT_BEFORE_INSERT, $veto);
        }

        self::assertFalse($this->rows('identity')->exists($this->db), 'A rejected batch must leave no identities.');
        self::assertFalse($this->rows('profile')->exists($this->db), 'Earlier profiles must roll back.');
        self::assertSame(3, $service->inspect(), 'Operators must be able to retry after rollback.');
    }

    /**
     * Checks that inspection rejects unsafe input or an occupied destination before import.
     *
     * @param string $case Incompatible snapshot condition.
     */
    #[TestWith(['email'])]
    #[TestWith(['username'])]
    #[TestWith(['orphan'])]
    #[TestWith(['social'])]
    #[TestWith(['factor'])]
    #[TestWith(['hash'])]
    #[TestWith(['flags'])]
    #[TestWith(['occupied'])]
    public function testThrowRuntimeExceptionForUnsupportedSnapshot(string $case): void
    {
        $source = AccountSnapshot::create();
        $service = new AccountImporter($source, $this->db);
        $command = $source->createCommand();

        match ($case) {
            'email' => $command->update('{{%account}}', ['email' => 'member@example.test'], ['id' => 62])->execute(),
            'username' => $command->update('{{%account}}', ['username' => 'member'], ['id' => 62])->execute(),
            'orphan' => $command->insert('{{%identity}}', ['id' => 95])->execute(),
            'social' => $command->insert('{{%social_account}}', ['id' => 47])->execute(),
            'factor' => $command->addColumn('{{%identity}}', 'factor_key', 'TEXT')->execute(),
            'hash' => $command->update('{{%account}}', ['password_hash' => ''], ['id' => 62])->execute(),
            'flags' => $command->update('{{%account}}', ['flags' => 1], ['id' => 62])->execute(),
            'occupied' => $this->member(),
        };

        $this->expectException(RuntimeException::class);
        $service->inspect();
    }
}
