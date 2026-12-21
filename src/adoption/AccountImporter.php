<?php

declare(strict_types=1);

namespace yii2\extensions\user\adoption;

use Generator;
use RuntimeException;
use SensitiveParameter;
use Throwable;
use yii\base\InvalidConfigException;
use yii\db\{Connection, Query};
use yii2\extensions\user\profile\Profile;
use yii2\extensions\user\registration\{AccountRecord, Credentials, IdentityRecord, RegistrationCommand};
use yii2\extensions\user\storage\AccountStorage;

use function array_diff;
use function array_keys;
use function bin2hex;
use function in_array;
use function is_string;
use function max;
use function password_get_info;
use function preg_match;
use function random_bytes;
use function strtolower;
use function trim;

/**
 * Imports accounts offline from the previous Yii2 schema into a new installation with its own table prefix.
 */
final readonly class AccountImporter
{
    private const array ACCOUNT_COLUMNS = [
        'id', 'username', 'email', 'password_hash', 'confirmed_at', 'blocked_at', 'unconfirmed_email', 'flags',
    ];

    private const array METADATA = [
        'accept_terms', 'registration_ip', 'created_at', 'updated_at', 'ip_last_login', 'last_login_at', 'last_logout_at',
    ];

    /**
     * Keeps the frozen source separate from the destination throughout inspection and import.
     *
     * @param Connection $source Read-only connection to a frozen snapshot of the existing accounts.
     * @param Connection $target Dedicated target with the new migration already installed.
     */
    public function __construct(private Connection $source, private Connection $target)
    {
    }

    /**
     * Validates the snapshot again and inserts the complete set under one target transaction.
     *
     * Oracle advances the identity generator before the transaction. A rollback can leave gaps in its IDs.
     *
     * @throws InvalidConfigException if the destination writer cannot own the import transaction.
     * @throws RuntimeException if any record is incompatible or could not be adopted.
     *
     * @return int Number of accounts committed.
     */
    public function import(): int
    {
        [, $highestId] = $this->preflight();
        $storage = new AccountStorage($this->target);

        try {
            if ($storage->db->getDriverName() === 'oci' && $highestId > 0) {
                // Oracle commits DDL implicitly. Reserve the imported IDs before the first transactional write.
                $storage->db->createCommand()->executeResetSequence(IdentityRecord::tableName(), $highestId + 1);
            }

            return $storage->transaction(function () use ($storage): int {
                $this->requireEmptyTarget($storage->db);
                $count = 0;

                foreach ($this->accounts() as [$account, $profile]) {
                    $identity = ['id' => $account['id'], 'auth_key' => bin2hex(random_bytes(16))];

                    if (
                        !(new IdentityRecord())->insertOn($storage->db, $identity)
                        || !(new AccountRecord())->insertOn($storage->db, $account)
                        || ($profile !== null && !(new Profile())->insertOn($storage->db, $profile))
                    ) {
                        throw new RuntimeException('An account could not be inserted.');
                    }

                    ++$count;
                }

                return $count;
            });
        } catch (Throwable) {
            throw new RuntimeException('Unable to adopt the snapshot. Check the source and the empty destination.');
        }
    }

    /**
     * Reads the source and checks the empty destination without changing either database.
     *
     * @throws RuntimeException on an incompatible schema, unsupported credential, orphan or normalized collision.
     *
     * @return int Number of eligible source accounts, including blocked and pending accounts.
     */
    public function inspect(): int
    {
        return $this->preflight()[0];
    }

    /**
     * Checks both ends of the identity relationship, canonical uniqueness and source credential requirements.
     *
     * @throws RuntimeException if an account, its profile or a normalized identifier cannot be imported.
     *
     * @return Generator<int, array{array<string, int|string>, array<string, int|string|null>|null}>
     */
    private function accounts(): Generator
    {
        $db = RegistrationCommand::connectionFor($this->source);
        $this->requireSourceSchema($db);
        $seenNames = [];
        $seenEmails = [];

        $query = (new Query())
            ->select(self::ACCOUNT_COLUMNS)
            ->from('{{%account}}')
            ->orderBy(['id' => SORT_ASC]);

        foreach ($query->each(100, $db) as $row) {
            $id = $row['id'];
            $name = strtolower(trim((string) $row['username']));
            $email = Credentials::email($row['email']);

            if (
                preg_match('/\A[1-9][0-9]{0,17}\z/', (string) $id) !== 1
                || !Credentials::validUsername($name) || $email === null
                || (string) $row['flags'] !== '0' || (string) $row['unconfirmed_email'] !== ''
                || !self::validHash($row['password_hash'])
                || !self::validTimestamp($row['confirmed_at']) || !self::validTimestamp($row['blocked_at'])
            ) {
                throw new RuntimeException('Resolve unsupported credentials, status or identifiers in the source before import.');
            }

            if (isset($seenNames[$name]) || isset($seenEmails[$email])) {
                throw new RuntimeException('Resolve duplicate canonical usernames or mailboxes before import.');
            }

            $seenNames[$name] = $seenEmails[$email] = true;
            $profile = (new Query())->from('{{%profile}}')->where(['id' => $id])->one($db);

            if ($profile !== false) {
                unset($profile['id']);
                $fields = Profile::normalize($profile);

                if ($fields === null) {
                    throw new RuntimeException('Resolve incompatible profile fields before import.');
                }

                $profile = ['id' => $id, ...$fields];
            }

            yield [
                [
                    'id' => $id,
                    'username' => $name,
                    'email' => $email,
                    'password_hash' => $row['password_hash'],
                    'confirmed_at' => (int) $row['confirmed_at'],
                    'blocked_at' => (int) $row['blocked_at'],
                ],
                $profile === false ? null : $profile,
            ];
        }
    }

    /**
     * Checks the frozen input without advancing any sequence or inserting rows.
     *
     * @throws RuntimeException if either schema or any account fails inspection.
     *
     * @return array{int, int} Number of eligible accounts and the highest ID to preserve.
     */
    private function preflight(): array
    {
        $this->requireEmptyTarget(RegistrationCommand::connectionFor($this->target));
        $count = 0;
        $highestId = 0;

        foreach ($this->accounts() as [$account]) {
            ++$count;
            $highestId = max($highestId, (int) $account['id']);
        }

        return [$count, $highestId];
    }

    /**
     * Refuses existing accounts or any residual state from a previous installation.
     *
     * @param Connection $db Destination writer with the new table prefix.
     *
     * @throws RuntimeException if the account schema is missing or any destination table contains rows.
     */
    private function requireEmptyTarget(Connection $db): void
    {
        if (!isset($db->getTableSchema('{{%account}}')->columns['factor_secret'])) {
            throw new RuntimeException('Install a fresh account schema before adoption.');
        }

        foreach (['identity', 'account', 'profile', 'account_confirmation', 'account_link', 'account_code', 'account_attempt', 'account_event'] as $table) {
            if ((new Query())->from('{{%' . $table . '}}')->exists($db)) {
                throw new RuntimeException('Adoption requires an empty destination.');
            }
        }
    }

    /**
     * Accepts only the known Yii2 account shape. Unknown factor and provider state needs operator review.
     *
     * @param Connection $db Read-only connection to the frozen source.
     *
     * @throws RuntimeException on unsupported columns, external identities, factor tables or orphaned rows.
     */
    private function requireSourceSchema(Connection $db): void
    {
        $identity = $db->getTableSchema('{{%identity}}');
        $profile = $db->getTableSchema('{{%profile}}');
        $account = $db->getTableSchema('{{%account}}');
        $columns = array_keys($account->columns ?? []);

        if (
            array_diff(self::ACCOUNT_COLUMNS, $columns) !== []
            || array_diff($columns, self::ACCOUNT_COLUMNS, self::METADATA) !== []
            || $account?->primaryKey !== ['id']
            || $identity?->primaryKey !== ['id']
            || !isset($identity->columns['auth_key'])
            || array_diff(array_keys($identity->columns), ['id', 'auth_key']) !== []
            || $profile?->primaryKey !== ['id']
            || array_diff(array_keys($profile->columns), ['id'], array_keys(Profile::FIELDS)) !== []
            || $db->getTableSchema('{{%token}}') === null
            || $db->getTableSchema('{{%social_account}}') === null
            || $db->getTableSchema('{{%totp}}') !== null
            || $db->getTableSchema('{{%account_factor}}') !== null
            || (new Query())->from('{{%social_account}}')->exists($db)
        ) {
            throw new RuntimeException('Use the supported Yii2 snapshot and resolve external identities or factors first.');
        }

        foreach (['identity' => 'account', 'account' => 'identity', 'profile' => 'account'] as $child => $parent) {
            if ((new Query())
                ->from(['c' => '{{%' . $child . '}}'])
                ->leftJoin(['p' => '{{%' . $parent . '}}'], '[[c.id]] = [[p.id]]')
                ->where(['p.id' => null])
                ->exists($db)
            ) {
                throw new RuntimeException('Resolve orphaned accounts, identities or profiles before import.');
            }
        }
    }

    /**
     * Accepts the complete PHP Argon2 hash format used by the previous registration service.
     *
     * @param mixed $hash Encoded password digest read from the snapshot.
     */
    private static function validHash(#[SensitiveParameter] mixed $hash): bool
    {
        return is_string($hash)
            && in_array(password_get_info($hash)['algoName'], ['argon2i', 'argon2id'], true)
            && preg_match('/\A\$argon2id?\$v=19\$m=\d+,t=\d+,p=\d+\$[A-Za-z0-9+\/]{22}\$[A-Za-z0-9+\/]{43}\z/', $hash) === 1;
    }

    /**
     * Requires an explicit timestamp so missing values cannot silently change the account status.
     *
     * @param mixed $value Source confirmation or blocking time, with zero denoting an unset status.
     */
    private static function validTimestamp(mixed $value): bool
    {
        return preg_match('/\A[0-9]{1,12}\z/', (string) $value) === 1;
    }
}
