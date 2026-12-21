<?php

declare(strict_types=1);

namespace yii2\extensions\user\link;

use yii2\extensions\user\registration\RegistrationRecord;

/**
 * One outstanding digest for an account and a single purpose.
 */
final class LinkRecord extends RegistrationRecord
{
    /**
     * Returns the table for password recovery and address verification.
     */
    public static function tableName(): string
    {
        return '{{%account_link}}';
    }
}
