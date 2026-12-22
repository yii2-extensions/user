<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\provider;

use yii2\extensions\user\tests\integration\AuthenticatorTest;

/**
 * Data provider for {@see AuthenticatorTest} test cases.
 */
final class AuthenticatorProvider
{
    /**
     * Valid 32-byte key.
     */
    private const string KEY = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /**
     * @phpstan-return array<string, array{string}>
     */
    public static function invalidIssuers(): array
    {
        return [
            'empty string' => [''],
            'only spaces' => ['   '],
            'colon' => ['Example: accounts'],
            'percent sign' => ['Example%20accounts'],
            'newline' => ["Example\naccounts"],
            'control character' => ["Example\x7f"],
            '81 characters' => ['iiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiii'],
        ];
    }

    /**
     * @phpstan-return array<string, array{string, int|string}>
     */
    public static function malformedKeys(): array
    {
        return [
            'space in the ID' => ['bad id', self::KEY],
            'empty ID' => ['', self::KEY],
            'trailing newline in the ID' => ["retired\n", self::KEY],
            '33-character ID' => ['kkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkk', self::KEY],
            '31-byte key' => ['retired', '0123456789abcdef0123456789abcde'],
            '33-byte key' => ['retired', '0123456789abcdef0123456789abcdef0'],
            'integer key' => ['retired', 32],
        ];
    }
}
