<?php

declare(strict_types=1);

namespace yii2\extensions\user\registration;

use SensitiveParameter;
use yii\db\sqlite\Command;

/**
 * Keeps bound registration values out of Yii's SQL logs, profile tokens and database error messages.
 */
final class RegistrationCommand extends Command
{
    public function getRawSql(): string
    {
        return (string) $this->getSql();
    }

    public function insert($table, #[SensitiveParameter] $columns): static
    {
        $params = [];
        $sql = $this->db->getQueryBuilder()->insert($table, $columns, $params);

        if ($table === AccountRecord::tableName()) {
            $sql = <<<SQL
            {$sql}
            ON CONFLICT (username) DO NOTHING
            ON CONFLICT (email) DO NOTHING
            SQL;
        }

        return $this->setSql($sql)->bindValues($params);
    }
}
