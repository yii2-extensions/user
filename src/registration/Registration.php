<?php

declare(strict_types=1);

namespace yii2\extensions\user\registration;

use Closure;
use RuntimeException;
use SensitiveParameter;
use Throwable;
use yii\base\{InvalidArgumentException, InvalidConfigException};
use yii\db\{Connection, Exception};
use yii\web\ForbiddenHttpException;
use yii2\extensions\user\confirmation\Confirmation;
use yii2\extensions\user\session\AccountIdentity;
use yii2\extensions\user\storage\{AccountEvent, AccountStorage};

use function in_array;
use function is_string;
use function time;

/**
 * Stores new accounts, pending or already confirmed, without creating authenticated sessions.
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
     * Saves an account whose mailbox the operator vouches for, so it can sign in without a confirmation link.
     *
     * Unlike {@see accept()}, the result reveals whether the username or email is taken. Keep it out of public forms.
     *
     * @param string $username Lowercase account username.
     * @param string $email Contact email address.
     * @param string $password New account password.
     * @param AccountIdentity|null $actor Staff member who creates the account and is named in the audit log, or `null`
     * for the console.
     * @param Closure(): void|null $authorize Check that runs under the lock of the staff member and throws when a grant is
     * missing.
     *
     * @throws ForbiddenHttpException if the check denies the creation.
     * @throws InvalidArgumentException if a value does not satisfy the {@see Credentials} rules.
     * @throws InvalidConfigException if the host cannot enforce the database or password requirements.
     * @throws RuntimeException if an account cannot be stored safely.
     *
     * @return int|string|null New account ID, or `null` when the username or email is taken.
     */
    public function createConfirmed(
        string $username,
        string $email,
        #[SensitiveParameter]
        string $password,
        AccountIdentity|null $actor = null,
        Closure|null $authorize = null,
    ): int|string|null {
        $email = Credentials::email($email);

        if ($email === null || !Credentials::validUsername($username) || !Credentials::validPassword($password)) {
            throw new InvalidArgumentException(
                'Provide a valid username, email and password.',
            );
        }

        return $this->persist($username, $email, Credentials::hash($password), time(), $actor, $authorize);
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
     * @param int $confirmedAt Confirmation time, or `0` for a pending account that receives a link.
     * @param AccountIdentity|null $actor Staff member who must still be active, or `null` when nobody is audited.
     * @param Closure(): void|null $authorize Check that runs under the lock of the staff member.
     *
     * @throws ForbiddenHttpException if the check denies the creation.
     * @throws InvalidConfigException if the account cannot be tied to its identity.
     * @throws RuntimeException if the transaction cannot store the account safely.
     *
     * @return int|string|null New account ID, or `null` for a duplicate.
     */
    private function persist(
        string $username,
        string $email,
        #[SensitiveParameter]
        string $hash,
        int $confirmedAt = 0,
        AccountIdentity|null $actor = null,
        Closure|null $authorize = null,
    ): int|string|null {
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

            $stored = $storage->transaction(function () use (
                $storage,
                $username,
                $email,
                $hash,
                $confirmedAt,
                $actor,
                $authorize,
            ): array|false {
                if ($actor !== null && !AccountRecord::lockActive($actor->getId(), $actor)) {
                    throw new RuntimeException(
                        'The staff account is no longer active.',
                    );
                }

                if ($authorize !== null) {
                    $authorize();
                }

                $id = IdentityRecord::createIdentity($storage->db);

                try {
                    $inserted = (new AccountRecord())->insertOn(
                        $storage->db,
                        [
                            'id' => $id,
                            'username' => $username,
                            'email' => $email,
                            'password_hash' => $hash,
                            'confirmed_at' => $confirmedAt,
                            'blocked_at' => 0,
                            'registered_at' => time(),
                        ],
                    );
                } catch (Exception $failure) {
                    if (!self::duplicateKey($failure, $storage->db)) {
                        throw $failure;
                    }

                    return false;
                }

                if (!$inserted) {
                    return false;
                }

                if ($actor !== null) {
                    AccountEvent::record('admin-create', $id, $actor->getId());
                }

                return [
                    'id' => $id,
                    'token' => $confirmedAt === 0
                        ? $this->confirmation?->issueForRegistration($this->db, $email)
                        : null,
                ];
            });

            // PostgreSQL must roll back before a query can identify the conflicting value.
            if (
                $stored === false
                && !AccountRecord::find()
                    ->where(['or', ['username' => $username], ['email' => $email]])
                    ->exists($storage->db)
            ) {
                throw new RuntimeException(
                    'Unable to insert the account.',
                );
            }
        } catch (ForbiddenHttpException|InvalidConfigException $error) {
            throw $error;
        } catch (Throwable) {
            // Driver messages and framework stack arguments can contain credentials.
            throw new RuntimeException(
                'Unable to store the new account.',
            );
        }

        if ($stored === false) {
            return null;
        }

        if ($stored['token'] !== null) {
            $this->confirmation?->deliver($email, $stored['token']);
        }

        return $stored['id'];
    }
}
