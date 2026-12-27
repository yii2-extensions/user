<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\provider;

use yii2\extensions\user\tests\integration\AccountSearchTest;

use function str_repeat;

/**
 * Data provider for {@see AccountSearchTest} test cases.
 */
final class AccountSearchProvider
{
    /**
     * @phpstan-return array<string, array{string}>
     */
    public static function dateOrders(): array
    {
        return [
            'registration' => ['registered_at'],
            'latest registration' => ['-registered_at'],
            'last sign-in' => ['last_login_at'],
            'latest sign-in' => ['-last_login_at'],
        ];
    }

    /**
     * @phpstan-return array<string, array{array<string, mixed>, list<string>}>
     */
    public static function filters(): array
    {
        return [
            'none' => [
                [],
                [
                    'member',
                    'operator',
                    'under_score',
                    'underxscore',
                    'waiting',
                ],
            ],
            'empty values' => [
                [
                    'username' => ' ',
                    'email' => '',
                    'status' => '',
                    'role' => '',
                ],
                [
                    'member',
                    'operator',
                    'under_score',
                    'underxscore',
                    'waiting',
                ],
            ],
            'part of the username' => [
                ['username' => 'era'],
                ['operator'],
            ],
            'username in another case' => [
                ['username' => ' MEM '],
                ['member'],
            ],
            'underscore as a literal' => [
                ['username' => 'r_s'],
                ['under_score'],
            ],
            'percent sign as a literal' => [
                ['username' => '%'],
                [],
            ],
            'part of the email' => [
                ['email' => '@OTHER'],
                ['underxscore'],
            ],
            'active' => [
                ['status' => 'active'],
                ['member', 'operator'],
            ],
            'pending' => [
                ['status' => 'pending'],
                ['under_score'],
            ],
            'blocked' => [
                ['status' => 'blocked'],
                ['underxscore', 'waiting'],
            ],
            'role' => [
                ['role' => 'editor'],
                ['member'],
            ],
            'role without holders' => [
                ['role' => 'manager'],
                [],
            ],
            'every filter' => [
                [
                    'username' => 'm',
                    'email' => 'example',
                    'status' => 'active',
                    'role' => 'support',
                ],
                ['member'],
            ],
            'contradiction' => [
                [
                    'username' => 'member',
                    'status' => 'blocked',
                ],
                [],
            ],
            'array instead of text' => [
                [
                    'username' => ['member'],
                    'status' => ['blocked'],
                ],
                [
                    'member',
                    'operator',
                    'under_score',
                    'underxscore',
                    'waiting',
                ],
            ],
            'unknown parameter' => [
                [
                    'password_hash' => 'x',
                    'id' => '1',
                ],
                [
                    'member',
                    'operator',
                    'under_score',
                    'underxscore',
                    'waiting',
                ],
            ],
        ];
    }

    /**
     * @phpstan-return array<string, array{array<string, mixed>, list<string>}>
     */
    public static function orders(): array
    {
        $default = [
            'member',
            'operator',
            'under_score',
            'underxscore',
            'waiting',
        ];

        return [
            'username descending' => [
                ['sort' => '-username'],
                [
                    'waiting',
                    'underxscore',
                    'under_score',
                    'operator',
                    'member',
                ],
            ],
            'email' => [
                ['sort' => 'email'],
                [
                    'underxscore',
                    'member',
                    'operator',
                    'under_score',
                    'waiting',
                ],
            ],
            'email descending' => [
                ['sort' => '-email'],
                [
                    'waiting',
                    'under_score',
                    'operator',
                    'member',
                    'underxscore',
                ],
            ],
            'registration, unknown last' => [
                ['sort' => 'registered_at'],
                [
                    'member',
                    'waiting',
                    'under_score',
                    'operator',
                    'underxscore',
                ],
            ],
            'latest registration, unknown last' => [
                ['sort' => '-registered_at'],
                [
                    'operator',
                    'under_score',
                    'member',
                    'waiting',
                    'underxscore',
                ],
            ],
            'last sign-in, unknown last' => [
                ['sort' => 'last_login_at'],
                [
                    'under_score',
                    'operator',
                    'member',
                    'underxscore',
                    'waiting',
                ],
            ],
            'latest sign-in, unknown last' => [
                ['sort' => '-last_login_at'],
                [
                    'operator',
                    'under_score',
                    'member',
                    'underxscore',
                    'waiting',
                ],
            ],
            'secret column' => [
                ['sort' => '-password_hash'],
                $default,
            ],
            'internal column' => [
                ['sort' => '-id'],
                $default,
            ],
            'expression' => [
                ['sort' => '-username;DROP'],
                $default,
            ],
            'array instead of text' => [
                ['sort' => ['-username']],
                $default,
            ],
        ];
    }

    /**
     * @phpstan-return array<string, array{string, int}>
     */
    public static function pageSizes(): array
    {
        return [
            'below the minimum' => [
                '0',
                1,
            ],
            'within the limits' => [
                '3',
                3,
            ],
            'maximum' => [
                '100',
                100,
            ],
            'above the maximum' => [
                '101',
                100,
            ],
            'not a number' => [
                'x',
                1,
            ],
        ];
    }

    /**
     * @phpstan-return array<string, array{array<string, mixed>, string}>
     */
    public static function rejectedFilters(): array
    {
        return [
            'long username' => [
                ['username' => str_repeat('a', 33)],
                'Username should contain at most 32 characters.',
            ],
            'long email' => [
                ['email' => str_repeat('a', 255)],
                'Email address should contain at most 254 characters.',
            ],
            'long role' => [
                ['role' => str_repeat('a', 256)],
                'Role should contain at most 255 characters.',
            ],
            'unknown role' => [
                ['role' => 'owner'],
                'Unknown role.',
            ],
            'permission instead of a role' => [
                ['role' => 'accounts.view'],
                'Unknown role.',
            ],
            'unknown status' => [
                ['status' => 'deleted'],
                'Status is invalid.',
            ],
        ];
    }
}
