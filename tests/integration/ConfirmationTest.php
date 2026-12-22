<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\integration;

use PHPUnit\Framework\Attributes\{DataProviderExternal, Group, TestWith};
use Yii;
use yii\base\InvalidConfigException;
use yii\db\{Connection, Query};
use yii\log\{Logger, Target};
use yii2\extensions\user\confirmation\{Confirmation, ConfirmationRecord};
use yii2\extensions\user\registration\{Registration, RegistrationCommand};
use yii2\extensions\user\storage\AccountStorage;
use yii2\extensions\user\tests\provider\ConfirmationProvider;
use yii2\extensions\user\tests\support\ConfirmationTestCase;

use function is_int;
use function is_string;

/**
 * Integration tests for {@see Confirmation} on the migrated schema with an in-memory delivery adapter.
 *
 * {@see ConfirmationProvider} for test case data providers.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
final class ConfirmationTest extends ConfirmationTestCase
{
    public function testDeliverAfterCommitAndKeepTheTokenOutOfStorageAndDiagnostics(): void
    {
        $previousLogger = Yii::getLogger();

        $logger = new Logger(['flushInterval' => 0]);

        Yii::setLogger($logger);

        try {
            $before = time();

            self::assertTrue(
                $this->register(),
                'Registration must accept the new pending account.',
            );
            self::assertCount(
                1,
                $this->deliveries,
                'Registration must send exactly one confirmation link.',
            );

            $message = $this->deliveries[0];

            self::assertFalse(
                $message['inTransaction'],
                'Registration must commit before delivery.',
            );
            self::assertSame(
                self::EMAIL,
                $message['email'],
                'The link must go to the account email.',
            );
            self::assertSame(
                'https://accounts.example.test/tenant/index.php',
                explode('?', $message['url'], 2)[0],
                'The link must retain the configured origin and mount path.',
            );

            parse_str((string) parse_url($message['url'], PHP_URL_QUERY), $query);

            self::assertSame(
                'members/confirm',
                $query['r'] ?? null,
                'The configured Yii route must be preserved.',
            );

            $token = $this->token();

            $row = (new Query())
                ->from('{{%account_confirmation}}')
                ->one($this->db);

            self::assertIsArray(
                $row,
                'A pending registration must create a confirmation record.',
            );

            $accountId = (new Query())
                ->select('id')
                ->from('{{%account}}')
                ->scalar($this->db);

            self::assertIsNumeric(
                $accountId,
                'The account ID must be numeric.',
            );
            self::assertArrayHasKey(
                'account_id',
                $row,
                'The confirmation record must name its account.',
            );
            self::assertIsNumeric(
                $row['account_id'],
                'The referenced account ID must be numeric.',
            );
            self::assertSame(
                (int) $accountId,
                (int) $row['account_id'],
                'The pending token must belong to the newly created account.',
            );
            self::assertArrayHasKey(
                'digest',
                $row,
                'The confirmation record must store a digest.',
            );
            self::assertIsString(
                $row['digest'],
                'The stored digest must be text.',
            );
            self::assertTrue(
                hash_equals(hash('sha256', "account-confirmation\0" . $token), $row['digest']),
                'Only the purpose-bound digest of the delivered token may be stored.',
            );
            self::assertArrayHasKey(
                'issued_at',
                $row,
                'The confirmation record must store its issue time.',
            );
            self::assertIsNumeric(
                $row['issued_at'],
                'The issue time must be numeric.',
            );
            self::assertArrayHasKey(
                'expires_at',
                $row,
                'The confirmation record must store its expiry time.',
            );
            self::assertIsNumeric(
                $row['expires_at'],
                'The expiry time must be numeric.',
            );
            self::assertGreaterThanOrEqual(
                $before,
                (int) $row['issued_at'],
                'The issue time must follow registration.',
            );
            self::assertLessThanOrEqual(
                time(),
                (int) $row['issued_at'],
                'The token cannot be issued in the future.',
            );
            self::assertSame(
                3600,
                (int) $row['expires_at'] - (int) $row['issued_at'],
                'The link must last an hour.',
            );
            self::assertSame(
                0,
                $this->confirmedAt(),
                'Issuing the link must leave the account pending.',
            );
            self::assertTrue(
                $this->confirmation->confirm($token),
                'The link must confirm the pending account.',
            );
            self::assertGreaterThan(
                0,
                $this->confirmedAt(),
                'Consuming the token must timestamp the account.',
            );
            self::assertSame(
                0,
                $this->rowCount('account_confirmation'),
                'A consumed token must be removed.',
            );
            self::assertFalse(
                $this->confirmation->confirm($token),
                'A second use of the same token must fail.',
            );

            $tokenWrites = array_filter(
                $logger->messages,
                fn(array $entry): bool => is_string($entry[0])
                    && str_contains($entry[0], 'INSERT INTO')
                    && str_contains($entry[0], $this->db->tablePrefix . 'account_confirmation'),
            );
            $levels = array_column($tokenWrites, 1);

            self::assertContains(
                Logger::LEVEL_INFO,
                $levels,
                'The fixture must capture real database log messages.',
            );
            self::assertContains(
                Logger::LEVEL_PROFILE_END,
                $levels,
                'Yii must profile the token insertion.',
            );

            $diagnostics = print_r($logger->messages, true);

            foreach ([$token, $row['digest']] as $secret) {
                self::assertStringNotContainsString(
                    $secret,
                    $diagnostics,
                    'The bearer token and its digest must stay out of database logs and profiles.',
                );
            }
        } finally {
            Yii::setLogger($previousLogger);
        }
    }

    public function testDuplicateRegistrationKeepsTheOriginalLink(): void
    {
        self::assertTrue(
            $this->register(),
            'The first registration must succeed.',
        );

        $token = $this->token();

        self::assertTrue(
            $this->register('test_person', 'other@example.test'),
            'A duplicate username must receive the neutral registration receipt.',
        );
        self::assertTrue(
            $this->register('another', 'PERSON@example.test'),
            'A duplicate canonical email must receive the neutral registration receipt.',
        );
        self::assertCount(
            1,
            $this->deliveries,
            'Duplicate submissions must not send additional links.',
        );
        self::assertSame(
            1,
            $this->rowCount('identity'),
            'Duplicate registrations must not leave orphan identities.',
        );
        self::assertSame(
            1,
            $this->rowCount('account'),
            'Duplicate registrations must not create accounts.',
        );
        self::assertTrue(
            $this->confirmation->confirm($token),
            'Duplicates must preserve the original link.',
        );
    }

    public function testExpiredTokenCannotConfirmAndCanBeReplaced(): void
    {
        $this->register();

        $expired = $this->token();

        $this->ageIssue(3601);

        self::assertFalse(
            $this->confirmation->confirm($expired),
            'An expired token must fail.',
        );
        self::assertSame(
            0,
            $this->confirmedAt(),
            'An expired link must leave its account pending.',
        );

        $this->resend(self::EMAIL);

        self::assertCount(
            2,
            $this->deliveries,
            'The pending account must be able to request a replacement.',
        );
        self::assertTrue(
            $this->confirmation->confirm($this->token(1)),
            'The replacement link must work.',
        );
    }

    #[TestWith([null])]
    #[TestWith([['person@example.test']])]
    #[TestWith(['person.example.test'])]
    public function testIgnoreMalformedResendAddressWithoutTouchingStorage(mixed $address): void
    {
        $this->register();

        $previousLogger = Yii::getLogger();

        $logger = new Logger(['flushInterval' => 0]);

        Yii::setLogger($logger);

        try {
            $this
                ->confirmation
                ->resend($address);
        } finally {
            Yii::setLogger($previousLogger);
        }

        self::assertSame(
            [],
            $logger->messages,
            'A malformed address must end before any query or warning.',
        );
        self::assertCount(
            1,
            $this->deliveries,
            'Only the registration link may have been sent.',
        );
    }

    public function testOnlyEligibleAccountsCanReceiveOrConsumeLinks(): void
    {
        $this->register();

        $token = $this->token();

        $this->ageIssue();

        $this->resend('missing@example.test');
        $this->resend('not-an-email');
        $this
            ->db
            ->createCommand()
            ->update('{{%account}}', ['blocked_at' => 1])
            ->execute();
        $this->resend(self::EMAIL);

        self::assertCount(
            1,
            $this->deliveries,
            'Unknown, invalid and blocked recipients must not receive messages.',
        );
        self::assertFalse(
            $this->confirmation->confirm($token),
            'A blocked pending account cannot consume its link.',
        );
        self::assertSame(
            0,
            $this->confirmedAt(),
            'A blocked account must stay unconfirmed.',
        );

        $this
            ->db
            ->createCommand()
            ->update('{{%account}}', ['blocked_at' => 0, 'confirmed_at' => 1])
            ->execute();
        $this->resend(self::EMAIL);

        self::assertCount(
            1,
            $this->deliveries,
            'An already confirmed account must not receive a replacement link.',
        );
        self::assertFalse(
            $this->confirmation->confirm($token),
            'A link cannot confirm an already confirmed account.',
        );
        self::assertSame(
            1,
            $this->confirmedAt(),
            'A later link must preserve the original confirmation timestamp.',
        );
    }

    public function testOriginalLinkCannotConfirmAnAddressChangedByTheHost(): void
    {
        $this->register();

        $original = $this->token();

        $this
            ->db
            ->createCommand()
            ->update('{{%account}}', ['email' => 'corrected@example.test'])
            ->execute();

        self::assertFalse(
            $this->confirmation->confirm($original),
            'A link must confirm only its original email.',
        );
        self::assertSame(
            0,
            $this->confirmedAt(),
            'The corrected email must remain pending until verified.',
        );

        $this->resend(self::EMAIL);

        self::assertCount(
            1,
            $this->deliveries,
            'The previous address must not receive another link.',
        );

        $this->resend('corrected@example.test');

        self::assertCount(
            2,
            $this->deliveries,
            'The corrected address must receive its own link immediately.',
        );
        self::assertSame(
            'corrected@example.test',
            $this->deliveries[1]['email'],
            'Delivery must use the new address.',
        );
        self::assertTrue(
            $this->confirmation->confirm($this->token(1)),
            'The new link must confirm the new address.',
        );
    }

    public function testProofOfOneAccountCannotConfirmAnotherThatTookItsAddress(): void
    {
        $this->register();

        $original = $this->token();

        $this
            ->db
            ->createCommand()
            ->update('{{%account}}', ['email' => 'corrected@example.test'], ['username' => 'test_person'])
            ->execute();

        self::assertTrue(
            $this->register('second_person'),
            'Another account must be able to take the released address.',
        );
        self::assertFalse(
            $this->confirmation->confirm($original),
            'A link must confirm only the account it was issued to.',
        );

        $second = $this
            ->rows('account')
            ->select('id')
            ->where(['username' => 'second_person'])
            ->scalar($this->db);

        if (!is_int($second) && !is_string($second)) {
            self::fail('The second account must have an ID.');
        }

        $digest = hash('sha256', "account-confirmation\0{$original}");

        self::assertFalse(
            (new AccountStorage($this->db))->transaction(
                static fn(): bool => ConfirmationRecord::consume($second, self::EMAIL, $digest),
            ),
            'A digest stored for one account must not be consumed for another.',
        );
        self::assertSame(
            0,
            (int) $this->rows('account')->where(['>', 'confirmed_at', 0])->count('*', $this->db),
            'Both accounts must remain pending.',
        );
        self::assertSame(
            2,
            $this->rowCount('account_confirmation'),
            'Both links must remain stored.',
        );
        self::assertTrue(
            $this->confirmation->confirm($this->token(1)),
            'The second account must confirm with its own link.',
        );
    }

    #[DataProviderExternal(ConfirmationProvider::class, 'malformedTokens')]
    public function testRejectMalformedTokenWithoutTouchingStorage(mixed $token): void
    {
        $this->register();

        $previousLogger = Yii::getLogger();

        $logger = new Logger(['flushInterval' => 0]);

        Yii::setLogger($logger);

        try {
            $confirmed = $this
                ->confirmation
                ->confirm($token);
        } finally {
            Yii::setLogger($previousLogger);
        }

        self::assertFalse(
            $confirmed,
            'A malformed token must not confirm an account.',
        );
        self::assertSame(
            [],
            $logger->messages,
            'A malformed token must end before any query.',
        );
    }

    public function testResendPreservesAnotherAccountsLinkOnAUniqueEmailConflict(): void
    {
        $this->register();
        $this->ageIssue();

        $this
            ->db
            ->createCommand()
            ->createIndex('{{%uq_fixture_confirm_mail}}', '{{%account_confirmation}}', 'email', true)
            ->execute();
        $this
            ->db
            ->createCommand()
            ->update('{{%account}}', ['email' => 'corrected@example.test'])
            ->execute();

        self::assertTrue(
            (new Registration($this->db))->accept('second_person', self::EMAIL, 'synthetic registration phrase'),
            'A second pending account must be able to use the released address.',
        );

        $links = (new Query())->from('{{%account_confirmation}}');

        $before = $links->all($this->db);

        self::assertCount(
            1,
            $before,
            'Only the first account should have an outstanding link.',
        );

        $previousLogger = Yii::getLogger();

        $logger = new Logger(['flushInterval' => 0]);

        Yii::setLogger($logger);

        try {
            $this->resend(self::EMAIL);
        } finally {
            Yii::setLogger($previousLogger);
        }

        $warnings = Target::filterMessages(
            $logger->messages,
            Logger::LEVEL_WARNING,
            [Confirmation::class . '::resend'],
        );

        self::assertSame(
            ['Unable to store the account confirmation. Failure: RuntimeException'],
            array_column($warnings, 0),
            'Resend must report a conflicting unique index as a storage failure.',
        );
        self::assertTrue(
            $before === $links->all($this->db),
            'The collision must preserve the original row.',
        );
        self::assertCount(
            1,
            $this->deliveries,
            'A conflicting insert must not send an unrecorded link.',
        );

        $this->resend('corrected@example.test');
        $this->resend(self::EMAIL);

        self::assertCount(
            3,
            $this->deliveries,
            'Both accounts must receive a link after the address is released.',
        );
        self::assertSame(
            self::EMAIL,
            $this->deliveries[2]['email'],
            'The second account must receive its own link.',
        );
        self::assertTrue(
            $this->confirmation->confirm($this->token(2)),
            'The second account must be able to confirm.',
        );
    }

    public function testResendRotatesTheLinkOnlyAfterTheCooldown(): void
    {
        $this->register();

        $original = $this->token();

        $this->resend(self::EMAIL);

        self::assertCount(
            1,
            $this->deliveries,
            'Immediate resend must leave the pending link in place.',
        );

        $this->ageIssue();

        $this->resend('  PERSON@example.test  ');

        self::assertCount(
            2,
            $this->deliveries,
            'An eligible normalized email must receive one replacement link.',
        );
        self::assertFalse(
            $this->deliveries[1]['inTransaction'],
            'The replacement must be sent after commit.',
        );
        self::assertSame(
            1,
            $this->rowCount('account_confirmation'),
            'Rotation must retain exactly one pending token.',
        );
        self::assertFalse(
            $this->confirmation->confirm($original),
            'Resending must invalidate the previous link.',
        );
        self::assertTrue(
            $this->confirmation->confirm($this->token(1)),
            'The most recently issued link must work.',
        );
    }

    #[TestWith(['uq_account_mail', 'account'])]
    #[TestWith(['uq_confirm_digest', 'account_confirmation'])]
    public function testThrowInvalidConfigExceptionWhenARequiredUniqueIndexIsMissing(string $index, string $table): void
    {
        $this->register();
        $this->ageIssue();
        $this
            ->db
            ->createCommand()
            ->dropIndex("{{%{$index}}}", "{{%{$table}}}")
            ->execute();

        RegistrationCommand::connectionFor($this->db)->getSchema()->refresh();

        try {
            $this->expectException(InvalidConfigException::class);
            $this->expectExceptionMessage(
                'Require an account_id primary key and unique account emails and digests.',
            );

            $this->resend(self::EMAIL);
        } finally {
            self::assertCount(
                1,
                $this->deliveries,
                'No replacement link may be sent.',
            );
        }
    }

    public function testThrowInvalidConfigExceptionWhenRegistrationUsesAnotherConnection(): void
    {
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage(
            'Account registration and confirmation must share a connection.',
        );

        $this
            ->confirmation
            ->issueForRegistration(new Connection(['dsn' => 'sqlite::memory:']), self::EMAIL);
    }

    #[TestWith(['confirm'])]
    #[TestWith(['resend'])]
    public function testThrowInvalidConfigExceptionWhenTheHostOwnsTheTransaction(string $operation): void
    {
        $this->register();
        $this->ageIssue();

        $token = $this->token();

        $transaction = $this
            ->db
            ->beginTransaction();

        try {
            $this->expectException(InvalidConfigException::class);

            match ($operation) {
                'confirm' => $this->confirmation->confirm($token),
                'resend' => $this->confirmation->resend(self::EMAIL),
                default => self::fail("The '{$operation}' operation is not covered."),
            };
        } finally {
            $transaction->rollBack();

            self::assertSame(
                0,
                $this->confirmedAt(),
                'The account must remain pending.',
            );
            self::assertCount(
                1,
                $this->deliveries,
                'No replacement link may be sent.',
            );
        }
    }

    public function testTransportFailureLeavesAPendingAccountThatCanRetry(): void
    {
        $previousLogger = Yii::getLogger();

        $logger = new Logger(['flushInterval' => 0]);

        Yii::setLogger($logger);

        try {
            $this->rejectDelivery = true;

            self::assertTrue(
                $this->register(),
                'A delivery failure must still yield the neutral receipt.',
            );
            self::assertSame(
                0,
                $this->confirmedAt(),
                'A delivery failure must leave the committed account pending.',
            );
            self::assertCount(
                1,
                $this->deliveries,
                'The host adapter must have been called.',
            );
            self::assertStringNotContainsString(
                $this->token(),
                print_r($logger->messages, true),
                'Transport diagnostics must not disclose a confirmation link from the exception.',
            );

            $this->rejectDelivery = false;

            $this->ageIssue();

            $this->resend(self::EMAIL);

            self::assertCount(
                2,
                $this->deliveries,
                'A pending account must be able to retry delivery.',
            );
            self::assertTrue(
                $this->confirmation->confirm($this->token(1)),
                'The link sent after recovery must work.',
            );
        } finally {
            Yii::setLogger($previousLogger);
        }
    }
}
