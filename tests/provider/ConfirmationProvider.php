<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\provider;

use yii2\extensions\user\tests\integration\ConfirmationTest;

/**
 * Data provider for {@see ConfirmationTest} test cases.
 */
final class ConfirmationProvider
{
    /**
     * @phpstan-return array<string, array{mixed}>
     */
    public static function malformedTokens(): array
    {
        return [
            'null' => [null],
            'array' => [['token']],
            '16 digits' => ['0123456789abcdef'],
            'uppercase digits' => ['ABCDEF0123456789ABCDEF0123456789ABCDEF0123456789ABCDEF0123456789'],
        ];
    }
}
