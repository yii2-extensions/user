<?php

declare(strict_types=1);

namespace yii2\extensions\user\registration;

use RuntimeException;
use yii\db\Connection;
use yii2\extensions\user\link\LinkRecord;

use function bin2hex;
use function in_array;
use function is_int;
use function is_string;
use function preg_match;
use function random_bytes;
use function random_int;

/**
 * Identity created for a pending account.
 */
final class IdentityRecord extends RegistrationRecord
{
    /**
     * Inserts a fresh authentication key and returns the new account ID.
     *
     * @param Connection $db Account database connection for the current application.
     *
     * @throws RuntimeException if the identity cannot be saved or assigned an ID.
     *
     * @return int|string Positive primary key to reuse for the account and its dependent rows.
     */
    public static function createIdentity(Connection $db): int|string
    {
        $identity = new self();

        $values = ['auth_key' => bin2hex(random_bytes(16))];

        // SQLite and Oracle return the generated primary key to ActiveRecord.
        if (!in_array($db->getDriverName(), ['sqlite', 'oci'], true)) {
            $values['id'] = random_int(1, 9_007_199_254_740_991);
        }

        if (!$identity->insertOn($db, $values)) {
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

    /**
     * Invalidates sessions, pending challenges and outstanding account links under the account lock.
     *
     * @param int|string $id Account ID on the current writer.
     *
     * @throws RuntimeException if the current session key cannot be replaced.
     */
    public static function revoke(int|string $id): void
    {
        if (self::updateAll(['auth_key' => bin2hex(random_bytes(16))], ['id' => $id]) !== 1) {
            throw new RuntimeException('Unable to rotate the account key.');
        }

        LinkRecord::deleteAll(['account_id' => $id]);
    }

    /**
     * Returns the shared session identity table.
     */
    public static function tableName(): string
    {
        return '{{%identity}}';
    }
}
