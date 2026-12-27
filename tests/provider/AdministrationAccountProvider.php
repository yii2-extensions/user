<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\provider;

use yii2\extensions\user\tests\functional\AdministrationAccountTest;

/**
 * Data provider for {@see AdministrationAccountTest} test cases.
 */
final class AdministrationAccountProvider
{
    /**
     * @phpstan-return array<string, array{list<string>, string, array<string, string>, bool}>
     */
    public static function deniedRoutes(): array
    {
        return [
            'details without the directory' => [
                ['editor'],
                'admin-view',
                [],
                false,
            ],
            'details of a malformed ID' => [
                ['administrator'],
                'admin-view',
                ['id' => '01'],
                false,
            ],
            'roles without the grant' => [
                ['support'],
                'admin-roles',
                [],
                false,
            ],
            'role change without the grant' => [
                ['support'],
                'admin-role-assign',
                ['role' => 'editor'],
                true,
            ],
            'administrator role as a delegate' => [
                ['manager'],
                'admin-role-assign',
                ['role' => 'administrator'],
                true,
            ],
            'creation without the grant' => [
                ['support'],
                'admin-create',
                [],
                true,
            ],
            'creation without the directory' => [
                ['editor'],
                'admin-create',
                [],
                true,
            ],
        ];
    }

    /**
     * @phpstan-return array<string, array{array<string, mixed>, string, string, string}>
     */
    public static function rejectedAccounts(): array
    {
        $invalid = 'Check the username, email address, and new password and try again.';
        $taken = 'Another account has this username or email address.';

        return [
            'invalid username' => [
                ['username' => 'No'],
                $invalid,
                'No',
                'created@example.test',
            ],
            'array as username' => [
                ['username' => ['x']],
                $invalid,
                '',
                'created@example.test',
            ],
            'invalid email' => [
                ['email' => '"><i>'],
                $invalid,
                'created',
                '"><i>',
            ],
            'array as email' => [
                ['email' => ['x']],
                $invalid,
                'created',
                '',
            ],
            'short password' => [
                ['new_password' => 'short'],
                $invalid,
                'created',
                'created@example.test',
            ],
            'taken username' => [
                ['username' => 'member'],
                $taken,
                'member',
                'created@example.test',
            ],
            'taken email' => [
                ['email' => 'member@example.test'],
                $taken,
                'created',
                'member@example.test',
            ],
            'wrong operator password' => [
                ['password' => 'incorrect'],
                'Check your current password, or try again later.',
                'created',
                'created@example.test',
            ],
        ];
    }

    /**
     * @phpstan-return array<string, array{string, array<string, mixed>}>
     */
    public static function unknownTargets(): array
    {
        return [
            'details of an unknown account' => [
                'admin-view',
                ['id' => '999'],
            ],
            'details without text' => [
                'admin-view',
                ['id' => ['1']],
            ],
            'roles of an unknown account' => [
                'admin-roles',
                ['id' => '999'],
            ],
            'assignment to an unknown account' => [
                'admin-role-assign',
                [
                    'id' => '999',
                    'role' => 'editor',
                ],
            ],
            'assignment without a role' => [
                'admin-role-assign',
                [],
            ],
            'assignment of an unknown role' => [
                'admin-role-assign',
                ['role' => 'unknown'],
            ],
            'revocation of a role that is not held' => [
                'admin-role-revoke',
                ['role' => 'editor'],
            ],
        ];
    }
}
