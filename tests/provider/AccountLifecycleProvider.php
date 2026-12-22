<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\provider;

use yii2\extensions\user\tests\integration\AccountLifecycleTest;

/**
 * Data provider for {@see AccountLifecycleTest} test cases.
 */
final class AccountLifecycleProvider
{
    /**
     * @phpstan-return array<string, array{string}>
     */
    public static function operations(): array
    {
        return [
            'password reset request' => ['request reset'],
            'password reset' => ['reset password'],
            'email confirmation' => ['confirm email'],
            'email change request' => ['request email'],
        ];
    }
}
