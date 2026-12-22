<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\provider;

use yii2\extensions\user\tests\integration\RowTest;

/**
 * Data provider for {@see RowTest} test cases.
 */
final class RowProvider
{
    /**
     * @phpstan-return array<string, array{array<array-key, mixed>}>
     */
    public static function unusableIntegers(): array
    {
        return [
            'missing column' => [[]],
            'null' => [['count' => null]],
            'float' => [['count' => 1.0]],
            'boolean' => [['count' => true]],
            'empty string' => [['count' => '']],
            'lone minus sign' => [['count' => '-']],
            'decimal fraction' => [['count' => '1.0']],
            'exponent' => [['count' => '1e3']],
            'leading space' => [['count' => ' 1']],
            'leading letter' => [['count' => 'x1']],
            'trailing letter' => [['count' => '1x']],
            'trailing newline' => [['count' => "1\n"]],
            'plus sign' => [['count' => '+1']],
            '19 digits' => [['count' => '1000000000000000000']],
        ];
    }

    /**
     * @phpstan-return array<string, array{array<array-key, mixed>}>
     */
    public static function unusableKeys(): array
    {
        return [
            'missing column' => [[]],
            'null' => [['id' => null]],
            'float' => [['id' => 1.5]],
            'boolean' => [['id' => true]],
            'only another column' => [['other' => 7]],
        ];
    }

    /**
     * @phpstan-return array<string, array{array<array-key, mixed>}>
     */
    public static function unusableTexts(): array
    {
        return [
            'missing column' => [[]],
            'null' => [['email' => null]],
            'integer' => [['email' => 7]],
            'only another column' => [['other' => 'member@example.test']],
        ];
    }
}
