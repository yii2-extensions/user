<?php

declare(strict_types=1);

namespace yii2\extensions\user\storage;

use yii\db\Connection;
use yii\rbac\{DbManager, ManagerInterface, PhpManager};
use yii2\extensions\user\registration\RegistrationRecord;

use function hash;

/**
 * Coordinates the writers of the host's role assignments through the account database.
 *
 * {@see PhpManager} writes all assignments back at once, so its changes take turns on one row of the attempt table.
 * {@see DbManager} inserts or deletes the single row of an assignment and needs no turn.
 */
final class RoleStore extends RegistrationRecord
{
    /**
     * Expiry that no purge of {@see Attempt} reaches.
     */
    private const int NEVER = 99_999_999_999;

    /**
     * Discards the grants that the manager read earlier in the request.
     *
     * @param ManagerInterface|null $auth Host's authorization manager.
     */
    public static function forget(ManagerInterface|null $auth): void
    {
        if ($auth instanceof PhpManager) {
            $auth->init();
        } elseif ($auth instanceof DbManager) {
            $auth->invalidateCache();
        }
    }

    /**
     * Holds the turn until the current transaction ends. Take it before any account lock.
     *
     * @param ManagerInterface $auth Host's authorization manager, passed to {@see prepare()} before.
     *
     * @return bool Whether the change may proceed.
     */
    public static function lock(ManagerInterface $auth): bool
    {
        return !$auth instanceof PhpManager
            || self::updateAllCounters(['attempts' => 1], ['bucket' => self::bucket()]) === 1;
    }

    /**
     * Creates the row that {@see lock()} holds, in a transaction of its own.
     *
     * @param Connection $db Application writer.
     * @param ManagerInterface $auth Host's authorization manager.
     */
    public static function prepare(Connection $db, ManagerInterface $auth): void
    {
        if (!$auth instanceof PhpManager) {
            return;
        }

        $storage = new AccountStorage($db);

        // Yii reads the unique indexes to build the statement, before SQLite starts to write.
        $command = $storage
            ->db
            ->createCommand()
            ->upsert(
                self::tableName(),
                [
                    'bucket' => self::bucket(),
                    'attempts' => 0,
                    'expires_at' => self::NEVER,
                ],
                false,
            );

        $storage->transaction(static fn(): int => $command->execute());
    }

    /**
     * Returns the attempt table, which every process of the application shares.
     */
    public static function tableName(): string
    {
        return Attempt::tableName();
    }

    /**
     * Names the shared row.
     */
    private static function bucket(): string
    {
        return hash('sha256', 'yii-user:role-assignments');
    }
}
