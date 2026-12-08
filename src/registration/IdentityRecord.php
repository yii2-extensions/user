<?php

declare(strict_types=1);

namespace yii2\extensions\user\registration;

use RuntimeException;
use yii\db\Connection;

use function bin2hex;
use function is_int;
use function is_string;
use function preg_match;
use function random_bytes;

/**
 * Identity created for a pending account.
 */
final class IdentityRecord extends RegistrationRecord
{
    /**
     * Inserts a fresh authentication key and returns the identity assigned by SQLite.
     */
    public static function createIdentity(Connection $db): int|string
    {
        $identity = new self();

        if (!$identity->insertOn($db, ['auth_key' => bin2hex(random_bytes(16))])) {
            throw new RuntimeException(
                'Unable to insert an identity.',
            );
        }

        $id = $identity->getAttribute('id');

        if ((!is_int($id) && !is_string($id)) || preg_match('/\A[1-9][0-9]*\z/', (string) $id) !== 1) {
            throw new RuntimeException(
                'Unable to assign an identity to the new account.',
            );
        }

        return $id;
    }

    public static function tableName(): string
    {
        return '{{%identity}}';
    }
}
