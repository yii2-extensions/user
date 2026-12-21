<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\integration;

use DomainException;
use PHPUnit\Framework\Attributes\{Group, TestWith};
use Yii;
use yii\base\{Event, InvalidConfigException};
use yii\db\ActiveRecord;
use yii\log\{Logger, Target};
use yii2\extensions\user\link\{AccountLinks, LinkRecord, LinkSender};
use yii2\extensions\user\profile\Profile;
use yii2\extensions\user\session\{AccountIdentity, PasswordAuthentication};
use yii2\extensions\user\storage\AccountEvent;
use yii2\extensions\user\tests\support\{DatabaseTestCase, Mailbox};

/**
 * Integration tests for {@see AccountLinks} and {@see Profile} with the installed account schema.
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
        self::assertSame(
            'Ada',
            Profile::forOwner($this->db, $owner)['first_name'],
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
            $mail->messages[0]['email'],
            'Verify the canonical new address.',
        );

        $token = $mail->messages[0]['token'];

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

            $token = $mail->messages[0]['token'];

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

            $first = $mail->messages[0]['token'];

            $link = $this
                ->rows('account_link')
                ->one($this->db);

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

            $token = $mail->messages[1]['token'];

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

    /**
     * Checks that a host-owned transaction is reported as a configuration error instead of a neutral result.
     *
     * @param string $operation Link operation started while the host holds a transaction.
     */
    #[TestWith(['request reset'])]
    #[TestWith(['reset password'])]
    #[TestWith(['confirm email'])]
    #[TestWith(['request email'])]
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
