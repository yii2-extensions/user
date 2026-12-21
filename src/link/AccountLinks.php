<?php

declare(strict_types=1);

namespace yii2\extensions\user\link;

use SensitiveParameter;
use Throwable;
use Yii;
use yii\base\InvalidConfigException;
use yii\db\Connection;
use yii2\extensions\user\registration\{AccountRecord, Credentials, IdentityRecord, RegistrationCommand};
use yii2\extensions\user\session\{AccountIdentity, PasswordAuthentication};
use yii2\extensions\user\storage\{AccountEvent, AccountStorage, Attempt, Row};

use function bin2hex;
use function hash;
use function is_array;
use function is_int;
use function is_string;
use function random_bytes;
use function time;

/**
 * Issues and redeems one-time links for active accounts under the writer's account lock.
 */
final readonly class AccountLinks
{
    private const string ADDRESS = 'email-change';
    private const int INTERVAL = 60;
    private const int LIFETIME = 1800;
    private const string RESET = 'password-reset';

    /**
     * Binds password resets and mailbox changes to the current account database.
     *
     * @param Connection $db Current application's account writer.
     */
    public function __construct(private Connection $db) {}

    /**
     * Applies a verified mailbox change for its signed-in owner and revokes existing sessions.
     *
     * @param AccountIdentity $owner Signed-in account whose session key must still be current.
     * @param mixed $token One-time value submitted by the browser.
     *
     * @throws InvalidConfigException if the account storage is incompatible.
     *
     * @return bool Whether the proposed address replaced the current mailbox.
     */
    public function confirmEmail(AccountIdentity $owner, #[SensitiveParameter] mixed $token): bool
    {
        return LinkSender::valid($token) && $this->consume(self::ADDRESS, $token, $owner);
    }

    /**
     * Stages an administrator-requested reset for the already locked account in the caller's transaction.
     *
     * @param int|string $id Confirmed account selected by the authorized operator.
     * @param string $email Address read from the locked row, never from an administration form.
     *
     * @return string|null Single-use token for delivery after commit, or `null` during the cooldown.
     */
    public static function prepareReset(int|string $id, string $email): string|null
    {
        $token = bin2hex(random_bytes(32));

        return self::store($id, self::RESET, $email, self::digest(self::RESET, $token))
            ? $token
            : null;
    }

    /**
     * Validates ownership and sends a link to the proposed mailbox without disclosing other accounts.
     *
     * @param AccountIdentity $owner Current session identity.
     * @param mixed $password Current password for this change.
     * @param mixed $address Proposed new email address.
     * @param LinkSender $sender Host-configured mailbox verification sender.
     *
     * @throws InvalidConfigException if the account storage is incompatible.
     *
     * @return bool Whether the request is suitable for the neutral receipt.
     */
    public function requestEmail(
        AccountIdentity $owner,
        #[SensitiveParameter]
        mixed $password,
        mixed $address,
        LinkSender $sender,
    ): bool {
        $email = Credentials::email($address);

        if (
            $email === null || !Attempt::take($this->db, 'reauth:' . $owner->getId())
            || !(new PasswordAuthentication())->reauthenticate($this->db, $owner, $password)
        ) {
            return false;
        }

        $this->issue($owner->getId(), self::ADDRESS, $email, $sender, $owner);

        return true;
    }

    /**
     * Requests a password link for an eligible mailbox. The caller always shows the same receipt.
     *
     * @param mixed $address Submitted mailbox for the recovery request.
     * @param LinkSender $sender Trusted reset endpoint and delivery adapter.
     *
     * @throws InvalidConfigException if the account storage is incompatible.
     */
    public function requestReset(mixed $address, LinkSender $sender): void
    {
        $email = Credentials::email($address);

        if ($email === null) {
            return;
        }

        try {
            $id = AccountRecord::find()
                ->select('id')
                ->where(['email' => $email, 'blocked_at' => 0])
                ->andWhere(['>', 'confirmed_at', 0])
                ->scalar(RegistrationCommand::connectionFor($this->db));

            if (is_int($id) || is_string($id)) {
                $this->issue($id, self::RESET, $email, $sender);
            }
        } catch (InvalidConfigException $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            Yii::warning(
                'Unable to request an account recovery link. Failure: ' . $failure::class,
                __METHOD__,
            );
        }
    }

    /**
     * Replaces a password after proof of possession. Enrollment survives, existing sessions and links expire.
     *
     * @param mixed $token One-time value submitted by the browser.
     * @param mixed $password Proposed replacement password.
     *
     * @throws InvalidConfigException if the account storage is incompatible.
     *
     * @return bool Whether the link was consumed and all previous sessions revoked.
     */
    public function resetPassword(#[SensitiveParameter] mixed $token, #[SensitiveParameter] mixed $password): bool
    {
        if (!LinkSender::valid($token) || !Credentials::validPassword($password)) {
            return false;
        }

        return $this->consume(self::RESET, $token, null, $password);
    }

    /**
     * Rechecks the purpose, expiry, recipient and owner after obtaining the account write lock.
     *
     * @param string $purpose Link operation selected by the calling action.
     * @param string $token Raw link value submitted for this operation.
     * @param AccountIdentity|null $owner Current session identity for mailbox changes, or `null` for a reset.
     * @param string|null $password Validated replacement password for a reset only.
     *
     * @throws InvalidConfigException if the account storage is incompatible.
     *
     * @return bool Whether the change and session revocation committed together.
     */
    private function consume(
        string $purpose,
        #[SensitiveParameter]
        string $token,
        AccountIdentity|null $owner,
        #[SensitiveParameter]
        string|null $password = null,
    ): bool {
        try {
            $storage = new AccountStorage($this->db);

            $match = [
                'purpose' => $purpose,
                'digest' => self::digest($purpose, $token),
            ];

            $link = LinkRecord::find()
                ->select(['account_id', 'email'])
                ->where($match)
                ->andWhere(['>', 'expires_at', time()])
                ->asArray()
                ->one($storage->db);

            if (!is_array($link)) {
                return false;
            }

            $id = Row::id($link, 'account_id');
            $email = Row::string($link, 'email');

            $hash = $password === null ? null : Credentials::hash($password);

            return $storage->transaction(static function () use ($owner, $id, $match, $hash, $email, $purpose): bool {
                if (!AccountRecord::lockActive($id, $owner)) {
                    return false;
                }

                if (LinkRecord::deleteAll(
                    [
                        'and',
                        [...$match, 'account_id' => $id, 'email' => $email],
                        ['>', 'expires_at', time()],
                    ],
                ) !== 1) {
                    return false;
                }

                $where = ['id' => $id];

                if ($purpose === self::RESET) {
                    $where['email'] = $email;
                } elseif (AccountRecord::find()->where(['email' => $email])->exists()) {
                    return false;
                }

                if (AccountRecord::updateAll(
                    $hash === null ? ['email' => $email] : ['password_hash' => $hash],
                    $where,
                ) !== 1) {
                    return false;
                }

                IdentityRecord::revoke($id);
                AccountEvent::record($purpose, $id);

                return true;
            });
        } catch (InvalidConfigException $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            Yii::warning(
                'Unable to redeem the account link. Failure: ' . $failure::class,
                __METHOD__,
            );

            return false;
        }
    }

    /**
     * Separates recovery from both registration and email verification.
     *
     * @param string $purpose Operation the proof is authorized to perform.
     * @param string $token Random link token before hashing.
     */
    private static function digest(string $purpose, #[SensitiveParameter] string $token): string
    {
        return hash('sha256', "{$purpose}\0{$token}");
    }

    /**
     * Stores at most one active link per account and purpose. Delivery runs after the commit.
     *
     * @param int|string $id Active account selected by the request.
     * @param string $purpose Password reset or mailbox verification.
     * @param string $email Current reset address or proposed replacement mailbox.
     * @param LinkSender $sender Trusted delivery endpoint for this operation.
     * @param AccountIdentity|null $owner Session to recheck under lock for a mailbox change.
     *
     * @throws InvalidConfigException if the account storage is incompatible.
     */
    private function issue(
        int|string $id,
        string $purpose,
        string $email,
        LinkSender $sender,
        AccountIdentity|null $owner = null,
    ): void {
        try {
            $token = bin2hex(random_bytes(32));

            $digest = self::digest($purpose, $token);

            $storage = new AccountStorage($this->db);

            $issued = $storage->transaction(static function () use ($id, $owner, $purpose, $email, $digest): bool {
                if (!AccountRecord::lockActive($id, $owner)) {
                    return false;
                }

                if ($purpose === self::RESET) {
                    if (!AccountRecord::find()->where(['id' => $id, 'email' => $email])->exists()) {
                        return false;
                    }
                } elseif (AccountRecord::find()->where(['email' => $email])->exists()) {
                    return false;
                }

                return self::store($id, $purpose, $email, $digest);
            });

            if ($issued) {
                $sender->deliver($email, $token);
            }
        } catch (InvalidConfigException $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            Yii::warning(
                'Unable to issue the account link. Failure: ' . $failure::class,
                __METHOD__,
            );
        }
    }

    /**
     * Inserts or rotates the owner's single link after checking the per-purpose cooldown under lock.
     *
     * @param int|string $id Owner of the link under the current write lock.
     * @param string $purpose Operation whose cooldown applies.
     * @param string $email Address that must still match when the proof is consumed.
     * @param string $digest Purpose-bound hash of the token sent to the recipient.
     *
     * @return bool Whether a fresh proof was stored for delivery.
     */
    private static function store(
        int|string $id,
        string $purpose,
        string $email,
        #[SensitiveParameter]
        string $digest,
    ): bool {
        $now = time();

        $where = [
            'account_id' => $id,
            'purpose' => $purpose,
        ];

        $previous = LinkRecord::find()
            ->select('issued_at')
            ->where($where)->scalar();

        if ($previous !== false && (int) $previous > $now - self::INTERVAL) {
            return false;
        }

        $values = [
            'email' => $email,
            'digest' => $digest,
            'issued_at' => $now,
            'expires_at' => $now + self::LIFETIME,
        ];

        if ($previous === false) {
            return (new LinkRecord())->insertOn(LinkRecord::getDb(), [...$where, ...$values]);
        }

        return LinkRecord::updateAll($values, $where) === 1;
    }
}
