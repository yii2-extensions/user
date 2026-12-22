<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\provider;

use yii2\extensions\user\tests\integration\RegistrationRecordTest;

/**
 * Data provider for {@see RegistrationRecordTest} test cases.
 */
final class RegistrationRecordProvider
{
    /**
     * @phpstan-return array<string, array{mixed}>
     */
    public static function unusableKeys(): array
    {
        return [
            'integer zero' => [0],
            'text zero' => ['0'],
            'negative integer' => [-7],
            'digits followed by a letter' => ['12a'],
            'float' => [1.5],
            'null' => [null],
        ];
    }
}
