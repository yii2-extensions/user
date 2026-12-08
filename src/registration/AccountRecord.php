<?php

declare(strict_types=1);

namespace yii2\extensions\user\registration;

use RuntimeException;

/**
 * Pending account linked to its newly generated identity.
 */
final class AccountRecord extends RegistrationRecord
{
    /**
     * An event veto is a storage failure. Only a database conflict can produce a duplicate receipt.
     */
    public function beforeSave($insert): bool
    {
        if (!parent::beforeSave($insert)) {
            throw new RuntimeException(
                'The pending account insert was cancelled.',
            );
        }

        return true;
    }

    public static function tableName(): string
    {
        return '{{%account}}';
    }
}
