<?php

declare(strict_types=1);

namespace yii2\extensions\user\registration;

use LogicException;
use SensitiveParameter;
use yii\db\{ActiveRecord, Connection};

/**
 * Binds Yii static ActiveRecord connection to a single registration insert.
 */
abstract class RegistrationRecord extends ActiveRecord
{
    private static Connection|null $connection = null;

    public static function getDb(): Connection
    {
        return self::$connection ?? throw new LogicException(
            'Registration records require an active insert.',
        );
    }

    /**
     * @param array<string, int|string> $values Validated attributes for this record.
     */
    final public function insertOn(Connection $db, #[SensitiveParameter] array $values): bool
    {
        if (self::$connection !== null) {
            throw new LogicException(
                'A registration record insert is already active.',
            );
        }

        self::$connection = $db;

        try {
            foreach ($values as $name => $value) {
                $this->setAttribute($name, $value);
            }

            return $this->insert(false);
        } finally {
            self::$connection = null;
        }
    }
}
