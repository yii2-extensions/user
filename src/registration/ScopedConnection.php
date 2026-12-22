<?php

declare(strict_types=1);

namespace yii2\extensions\user\registration;

use yii\db\Connection;

/**
 * Owns one scoped account connection and releases its PDO as soon as the host connection discards its schema.
 *
 * A Yii connection and its schema reference each other, so without this owner the shared PDO would stay open until
 * the cycle collector runs.
 */
final readonly class ScopedConnection
{
    /**
     * @param Connection $connection Scoped connection that shares the host's master PDO.
     */
    public function __construct(public Connection $connection) {}

    /**
     * Drops the scoped connection's reference to the shared PDO and its schema.
     */
    public function __destruct()
    {
        $this->connection->close();
    }
}
