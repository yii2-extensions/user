<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\support;

use RuntimeException;
use Yii;
use yii\db\{Connection, Migration};
use yii\rbac\DbManager;

use function array_reverse;
use function basename;
use function glob;
use function is_subclass_of;

/**
 * Installs and removes the tables of {@see DbManager} with the migrations that Yii ships.
 */
final class RbacTables
{
    /**
     * Creates the tables under the prefix of the connection. The application must provide the same manager.
     *
     * @param Connection $db Test database.
     */
    public static function install(Connection $db): void
    {
        foreach (self::migrations($db) as $migration) {
            if ($migration->up() === false) {
                throw new RuntimeException(
                    'The RBAC tables must install.',
                );
            }
        }
    }

    /**
     * Drops the tables in reverse order.
     *
     * @param Connection $db Test database.
     */
    public static function remove(Connection $db): void
    {
        foreach (array_reverse(self::migrations($db)) as $migration) {
            if ($migration->down() === false) {
                throw new RuntimeException(
                    'The RBAC tables must be removed.',
                );
            }
        }
    }

    /**
     * Loads the migration classes, which have no namespace.
     *
     * @param Connection $db Test database.
     *
     * @throws RuntimeException if Yii does not ship the migrations.
     *
     * @return list<Migration> Migrations in order.
     */
    private static function migrations(Connection $db): array
    {
        $migrations = [];
        $files = glob(Yii::getAlias('@yii/rbac/migrations') . '/*.php');

        foreach ($files === false ? [] : $files as $file) {
            require_once $file;

            $class = basename($file, '.php');

            if (!is_subclass_of($class, Migration::class)) {
                throw new RuntimeException(
                    "'{$class}' must be a migration.",
                );
            }

            $migrations[] = new $class(['db' => $db, 'compact' => true]);
        }

        return $migrations !== []
            ? $migrations
            : throw new RuntimeException(
                'Yii must ship the RBAC migrations.',
            );
    }
}
