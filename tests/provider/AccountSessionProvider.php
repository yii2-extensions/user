<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\provider;

use yii2\extensions\user\tests\functional\AccountSessionTest;

/**
 * Data provider for {@see AccountSessionTest} test cases.
 */
final class AccountSessionProvider
{
    /**
     * Password of the fixture account.
     */
    private const string PASSWORD = 'synthetic fixture password';

    /**
     * @phpstan-return array<string, array{bool, bool}>
     */
    public static function idRepresentations(): array
    {
        return [
            'both integers' => [false, false],
            'stored integer, requested text' => [false, true],
            'stored text, requested integer' => [true, false],
            'both text' => [true, true],
        ];
    }

    /**
     * @phpstan-return array<string, array{mixed, mixed}>
     */
    public static function malformedCredentials(): array
    {
        return [
            'null username' => [null, self::PASSWORD],
            'empty username' => ['', self::PASSWORD],
            'array username' => [['member'], self::PASSWORD],
            'integer username' => [7, self::PASSWORD],
            'null password' => ['member', null],
            'empty password' => ['member', ''],
            'array password' => ['member', [self::PASSWORD]],
            'integer password' => ['member', 7],
        ];
    }

    /**
     * @phpstan-return array<string, array{mixed}>
     */
    public static function unusableIds(): array
    {
        return [
            'null' => [null],
            'float' => [1.0],
            'boolean' => [true],
            'array' => [['1']],
        ];
    }
}
