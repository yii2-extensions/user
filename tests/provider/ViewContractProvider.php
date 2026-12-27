<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\provider;

use yii2\extensions\user\tests\functional\ViewContractTest;

/**
 * Data provider for {@see ViewContractTest} test cases.
 */
final class ViewContractProvider
{
    /**
     * @phpstan-return array<string, array{string}>
     */
    public static function enrolledPages(): array
    {
        return [
            'codes' => ['codes'],
            'disable' => ['disable'],
        ];
    }

    /**
     * @phpstan-return array<string, array{string, string}>
     */
    public static function guestPages(): array
    {
        return [
            'login' => ['login', 'loginView'],
            'register' => ['register', 'registrationView'],
            'confirm' => ['confirm', 'confirmationView'],
            'resend' => ['resend', 'resendView'],
            'recover' => ['recover', 'views'],
            'reset' => ['reset', 'views'],
        ];
    }

    /**
     * @phpstan-return array<string, array{string}>
     */
    public static function ownerPages(): array
    {
        return [
            'security' => ['security'],
            'setup' => ['setup'],
            'email' => ['email'],
            'verify-email' => ['verify-email'],
            'profile' => ['profile'],
        ];
    }
}
