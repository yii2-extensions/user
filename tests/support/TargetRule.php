<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\support;

use yii\rbac\Rule;

/**
 * Synthetic rule that an application attached to one of the staff permissions.
 */
final class TargetRule extends Rule
{
    /**
     * @var string Name stored on the permission.
     */
    public $name = 'target';
    /**
     * @var list<array<array-key, mixed>> Parameters of every check.
     */
    public static array $seen = [];

    /**
     * @param array<array-key, mixed> $params Parameters of the access check.
     */
    public function execute($user, $item, $params): bool
    {
        self::$seen[] = $params;

        return true;
    }
}
