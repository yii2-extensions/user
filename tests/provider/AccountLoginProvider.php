<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\provider;

use yii2\extensions\user\tests\integration\AccountLoginTest;

/**
 * Data provider for {@see AccountLoginTest} test cases.
 */
final class AccountLoginProvider
{
    /**
     * @phpstan-return array<string, array{string, string, string}>
     */
    public static function unsupportedMethods(): array
    {
        return [
            'GET on logout' => ['account/logout', 'GET', 'POST'],
            'POST on security' => ['account/security', 'POST', 'GET'],
            'POST on the staff directory' => ['account/admin', 'POST', 'GET'],
            'PUT on login' => ['account/login', 'PUT', 'GET, POST'],
        ];
    }
}
