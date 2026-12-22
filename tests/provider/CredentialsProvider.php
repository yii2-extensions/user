<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\provider;

use yii2\extensions\user\tests\unit\CredentialsTest;

/**
 * Data provider for {@see CredentialsTest} test cases.
 */
final class CredentialsProvider
{
    /**
     * @phpstan-return array<string, array{mixed}>
     */
    public static function malformedAddresses(): array
    {
        return [
            'null' => [null],
            'integer' => [42],
            'array holding a valid address' => [['person@example.test']],
            'empty string' => [''],
            'missing at sign' => ['person.example.test'],
            'two addresses' => ['person@example.test, other@example.test'],
            'quoted local part with a space' => ['"quoted\\ space"@example.test'],
            'control character' => ["\"control\x7f\"@example.test"],
            'non-ASCII letter' => ["pers\u{00f6}n@example.test"],
        ];
    }

    /**
     * @phpstan-return array<string, array{mixed}>
     */
    public static function nonCanonicalUsernames(): array
    {
        return [
            'null' => [null],
            'integer' => [12345],
            'array holding a valid name' => [['abc']],
            '2 characters' => ['ab'],
            '33 characters' => ['abcdefghijklmnopqrstuvwxyz_012345'],
            'uppercase letter' => ['Abc'],
            'hyphen' => ['ab-c'],
            'inner space' => ['ab c'],
            'trailing newline' => ["abc\n"],
            'leading space' => [' abc'],
        ];
    }

    /**
     * @phpstan-return array<string, array{mixed}>
     */
    public static function unusablePasswords(): array
    {
        return [
            'null' => [null],
            'integer' => [123456789012345],
            'array holding a valid password' => [['fifteen bytes ok']],
            '14 bytes' => ['fourteen bytes'],
            'NUL byte' => ["fifteen bytes \0 with a NUL"],
        ];
    }
}
