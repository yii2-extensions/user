<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\provider;

use yii2\extensions\user\tests\integration\RoleChangeTest;

/**
 * Data provider for {@see RoleChangeTest} test cases.
 */
final class RoleChangeProvider
{
    /**
     * @phpstan-return array<string, array{list<string>, string, bool}>
     */
    public static function grants(): array
    {
        return [
            'administrator and a staff role' => [['administrator'], 'administrator', true],
            'administrator and an application role' => [['administrator'], 'editor', true],
            'administrator and an unknown role' => [['administrator'], 'unknown', false],
            'administrator and a permission' => [['administrator'], 'posts.edit', false],
            'delegate and an application role' => [['manager'], 'editor', true],
            'delegate and the administrator role' => [['manager'], 'administrator', false],
            'delegate and a lesser staff role' => [['manager'], 'support', false],
            'viewer' => [['support'], 'editor', false],
            'no staff role' => [['editor'], 'editor', false],
        ];
    }
}
