<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\provider;

use yii2\extensions\user\tests\functional\AdministrationDirectoryTest;

/**
 * Data provider for {@see AdministrationDirectoryTest} test cases.
 */
final class AdministrationDirectoryProvider
{
    /**
     * @phpstan-return array<string, array{string, array<string, string>}>
     */
    public static function pages(): array
    {
        return [
            'admin' => ['admin', []],
            'admin-view' => ['admin-view', []],
            'admin-create' => ['admin-create', []],
            'admin-roles' => ['admin-roles', []],
            'admin-role-assign' => ['admin-role-assign', ['role' => 'editor']],
            'admin-role-revoke' => ['admin-role-revoke', ['role' => 'support']],
            'admin-block' => ['admin-block', []],
            'admin-reset' => ['admin-reset', []],
        ];
    }
}
