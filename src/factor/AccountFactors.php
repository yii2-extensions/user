<?php

declare(strict_types=1);

namespace yii2\extensions\user\factor;

use RuntimeException;
use SensitiveParameter;
use yii\db\Connection;
use yii2\extensions\user\registration\{AccountRecord, IdentityRecord, RegistrationCommand};
use yii2\extensions\user\session\{AccountIdentity, PasswordAuthentication};
use yii2\extensions\user\storage\{AccountEvent, AccountStorage, Attempt};

use function explode;
use function hash;
use function is_array;
use function is_string;
use function preg_match;

/**
 * Coordinates password reauthentication, authenticator enrollment, login proof and factor recovery.
 */
final readonly class AccountFactors
{
    /**
     * Lifetime of password-verified setup, login and recovery state, in seconds.
     */
    public const int LIFETIME = 300;

    /**
     * Uses the same key ring and clock for enrollment, challenges and device replacement.
     *
     * @param Connection $db Writer of the current application.
     * @param Authenticator $device Host's authenticator key ring and clock.
     */
    public function __construct(private Connection $db, private Authenticator $device)
    {
    }

    /**
     * Activates a fresh seed only after a recent password check and proof from the new device.
     *
     * @param AccountIdentity $owner Current signed-in account.
     * @param mixed $pending Encrypted setup state from the same session.
     * @param mixed $code Code generated with the pending seed.
     *
     * @return array{identity: AccountIdentity, codes: list<string>}|false New session identity and one-time codes.
     */
    public function activate(
        AccountIdentity $owner,
        #[SensitiveParameter]
        mixed $pending,
        #[SensitiveParameter]
        mixed $code,
    ): array|false {
        $id = $owner->getId();

        if (!Attempt::take($this->db, 'setup:' . $id)) {
            return false;
        }

        return (new AccountStorage($this->db))->transaction(function () use ($owner, $id, $pending, $code): array|false {
            if (!AccountRecord::lockActive($id, $owner)) {
                return false;
            }

            $seed = $this->pendingSecret($owner, $pending);
            $step = $seed === null ? null : $this->device->step($seed, $code);

            if ($seed === null || $step === null) {
                return false;
            }

            $enabled = [
                'factor_enabled_at' => $this->device->now(),
                'factor_secret' => $this->device->seal('factor:' . $id, $seed),
                'factor_step' => $step,
            ];

            if (AccountRecord::updateAll($enabled, ['id' => $id]) !== 1) {
                return false;
            }

            return $this->finishChange($id, 'factor-enabled');
        });
    }

    /**
     * Starts setup after reauthentication. Replacing an enrolled device also needs a fresh recovery-code login.
     *
     * @param AccountIdentity $owner Current signed-in account.
     * @param mixed $password Current password.
     * @param mixed $recovery Encrypted replacement authorization from a successful recovery login.
     *
     * @return string|null Encrypted expiring setup ticket, or `null` when the request is ineligible.
     */
    public function begin(
        AccountIdentity $owner,
        #[SensitiveParameter]
        mixed $password,
        #[SensitiveParameter]
        mixed $recovery = null,
    ): string|null {
        if (
            !Attempt::take($this->db, 'reauth:' . $owner->getId())
            || !(new PasswordAuthentication())->reauthenticate($this->db, $owner, $password)
        ) {
            return null;
        }

        $enabled = self::enrolled($this->db, $owner);

        if ($enabled === null || ($enabled && !$this->canReplace($owner, $recovery))) {
            return null;
        }

        return $this->device->seal(
            self::binding('setup', $owner),
            ($this->device->now() + self::LIFETIME) . ':' . $this->device->generate(),
        );
    }

    /**
     * Checks whether this owner is within the session's recovery window for replacing a lost device.
     *
     * @param AccountIdentity $owner Signed-in account whose session key must still be current.
     * @param mixed $ticket Sealed replacement grant from a recovery login.
     */
    public function canReplace(AccountIdentity $owner, #[SensitiveParameter] mixed $ticket): bool
    {
        $expires = $this->device->open(self::binding('replace', $owner), $ticket);

        return $expires !== null && (int) $expires > $this->device->now();
    }

    /**
     * Disables the enrolled device or replaces unused recovery codes after password and device verification.
     *
     * @param AccountIdentity $owner Current signed-in account.
     * @param mixed $password Current password.
     * @param mixed $code Fresh authenticator code.
     * @param bool $disable Whether to remove the factor and all recovery codes.
     *
     * @return array{identity: AccountIdentity, codes: list<string>}|false New session identity and any issued codes.
     */
    public function change(
        AccountIdentity $owner,
        #[SensitiveParameter]
        mixed $password,
        #[SensitiveParameter]
        mixed $code,
        bool $disable,
    ): array|false {
        $id = $owner->getId();

        if (
            !Attempt::take($this->db, 'reauth:' . $id)
            || !(new PasswordAuthentication())->reauthenticate($this->db, $owner, $password)
            || !Attempt::take($this->db, 'factor:' . $id)
        ) {
            return false;
        }

        return (new AccountStorage($this->db))->transaction(function () use ($owner, $id, $code, $disable): array|false {
            $seed = $this->lockSeed($owner);

            if ($seed === null || !$this->consumeStep($id, $seed, $code)) {
                return false;
            }

            if ($disable) {
                $off = ['factor_enabled_at' => 0, 'factor_secret' => null, 'factor_step' => -1];

                if (AccountRecord::updateAll($off, ['id' => $id]) !== 1) {
                    return false;
                }
            }

            return $this->finishChange($id, $disable ? 'factor-disabled' : 'codes-replaced');
        });
    }

    /**
     * Reads the current factor requirement together with the active identity key.
     *
     * @param Connection $db Account database connection for the current application.
     * @param AccountIdentity $owner Account verified by password or restored from the session.
     *
     * @return bool|null Whether the account has a factor, or `null` for a stale identity.
     */
    public static function enrolled(Connection $db, AccountIdentity $owner): bool|null
    {
        $row = AccountIdentity::activeRecords()
            ->addSelect(['a.factor_enabled_at', 'a.factor_secret', 'a.factor_step'])
            ->andWhere(['a.id' => $owner->getId()])
            ->one(RegistrationCommand::connectionFor($db));

        if (!is_array($row) || !$owner->validateAuthKey($row['auth_key'])) {
            return null;
        }

        return (int) $row['factor_enabled_at'] !== 0 || $row['factor_secret'] !== null || (int) $row['factor_step'] !== -1;
    }

    /**
     * Returns provisioning data only for a current, owner-bound setup ticket.
     *
     * @param AccountIdentity $owner Signed-in account whose session key must still be current.
     * @param mixed $pending Sealed enrollment ticket held in this session.
     *
     * @return array{secret: string, image: string}|null Manual key and inline QR image.
     */
    public function provisioning(AccountIdentity $owner, #[SensitiveParameter] mixed $pending): array|null
    {
        $secret = $this->pendingSecret($owner, $pending);

        if ($secret === null || self::enrolled($this->db, $owner) === null) {
            return null;
        }

        $name = AccountRecord::find()->select('username')->where(['id' => $owner->getId()])
            ->scalar(RegistrationCommand::connectionFor($this->db));

        return is_string($name) ? ['secret' => $secret, 'image' => $this->device->image($secret, $name)] : null;
    }

    /**
     * Consumes an unused step or one printed code for the password-verified active identity.
     *
     * @param AccountIdentity $owner Identity resolved from the pending password challenge.
     * @param mixed $input Submitted authenticator or printed code.
     * @param bool $recovery Whether to verify a one-time recovery code.
     *
     * @return array{identity: AccountIdentity, recovery: string|null}|false Proof result, including a short-lived
     * replacement ticket only after recovery.
     */
    public function verify(
        AccountIdentity $owner,
        #[SensitiveParameter]
        mixed $input,
        bool $recovery = false,
    ): array|false {
        $id = $owner->getId();

        if (!Attempt::take($this->db, 'factor:' . $id)) {
            return false;
        }

        return (new AccountStorage($this->db))->transaction(function () use ($owner, $id, $input, $recovery): array|false {
            $seed = $this->lockSeed($owner);

            if ($seed === null) {
                return false;
            }

            if (!$recovery) {
                return $this->consumeStep($id, $seed, $input) ? ['identity' => $owner, 'recovery' => null] : false;
            }

            if (!RecoveryCode::consume($id, $input)) {
                return false;
            }

            IdentityRecord::revoke($id);
            AccountEvent::record('factor-recovered', $id);
            $identity = $this->refreshed($id);

            return [
                'identity' => $identity,
                'recovery' => $this->device->seal(
                    self::binding('replace', $identity),
                    (string) ($this->device->now() + self::LIFETIME),
                ),
            ];
        });
    }

    /**
     * Binds temporary tickets to the purpose, owner and current session-key generation.
     *
     * @param string $purpose Ticket type expected by the consuming operation.
     * @param AccountIdentity $owner Current identity whose session key invalidates old tickets on rotation.
     */
    private static function binding(string $purpose, AccountIdentity $owner): string
    {
        return $purpose . ':' . $owner->getId() . ':' . hash('sha256', $owner->getAuthKey());
    }

    /**
     * Advances the last accepted step and rewraps the seed using the current key.
     *
     * @param int|string $id Account locked for this proof.
     * @param string $seed Decrypted authenticator secret for this owner.
     * @param mixed $input Submitted authenticator code.
     *
     * @return bool Whether the writer accepted a previously unused step.
     */
    private function consumeStep(
        int|string $id,
        #[SensitiveParameter]
        string $seed,
        #[SensitiveParameter]
        mixed $input,
    ): bool {
        $step = $this->device->step($seed, $input);

        return $step !== null && AccountRecord::updateAll(
            ['factor_step' => $step, 'factor_secret' => $this->device->seal('factor:' . $id, $seed)],
            ['and', ['id' => $id], ['<', 'factor_step', $step]],
        ) === 1;
    }

    /**
     * Rotates the session key, invalidates all links and records the change in the same transaction.
     *
     * @param int|string $id Account locked for the current change.
     * @param string $operation Audit event identifying the change and whether to issue fresh codes.
     *
     * @return array{identity: AccountIdentity, codes: list<string>} Refreshed identity and any new codes.
     */
    private function finishChange(int|string $id, string $operation): array
    {
        $codes = [];

        if ($operation === 'factor-disabled') {
            RecoveryCode::deleteAll(['account_id' => $id]);
        } else {
            $codes = RecoveryCode::replace($id);
        }

        IdentityRecord::revoke($id);
        AccountEvent::record($operation, $id);

        return ['identity' => $this->refreshed($id), 'codes' => $codes];
    }

    /**
     * Serializes proofs and fails closed for a missing or unreadable enrollment, even during recovery.
     *
     * @param AccountIdentity $owner Identity to check under the account lock.
     *
     * @return string|null Decrypted secret, or `null` if the identity or enrollment is unusable.
     */
    private function lockSeed(AccountIdentity $owner): string|null
    {
        $id = $owner->getId();

        if (!AccountRecord::lockActive($id, $owner)) {
            return null;
        }

        $ciphertext = AccountRecord::find()->select('factor_secret')->where(['id' => $id])
            ->andWhere(['>', 'factor_enabled_at', 0])->scalar();

        return $this->device->open('factor:' . $id, $ciphertext);
    }

    /**
     * Rejects expired setup state before displaying or activating it.
     *
     * @param AccountIdentity $owner Signed-in owner requesting enrollment.
     * @param mixed $pending Sealed provisioning ticket from this session.
     *
     * @return string|null Pending seed for a valid ticket, or `null` if it must be discarded.
     */
    private function pendingSecret(AccountIdentity $owner, #[SensitiveParameter] mixed $pending): string|null
    {
        $value = $this->device->open(self::binding('setup', $owner), $pending);
        $parts = explode(':', $value ?? '', 2);

        return (int) $parts[0] > $this->device->now() && preg_match('/\A[A-Z2-7]{32}\z/', $parts[1] ?? '') === 1
            ? $parts[1] : null;
    }

    /**
     * Resolves the new identity inside the same transaction as the rotation.
     *
     * @param int|string $id Account whose key was rotated.
     *
     * @throws RuntimeException if the owner cannot be reloaded with its new session key.
     */
    private function refreshed(int|string $id): AccountIdentity
    {
        return AccountIdentity::load($this->db, $id) ?? throw new RuntimeException('Unable to refresh the session.');
    }
}
