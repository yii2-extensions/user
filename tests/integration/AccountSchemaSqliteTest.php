<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\integration;

use PHPUnit\Framework\Attributes\Group;
use yii\base\InvalidConfigException;
use yii\db\ConstraintFinderInterface;
use yii2\extensions\user\migration\{M261214000001CreateAccounts, M261226000001AddAccountActivity};
use yii2\extensions\user\storage\AccountStorage;
use yii2\extensions\user\tests\support\DatabaseTestCase;

use function ksort;
use function str_starts_with;

/**
 * Integration tests for the tables, columns, indexes and relationships that {@see M261214000001CreateAccounts} creates
 * and {@see M261226000001AddAccountActivity} completes.
 *
 * The cases read SQLite metadata on a private in-memory database whatever service the test DSN selects.
 */
#[Group('sqlite')]
final class AccountSchemaSqliteTest extends DatabaseTestCase
{
    /**
     * Declared type, nullability and default of every column, keyed by table and column.
     */
    private const array COLUMNS = [
        'identity' => [
            'id' => [
                'integer',
                false,
                null,
            ],
            'auth_key' => [
                'varchar(32)',
                false,
                null,
            ],
        ],
        'account' => [
            'id' => [
                'bigint',
                false,
                null,
            ],
            'username' => [
                'varchar(32)',
                false,
                null,
            ],
            'email' => [
                'varchar(254)',
                false,
                null,
            ],
            'password_hash' => [
                'varchar(255)',
                false,
                null,
            ],
            'confirmed_at' => [
                'bigint',
                false,
                0,
            ],
            'blocked_at' => [
                'bigint',
                false,
                0,
            ],
            'revision' => [
                'bigint',
                false,
                0,
            ],
            'factor_secret' => [
                'varchar(512)',
                true,
                null,
            ],
            'factor_step' => [
                'bigint',
                false,
                -1,
            ],
            'factor_enabled_at' => [
                'bigint',
                false,
                0,
            ],
            'registered_at' => [
                'bigint',
                true,
                null,
            ],
            'last_login_at' => [
                'bigint',
                true,
                null,
            ],
        ],
        'account_confirmation' => [
            'account_id' => [
                'bigint',
                false,
                null,
            ],
            'email' => [
                'varchar(254)',
                false,
                null,
            ],
            'digest' => [
                'varchar(64)',
                false,
                null,
            ],
            'issued_at' => [
                'bigint',
                false,
                null,
            ],
            'expires_at' => [
                'bigint',
                false,
                null,
            ],
        ],
        'account_link' => [
            'account_id' => [
                'bigint',
                false,
                null,
            ],
            'purpose' => [
                'varchar(16)',
                false,
                null,
            ],
            'email' => [
                'varchar(254)',
                false,
                null,
            ],
            'digest' => [
                'varchar(64)',
                false,
                null,
            ],
            'issued_at' => [
                'bigint',
                false,
                null,
            ],
            'expires_at' => [
                'bigint',
                false,
                null,
            ],
        ],
        'profile' => [
            'id' => [
                'bigint',
                false,
                null,
            ],
            'first_name' => [
                'varchar(255)',
                true,
                null,
            ],
            'last_name' => [
                'varchar(255)',
                true,
                null,
            ],
            'public_email' => [
                'varchar(254)',
                true,
                null,
            ],
            'location' => [
                'varchar(255)',
                true,
                null,
            ],
            'bio' => [
                'varchar(1000)',
                true,
                null,
            ],
            'timezone' => [
                'varchar(64)',
                true,
                null,
            ],
        ],
        'account_code' => [
            'digest' => [
                'varchar(64)',
                false,
                null,
            ],
            'account_id' => [
                'bigint',
                false,
                null,
            ],
        ],
        'account_attempt' => [
            'bucket' => [
                'varchar(64)',
                false,
                null,
            ],
            'attempts' => [
                'integer',
                false,
                null,
            ],
            'expires_at' => [
                'bigint',
                false,
                null,
            ],
        ],
        'account_event' => [
            'id' => [
                'varchar(32)',
                false,
                null,
            ],
            'account_id' => [
                'bigint',
                false,
                null,
            ],
            'actor_id' => [
                'bigint',
                false,
                null,
            ],
            'operation' => [
                'varchar(40)',
                false,
                null,
            ],
            'occurred_at' => [
                'bigint',
                false,
                null,
            ],
            'subject' => [
                'varchar(255)',
                true,
                null,
            ],
        ],
    ];

    /**
     * Columns and uniqueness of every named index, keyed by table and unprefixed index name.
     */
    private const array INDEXES = [
        'identity' => [],
        'account' => [
            'uq_account_mail' => [
                ['email'],
                true,
            ],
            'uq_account_name' => [
                ['username'],
                true,
            ],
        ],
        'account_confirmation' => [
            'uq_confirm_digest' => [
                ['digest'],
                true,
            ],
        ],
        'account_link' => [
            'uq_link_digest' => [
                ['digest'],
                true,
            ],
        ],
        'profile' => [],
        'account_code' => [
            'idx_code_owner' => [
                ['account_id'],
                false,
            ],
        ],
        'account_attempt' => [
            'idx_attempt_expiry' => [
                ['expires_at'],
                false,
            ],
        ],
        'account_event' => [
            'idx_event_owner' => [
                [
                    'account_id',
                    'occurred_at',
                ],
                false,
            ],
        ],
    ];

