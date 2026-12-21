<?php

declare(strict_types=1);

namespace yii2\extensions\user\storage;

use SensitiveParameter;
use yii\db\Connection;
use yii2\extensions\user\registration\RegistrationRecord;

use function hash;
use function random_int;
use function time;

/**
 * Charges a persistent, bounded attempt window independently of any subsequent credential transaction.
 */
final class Attempt extends RegistrationRecord
{
    /**
     * Odds of removing expired counters inside a {@see take()} transaction: one call in `$purgeOdds` purges, `1`
     * purges on every call and `0` disables it. A purge is part of the take transaction and is undone when the window
     * is exhausted.
     */
    public static int $purgeOdds = 100;

    /**
     * Removes expired counters. Hosts can call this method during scheduled database maintenance.
     *
     * @param Connection $db Account database connection for the current application.
     *
     * @return int Number of expired counters removed.
     */
    public static function purge(Connection $db): int
    {
        return (new AccountStorage($db))->transaction(static fn(): int => self::deleteAll(['<=', 'expires_at', time()]));
    }

    /**
     * Returns the attempt table shared across web workers.
     */
    public static function tableName(): string
    {
        return '{{%account_attempt}}';
    }

    /**
     * Charges one attempt only when the current window has capacity, occasionally removing expired counters.
     *
     * @param Connection $db Application writer.
     * @param string $scope Operation and canonical subject. Only its digest is persisted.
     * @param int $limit Maximum number of attempts during the window.
     * @param int $seconds Window size from the first request.
     */
    public static function take(
        Connection $db,
        #[SensitiveParameter]
        string $scope,
        int $limit = 5,
        int $seconds = 300,
    ): bool {
        $bucket = hash('sha256', 'yii-user:' . $scope);
        $storage = new AccountStorage($db);
        $key = ['bucket' => $bucket];
        $now = time();
        $purge = self::$purgeOdds > 0 && random_int(1, self::$purgeOdds) === 1;

        // Yii inspects unique indexes to build the upsert. Finish those reads before SQLite starts a deferred write.
        $initialize = $storage->db->createCommand()->upsert(
            self::tableName(),
            [...$key, 'attempts' => 0, 'expires_at' => $now + $seconds],
            false,
        );

        return $storage->transaction(static function () use ($initialize, $key, $limit, $now, $purge, $seconds): bool {
            $available = ['and', $key, ['>', 'expires_at', $now], ['<', 'attempts', $limit]];

            if ($purge) {
                self::deleteAll(['<=', 'expires_at', $now]);
            }

            $initialize->execute();
            self::updateAll(
                ['attempts' => 0, 'expires_at' => $now + $seconds],
                ['and', $key, ['<=', 'expires_at', $now]],
            );

            return self::updateAllCounters(['attempts' => 1], $available) === 1;
        });
    }
}
