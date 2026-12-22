<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\support;

use RuntimeException;
use SensitiveParameter;
use yii\db\{Connection, Query};
use yii2\extensions\user\session\AccountIdentity;

/**
 * Stores confirmed synthetic accounts directly, with a low-cost Argon2id hash that keeps staff fixtures fast.
 */
final class StaffAccounts
{
    /**
     * Inserts an active account under the next free ID and returns its identity.
     *
     * @param Connection $db Test database with the account schema installed.
     * @param string $name Username and local part of the synthetic mailbox.
     * @param string $password Synthetic password the account accepts.
     *
     * @throws RuntimeException if the stored account does not resolve to an active identity.
     */
    public static function enroll(Connection $db, string $name, #[SensitiveParameter] string $password): AccountIdentity
    {
        $id = (int) (new Query())->from('{{%identity}}')->count('*', $db) + 1;

        $db
            ->createCommand()
            ->insert('{{%identity}}', ['id' => $id, 'auth_key' => bin2hex(random_bytes(16))])
            ->execute();
        $db
            ->createCommand()
            ->insert(
                '{{%account}}',
                [
                    'id' => $id,
                    'username' => $name,
                    'email' => $name . '@example.test',
                    'password_hash' => password_hash(
                        $password,
                        PASSWORD_ARGON2ID,
                        ['memory_cost' => 1024, 'time_cost' => 1, 'threads' => 1],
                    ),
                    'confirmed_at' => time(),
                ],
            )
            ->execute();

        return AccountIdentity::load($db, $id) ?? throw new RuntimeException('The staff fixture must be active.');
    }
}
