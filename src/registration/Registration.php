<?php

declare(strict_types=1);

namespace yii2\extensions\user\registration;

use RuntimeException;
use SensitiveParameter;
use Throwable;
use yii\base\InvalidConfigException;
use yii\db\{Connection, Exception};
use yii2\extensions\user\confirmation\Confirmation;
use yii2\extensions\user\storage\AccountStorage;

use function in_array;
use function is_string;

/**
 * Accepts pending registrations on a fresh account schema without creating authenticated sessions.
 */
final readonly class Registration
{
    /**
     * Connects registration to optional confirmation on the same database writer.
     *
     * @param Connection $db Connection configured by the host for account persistence.
     * @param Confirmation|null $confirmation Optional confirmation service sharing the same connection.
     */
    public function __construct(
        private Connection $db,
        private Confirmation|null $confirmation = null,
    ) {}

    /**
     * Validates input, then saves a pending identity and account atomically.
     *
     * A repeated username or email is accepted without writing a second account. The caller must not
     * distinguish a duplicate from a new pending account in the public receipt.
     *
     * @param mixed $username Lowercase account username.
     * @param mixed $email Contact email address.
     * @param mixed $password New account password.
     *
     * @throws InvalidConfigException if the host cannot enforce the database or password requirements.
     * @throws RuntimeException if an account cannot be stored safely.
     *
     * @return bool Whether the submission is valid, including duplicates.
     */
    public function accept(mixed $username, mixed $email, #[SensitiveParameter] mixed $password): bool
    {
        $email = Credentials::email($email);

        if ($email === null || !Credentials::validUsername($username) || !Credentials::validPassword($password)) {
            return false;
        }

        $this->persist($username, $email, Credentials::hash($password));

        return true;
    }

    /**
     * Identifies a native duplicate-key result without parsing messages that may contain user data.
     *
     * @param Exception $error Database failure from the account insert.
     * @param Connection $db Writer that defines the native error codes.
     */
    private static function duplicateKey(#[SensitiveParameter] Exception $error, Connection $db): bool
    {
        $state = $error->errorInfo[0] ?? null;
        $code = $error->errorInfo[1] ?? null;

        // A numeric string code is compared as its integer value.
        $driverCode = is_string($code) ? (int) $code : $code;
        $driver = $db->getDriverName();

        return ($driver === 'mysql' && $driverCode === 1062)
            || ($driver === 'pgsql' && $state === '23505')
            || ($driver === 'sqlsrv' && in_array($driverCode, [2601, 2627], true))
            || ($driver === 'oci' && $driverCode === 1);
    }

    /**
     * Saves both rows in one transaction and rolls back the unused identity for a duplicate.
     *
     * @param string $username Validated account username.
     * @param string $email Normalized contact address.
     * @param string $hash New password digest.
     *
     * @throws InvalidConfigException if the account cannot be tied to its identity.
     * @throws RuntimeException if the transaction cannot store the account safely.
     */
    private function persist(string $username, string $email, #[SensitiveParameter] string $hash): void
    {
        try {
            $storage = new AccountStorage($this->db);

            if (!$storage->hasOwner(AccountRecord::tableName(), 'id', IdentityRecord::tableName(), false)) {
                throw new InvalidConfigException(
                    'The account must reference its identity.',
                );
            }

            if (
                !$storage->unique(AccountRecord::tableName(), 'username')
                || !$storage->unique(AccountRecord::tableName(), 'email')
            ) {
                throw new RuntimeException(
                    'Require unique usernames and account emails.',
                );
            }

            // Resolve identity metadata before two deferred SQLite transactions compete for their first write.
            if ($storage->db->getDriverName() === 'sqlite') {
                $storage->db->getTableSchema(IdentityRecord::tableName());
            }

            $token = $storage->transaction(function () use ($storage, $username, $email, $hash): string|false|null {
                $id = IdentityRecord::createIdentity($storage->db);

                try {
                    $inserted = (new AccountRecord())->insertOn(
                        $storage->db,
                        [
                            'id' => $id,
                            'username' => $username,
                            'email' => $email,
                            'password_hash' => $hash,
                            'confirmed_at' => 0,
                            'blocked_at' => 0,
                        ],
                    );
                } catch (Exception $failure) {
                    if (!self::duplicateKey($failure, $storage->db)) {
                        throw $failure;
                    }

                    return false;
                }

                return $inserted ? $this->confirmation?->issueForRegistration($this->db, $email) : false;
            });

            // PostgreSQL must roll back before a query can identify the conflicting value.
            if (
                $token === false
                && !AccountRecord::find()
                    ->where(['or', ['username' => $username], ['email' => $email]])
                    ->exists($storage->db)
            ) {
                throw new RuntimeException(
                    'Unable to insert the account.',
                );
            }
        } catch (InvalidConfigException $error) {
            throw $error;
        } catch (Throwable) {
            // Driver messages and framework stack arguments can contain credentials.
            throw new RuntimeException(
                'Unable to store the new account.',
            );
        }

        if (is_string($token)) {
            $this->confirmation?->deliver($email, $token);
        }
    }
}
