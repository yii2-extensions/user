<?php

declare(strict_types=1);

namespace yii2\extensions\user\session;

use SensitiveParameter;
use yii\base\InvalidConfigException;
use yii\db\Connection;
use yii2\extensions\user\registration\{AccountRecord, Credentials, RegistrationCommand};
use yii2\extensions\user\storage\AccountStorage;

use function count;
use function in_array;
use function is_array;
use function is_string;
use function password_needs_rehash;
use function strtolower;
use function trim;

/**
 * Verifies a password without touching the web identity or session.
 */
final class PasswordAuthentication
{
    /**
     * Fixed Argon2id digest for timing work when no usable account hash exists. It never authenticates anyone.
     */
    private const string DUMMY_HASH
        = '$argon2id$v=19$m=65536,t=4,p=1$9S9Dhvl7jho5p6UmbjvhLg$cEoxj74W66Tg4Tf7KNuU+EMPJBHxeWhUotN1LN/MEEA';

    /**
     * Rechecks the active account, session key and current password for a sensitive operation.
     *
     * @param Connection $db Account database connection for the current application.
     * @param AccountIdentity $owner Signed-in account whose session key must still be current.
     * @param mixed $password Current password submitted for a sensitive change.
     *
     * @return bool Whether the submitted password and current session key both match the active account.
     */
    public function reauthenticate(
        Connection $db,
        AccountIdentity $owner,
        #[SensitiveParameter]
        mixed $password,
    ): bool {
        if (!is_string($password) || $password === '' || strlen($password) > 1024) {
            return false;
        }

        $row = AccountIdentity::activeRecords()
            ->addSelect(['a.password_hash'])
            ->andWhere(['i.id' => $owner->getId()])
            ->one(RegistrationCommand::connectionFor($db));

        return self::matches($password, $row['password_hash'] ?? null)
            && $owner->validateAuthKey($row['auth_key'] ?? null);
    }

    /**
     * Checks submitted credentials against an active account's persisted Argon2 hash.
     *
     * @param mixed $username Submitted username. Accepts non-empty strings up to 255 bytes, matched after trimming and
     * ASCII lowercasing, the canonical form that registration stores.
     * @param mixed $password Submitted password. Accepts non-empty strings up to 1,024 bytes.
     *
     * @throws InvalidConfigException If the PHP runtime does not support Argon2id.
     *
     * @return AccountIdentity|null The verified identity, or `null` if verification fails.
     */
    public function verify(mixed $username, #[SensitiveParameter] mixed $password): AccountIdentity|null
    {
        if (!in_array('argon2id', password_algos(), true)) {
            throw new InvalidConfigException('Account passwords require Argon2 support in PHP.');
        }

        if (
            !is_string($username) || $username === '' || strlen($username) > 255
            || !is_string($password) || $password === '' || strlen($password) > 1024
        ) {
            return null;
        }

        $username = strtolower(trim($username));

        $db = AccountIdentity::db();
        $writer = RegistrationCommand::connectionFor($db);
        $rows = AccountIdentity::activeRecords()
            ->addSelect(['a.password_hash'])
            ->andWhere(['a.username' => $username])
            ->all($writer);

        $row = count($rows) === 1 ? ($rows[0] ?? null) : null;
        $row = is_array($row) ? $row : [];

        $hash = $row['password_hash'] ?? null;

        if (!self::matches($password, $hash)) {
            return null;
        }

        $identity = AccountIdentity::fromRow($row);

        if ($identity !== null && password_needs_rehash($hash, 'argon2id')) {
            $replacement = Credentials::hash($password);
            $upgraded = (new AccountStorage($db))->transaction(
                static fn(): bool => AccountRecord::updateAll(
                    ['password_hash' => $replacement],
                    ['id' => $identity->getId(), 'password_hash' => $hash, 'blocked_at' => 0],
                ) === 1,
            );

            if (!$upgraded) {
                return null;
            }
        }

        return $identity;
    }

    /**
     * Verifies only recognized Argon2 credentials and performs dummy work for an unusable row.
     *
     * @param string $password Submitted password.
     * @param mixed $hash Stored digest, or a missing value when the lookup finds no account.
     *
     * @phpstan-assert-if-true string $hash
     */
    private static function matches(#[SensitiveParameter] string $password, #[SensitiveParameter] mixed $hash): bool
    {
        $supported = is_string($hash)
            && in_array(password_get_info($hash)['algoName'], ['argon2i', 'argon2id'], true);

        $verified = password_verify($password, $supported ? $hash : self::DUMMY_HASH);

        return $supported && $verified;
    }
}
