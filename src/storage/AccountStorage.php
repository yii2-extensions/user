<?php

declare(strict_types=1);

namespace yii2\extensions\user\storage;

use PDO;
use PDOException;
use RuntimeException;
use SensitiveParameter;
use Throwable;
use yii\base\InvalidConfigException;
use yii\db\{Connection, ConstraintFinderInterface, Exception, Query};
use yii2\extensions\user\registration\{AccountRecord, RegistrationCommand, RegistrationRecord};

use function in_array;

/**
 * Scopes account records to the host's writer and coordinates commit, rollback and SQL redaction.
 */
final readonly class AccountStorage
{
    /**
     * Isolated Yii commands sharing the transaction of the host's master connection.
     */
    public Connection $db;

    /**
     * Checks the driver, transaction boundary, SQLite foreign key enforcement and schema version before writing.
     *
     * @param Connection $host Yii connection that owns the transaction.
     * @param bool $joining Whether initial confirmation is joining a registration already in progress.
     *
     * @throws InvalidConfigException if the host cannot provide a supported writer or transaction boundary.
     */
    public function __construct(private Connection $host, bool $joining = false)
    {
        if (!in_array($host->getDriverName(), ['mysql', 'pgsql', 'sqlite', 'sqlsrv', 'oci'], true)) {
            throw new InvalidConfigException(
                'Unsupported account storage driver.',
            );
        }

        $this->db = RegistrationCommand::connectionFor($host);
        $writer = $this->db->getMasterPdo();

        if (
            $writer->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION
            || ($host->getTransaction() !== null) !== $joining
            || $writer->inTransaction() !== $joining
        ) {
            throw new InvalidConfigException(
                'Configure exception mode and let the account service own its transaction.',
            );
        }

        if (
            $host->getDriverName() === 'sqlite'
            && (int) (new Query())->select('foreign_keys')->from('pragma_foreign_keys')->scalar($this->db) !== 1
        ) {
            throw new InvalidConfigException(
                'Enable SQLite foreign keys on each account connection.',
            );
        }

        // Warms the metadata before the first write in a deferred SQLite transaction.
        if (!$this->isMigrated()) {
            // A long-running worker may remember the columns from before the migration.
            $this->db->getSchema()->refresh();

            if (!$this->isMigrated()) {
                throw new InvalidConfigException(
                    'Run the pending account migrations.',
                );
            }
        }
    }

    /**
     * Checks the single-column relationship required for account ownership.
     *
     * @param string $table Referencing table.
     * @param string $column Referencing column.
     * @param string $parent Referenced table with an id primary key.
     * @param bool $cascade Whether deleting the parent must remove the dependent row.
     */
    public function hasOwner(string $table, string $column, string $parent, bool $cascade = true): bool
    {
        $schema = $this->db->getSchema();

        if (!$schema instanceof ConstraintFinderInterface) {
            return false;
        }

        foreach ($schema->getTableForeignKeys($schema->getRawTableName($table)) as $constraint) {
            if (
                $constraint->columnNames === [$column]
                && $constraint->foreignTableName === $schema->getRawTableName($parent)
                && $constraint->foreignColumnNames === ['id']
                && (!$cascade || $constraint->onDelete === 'CASCADE')
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Rolls back on an exception or a literal `false` result. Other return values commit the operation.
     *
     * @template T
     *
     * @param callable(): T $operation Operation using the scoped ActiveRecord connection.
     *
     * @throws RuntimeException if a database failure must be reported without its statement or parameters.
     * @throws InvalidConfigException if the caller already owns a transaction.
     * @throws Throwable if the operation raises a non-database error.
     *
     * @return T Result once the transaction is closed.
     */
    public function transaction(#[SensitiveParameter] callable $operation): mixed
    {
        if ($this->host->getTransaction() !== null) {
            throw new InvalidConfigException('The account service requires its own transaction.');
        }

        $transaction = $this->host->beginTransaction();

        try {
            $result = RegistrationRecord::withConnection($this->db, $operation);

            if ($result === false) {
                $transaction->rollBack();
            } else {
                $transaction->commit();
            }

            return $result;
        } catch (Throwable $failure) {
            if ($transaction->getIsActive()) {
                $transaction->rollBack();
            } elseif ($this->db->getMasterPdo()->inTransaction()) {
                // Yii clears its transaction level before SQLite checks deferred constraints at COMMIT.
                $this->db->getMasterPdo()->rollBack();
            }

            if ($failure instanceof Exception || $failure instanceof PDOException) {
                throw new RuntimeException(
                    'Unable to store the account change.',
                );
            }

            throw $failure;
        }
    }

    /**
     * Requires a global single-column unique constraint, including a separately created index.
     *
     * @param string $table Table name, including any Yii prefix placeholder.
     * @param string $column Column that must be unique by itself.
     */
    public function unique(string $table, string $column): bool
    {
        $schema = $this->db->getSchema();
        $table = $schema->getRawTableName($table);

        if ($this->db->getDriverName() === 'sqlite') {
            // SQLite's portable index metadata omits the partial-index flag.
            return (new Query())
                ->from(['idx' => 'pragma_index_list(:table)'])
                ->innerJoin(['info' => 'pragma_index_info([[idx]].[[name]])'])
                ->where(
                    [
                        'idx.unique' => 1,
                        'idx.partial' => 0,
                    ],
                )
                ->groupBy('idx.name')
                ->having('COUNT(*) = 1 AND MAX([[info]].[[name]]) = :column', [':column' => $column])
                ->addParams([':table' => $table])
                ->exists($this->db);
        }

        if ($schema instanceof ConstraintFinderInterface) {
            foreach ($schema->getTableIndexes($table) as $index) {
                if (
                    $index->isUnique && $index->columnNames === [$column]
                    && !$this->conditional($table, (string) $index->name)
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Detects a PostgreSQL partial index or a SQL Server filtered index, which Yii reports as an ordinary unique index.
     *
     * @param string $table Raw table name that owns the index.
     * @param string $index Index name reported by the schema.
     *
     * @return bool Whether the index covers only the rows matching a predicate. Always `false` on other drivers.
     */
    private function conditional(string $table, string $index): bool
    {
        $owner = $this->db->getSchema()->getTableSchema($table);

        $sql = match ($this->db->getDriverName()) {
            'pgsql' => <<<SQL
                SELECT 1
                FROM pg_index i
                JOIN pg_class c ON c.oid = i.indexrelid
                JOIN pg_class t ON t.oid = i.indrelid
                JOIN pg_namespace n ON n.oid = t.relnamespace
                WHERE c.relname = :index AND t.relname = :table AND n.nspname = :schema AND i.indpred IS NOT NULL
                SQL,
            'sqlsrv' => <<<SQL
                SELECT 1
                FROM sys.indexes i
                JOIN sys.objects t ON t.object_id = i.object_id
                WHERE i.name = :index AND t.name = :table AND SCHEMA_NAME(t.schema_id) = :schema AND i.has_filter = 1
                SQL,
            default => null,
        };

        if ($sql === null || $owner === null) {
            return false;
        }

        $params = [
            ':index' => $index,
            ':table' => $owner->name,
            ':schema' => $owner->schemaName,
        ];

        return $this
            ->db
            ->createCommand($sql, $params)
            ->queryScalar() !== false;
    }

    /**
     * Checks for the column that the latest account migration adds.
     *
     * @phpstan-impure
     */
    private function isMigrated(): bool
    {
        return $this->db->getTableSchema(AccountRecord::tableName())?->getColumn('last_login_at') !== null;
    }
}
