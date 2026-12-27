<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\provider;

use yii\console\ExitCode;
use yii\rbac\{DbManager, PhpManager};
use yii2\extensions\user\tests\functional\ConsoleAdminRoleTest;

/**
 * Data provider for {@see ConsoleAdminRoleTest} test cases.
 */
final class ConsoleAdminRoleProvider
{
    /**
     * @phpstan-return array<string, array{class-string<DbManager|PhpManager>, list<string>, list<string>, string, int, string}>
     */
    public static function conflicts(): array
    {
        $cases = [];

        foreach (self::managers() as $label => $class) {
            $cases["{$label}: role in place of the first permission"] = [
                $class,
                ['accounts.administrator'],
                [],
                'administrator',
                ExitCode::CONFIG,
                "The 'authManager' component has a role 'accounts.administrator' where a permission is required.",
            ];
            $cases["{$label}: role in place of the last permission"] = [
                $class,
                [
                    'administrator',
                    'accounts.view',
                ],
                [],
                'administrator',
                ExitCode::CONFIG,
                "The 'authManager' component has a role 'accounts.view' where a permission is required.",
            ];
            $cases["{$label}: permission in place of the role"] = [
                $class,
                [],
                ['administrator'],
                'administrator',
                ExitCode::CONFIG,
                "The name 'administrator' belongs to a permission and cannot be used for the role.",
            ];
            $cases["{$label}: name of a staff permission"] = [
                $class,
                [],
                [],
                'accounts.view',
                ExitCode::CONFIG,
                "The name 'accounts.view' belongs to a permission and cannot be used for the role.",
            ];
            $cases["{$label}: empty name"] = [
                $class,
                [],
                [],
                '',
                ExitCode::DATAERR,
                'The role name must not be empty.',
            ];
        }

        return $cases;
    }

    /**
     * @phpstan-return array<string, array{class-string<DbManager|PhpManager>, list<array{string, string}>, list<string>}>
     */
    public static function existingItems(): array
    {
        $cases = [];

        foreach (self::managers() as $label => $class) {
            $cases["{$label}: no child"] = [
                $class,
                [],
                [
                    "Created the permission 'accounts.administrator'.",
                    "Added the permission 'accounts.administrator' to the role 'administrator'.",
                    "Added the permission 'accounts.block' to the role 'administrator'.",
                    "Created the permission 'accounts.create'.",
                    "Added the permission 'accounts.create' to the role 'administrator'.",
                    "Created the permission 'accounts.reset'.",
                    "Added the permission 'accounts.reset' to the role 'administrator'.",
                    "Created the permission 'accounts.roles'.",
                    "Added the permission 'accounts.roles' to the role 'administrator'.",
                    "Created the permission 'accounts.unblock'.",
                    "Added the permission 'accounts.unblock' to the role 'administrator'.",
                    "Added the permission 'accounts.view' to the role 'administrator'.",
                ],
            ];
            $cases["{$label}: one direct child"] = [
                $class,
                [
                    [
                        'administrator',
                        'accounts.block',
                    ],
                ],
                [
                    "Created the permission 'accounts.administrator'.",
                    "Added the permission 'accounts.administrator' to the role 'administrator'.",
                    "Created the permission 'accounts.create'.",
                    "Added the permission 'accounts.create' to the role 'administrator'.",
                    "Created the permission 'accounts.reset'.",
                    "Added the permission 'accounts.reset' to the role 'administrator'.",
                    "Created the permission 'accounts.roles'.",
                    "Added the permission 'accounts.roles' to the role 'administrator'.",
                    "Created the permission 'accounts.unblock'.",
                    "Added the permission 'accounts.unblock' to the role 'administrator'.",
                    "Added the permission 'accounts.view' to the role 'administrator'.",
                ],
            ];
            $cases["{$label}: one inherited permission"] = [
                $class,
                [
                    [
                        'administrator',
                        'support',
                    ],
                    [
                        'support',
                        'accounts.view',
                    ],
                ],
                [
                    "Created the permission 'accounts.administrator'.",
                    "Added the permission 'accounts.administrator' to the role 'administrator'.",
                    "Added the permission 'accounts.block' to the role 'administrator'.",
                    "Created the permission 'accounts.create'.",
                    "Added the permission 'accounts.create' to the role 'administrator'.",
                    "Created the permission 'accounts.reset'.",
                    "Added the permission 'accounts.reset' to the role 'administrator'.",
                    "Created the permission 'accounts.roles'.",
                    "Added the permission 'accounts.roles' to the role 'administrator'.",
                    "Created the permission 'accounts.unblock'.",
                    "Added the permission 'accounts.unblock' to the role 'administrator'.",
                ],
            ];
        }

        return $cases;
    }

    /**
     * @phpstan-return array<string, array{class-string<DbManager|PhpManager>, list<string>, string}>
     */
    public static function roles(): array
    {
        $cases = [];

        foreach (self::managers() as $label => $class) {
            $cases["{$label}: default role"] = [
                $class,
                [],
                'administrator',
            ];
            $cases["{$label}: role of the application"] = [
                $class,
                ['staff'],
                'staff',
            ];
        }

        return $cases;
    }

    /**
     * @phpstan-return array<string, class-string<DbManager|PhpManager>>
     */
    private static function managers(): array
    {
        return [
            'files' => PhpManager::class,
            'database' => DbManager::class,
        ];
    }
}
