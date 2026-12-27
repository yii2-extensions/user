<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\support;

use yii\rbac\Rule;

use function in_array;

/**
 * Host rule that opens the directory and only the two accounts of the fixture.
 */
final class KnownAccountRule extends Rule
{
    /**
     * @var string Name stored on the permission.
     */
    public $name = 'knownAccount';

    /**
     * @param array<array-key, mixed> $params Parameters of the access check.
     */
    public function execute($user, $item, $params): bool
    {
        $id = $params['accountId'] ?? null;

        return $id === null || in_array($id, ['1', '2'], true);
    }
}
