<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\provider;

use yii2\extensions\user\tests\integration\AccountIdentityTest;

/**
 * Data provider for {@see AccountIdentityTest} test cases.
 */
final class AccountIdentityProvider
{
    /**
     * @phpstan-return array<string, array{array<array-key, mixed>}>
     */
    public static function malformedRows(): array
    {
        return [
            'empty row' => [[]],
            'missing session key' => [['id' => 7]],
            'missing ID' => [['auth_key' => 'key']],
            'empty session key' => [['id' => 7, 'auth_key' => '']],
            'integer session key' => [['id' => 7, 'auth_key' => 12_345]],
            'float ID' => [['id' => 7.0, 'auth_key' => 'key']],
            'null ID' => [['id' => null, 'auth_key' => 'key']],
        ];
    }
}
