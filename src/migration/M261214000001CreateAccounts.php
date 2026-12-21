<?php

declare(strict_types=1);

namespace yii2\extensions\user\migration;

use yii\base\InvalidConfigException;
use yii\db\{ColumnSchemaBuilder, Migration, Query};
use yii2\extensions\user\registration\RegistrationCommand;

use function array_reverse;
use function in_array;

/**
 * Creates a fresh account schema under the host's table prefix.
 *
 * Both directions refresh the table metadata of the scoped account connection, so account operations that ran earlier
 * on the same open connection see the new tables.
 */
final class M261214000001CreateAccounts extends Migration
{
    private const array TABLES = [
        'identity', 'account', 'account_confirmation', 'account_link', 'profile', 'account_code', 'account_attempt',
        'account_event',
    ];

    /**
     * Drops only tables installed by this migration, in reverse dependency order.
     */
    public function safeDown(): void
    {
        foreach (array_reverse(self::TABLES) as $name) {
            $this->dropTable('{{%' . $name . '}}');
        }

        $this->refreshAccountSchema();
    }

    /**
     * Checks all target names before creating any objects, including on engines with implicit DDL commits.
     *
     * @throws InvalidConfigException if the target is in use or cannot enforce the required relationships.
     */
    public function safeUp(): void
    {
        $driver = $this->db->getDriverName();

        if (!in_array($driver, ['sqlite', 'mysql', 'pgsql', 'sqlsrv', 'oci'], true)) {
            throw new InvalidConfigException('The configured driver cannot install the account schema.');
        }

        if (
            $driver === 'sqlite'
            && (int) (new Query())->select('foreign_keys')->from('pragma_foreign_keys')->scalar($this->db) !== 1
        ) {
            throw new InvalidConfigException('Enable SQLite foreign keys on the connection before migrating.');
        }

        foreach (self::TABLES as $name) {
            if ($this->db->getTableSchema('{{%' . $name . '}}', true) !== null) {
                throw new InvalidConfigException('Install the account tables under an unused table prefix.');
            }
        }

        $options = $driver === 'mysql' ? 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : null;

        $this->createTable(
            '{{%identity}}',
            [
                'id' => match ($driver) {
                    'sqlite' => $this->primaryKey(),
                    'oci' => $this->bigPrimaryKey(),
                    default => $this->key(),
                },
                'auth_key' => $this->string(32)->notNull(),
            ],
            $options,
        );

        $this->createTable(
            '{{%account}}',
            [
                'id' => $this->key(),
                'username' => $this->identifier(32),
                'email' => $this->identifier(254),
                'password_hash' => $this->string(255)->notNull(),
                'confirmed_at' => $this->bigInteger()->notNull()->defaultValue(0),
                'blocked_at' => $this->bigInteger()->notNull()->defaultValue(0),
                'revision' => $this->bigInteger()->notNull()->defaultValue(0),
                'factor_secret' => $this->string(512),
                'factor_step' => $this->bigInteger()->notNull()->defaultValue(-1),
                'factor_enabled_at' => $this->bigInteger()->notNull()->defaultValue(0),
                'FOREIGN KEY ([[id]]) REFERENCES {{%identity}} ([[id]]) ON DELETE CASCADE',
            ],
            $options,
        );

        $this->createIndex('{{%uq_account_name}}', '{{%account}}', 'username', true);
        $this->createIndex('{{%uq_account_mail}}', '{{%account}}', 'email', true);

        $this->createTable(
            '{{%account_confirmation}}',
            [
                'account_id' => $this->key(),
                'email' => $this->identifier(254),
                'digest' => $this->string(64)->notNull(),
                'issued_at' => $this->bigInteger()->notNull(),
                'expires_at' => $this->bigInteger()->notNull(),
                'FOREIGN KEY ([[account_id]]) REFERENCES {{%account}} ([[id]]) ON DELETE CASCADE',
            ],
            $options,
        );

        $this->createIndex('{{%uq_confirm_digest}}', '{{%account_confirmation}}', 'digest', true);

        $this->createTable(
            '{{%account_link}}',
            [
                'account_id' => $this->bigInteger()->notNull(),
                'purpose' => $this->string(16)->notNull(),
                'email' => $this->identifier(254),
                'digest' => $this->string(64)->notNull(),
                'issued_at' => $this->bigInteger()->notNull(),
                'expires_at' => $this->bigInteger()->notNull(),
                'PRIMARY KEY ([[account_id]], [[purpose]])',
                'FOREIGN KEY ([[account_id]]) REFERENCES {{%account}} ([[id]]) ON DELETE CASCADE',
            ],
            $options,
        );

        $this->createIndex('{{%uq_link_digest}}', '{{%account_link}}', 'digest', true);

        $this->createTable(
            '{{%profile}}',
            [
                'id' => $this->key(),
                'first_name' => $this->string(255),
                'last_name' => $this->string(255),
                'public_email' => $this->string(254),
                'location' => $this->string(255),
                'bio' => $this->string(1000),
                'timezone' => $this->string(64),
                'FOREIGN KEY ([[id]]) REFERENCES {{%account}} ([[id]]) ON DELETE CASCADE',
            ],
            $options,
        );

        $this->createTable(
            '{{%account_code}}',
            [
                'digest' => $this->string(64)->notNull()->append('PRIMARY KEY'),
                'account_id' => $this->bigInteger()->notNull(),
                'FOREIGN KEY ([[account_id]]) REFERENCES {{%account}} ([[id]]) ON DELETE CASCADE',
            ],
            $options,
        );

        $this->createIndex('{{%idx_code_owner}}', '{{%account_code}}', 'account_id');

        $this->createTable(
            '{{%account_attempt}}',
            [
                'bucket' => $this->string(64)->notNull()->append('PRIMARY KEY'),
                'attempts' => $this->integer()->notNull(),
                'expires_at' => $this->bigInteger()->notNull(),
            ],
            $options,
        );

        $this->createIndex('{{%idx_attempt_expiry}}', '{{%account_attempt}}', 'expires_at');

        $this->createTable(
            '{{%account_event}}',
            [
                'id' => $this->string(32)->notNull()->append('PRIMARY KEY'),
                'account_id' => $this->bigInteger()->notNull(),
                'actor_id' => $this->bigInteger()->notNull(),
                'operation' => $this->string(40)->notNull(),
                'occurred_at' => $this->bigInteger()->notNull(),
            ],
            $options,
        );

        $this->createIndex('{{%idx_event_owner}}', '{{%account_event}}', ['account_id', 'occurred_at']);

        $this->refreshAccountSchema();
    }

    /**
     * Keeps canonical logins and mailboxes case-sensitive on SQL Server as well as MySQL.
     *
     * @param int $length Maximum number of characters accepted for the canonical value.
     */
    private function identifier(int $length): ColumnSchemaBuilder
    {
        $column = $this->string($length);

        if ($this->db->getDriverName() === 'sqlsrv') {
            return $column->append('COLLATE Latin1_General_100_BIN2 NOT NULL');
        }

        return $column->notNull();
    }

    /**
     * Uses explicit keys so that adoption can preserve existing IDs without reseeding a shared generator.
     */
    private function key(): ColumnSchemaBuilder
    {
        return $this->bigInteger()->notNull()->append('PRIMARY KEY');
    }

    /**
     * Discards the cached table metadata, including missing-table lookups, of the scoped account connection.
     */
    private function refreshAccountSchema(): void
    {
        RegistrationCommand::connectionFor($this->db)->getSchema()->refresh();
    }
}
