<?php

declare(strict_types=1);

namespace yii2\extensions\user\registration;

use PDO;
use SensitiveParameter;
use WeakMap;
use yii\db\{Connection, Query, Schema};
use yii\db\sqlite\Command;
use yii2\extensions\user\storage\AccountCommand;

/**
 * Keeps bound registration values out of Yii's SQL logs, profile tokens and database error messages.
 */
final class RegistrationCommand extends Command
{
    /**
     * @var WeakMap<Schema, ScopedConnection>|null Scoped connections keyed by the schema of the host connection they
     * share.
     */
    private static WeakMap|null $scoped = null;

    /**
     * Returns the private connection that shares the host's master PDO and redacts bound values in SQL diagnostics.
     *
     * The connection is created once per open host connection and reused while the host keeps the same master PDO, so
     * its in-memory table metadata survives between account operations. Closing the host releases it; it is rebuilt
     * after the host reconnects. The host's schema cache component is never used.
     *
     * @param Connection $db Host connection that owns the writer and its transaction.
     */
    public static function connectionFor(Connection $db): Connection
    {
        $pdo = $db->getMasterPdo();

        // Yii discards the host schema on close(), which releases the entry; its owner then closes the scoped
        // connection, so the shared PDO does not wait for the cycle collector.
        $schema = $db->getSchema();

        self::$scoped ??= new WeakMap();

        $scoped = (self::$scoped[$schema] ?? null)?->connection;

        if ($scoped === null || $scoped->pdo !== $pdo || $scoped->tablePrefix !== $db->tablePrefix) {
            $scoped = self::scope($db, $pdo, $schema);
            self::$scoped[$schema] = new ScopedConnection($scoped);
        }

        $scoped->enableLogging = $db->enableLogging;
        $scoped->enableProfiling = $db->enableProfiling;

        return $scoped;
    }

    /**
     * Returns SQL with the original placeholders, including when logging is disabled.
     */
    public function getRawSql(): string
    {
        return (string) $this->getSql();
    }

    /**
     * Uses Yii's SQLite conflict handling. Registration checks the conflicting identifiers after rollback.
     *
     * @param string $table Destination table.
     * @param array<mixed>|Query $columns Bound attributes or a query providing the values.
     */
    public function insert($table, #[SensitiveParameter] $columns): static
    {
        return $table === AccountRecord::tableName()
            ? $this->upsert($table, $columns, false)
            : parent::insert($table, $columns);
    }

    /**
     * Creates the scoped connection for the host's current master PDO.
     *
     * @param Connection $db Host connection that owns the writer and its transaction.
     * @param PDO $pdo Master PDO instance of the host connection.
     * @param Schema $schema Schema of the host connection, supplying the driver schema class and default schema.
     */
    private static function scope(Connection $db, PDO $pdo, Schema $schema): Connection
    {
        $driver = $db->getDriverName();

        return new Connection(
            [
                'pdo' => $pdo,
                'tablePrefix' => $db->tablePrefix,
                'driverName' => $driver,
                'schemaMap' => [
                    $driver ?? '' => [
                        'class' => $schema::class,
                        'defaultSchema' => $schema->defaultSchema,
                    ],
                ],
                'commandMap' => [
                    'sqlite' => self::class,
                    'mysql' => AccountCommand::class,
                    'pgsql' => AccountCommand::class,
                    'sqlsrv' => AccountCommand::class,
                    'oci' => AccountCommand::class,
                ],
                'schemaCache' => false,
            ],
        );
    }
}
