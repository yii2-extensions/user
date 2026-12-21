<?php

declare(strict_types=1);

namespace yii2\extensions\user\storage;

use yii\db\Command;

/**
 * Preserves parameter markers in account SQL used for logging, profiling and database exceptions.
 */
final class AccountCommand extends Command
{
    /**
     * Returns the SQL template without expanding credential parameters.
     */
    public function getRawSql(): string
    {
        return (string) $this->getSql();
    }
}
