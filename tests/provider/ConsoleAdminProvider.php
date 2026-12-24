<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\provider;

use yii2\extensions\user\tests\functional\ConsoleAdminTest;

/**
 * Data provider for {@see ConsoleAdminTest} test cases.
 */
final class ConsoleAdminProvider
{
    /**
     * @phpstan-return array<string, array{string, string}>
     */
    public static function repeatedRuns(): array
    {
        return [
            'same arguments' => [
                'admin',
                'admin@example.test',
            ],
            'taken username' => [
                'admin',
                'other@example.test',
            ],
            'taken email' => [
                'other',
                'admin@example.test',
            ],
            'taken email in another case' => [
                'other',
                'ADMIN@example.test',
            ],
        ];
    }

    /**
     * Whether the application has an authorization manager, the role argument and the roles of the new account.
     *
     * @phpstan-return array<string, array{bool, list<string>, list<string>}>
     */
    public static function roles(): array
    {
        return [
            'no role without a manager' => [
                false,
                [],
                [],
            ],
            'no role with a manager' => [
                true,
                [],
                [],
            ],
            'existing role' => [
                true,
                ['administrator'],
                ['administrator'],
            ],
            'another existing role' => [
                true,
                ['support'],
                ['support'],
            ],
        ];
    }

    /**
     * @phpstan-return array<string, array{bool, string, string}>
     */
    public static function unavailableRoles(): array
    {
        return [
            'no manager' => [
                false,
                'administrator',
                "The role 'administrator' needs an 'authManager' component.",
            ],
            'unknown role' => [
                true,
                'missing',
                "The 'authManager' component has no role 'missing'.",
            ],
            'permission instead of a role' => [
                true,
                'accounts.view',
                "The 'authManager' component has no role 'accounts.view'.",
            ],
            'empty name' => [
                true,
                '',
                "The 'authManager' component has no role ''.",
            ],
        ];
    }
}
