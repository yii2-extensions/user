<?php

declare(strict_types=1);

namespace yii2\extensions\user\registration;

use LogicException;
use SensitiveParameter;
use Yii;
use yii\base\InvalidConfigException;
use yii\db\{ActiveRecord, Connection, Exception};

/**
 * Binds the static ActiveRecord connection for the duration of an account operation.
 *
 * Outside an operation the records query the scoped connection of the current application's `db` component, so host
 * code can use them in queries, relations, data providers and fixtures.
 */
abstract class RegistrationRecord extends ActiveRecord
{
    private static Connection|null $connection = null;

    /**
     * Resolves the connection bound by {@see withConnection()}, or else the redacting scoped connection of the current
     * application's `db` component.
     *
     * @throws InvalidConfigException if the application cannot resolve its `db` component.
     * @throws LogicException if no operation is bound and no Yii application is running.
     */
    public static function getDb(): Connection
    {
        if (self::$connection !== null) {
            return self::$connection;
        }

        if (Yii::$app === null) {
            throw new LogicException(
                'Account records require an active connection.',
            );
        }

        return RegistrationCommand::connectionFor(Yii::$app->getDb());
    }

    /**
     * Inserts prevalidated attributes through ActiveRecord while the supplied connection is bound.
     *
     * @param Connection $db Protected account connection.
     * @param array<string, int|string|null> $values Validated attributes for this record.
     *
     * @throws Exception if the database cannot insert the row.
     *
     * @return bool `false` if a save hook vetoes the insert.
     */
    final public function insertOn(Connection $db, #[SensitiveParameter] array $values): bool
    {
        return self::withConnection($db, function () use ($values): bool {
            foreach ($values as $name => $value) {
                $this->setAttribute($name, $value);
            }

            return $this->insert(false);
        });
    }

    /**
     * Restores the previous account connection even if the callback throws.
     *
     * @template T
     *
     * @param Connection $db Protected connection temporarily bound to the account records.
     * @param callable(): T $work Operation on records sharing the supplied connection.
     *
     * @return T Result of the operation.
     */
    final public static function withConnection(Connection $db, #[SensitiveParameter] callable $work): mixed
    {
        $previous = self::$connection;
        self::$connection = $db;

        try {
            return $work();
        } finally {
            self::$connection = $previous;
        }
    }
}
