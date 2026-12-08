<?php

declare(strict_types=1);

namespace yii2\extensions\user\registration;

use PDO;
use PDOException;
use RuntimeException;
use SensitiveParameter;
use Throwable;
use yii\base\InvalidConfigException;
use yii\db\{Connection, Exception};
use yii\db\sqlite\Schema;

use function filter_var;
use function in_array;
use function is_string;
use function password_algos;
use function password_hash;
use function preg_match;
use function str_contains;
use function strlen;
use function strtolower;
use function trim;

use const FILTER_VALIDATE_EMAIL;

/**
 * Accepts pending registrations on a greenfield SQLite schema without creating authenticated sessions.
 */
final readonly class Registration
{
    /**
     * @param Connection $db Connection configured by the host for account persistence.
     */
    public function __construct(private Connection $db)
    {
    }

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
     * @throws InvalidConfigException if the host cannot enforce the preview's database or password requirements.
     * @throws RuntimeException if an account cannot be stored safely.
     *
     * @return bool Whether the submission is valid, including duplicates.
     */
    public function accept(mixed $username, mixed $email, #[SensitiveParameter] mixed $password): bool
    {
        if (
            !is_string($username) || preg_match('/\A[a-z0-9_]{3,32}\z/', $username) !== 1
            || !is_string($email) || strlen($email) > 254
            || !is_string($password) || strlen($password) < 15 || strlen($password) > 1024
            || str_contains($password, "\0")
        ) {
            return false;
        }

        $email = strtolower(trim($email));

        if (preg_match('/\A[!-~]+\z/', $email) !== 1 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        if (!in_array('argon2id', password_algos(), true)) {
            throw new InvalidConfigException(
                'Account registration requires Argon2id support in PHP.',
            );
        }

        $this->persist($username, $email, password_hash($password, 'argon2id'));

        return true;
    }

    /**
     * Saves both rows in one transaction and rolls back the unused identity for a duplicate.
     *
     * @param string $username Validated account username.
     * @param string $email Normalized contact address.
     * @param string $hash New password digest.
     */
    private function persist(string $username, string $email, #[SensitiveParameter] string $hash): void
    {
        try {
            $db = $this->storage();
        } catch (PDOException|Exception) {
            throw new RuntimeException(
                'Unable to store the new account.',
            );
        }

        try {
            $transaction = $this->db->beginTransaction();

            try {
                $inserted = (new AccountRecord())->insertOn(
                    $db,
                    [
                        'id' => IdentityRecord::createIdentity($db),
                        'username' => $username,
                        'email' => $email,
                        'password_hash' => $hash,
                        'confirmed_at' => 0,
                        'blocked_at' => 0,
                    ],
                );

                if (!$inserted) {
                    $transaction->rollBack();

                    return;
                }

                $transaction->commit();
            } catch (Throwable $failure) {
                if ($transaction->getIsActive()) {
                    $transaction->rollBack();
                } elseif ($failure instanceof PDOException && $this->db->getTransaction() === null) {
                    // Yii clears its transaction level before SQLite checks deferred constraints at COMMIT.
                    $pdo = $db->getMasterPdo();

                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                }

                throw $failure;
            }
        } catch (Throwable) {
            // Driver messages and framework stack arguments can contain credentials.
            throw new RuntimeException(
                'Unable to store the new account.',
            );
        }
    }

    /**
     * Resolves the preview schema and verifies that SQLite enforces the account's identity relationship.
     *
     * @throws InvalidConfigException if the database is not a compatible greenfield schema.
     * @throws Exception|PDOException if the connection or schema lookup fails.
     *
     * @return Connection The write connection sharing the host's PDO and its transaction.
     */
    private function storage(): Connection
    {
        $schema = $this->db->getSchema();

        if (!$schema instanceof Schema) {
            throw new InvalidConfigException(
                'Preview registration requires SQLite.',
            );
        }

        $pdo = $this->db->getMasterPdo();

        if ($pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION || $pdo->inTransaction()) {
            throw new InvalidConfigException(
                'Preview registration requires exception-mode PDO and its own transaction.',
            );
        }

        $foreignKeys = $pdo->query(
            <<<SQL
            PRAGMA foreign_keys
            SQL,
        );

        if ($foreignKeys === false || (int) $foreignKeys->fetchColumn() !== 1) {
            throw new InvalidConfigException(
                'Preview registration requires active SQLite foreign keys.',
            );
        }

        $identity = $schema->getRawTableName(IdentityRecord::tableName());
        $account = $schema->getRawTableName(AccountRecord::tableName());

        foreach ($schema->getTableForeignKeys($account) as $constraint) {
            if (
                $constraint->columnNames === ['id']
                && $constraint->foreignTableName === $identity
                && $constraint->foreignColumnNames === ['id']
            ) {
                return new Connection(
                    [
                        'pdo' => $pdo,
                        'tablePrefix' => $this->db->tablePrefix,
                        'commandMap' => ['sqlite' => RegistrationCommand::class],
                        'enableLogging' => $this->db->enableLogging,
                        'enableProfiling' => $this->db->enableProfiling,
                    ],
                );
            }
        }

        throw new InvalidConfigException(
            'Preview registration requires an account-to-identity foreign key.',
        );
    }
}
