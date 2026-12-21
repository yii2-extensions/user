<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\integration;

use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Yii;
use yii\base\{Event, ModelEvent};
use yii\log\Logger;
use yii2\extensions\user\factor\{AccountFactors, Authenticator, RecoveryCode};
use yii2\extensions\user\link\AccountLinks;
use yii2\extensions\user\session\AccountIdentity;
use yii2\extensions\user\storage\{AccountEvent, Attempt};
use yii2\extensions\user\tests\support\{DatabaseTestCase, FactorClock, Mailbox, StaffAccounts};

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

    public function testChangeOnlyTheOwnerAfterPasswordAndUnusedDeviceCode(): void
    {
        $clock = new FactorClock();
        $service = new AccountFactors($this->db, $clock->device());
        $bystander = StaffAccounts::enroll($this->db, 'other', self::PASSWORD);
        $first = $this->enroll($service, $clock, StaffAccounts::enroll($this->db, 'member', self::PASSWORD));
        self::assertFalse(AccountFactors::enrolled($this->db, $bystander), 'Activation must change only its owner.');
        $second = $this->enroll($service, $clock, $bystander);
        $owner = $first['identity'];
        $id = $owner->getId();
        $digests = $this->rows('account_code')->select('digest')->orderBy('digest')->column($this->db);
        $used = $clock->code($first['secret']);
        self::assertFalse($service->change($owner, self::PASSWORD, $used, false), 'A consumed step cannot authorize a change.');
        $clock->timestamp += 30;
        $unused = $clock->code($first['secret']);
        self::assertFalse($service->change($owner, 'incorrect', $unused, false), 'A device code cannot replace the password.');
        self::assertSame(
            $digests,
            $this->rows('account_code')->select('digest')->orderBy('digest')->column($this->db),
            'Rejected changes must keep every recovery code.',
        );
        $replaced = $service->change($owner, self::PASSWORD, $unused, false);
        self::assertIsArray($replaced, 'The password and an unused code must replace the recovery codes.');
        self::assertCount(8, array_unique($replaced['codes']), 'Replacement must print eight distinct codes.');
        self::assertSame([], array_intersect($replaced['codes'], $first['codes']), 'Replacement codes must be new.');
        self::assertFalse($owner->validateAuthKey($replaced['identity']->getAuthKey()), 'Replacement must rotate sessions.');
        self::assertTrue(AccountFactors::enrolled($this->db, $replaced['identity']), 'Replacement must keep the device.');
        self::assertTrue(
            $this->rows('account_event')->where(['operation' => 'codes-replaced', 'account_id' => $id])->exists($this->db),
            'Replacement must be audited for its owner.',
        );
        self::assertArrayHasKey(0, $first['codes'], 'A first recovery code must be printed.');
        self::assertFalse(
            $service->verify($replaced['identity'], $first['codes'][0], true),
            'Replaced recovery codes must stop working.',
        );
        $this->db->createCommand()->delete('{{%account_attempt}}')->execute();
        $clock->timestamp += 30;
        $off = $service->change($replaced['identity'], self::PASSWORD, $clock->code($first['secret']), true);
        self::assertIsArray($off, 'The password and an unused code must remove the device.');
        self::assertSame([], $off['codes'], 'Removal must not print recovery codes.');
        self::assertFalse(AccountFactors::enrolled($this->db, $off['identity']), 'Removal must leave a password-only account.');
        self::assertFalse(
            $this->rows('account_code')->where(['account_id' => $id])->exists($this->db),
            'Removal must revoke every recovery code of its owner.',
        );
        self::assertTrue(
            $this->rows('account_event')->where(['operation' => 'factor-disabled', 'account_id' => $id])->exists($this->db),
            'Removal must be audited for its owner.',
        );
        self::assertTrue(AccountFactors::enrolled($this->db, $second['identity']), 'Another account must keep its device.');
        self::assertSame(
            8,
            (int) $this->rows('account_code')->where(['account_id' => $bystander->getId()])->count('*', $this->db),
            'Another account must keep its recovery codes.',
        );
        self::assertIsArray(
            $service->verify($second['identity'], $clock->code($second['secret'])),
            'Another account must keep its own seed.',
        );
    }

    public function testChargeEachProofAgainstTheBudgetOfItsOwner(): void
    {
        $clock = new FactorClock();
        $service = new AccountFactors($this->db, $clock->device());
        $first = $this->enroll($service, $clock, StaffAccounts::enroll($this->db, 'member', self::PASSWORD));
        $second = $this->enroll($service, $clock, StaffAccounts::enroll($this->db, 'other', self::PASSWORD));
        $owner = $first['identity'];
        $clock->timestamp += 30;
        $code = $clock->code($first['secret']);
        $this->exhaust('reauth:' . $owner->getId());
        self::assertFalse($service->change($owner, self::PASSWORD, $code, false), 'A spent password budget must block changes.');
        $this->db->createCommand()->delete('{{%account_attempt}}')->execute();
        $this->exhaust('factor:' . $owner->getId());
        self::assertFalse($service->change($owner, self::PASSWORD, $code, false), 'A spent proof budget must block changes.');
        self::assertFalse($service->verify($owner, $code), 'A spent proof budget must block sign-in.');
        self::assertIsArray(
            $service->verify($second['identity'], $clock->code($second['secret'])),
            'The budget of one account must not block another.',
        );
        $this->db->createCommand()->delete('{{%account_attempt}}')->execute();
        self::assertIsArray(
            $service->verify($owner, $clock->code($first['secret'])),
            'Blocked submissions must not consume the device step.',
        );
        $late = StaffAccounts::enroll($this->db, 'late', self::PASSWORD);
        $pending = $service->begin($late, self::PASSWORD);
        self::assertNotNull($pending, 'The setup ticket must be issued.');
        $setup = $service->provisioning($late, $pending);
        self::assertNotNull($setup, 'The setup key must be available.');
        $this->exhaust('setup:' . $late->getId());
        self::assertFalse(
            $service->activate($late, $pending, $clock->code($setup['secret'])),
            'A spent setup budget must block activation.',
        );
        self::assertFalse(AccountFactors::enrolled($this->db, $late), 'A blocked activation must not enroll the device.');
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

    public function testFailClosedForAnEnrollmentWithoutActivationTime(): void
    {
        $clock = new FactorClock();
        $service = new AccountFactors($this->db, $clock->device());
        $first = $this->enroll($service, $clock, StaffAccounts::enroll($this->db, 'member', self::PASSWORD));
        $owner = $first['identity'];
        $account = ['id' => $owner->getId()];
        $this->db->createCommand()->update('{{%account}}', ['factor_enabled_at' => 1], $account)->execute();
        $clock->timestamp += 30;
        self::assertIsArray(
            $service->verify($owner, $clock->code($first['secret'])),
            'Any positive activation time must keep the device usable.',
        );
        $this->db->createCommand()->update('{{%account}}', ['factor_enabled_at' => 0], $account)->execute();
        $clock->timestamp += 30;
        self::assertFalse(
            $service->verify($owner, $clock->code($first['secret'])),
            'A seed without an activation time must not prove sign-in.',
        );
        self::assertTrue(AccountFactors::enrolled($this->db, $owner), 'A leftover seed must still require a factor.');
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
            self::assertNotNull($pending, 'The setup ticket must be issued.');
            $setup = $service->provisioning($owner, $pending);
            self::assertNotNull($setup, 'The setup key must be available.');
            $secret = $setup['secret'];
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
            self::assertContainsOnlyString($stored, 'Every stored digest must be text.');
            self::assertSame([], array_intersect($activation['codes'], $stored), 'The database must store only digests.');
            $sealed = $this->rows('account')->select('factor_secret')->scalar($this->db);
            self::assertIsString($sealed, 'The stored seed must be text.');
            self::assertStringNotContainsString($secret, $sealed, 'The stored seed must be encrypted.');
            self::assertNull($device->open('factor:unrelated', $sealed), 'Ciphertext must be bound to the account.');
            self::assertFalse($service->verify($fresh, $proof), 'The initial code must be marked as consumed.');

            $clock->timestamp += 30;
            $newCode = $clock->code($secret);
            $lost = new AccountFactors($this->db, $clock->device());
            self::assertFalse($lost->verify($fresh, $newCode), 'A missing key must prevent device login.');
            self::assertArrayHasKey(0, $activation['codes'], 'A first recovery code must be printed.');
            self::assertFalse(
                $lost->verify($fresh, $activation['codes'][0], true),
                'A missing key must also prevent recovery login.',
            );
            $next = new Authenticator('Example', 'next', ['first' => $key, 'next' => random_bytes(32)], $clock);
            $rotated = new AccountFactors($this->db, $next);
            self::assertIsArray($rotated->verify($fresh, $newCode), 'A retained key must allow rotation on next proof.');
            $rewrapped = $this->rows('account')->select('factor_secret')->scalar($this->db);
            self::assertIsString($rewrapped, 'The rewrapped seed must be text.');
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

    public function testRecoveryAcceptsOnlyThePrintedCodeAsText(): void
    {
        $clock = new FactorClock();
        $service = new AccountFactors($this->db, $clock->device());
        $first = $this->enroll($service, $clock, StaffAccounts::enroll($this->db, 'member', self::PASSWORD));
        $owner = $first['identity'];
        self::assertArrayHasKey(0, $first['codes'], 'A first recovery code must be printed.');
        $code = $first['codes'][0];
        self::assertSame(1, preg_match('/\A[0-9A-F]{8}(?:-[0-9A-F]{8}){3}\z/', $code), 'Codes are printed in four groups.');
        self::assertFalse($service->verify($owner, [$code], true), 'Only text can be a recovery code.');
        self::assertFalse($service->verify($owner, str_replace('-', '', $code), true), 'The printed separators are required.');
        self::assertSame(8, (int) $this->rows('account_code')->count('*', $this->db), 'Rejected input must not consume a code.');
        $recovered = $service->verify($owner, '  ' . strtolower($code) . "\n", true);
        self::assertIsArray($recovered, 'Pasted whitespace and lower case must not reject a printed code.');
        self::assertFalse($owner->validateAuthKey($recovered['identity']->getAuthKey()), 'Recovery must rotate sessions.');
        self::assertTrue(
            $this->rows('account_event')->where(['operation' => 'factor-recovered', 'account_id' => $owner->getId()])
                ->exists($this->db),
            'Recovery must be audited for its owner.',
        );
        self::assertSame(7, (int) $this->rows('account_code')->count('*', $this->db), 'Recovery must consume one code.');
    }

    public function testRecoveryReplacesOneLostDeviceWithoutDowngradingPasswordReset(): void
    {
        $clock = new FactorClock();
        $service = new AccountFactors($this->db, $clock->device());
        $owner = $this->member();
        $pending = $service->begin($owner, self::PASSWORD);
        self::assertNotNull($pending, 'The setup ticket must be issued.');
        $setup = $service->provisioning($owner, $pending);
        self::assertNotNull($setup, 'The setup key must be available.');
        $secret = $setup['secret'];
        $activation = $service->activate($owner, $pending, $clock->code($secret));
        self::assertIsArray($activation, 'A valid first code must enable the authenticator.');
        $first = $activation['identity'];
        self::assertNull($service->begin($first, self::PASSWORD), 'A password alone cannot replace an active device.');

        $mail = new Mailbox();
        $links = new AccountLinks($this->db);
        $links->requestReset('member@example.test', $mail->sender('reset'));
        $newPassword = 'changed fixture password';
        self::assertTrue($links->resetPassword($mail->message()['token'], $newPassword), 'Password reset must succeed.');
        $active = AccountIdentity::load($this->db, $first->getId());
        self::assertNotNull($active, 'Password reset must leave the account active.');
        self::assertTrue(AccountFactors::enrolled($this->db, $active), 'Password recovery must preserve the second factor.');
        self::assertArrayHasKey(0, $activation['codes'], 'A first recovery code must be printed.');
        $code = $activation['codes'][0];
        self::assertFalse($service->verify($first, $code, true), 'A prior session must lose its challenge after a reset.');
        $recovered = $service->verify($active, $code, true);
        self::assertIsArray($recovered, 'A previously unused code must prove recovery.');
        $identity = $recovered['identity'];
        self::assertFalse($service->verify($identity, $code, true), 'Each recovery code must work only once.');
        self::assertSame(7, (int) $this->rows('account_code')->count('*', $this->db), 'Exactly one code must be consumed.');
        $replacement = $service->begin($identity, $newPassword, $recovered['recovery']);
        self::assertNotNull($replacement, 'Recent recovery and reauthentication must permit setup.');
        $replacementSetup = $service->provisioning($identity, $replacement);
        self::assertNotNull($replacementSetup, 'The replacement setup key must be available.');
        $newSeed = $replacementSetup['secret'];
        self::assertFalse(hash_equals($secret, $newSeed), 'A replacement must receive an independent seed.');
        self::assertTrue(AccountFactors::enrolled($this->db, $identity), 'The previous factor must remain until proof.');
        $result = $service->activate($identity, $replacement, $clock->code($newSeed));
        self::assertIsArray($result, 'The new device must prove its code before replacing the old one.');
        self::assertArrayHasKey(1, $activation['codes'], 'A second recovery code must be printed.');
        self::assertFalse(
            $service->verify($result['identity'], $activation['codes'][1], true),
            'Replacement must invalidate every old recovery code.',
        );
        $clock->timestamp += AccountFactors::LIFETIME;
        self::assertFalse($service->canReplace($identity, $recovered['recovery']), 'Recovery authorization must expire.');
    }

    public function testRejectActivationForAnUnavailableOrSupersededOwner(): void
    {
        $clock = new FactorClock();
        $service = new AccountFactors($this->db, $clock->device());
        $owner = StaffAccounts::enroll($this->db, 'member', self::PASSWORD);
        $account = ['id' => $owner->getId()];
        $pending = $service->begin($owner, self::PASSWORD);
        self::assertNotNull($pending, 'The setup ticket must be issued.');
        $setup = $service->provisioning($owner, $pending);
        self::assertNotNull($setup, 'The setup key must be available.');
        $code = $clock->code($setup['secret']);
        $this->db->createCommand()->update('{{%account}}', ['blocked_at' => time()], $account)->execute();
        self::assertFalse($service->activate($owner, $pending, $code), 'A blocked owner cannot enable a device.');
        $this->db->createCommand()->update('{{%account}}', ['blocked_at' => 0], $account)->execute();
        $this->db->createCommand()->update('{{%identity}}', ['auth_key' => bin2hex(random_bytes(16))], $account)->execute();
        self::assertFalse($service->activate($owner, $pending, $code), 'A superseded session cannot enable a device.');
        $current = AccountIdentity::load($this->db, $owner->getId());
        self::assertNotNull($current, 'The unblocked account must stay active.');
        self::assertFalse(AccountFactors::enrolled($this->db, $current), 'Rejected activations must not enroll the device.');
        self::assertFalse($this->rows('account_code')->exists($this->db), 'Rejected activations must not print codes.');
    }

    public function testRejectAReplacementTicketWithoutANumericExpiry(): void
    {
        $clock = new FactorClock();
        $device = $clock->device();
        $service = new AccountFactors($this->db, $device);
        $owner = StaffAccounts::enroll($this->db, 'member', self::PASSWORD);
        $binding = 'replace:' . $owner->getId() . ':' . hash('sha256', $owner->getAuthKey());
        self::assertTrue(
            $service->canReplace($owner, $device->seal($binding, (string) ($clock->timestamp + 1))),
            'A ticket must authorize replacement until its final second.',
        );
        self::assertFalse(
            $service->canReplace($owner, $device->seal($binding, (string) $clock->timestamp)),
            'A ticket must end at its expiry instant.',
        );
        self::assertFalse(
            $service->canReplace($owner, $device->seal($binding, 'never')),
            'A ticket without a numeric expiry must not authorize replacement.',
        );
        self::assertFalse(
            $service->canReplace($owner, $device->seal('setup' . substr($binding, 7), (string) ($clock->timestamp + 1))),
            'A ticket sealed for another purpose must not authorize replacement.',
        );
    }

    public function testRollbackOnAuditFailure(): void
    {
        $clock = new FactorClock();
        $service = new AccountFactors($this->db, $clock->device());
        $owner = $this->member();
        $pending = $service->begin($owner, self::PASSWORD);
        self::assertNotNull($pending, 'The setup ticket must be issued.');
        $setup = $service->provisioning($owner, $pending);
        self::assertNotNull($setup, 'The setup key must be available.');
        $secret = $setup['secret'];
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

    public function testThrowRuntimeExceptionWhenRecoveryCodesCannotBeSaved(): void
    {
        $clock = new FactorClock();
        $service = new AccountFactors($this->db, $clock->device());
        $owner = StaffAccounts::enroll($this->db, 'member', self::PASSWORD);
        $pending = $service->begin($owner, self::PASSWORD);
        self::assertNotNull($pending, 'The setup ticket must be issued.');
        $setup = $service->provisioning($owner, $pending);
        self::assertNotNull($setup, 'The setup key must be available.');
        $veto = static function (ModelEvent $event): void {
            $event->isValid = false;
        };
        Event::on(RecoveryCode::class, RecoveryCode::EVENT_BEFORE_INSERT, $veto);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to save the recovery codes.');

        try {
            $service->activate($owner, $pending, $clock->code($setup['secret']));
        } finally {
            Event::off(RecoveryCode::class, RecoveryCode::EVENT_BEFORE_INSERT, $veto);
        }
    }

    /**
     * Completes enrollment with a simulated device.
     *
     * @param AccountFactors $service Account service under test.
     * @param FactorClock $clock Clock that also simulates the device.
     * @param AccountIdentity $owner Confirmed account without a device.
     *
     * @return array{identity: AccountIdentity, secret: string, codes: list<string>} Rotated identity, seed and codes.
     */
    private function enroll(AccountFactors $service, FactorClock $clock, AccountIdentity $owner): array
    {
        $pending = $service->begin($owner, self::PASSWORD);
        self::assertNotNull($pending, 'The setup ticket must be issued.');
        $setup = $service->provisioning($owner, $pending);
        self::assertNotNull($setup, 'The setup key must be available.');
        $result = $service->activate($owner, $pending, $clock->code($setup['secret']));
        self::assertIsArray($result, 'A valid first code must enable the authenticator.');

        return ['identity' => $result['identity'], 'secret' => $setup['secret'], 'codes' => $result['codes']];
    }

    /**
     * Spends the whole attempt window of one scope.
     *
     * @param string $scope Operation and account whose budget the test exhausts.
     */
    private function exhaust(string $scope): void
    {
        for ($i = 0; $i < 5; ++$i) {
            Attempt::take($this->db, $scope);
        }

        self::assertFalse(Attempt::take($this->db, $scope), 'The fixture must leave no attempt in the window.');
    }
}
