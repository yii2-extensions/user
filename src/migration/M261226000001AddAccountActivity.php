<?php

declare(strict_types=1);

namespace yii2\extensions\user\migration;

use yii\db\Migration;
use yii2\extensions\user\registration\RegistrationCommand;

/**
 * Adds the registration and last sign-in times of an account, and the subject of an audit event.
 *
 * Existing rows keep `null`, which means that the value is unknown. Both directions refresh the table metadata of the
 * scoped account connection.
 */
final class M261226000001AddAccountActivity extends Migration
{
    /**
     * Drops the added columns and their data.
     */
    public function safeDown(): void
    {
        // Yii has no `dropColumn()` for SQLite. Every supported engine accepts this statement for a plain column.
        $this->execute(
            <<<SQL
            ALTER TABLE {{%account_event}} DROP COLUMN [[subject]]
            SQL,
        );
        $this->execute(
            <<<SQL
            ALTER TABLE {{%account}} DROP COLUMN [[last_login_at]]
            SQL,
        );
        $this->execute(
            <<<SQL
            ALTER TABLE {{%account}} DROP COLUMN [[registered_at]]
            SQL,
        );

        $this->refreshAccountSchema();
    }

    /**
     * Adds nullable columns without inventing values for existing rows.
     */
    public function safeUp(): void
    {
        $this->addColumn(
            '{{%account}}',
            'registered_at',
            $this->bigInteger(),
        );
        $this->addColumn(
            '{{%account}}',
            'last_login_at',
            $this->bigInteger(),
        );
        $this->addColumn(
            '{{%account_event}}',
            'subject',
            $this->string(255),
        );

        $this->refreshAccountSchema();
    }

    /**
     * Discards the cached table metadata of the scoped account connection.
     */
    private function refreshAccountSchema(): void
    {
        RegistrationCommand::connectionFor($this->db)
            ->getSchema()
            ->refresh();
    }
}
