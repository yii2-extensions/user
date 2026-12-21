<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\integration;

use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Yii;
use yii\base\{Event, ModelEvent};
use yii\log\Logger;
use yii2\extensions\user\factor\{AccountFactors, Authenticator};
use yii2\extensions\user\link\AccountLinks;
use yii2\extensions\user\session\AccountIdentity;
use yii2\extensions\user\storage\{AccountEvent, Attempt};
use yii2\extensions\user\tests\support\{DatabaseTestCase, FactorClock, Mailbox};

/**
 * Integration tests for {@see AccountFactors} using a migrated database and a controlled authenticator clock.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
final class AccountFactorsTest extends DatabaseTestCase
{
    public function testBoundVerificationClockAndAttemptWindow(): void
    {
        $clock = new FactorClock();
        $device = $clock->device();
        $seed = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

        foreach ([-30, 0, 30] as $offset) {
            self::assertSame(
                intdiv($clock->timestamp + $offset, 30),
                $device->step($seed, $clock->code($seed, $offset)),
                'Only the neighboring device steps may be accepted.',
            );
        }

        self::assertNull($device->step($seed, $clock->code($seed, 60)), 'A code two steps ahead must fail.');
        self::assertNull($device->step($seed, $clock->code($seed, -60)), 'A code two steps behind must fail.');
        self::assertTrue(Attempt::take($this->db, 'fixture', 1), 'The first attempt must pass.');
        self::assertFalse(Attempt::take($this->db, 'fixture', 1), 'A new request must share the same limit.');
        $this->db->createCommand()->update('{{%account_attempt}}', ['expires_at' => time() - 1])->execute();
        self::assertTrue(Attempt::take($this->db, 'fixture', 1), 'The expired window must be replaced.');
        self::assertSame(0, Attempt::purge($this->db), 'Cleanup must preserve a fresh counter.');
    }

    public function testEnrollmentRequiresFreshOwnerBoundProof(): void
    {
        $clock = new FactorClock();
        $device = $clock->device();
        $service = new AccountFactors($this->db, $device);
        $owner = $this->member();
        $other = $this->member('other');
        self::assertFalse(AccountFactors::enrolled($this->db, $owner), 'A fresh account starts without a device.');
        self::assertNull($service->begin($owner, 'incorrect'), 'A password check must precede setup.');
        $pending = $service->begin($owner, self::PASSWORD);
        self::assertNotNull($pending, 'The owner must receive a temporary enrollment ticket.');
        self::assertNull($service->provisioning($other, $pending), 'Another owner must not see the setup key.');
        $setup = $service->provisioning($owner, $pending);
        self::assertNotNull($setup, 'The setup key must be available to its owner.');
        self::assertStringStartsWith('data:image/svg+xml;base64,', $setup['image'], 'The QR must be generated locally.');
        self::assertStringNotContainsString($setup['secret'], $pending, 'Pending enrollment must be encrypted.');
        self::assertFalse($service->activate($owner, $pending, 'invalid'), 'A malformed proof cannot enable the device.');
        self::assertFalse(AccountFactors::enrolled($this->db, $owner), 'Pending setup must not change sign-in.');
        $clock->timestamp += AccountFactors::LIFETIME;
        self::assertNull($service->provisioning($owner, $pending), 'The setup key must disappear at expiry.');
        self::assertFalse(
            $service->activate($owner, $pending, $clock->code($setup['secret'])),
            'An expired ticket cannot authorize a new enrollment.',
        );
        self::assertFalse($this->rows('account_code')->exists($this->db), 'Failed proofs must not produce recovery codes.');
    }

    public function testProtectSecretsRejectReplayAndRotateEncryptionKeys(): void
    {
        $clock = new FactorClock();
        $key = random_bytes(32);
        $device = new Authenticator('Example', 'first', ['first' => $key], $clock);
        $service = new AccountFactors($this->db, $device);
        $owner = $this->member();
        $previous = Yii::getLogger();
        Yii::setLogger($log = new Logger(['flushInterval' => 0]));

        try {
            $pending = $service->begin($owner, self::PASSWORD);
            $secret = $service->provisioning($owner, $pending)['secret'];
            $proof = $clock->code($secret);
            $activation = $service->activate($owner, $pending, $proof);
            self::assertIsArray($activation, 'A valid first code must enable the authenticator.');
            $fresh = $activation['identity'];
            self::assertFalse($owner->validateAuthKey($fresh->getAuthKey()), 'Enabling the device must rotate sessions.');
            self::assertTrue(AccountFactors::enrolled($this->db, $fresh), 'The new identity must require a factor.');
            self::assertNull(AccountFactors::enrolled($this->db, $owner), 'The old identity must fail admission.');
            self::assertCount(8, array_unique($activation['codes']), 'Each printed recovery code must be distinct.');
            $stored = $this->rows('account_code')->select('digest')->column($this->db);
            self::assertCount(8, $stored, 'All recovery code digests must be saved in one transaction.');
            self::assertSame([], array_intersect($activation['codes'], $stored), 'The database must store only digests.');
            $sealed = $this->rows('account')->select('factor_secret')->scalar($this->db);
            self::assertStringNotContainsString($secret, $sealed, 'The stored seed must be encrypted.');
            self::assertNull($device->open('factor:unrelated', $sealed), 'Ciphertext must be bound to the account.');
            self::assertFalse($service->verify($fresh, $proof), 'The initial code must be marked as consumed.');

            $clock->timestamp += 30;
            $newCode = $clock->code($secret);
            $lost = new AccountFactors($this->db, $clock->device());
            self::assertFalse($lost->verify($fresh, $newCode), 'A missing key must prevent device login.');
            self::assertFalse(
                $lost->verify($fresh, $activation['codes'][0], true),
                'A missing key must also prevent recovery login.',
            );
            $next = new Authenticator('Example', 'next', ['first' => $key, 'next' => random_bytes(32)], $clock);
            $rotated = new AccountFactors($this->db, $next);
            self::assertIsArray($rotated->verify($fresh, $newCode), 'A retained key must allow rotation on next proof.');
            $rewrapped = $this->rows('account')->select('factor_secret')->scalar($this->db);
            self::assertStringStartsWith('v1:next:', $rewrapped, 'Successful proof must rewrap under the active key.');
            self::assertFalse($rotated->verify($fresh, $newCode), 'A second use of a time slot must fail.');

            $diagnostics = print_r($log->messages, true);
            self::assertStringContainsString('factor_secret', $diagnostics, 'The check must observe a real SQL statement.');

            foreach ([$secret, $pending, $sealed, $rewrapped, $owner->getAuthKey(), $fresh->getAuthKey(), ...$stored, ...$activation['codes']] as $value) {
                self::assertStringNotContainsString($value, $diagnostics, 'Logs and profiling must exclude credential values.');
            }
        } finally {
            Yii::setLogger($previous);
        }
    }

    public function testRecoveryReplacesOneLostDeviceWithoutDowngradingPasswordReset(): void
    {
        $clock = new FactorClock();
        $service = new AccountFactors($this->db, $clock->device());
        $owner = $this->member();
        $pending = $service->begin($owner, self::PASSWORD);
        $secret = $service->provisioning($owner, $pending)['secret'];
        $activation = $service->activate($owner, $pending, $clock->code($secret));
        $first = $activation['identity'];
        self::assertNull($service->begin($first, self::PASSWORD), 'A password alone cannot replace an active device.');

        $mail = new Mailbox();
        $links = new AccountLinks($this->db);
        $links->requestReset('member@example.test', $mail->sender('reset'));
        $newPassword = 'changed fixture password';
        self::assertTrue($links->resetPassword($mail->messages[0]['token'], $newPassword), 'Password reset must succeed.');
        $active = AccountIdentity::load($this->db, $first->getId());
        self::assertTrue(AccountFactors::enrolled($this->db, $active), 'Password recovery must preserve the second factor.');
        $code = $activation['codes'][0];
        self::assertFalse($service->verify($first, $code, true), 'A prior session must lose its challenge after a reset.');
        $recovered = $service->verify($active, $code, true);
        self::assertIsArray($recovered, 'A previously unused code must prove recovery.');
        $identity = $recovered['identity'];
        self::assertFalse($service->verify($identity, $code, true), 'Each recovery code must work only once.');
        self::assertSame(7, (int) $this->rows('account_code')->count('*', $this->db), 'Exactly one code must be consumed.');
        $replacement = $service->begin($identity, $newPassword, $recovered['recovery']);
        self::assertNotNull($replacement, 'Recent recovery and reauthentication must permit setup.');
        $newSeed = $service->provisioning($identity, $replacement)['secret'];
        self::assertFalse(hash_equals($secret, $newSeed), 'A replacement must receive an independent seed.');
        self::assertTrue(AccountFactors::enrolled($this->db, $identity), 'The previous factor must remain until proof.');
        $result = $service->activate($identity, $replacement, $clock->code($newSeed));
        self::assertIsArray($result, 'The new device must prove its code before replacing the old one.');
        self::assertFalse(
            $service->verify($result['identity'], $activation['codes'][1], true),
            'Replacement must invalidate every old recovery code.',
        );
        $clock->timestamp += AccountFactors::LIFETIME;
        self::assertFalse($service->canReplace($identity, $recovered['recovery']), 'Recovery authorization must expire.');
    }

    public function testRollbackOnAuditFailure(): void
    {
        $clock = new FactorClock();
        $service = new AccountFactors($this->db, $clock->device());
        $owner = $this->member();
        $pending = $service->begin($owner, self::PASSWORD);
        $secret = $service->provisioning($owner, $pending)['secret'];
        $veto = static function (ModelEvent $event): void {
            $event->isValid = false;
        };
        Event::on(AccountEvent::class, AccountEvent::EVENT_BEFORE_INSERT, $veto);

        try {
            $service->activate($owner, $pending, $clock->code($secret));
            self::fail('An audit veto must abort enrollment.');
        } catch (RuntimeException $failure) {
            self::assertStringNotContainsString($secret, (string) $failure, 'A storage failure must hide the setup seed.');
        } finally {
            Event::off(AccountEvent::class, AccountEvent::EVENT_BEFORE_INSERT, $veto);
        }

        self::assertFalse(AccountFactors::enrolled($this->db, $owner), 'The original key and factor state must survive.');
        self::assertFalse($this->rows('account_code')->exists($this->db), 'The failure must roll back all printed codes.');
        self::assertFalse($this->rows('account_event')->exists($this->db), 'A rejected enrollment leaves no audit entry.');
    }
}
