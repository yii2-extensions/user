<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\provider;

use yii2\extensions\user\tests\functional\PasswordAdmissionTest;

/**
 * Data provider for {@see PasswordAdmissionTest} test cases.
 */
final class PasswordAdmissionProvider
{
    /**
     * @phpstan-return array<string, array{bool, string, string|null, bool}>
     */
    public static function submissions(): array
    {
        return [
            'password only' => [false, '', 'security', true],
            'wrong password' => [false, 'x', null, false],
            'enrolled authenticator' => [true, '', 'challenge', false],
            'enrolled authenticator with a wrong password' => [true, 'x', null, false],
        ];
    }
}
