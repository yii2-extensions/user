<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\integration;

use DomainException;
use PHPUnit\Framework\Attributes\{DataProviderExternal, Group, TestWith};
use Yii;
use yii\base\{Event, InvalidConfigException};
use yii\db\{ActiveQuery, ActiveRecord};
use yii\log\{Logger, Target};
use yii2\extensions\user\link\{AccountLinks, LinkRecord, LinkSender};
use yii2\extensions\user\profile\Profile;
use yii2\extensions\user\registration\Registration;
use yii2\extensions\user\session\{AccountIdentity, PasswordAuthentication};
use yii2\extensions\user\storage\AccountEvent;
use yii2\extensions\user\tests\provider\AccountLifecycleProvider;
use yii2\extensions\user\tests\support\{DatabaseTestCase, Mailbox};

/**
 * Integration tests for {@see AccountLinks} and {@see Profile} with the installed account schema.
 *
 * {@see AccountLifecycleProvider} for test case data providers.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
final class AccountLifecycleTest extends DatabaseTestCase
{
    public function testEmailProofAndProfileBelongToTheAuthenticatedOwner(): void
    {
        $owner = $this->member();
        $other = $this->member('second');

        $mail = new Mailbox();

        $sender = $mail->sender('verify-email');

        $links = new AccountLinks($this->db);

        self::assertFalse(
            Profile::saveForOwner($this->db, $owner, ['id' => $other->getId(), 'first_name' => 'Ada']),
            'Profile input cannot select an owner.',
        );
        self::assertFalse(
            Profile::saveForOwner($this->db, $owner, ['timezone' => 'Unknown']),
            'Unsupported time zones must leave the profile untouched.',
        );
        self::assertTrue(
            Profile::saveForOwner($this->db, $owner, ['first_name' => 'Ada', 'timezone' => 'Europe/Madrid']),
            'The current account can create its public profile.',
        );
        self::assertTrue(
            Profile::saveForOwner($this->db, $owner, ['location' => 'Madrid']),
            'An owner can change a field without clearing other fields.',
        );

        $profile = Profile::forOwner($this->db, $owner);

        self::assertArrayHasKey(
            'first_name',
            $profile,
            'The stored profile must keep its first name field.',
        );
        self::assertSame(
            'Ada',
            $profile['first_name'],
            'A partial profile update must preserve the stored first name.',
        );
        self::assertSame(
            [],
            Profile::forOwner($this->db, $other),
            'A second account must have its own profile.',
        );
        self::assertFalse(
            $links->requestEmail($owner, 'incorrect password', 'new@example.test', $sender),
            'Changing the sign-in mailbox requires the current password.',
        );
        self::assertTrue(
            $links->requestEmail($owner, self::PASSWORD, 'second@example.test', $sender),
            'An occupied address must receive the same public receipt as a new one.',
        );
        self::assertCount(
            0,
            $mail->messages,
            'An occupied address must receive no verification.',
        );
        self::assertTrue(
            $links->requestEmail($owner, self::PASSWORD, 'NEW@example.test', $sender),
            'An eligible address may receive a verification link.',
        );
        self::assertCount(
            1,
            $mail->messages,
            'The new mailbox must receive one verification.',
        );
        self::assertSame(
            'new@example.test',
            $mail->message()['email'],
            'Verify the canonical new address.',
        );

        $token = $mail->message()['token'];

        self::assertFalse(
            $links->confirmEmail($other, $token),
            'Only the requesting owner can finish the change.',
        );
        self::assertFalse(
            $links->resetPassword($token, self::PASSWORD),
            'An email token must never reset a password.',
        );
        self::assertSame(
            'member@example.test',
            $this->rows('account')->select('email')->where(['id' => $owner->getId()])->scalar($this->db),
            'The original email must remain until its replacement is verified.',
        );
        self::assertTrue(
            $links->confirmEmail($owner, $token),
            'The signed-in owner can verify the new mailbox.',
        );
        self::assertFalse(
            $links->confirmEmail($owner, $token),
            'An already verified mailbox link must be spent.',
        );
        self::assertSame(
            'new@example.test',
            $this->rows('account')->select('email')->where(['id' => $owner->getId()])->scalar($this->db),
            'The verified address must replace the previous mailbox.',
        );
        self::assertFalse(
            Profile::saveForOwner($this->db, $owner, ['first_name' => 'Stale']),
            'A revoked session cannot edit the profile.',
        );
    }

    #[TestWith([null])]
    #[TestWith([['member@example.test']])]
    #[TestWith(['member.example.test'])]
    public function testIgnoreMalformedRecoveryAddressWithoutTouchingStorage(mixed $address): void
    {
        $this->member();

        $mail = new Mailbox();

        $previous = Yii::getLogger();

        $logger = new Logger(['flushInterval' => 0]);

        Yii::setLogger($logger);

        try {
            (new AccountLinks($this->db))->requestReset($address, $mail->sender('reset'));
        } finally {
            Yii::setLogger($previous);
        }

        self::assertSame(
            [],
            $logger->messages,
            'A malformed address must end before any query or warning.',
        );
        self::assertSame(
            [],
            $mail->messages,
            'No link may be sent.',
        );
    }

    public function testLimitEmailChangeReauthenticationPerAccount(): void
    {
        $owner = $this->member();
        $other = $this->member('second');

        $mail = new Mailbox();
        $links = new AccountLinks($this->db);

        $sender = $mail->sender('verify-email');

        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            self::assertFalse(
                $links->requestEmail($owner, 'incorrect password', 'new@example.test', $sender),
                'A wrong password must be refused.',
            );
        }

        self::assertFalse(
            $links->requestEmail($owner, self::PASSWORD, 'new@example.test', $sender),
            'An exhausted budget must refuse even the correct password.',
        );
        self::assertSame(
            [],
            $mail->messages,
            'A throttled request must not send a link.',
        );
        self::assertSame(
            [hash('sha256', 'yii-user:reauth:' . $owner->getId())],
            $this->rows('account_attempt')->select('bucket')->column($this->db),
            'The budget must be keyed by its purpose and account.',
        );
        self::assertTrue(
            $links->requestEmail($other, self::PASSWORD, 'fresh@example.test', $sender),
            'Another account must keep its own budget.',
        );
    }

    public function testLogOnlyTheFailureClassWhenALinkOperationFails(): void
    {
        $this->member();

        $mail = new Mailbox();
        $links = new AccountLinks($this->db);

        $previous = Yii::getLogger();

        $logger = new Logger(['flushInterval' => 0]);

        $detail = 'synthetic failure detail member@example.test';

        $reject = static function () use ($detail): never {
            throw new DomainException($detail);
        };

        Yii::setLogger($logger);

        Event::on(
            ActiveQuery::class,
            ActiveQuery::EVENT_INIT,
            $reject,
        );

        try {
            $links->requestReset('member@example.test', $mail->sender('reset'));
        } finally {
            Event::off(
                ActiveQuery::class,
                ActiveQuery::EVENT_INIT,
                $reject,
            );
        }

        Event::on(
            LinkRecord::class,
            ActiveRecord::EVENT_BEFORE_INSERT,
            $reject,
        );

        try {
            $links->requestReset('member@example.test', $mail->sender('reset'));
        } finally {
            Event::off(
                LinkRecord::class,
                ActiveRecord::EVENT_BEFORE_INSERT,
                $reject,
            );
        }

        try {
            $mail->reject = true;

            $links->requestReset('member@example.test', $mail->sender('reset'));

            $token = $mail->message()['token'];

            Event::on(
                AccountEvent::class,
                ActiveRecord::EVENT_BEFORE_INSERT,
                $reject,
            );

            self::assertFalse(
                $links->resetPassword($token, 'replacement test password'),
                'The failure must roll back.',
            );
        } finally {
            Event::off(
                AccountEvent::class,
                ActiveRecord::EVENT_BEFORE_INSERT,
                $reject,
            );

            Yii::setLogger($previous);
        }

        self::assertSame(
            [
                'Unable to request an account recovery link. Failure: DomainException',
                'Unable to issue the account link. Failure: DomainException',
                'Unable to deliver the account link. Failure: RuntimeException',
                'Unable to redeem the account link. Failure: DomainException',
            ],
            array_column(
                Target::filterMessages(
                    $logger->messages,
                    Logger::LEVEL_WARNING,
                    [
                        AccountLinks::class . '::*',
                        LinkSender::class . '::*',
                    ],
                ),
                0,
            ),
            'Each warning must name only the failure class.',
        );
        self::assertStringNotContainsString(
            $token,
            print_r($logger->messages, true),
            'The token must stay out of logs.',
        );
        self::assertStringNotContainsString(
            $detail,
            print_r($logger->messages, true),
            'Failure details must stay out.',
        );
    }

    public function testPasswordLinkExpiryRotationRedactionAndRevocation(): void
    {
        $identity = $this->member();

        $email = 'member@example.test';

        $mail = new Mailbox();
        $links = new AccountLinks($this->db);

        $sender = $mail->sender('reset');

        $password = 'replacement test password';

        $previous = Yii::getLogger();

        $logger = new Logger(['flushInterval' => 0]);

        Yii::setLogger($logger);

        try {
            $links->requestReset('missing@example.test', $sender);

            $this
                ->db
                ->createCommand()
                ->update('{{%account}}', ['blocked_at' => time()])
                ->execute();

            $links->requestReset($email, $sender);

            $this
                ->db
                ->createCommand()
                ->update('{{%account}}', ['blocked_at' => 0, 'confirmed_at' => 0])
                ->execute();

            $links->requestReset($email, $sender);

            self::assertCount(
                0,
                $mail->messages,
                'Missing, blocked and pending accounts must receive no reset.',
            );

            $this
                ->db
                ->createCommand()
                ->update('{{%account}}', ['confirmed_at' => time()])
                ->execute();

            $mail->reject = true;

            $links->requestReset($email, $sender);

            $mail->reject = false;

            $links->requestReset($email, $sender);

            self::assertCount(
                1,
                $mail->messages,
                'Delivery failures must preserve the request cooldown.',
            );

            $first = $mail->message()['token'];

            $link = $this
                ->rows('account_link')
                ->one($this->db);

            self::assertIsArray(
                $link,
                'The reset link must be stored.',
            );
            self::assertArrayHasKey(
                'expires_at',
                $link,
                'The stored link must record its expiry.',
            );
            self::assertArrayHasKey(
                'issued_at',
                $link,
                'The stored link must record its issue time.',
            );
            self::assertArrayHasKey(
                'digest',
                $link,
                'The stored link must record its digest.',
            );
            self::assertIsNumeric(
                $link['expires_at'],
                'The stored expiry must be a timestamp.',
            );
            self::assertIsNumeric(
                $link['issued_at'],
                'The stored issue time must be a timestamp.',
            );
            self::assertIsString(
                $link['digest'],
                'The stored digest must be text.',
            );
            self::assertSame(
                1800,
                (int) $link['expires_at'] - (int) $link['issued_at'],
                'Recovery lasts 30 minutes.',
            );
            self::assertFalse(
                in_array($first, $link, true),
                'The bearer token must not be stored.',
            );

            $this
                ->db
                ->createCommand()
                ->update(
                    '{{%account_link}}',
                    [
                        'issued_at' => time() - 1801,
                        'expires_at' => time() - 1,
                    ],
                )->execute();

            self::assertFalse(
                $links->resetPassword($first, $password),
                'An expired token must not reset the password.',
            );

            $links->requestReset($email, $sender);

            self::assertCount(
                2,
                $mail->messages,
                'The account must recover after transport is restored.',
            );

            $token = $mail->message(1)['token'];

            self::assertFalse(
                $links->resetPassword($token, 'short'),
                'A weak password must preserve the token.',
            );
            self::assertFalse(
                $links->confirmEmail($identity, $token),
                'A password token cannot verify an email change.',
            );
            self::assertTrue(
                $links->resetPassword($token, $password),
                'The current token must change the password.',
            );
            self::assertFalse(
                $links->resetPassword($token, self::PASSWORD),
                'A reset token can be used only once.',
            );

            $fresh = AccountIdentity::load($this->db, $identity->getId());

            self::assertNotNull(
                $fresh,
                'Reset must leave the account active.',
            );
            self::assertFalse(
                $identity->validateAuthKey($fresh->getAuthKey()),
                'Reset must revoke the old session key.',
            );
            self::assertTrue(
                (new PasswordAuthentication())->reauthenticate($this->db, $fresh, $password),
                'The new password must verify against the stored hash.',
            );

            $diagnostics = print_r($logger->messages, true);

            foreach ([$token, $first, $link['digest'], $identity->getAuthKey(), $fresh->getAuthKey(), $password] as $secret) {
                self::assertStringNotContainsString(
                    $secret,
                    $diagnostics,
                    'Recovery diagnostics must omit link and key material.',
                );
            }
        } finally {
            Yii::setLogger($previous);
        }
    }

    public function testRejectDigestStoredForAnotherPurpose(): void
    {
        $owner = $this->member();

        $mail = new Mailbox();
        $links = new AccountLinks($this->db);

        $links->requestReset('member@example.test', $mail->sender('reset'));

        $token = $mail->message()['token'];

        // Store the digest of a mailbox proof on the recovery link, so that only the purpose column tells them apart.
        $this
            ->db
            ->createCommand()
            ->update(
                '{{%account_link}}',
                ['email' => 'new@example.test', 'digest' => hash('sha256', "email-change\0{$token}")],
                ['purpose' => 'password-reset'],
            )
            ->execute();

        self::assertFalse(
            $links->confirmEmail($owner, $token),
            'A recovery link must not change the mailbox.',
        );
        self::assertSame(
            'member@example.test',
            $this->rows('account')->select('email')->scalar($this->db),
            'The account must keep its address.',
        );
        self::assertSame(
            1,
            (int) $this->rows('account_link')->count('*', $this->db),
            'The recovery link must remain stored.',
        );
    }

    public function testRejectEmailProofWhenAnotherAccountTookTheAddress(): void
    {
        $owner = $this->member();

        $mail = new Mailbox();
        $links = new AccountLinks($this->db);

        self::assertTrue(
            $links->requestEmail($owner, self::PASSWORD, 'new@example.test', $mail->sender('verify-email')),
            'The owner must be able to request the change.',
        );
        self::assertTrue(
            (new Registration($this->db))->accept('newcomer', 'new@example.test', self::PASSWORD),
            'Another visitor must be able to register the address first.',
        );

        $previous = Yii::getLogger();

        $logger = new Logger(['flushInterval' => 0]);

        Yii::setLogger($logger);

        try {
            $confirmed = $links->confirmEmail($owner, $mail->message()['token']);
        } finally {
            Yii::setLogger($previous);
        }

        self::assertFalse(
            $confirmed,
            'A taken address must not replace the mailbox.',
        );
        self::assertSame(
            [],
            Target::filterMessages($logger->messages, Logger::LEVEL_WARNING),
            'A taken address must be refused before any storage conflict.',
        );
        self::assertSame(
            'member@example.test',
            $this->rows('account')->select('email')->where(['username' => 'member'])->scalar($this->db),
            'The owner must keep the current address.',
        );
        self::assertNotNull(
            AccountIdentity::load($this->db, $owner->getId()),
            'The owner must stay signed in.',
        );
    }

    public function testRejectPasswordLinkIssuedForAPreviousAddress(): void
    {
        $this->member();

        $mail = new Mailbox();
        $links = new AccountLinks($this->db);

        $links->requestReset('member@example.test', $mail->sender('reset'));

        $hash = $this
            ->rows('account')
            ->select('password_hash')
            ->scalar($this->db);

        $this
            ->db
            ->createCommand()
            ->update('{{%account}}', ['email' => 'corrected@example.test'])
            ->execute();

        self::assertFalse(
            $links->resetPassword($mail->message()['token'], 'replacement test password'),
            'A link must reset only the address it was sent to.',
        );
        self::assertSame(
            $hash,
            $this->rows('account')->select('password_hash')->scalar($this->db),
            'The password must stay unchanged.',
        );
        self::assertSame(
            1,
            (int) $this->rows('account_link')->count('*', $this->db),
            'The refused attempt must roll back.',
        );
    }

    public function testRejectPasswordLinkOfAnAccountBlockedAfterTheRequest(): void
    {
        $this->member();

        $mail = new Mailbox();
        $links = new AccountLinks($this->db);

        $links->requestReset('member@example.test', $mail->sender('reset'));

        $hash = $this
            ->rows('account')
            ->select('password_hash')
            ->scalar($this->db);

        $this
            ->db
            ->createCommand()
            ->update('{{%account}}', ['blocked_at' => time()])
            ->execute();

        self::assertFalse(
            $links->resetPassword($mail->message()['token'], 'replacement test password'),
            'A blocked account must not redeem its link.',
        );
        self::assertSame(
            $hash,
            $this->rows('account')->select('password_hash')->scalar($this->db),
            'The password must stay unchanged.',
        );
        self::assertSame(
            1,
            (int) $this->rows('account_link')->count('*', $this->db),
            'The refused link must not be consumed.',
        );
    }

    public function testRejectUnknownLinkWithoutWarning(): void
    {
        $owner = $this->member();

        $links = new AccountLinks($this->db);

        $token = str_repeat('a', 64);

        $previous = Yii::getLogger();

        $logger = new Logger(['flushInterval' => 0]);

        Yii::setLogger($logger);

        try {
            $results = [
                $links->resetPassword($token, 'replacement test password'),
                $links->confirmEmail($owner, $token),
            ];
        } finally {
            Yii::setLogger($previous);
        }

        self::assertSame(
            [false, false],
            $results,
            'An unknown link must not be redeemed.',
        );
        self::assertSame(
            [],
            Target::filterMessages($logger->messages, Logger::LEVEL_WARNING),
            'An unknown link is an ordinary refusal, not a storage failure.',
        );
    }

    /**
     * Checks that a host-owned transaction is reported as a configuration error instead of a neutral result.
     *
     * @param string $operation Link operation started while the host holds a transaction.
     */
    #[DataProviderExternal(AccountLifecycleProvider::class, 'operations')]
    public function testThrowInvalidConfigExceptionWhenTheHostOwnsTheTransaction(string $operation): void
    {
        $owner = $this->member();
        $mail = new Mailbox();
        $links = new AccountLinks($this->db);
        $token = str_repeat('a', 64);
        $transaction = $this->db->beginTransaction();

        try {
            $this->expectException(InvalidConfigException::class);

            match ($operation) {
                'request reset' => $links->requestReset('member@example.test', $mail->sender('reset')),
                'reset password' => $links->resetPassword($token, 'replacement test password'),
                'confirm email' => $links->confirmEmail($owner, $token),
                'request email' => $links->requestEmail($owner, self::PASSWORD, 'new@example.test', $mail->sender('email')),
                default => self::fail("The '{$operation}' link operation is not covered."),
            };
        } finally {
            $transaction->rollBack();

            self::assertSame(
                [],
                $mail->messages,
                'No link may be sent.',
            );
        }
    }
}
