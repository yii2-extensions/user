<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\provider;

use yii2\extensions\user\tests\integration\ProfileTest;

/**
 * Data provider for {@see ProfileTest} test cases.
 */
final class ProfileProvider
{
    /**
     * @phpstan-return array<string, array{string, int}>
     */
    public static function byteLimits(): array
    {
        return [
            'first name' => ['first_name', 255],
            'last name' => ['last_name', 255],
            'location' => ['location', 255],
            'bio' => ['bio', 1000],
        ];
    }

    /**
     * @phpstan-return array<string, array{array<array-key, mixed>}>
     */
    public static function invalidSubmissions(): array
    {
        return [
            'submitted ID' => [['id' => '9']],
            'null ID' => [['id' => null]],
            'field outside the profile' => [['first_name' => 'Sam', 'password_hash' => 'x']],
            'value without a field name' => [['Sam']],
            'integer value' => [['first_name' => 7]],
            'array value' => [['first_name' => ['Sam']]],
            'boolean value' => [['first_name' => true]],
            'NUL byte' => [['first_name' => "Sam\0Smith"]],
            'invalid UTF-8' => [['first_name' => "Sam\xC3\x28"]],
            'malformed public email' => [['public_email' => 'not-an-address']],
            'malformed public email after a valid field' => [['first_name' => 'Sam', 'public_email' => 'sam@']],
            'unknown time zone' => [['timezone' => 'Nowhere/Invalid']],
            'lowercase time zone' => [['timezone' => 'europe/madrid']],
        ];
    }

    /**
     * @phpstan-return array<string, array{mixed}>
     */
    public static function submissionsWithoutFields(): array
    {
        return [
            'null' => [null],
            'string' => ['first_name'],
            'integer' => [7],
            'empty array' => [[]],
        ];
    }
}