    /**
     * Primary key columns of every table.
     */
    private const array KEYS = [
        'identity' => ['id'],
        'account' => ['id'],
        'account_confirmation' => ['account_id'],
        'account_link' => [
            'account_id',
            'purpose',
        ],
        'profile' => ['id'],
        'account_code' => ['digest'],
        'account_attempt' => ['bucket'],
        'account_event' => ['id'],
    ];

    public function testCascadeEveryDependentTableFromItsOwner(): void
    {
        $storage = new AccountStorage($this->db);

        $owners = [
            [
                '{{%account}}',
                'id',
                '{{%identity}}',
            ],
            [
                '{{%account_confirmation}}',
                'account_id',
                '{{%account}}',
            ],
            [
                '{{%account_link}}',
                'account_id',
                '{{%account}}',
            ],
            [
                '{{%profile}}',
                'id',
                '{{%account}}',
            ],
            [
                '{{%account_code}}',
                'account_id',
                '{{%account}}',
            ],
        ];

        foreach ($owners as [$table, $column, $parent]) {
            self::assertTrue(
                $storage->hasOwner($table, $column, $parent),
                "Deleting from '$parent' must remove the dependent rows of '$table'.",
            );
        }
    }

    public function testCreateEveryColumnWithItsDeclaredTypeNullabilityAndDefault(): void
    {
        foreach (self::COLUMNS as $name => $expected) {
            $table = $this
                ->db
                ->getTableSchema('{{%' . $name . '}}', true);

            self::assertNotNull(
                $table,
                "The '$name' table must exist.",
            );

            $columns = [];

            foreach ($table->columns as $column) {
                $columns[$column->name] = [$column->dbType, $column->allowNull, $column->defaultValue];
            }

            self::assertSame(
                $expected,
                $columns,
                "The '$name' columns must match the declared schema.",
            );
            self::assertSame(
                self::KEYS[$name],
                $table->primaryKey,
                "The '$name' primary key must match the declared schema.",
            );
        }
    }

    public function testCreateTheUniqueAndLookupIndexes(): void
    {
        $schema = $this
            ->db
            ->getSchema();

        self::assertInstanceOf(
            ConstraintFinderInterface::class,
            $schema,
            'The SQLite schema must expose index metadata.',
        );

        $prefix = $this->db->tablePrefix;

        foreach (self::INDEXES as $name => $expected) {
            $indexes = [];

            foreach ($schema->getTableIndexes($prefix . $name, true) as $index) {
                $label = (string) $index->name;

                // SQLite reports the primary key as an automatic index or without a name.
                if (!$index->isPrimary && str_starts_with($label, $prefix)) {
                    $indexes[substr($label, strlen($prefix))] = [$index->columnNames, $index->isUnique];
                }
            }

            ksort($indexes);

            self::assertSame(
                $expected,
                $indexes,
                "The '$name' indexes must match the declared schema.",
            );
        }
    }

    public function testRecognizeOnlyAnUnconditionalSingleColumnUniqueIndex(): void
    {
        $this
            ->db
            ->createCommand(
                'CREATE UNIQUE INDEX {{%uq_fixture_partial}} ON {{%account}} ([[revision]]) WHERE [[revision]] > 0',
            )
            ->execute();

        $storage = new AccountStorage($this->db);

        $unique = [
            [
                '{{%account}}',
                'username',
            ],
            [
                '{{%account}}',
                'email',
            ],
            [
                '{{%account_confirmation}}',
                'digest',
            ],
            [
                '{{%account_link}}',
                'digest',
            ],
            [
                '{{%account_code}}',
                'digest',
            ],
        ];

        foreach ($unique as [$table, $column]) {
            self::assertTrue(
                $storage->unique($table, $column),
                "The '$column' column of '$table' must be recognized as unique.",
            );
        }

        self::assertFalse(
            $storage->unique('{{%account_code}}', 'account_id'),
            'A lookup index must not count as a unique constraint.',
        );
        self::assertFalse(
            $storage->unique('{{%account_link}}', 'account_id'),
            'One column of a composite key must not count as unique by itself.',
        );
        self::assertFalse(
            $storage->unique('{{%account}}', 'password_hash'),
            'A column without an index must not count as unique.',
        );
        self::assertFalse(
            $storage->unique('{{%account}}', 'revision'),
            'A partial unique index must not count as a global constraint.',
        );
    }

    public function testThrowInvalidConfigExceptionForATableCreatedBehindTheMetadataCache(): void
    {
        $this->removeSchema();

        $migration = new M261214000001CreateAccounts(['db' => $this->db, 'compact' => true]);

        $name = $this->db->tablePrefix . 'account_event';

        self::assertNull(
            $this->db->getTableSchema('{{%account_event}}'),
            'The fixture must cache the table as missing.',
        );

        $this
            ->db
            ->getMasterPdo()
            ->exec("CREATE TABLE \"$name\" (id INTEGER PRIMARY KEY)");

        try {
            $migration->safeUp();

            self::fail(
                'A table created behind the metadata cache must stop the installation.',
            );
        } catch (InvalidConfigException $failure) {
            self::assertSame(
                'Install the account tables under an unused table prefix.',
                $failure->getMessage(),
                'The failure must name the occupied prefix as its cause.',
            );
            self::assertNull(
                $this->db->getTableSchema('{{%identity}}', true),
                'A refused installation must create no tables.',
            );
        } finally {
            $this
                ->db
                ->getMasterPdo()
                ->exec("DROP TABLE \"$name\"");
        }
    }

    /**
     * Forces private in-memory SQLite storage.
     *
     * @return array{dsn: string} Connection options without the table prefix.
     */
    protected function connection(): array
    {
        return ['dsn' => 'sqlite::memory:'];
    }
}
