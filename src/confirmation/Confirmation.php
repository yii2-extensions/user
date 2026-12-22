<?php

declare(strict_types=1);

namespace yii2\extensions\user\confirmation;

use RuntimeException;
use SensitiveParameter;
use Throwable;
use Yii;
use yii\base\InvalidConfigException;
use yii\db\Connection;
use yii2\extensions\user\link\LinkSender;
use yii2\extensions\user\registration\{AccountRecord, Credentials};
use yii2\extensions\user\storage\{AccountStorage, Row};

use function bin2hex;
use function hash;
use function is_array;
use function random_bytes;

/**
 * Issues and consumes single-use confirmation links for pending accounts.
 */
final readonly class Confirmation
{
    private const int LIFETIME = 3600;
    private const int RESEND_INTERVAL = 60;

    private LinkSender $sender;

    /**
     * Configures the trusted delivery endpoint for initial and replacement links.
     *
     * @param Connection $db Host connection to the account database.
     * @param ConfirmationDelivery $delivery Host's mail transport.
     * @param string $confirmationUrl Absolute endpoint from trusted configuration, HTTPS unless the host is loopback.
     */
    public function __construct(
        private Connection $db,
        ConfirmationDelivery $delivery,
        string $confirmationUrl,
    ) {
        $this->sender = new LinkSender($confirmationUrl, $delivery);
    }

    /**
     * Confirms a pending, unblocked account and removes the spent digest in one transaction.
     *
     * @param mixed $token One-time value submitted by the browser.
     *
     * @throws InvalidConfigException if the account storage is incompatible.
     * @throws RuntimeException if storage fails while consuming the link.
     *
     * @return bool Whether the pending account was confirmed and its link consumed.
     */
    public function confirm(#[SensitiveParameter] mixed $token): bool
    {
        if (!self::isValidToken($token)) {
            return false;
        }

        try {
            $storage = $this->storage();
            $digest = self::digest($token);
            $link = ConfirmationRecord::find()
                ->select(['account_id', 'email'])
                ->where(['digest' => $digest])
                ->andWhere(['>', 'expires_at', time()])
                ->asArray()
                ->one($storage->db);

            return is_array($link) && $storage->transaction(
                static fn(): bool => ConfirmationRecord::consume(
                    Row::id($link, 'account_id'),
                    Row::string($link, 'email'),
                    $digest,
                ),
            );
        } catch (InvalidConfigException $failure) {
            throw $failure;
        } catch (Throwable) {
            throw new RuntimeException(
                'Unable to confirm the account.',
            );
        }
    }

    /**
     * Hands the committed link to the host. A subsequent resend can recover a transport failure.
     *
     * @param string $email Normalized account address.
     * @param string $token Committed one-time token for the recipient.
     */
    public function deliver(string $email, #[SensitiveParameter] string $token): void
    {
        $this->sender->deliver($email, $token);
    }

    /**
     * Persists a new digest on the host connection inside the account's registration transaction.
     *
     * @param Connection $db Connection holding the new account transaction.
     * @param string $email Normalized account address.
     *
     * @throws InvalidConfigException if registration and confirmation do not share the same writer.
     * @throws RuntimeException if no link can be issued for the new account.
     *
     * @return string Token to send only after the registration commits.
     */
    public function issueForRegistration(Connection $db, string $email): string
    {
        if ($db !== $this->db) {
            throw new InvalidConfigException(
                'Account registration and confirmation must share a connection.',
            );
        }

        return ConfirmationRecord::withConnection(
            $this->storage(true)->db,
            fn(): string|null => $this->issue($email),
        ) ?? throw new RuntimeException(
            'Unable to issue the initial account confirmation.',
        );
    }

    /**
     * Checks a browser token's representation without looking up account state.
     *
     * @param mixed $token One-time value submitted by the browser.
     *
     * @phpstan-assert-if-true =string $token
     */
    public static function isValidToken(#[SensitiveParameter] mixed $token): bool
    {
        return LinkSender::valid($token);
    }

    /**
     * Rotates an eligible pending account's link after the resend interval.
     *
     * @param mixed $email Submitted address of a pending account.
     *
     * @throws InvalidConfigException if the account storage is incompatible.
     */
    public function resend(mixed $email): void
    {
        $email = Credentials::email($email);

        if ($email === null) {
            return;
        }

        try {
            $token = $this->storage()->transaction(fn(): string|null => $this->issue($email));
        } catch (InvalidConfigException $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            Yii::warning(
                'Unable to store the account confirmation. Failure: ' . $failure::class,
                __METHOD__,
            );

            return;
        }

        if ($token !== null) {
            $this->deliver($email, $token);
        }
    }

    /**
     * Binds the digest to confirmation so another link cannot serve as an account confirmation.
     *
     * @param string $token Unhashed confirmation token from the link.
     */
    private static function digest(#[SensitiveParameter] string $token): string
    {
        return hash('sha256', "account-confirmation\0" . $token);
    }

    /**
     * Generates a link only for an eligible pending account outside the resend cooldown.
     *
     * @param string $email Normalized mailbox of the requested account.
     *
     * @return string|null Token to deliver after commit, or `null` when no link was issued.
     */
    private function issue(string $email): string|null
    {
        $token = bin2hex(random_bytes(32));

        return ConfirmationRecord::issue($email, self::digest($token), self::LIFETIME, self::RESEND_INTERVAL)
            ? $token
            : null;
    }

    /**
     * Ensures the token follows its account when the host deletes it and reserves the commit for the caller.
     *
     * @param bool $registrationTransaction Whether registration already owns the writer transaction.
     *
     * @throws InvalidConfigException if account storage cannot enforce the confirmation constraints.
     */
    private function storage(bool $registrationTransaction = false): AccountStorage
    {
        $storage = new AccountStorage($this->db, $registrationTransaction);
        $table = ConfirmationRecord::tableName();

        if (
            $storage->db->getTableSchema($table)?->primaryKey !== ['account_id']
            || !$storage->unique(AccountRecord::tableName(), 'email')
            || !$storage->unique($table, 'digest')
        ) {
            throw new InvalidConfigException('Require an account_id primary key and unique account emails and digests.');
        }

        if (!$storage->hasOwner($table, 'account_id', AccountRecord::tableName())) {
            throw new InvalidConfigException(
                'The confirmation table requires a cascading foreign key to its account.',
            );
        }

        return $storage;
    }
}
