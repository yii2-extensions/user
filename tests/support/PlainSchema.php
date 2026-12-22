<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\support;

use yii\db\{Schema, TableSchema};
use yii\db\sqlite\Schema as SqliteSchema;

/**
 * Reads SQLite table metadata without exposing constraint metadata, as a host-mapped schema class could.
 */
final class PlainSchema extends Schema
{
    /**
     * Loads the columns through Yii's SQLite schema.
     *
     * @param string $name Table name.
     *
     * @return TableSchema|null Table metadata, or `null` if the table does not exist.
     */
    protected function loadTableSchema($name): TableSchema|null
    {
        return (new SqliteSchema(['db' => $this->db]))->getTableSchema($name);
    }
}
