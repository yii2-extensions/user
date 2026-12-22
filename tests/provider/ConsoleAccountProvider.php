<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\provider;

use yii2\extensions\user\tests\functional\ConsoleAccountTest;

/**
 * Data provider for {@see ConsoleAccountTest} test cases.
 */
final class ConsoleAccountProvider
{
    /**
     * @phpstan-return array<string, array{string, string, string}>
     */
    public static function invalidIdentifiers(): array
    {
        return [
            'username too short' => [
                'ab',
                'person@example.test',
                'The username must contain 3 to 32 lowercase ASCII letters, digits or underscores.',
            ],
            'uppercase username' => [
                'Test_Person',
                'person@example.test',
                'The username must contain 3 to 32 lowercase ASCII letters, digits or underscores.',
            ],
            'malformed email' => [
                'test_person',
                'person.example.test',
                'The email address is not valid.',
            ],
        ];
    }

    /**
     * @phpstan-return array<string, array{string}>
     */
    public static function missingPasswords(): array
    {
        return [
            'end of input' => [''],
            'empty line' => ["\n"],
        ];
    }

    /**
     * @phpstan-return array<string, array{string}>
     */
    public static function passwordTerminators(): array
    {
        return [
            'line feed' => ["\n"],
            'carriage return and line feed' => ["\r\n"],
            'end of input' => [''],
            'second line' => ["\nignored second line\n"],
        ];
    }

    /**
     * @phpstan-return array<string, array{string, string}>
     */
    public static function takenIdentifiers(): array
    {
        return [
            'taken username' => [
                'test_person',
                'other@example.test',
            ],
            'taken email in another case' => [
                'other',
                'PERSON@example.test',
            ],
        ];
    }

    /**
     * @phpstan-return array<string, array{string|false|null, string, list<string>}>
     */
    public static function terminals(): array
    {
        $hidden = [
            "stty '-g' 2>/dev/null",
            "stty '-echo' 2>/dev/null",
            "stty 'saved-mode' 2>/dev/null",
        ];
        $visible = 'Password (input is visible): Repeat password (input is visible): ';

        return [
            'hidden input' => [
                "saved-mode\n",
                "Password: \nRepeat password: \n",
                [
                    ...$hidden,
                    ...$hidden,
                ],
            ],
            'stty reports nothing' => [
                '',
                $visible,
                [
                    $hidden[0],
                    $hidden[0],
                ],
            ],
            'shell without output' => [
                null,
                $visible,
                [
                    $hidden[0],
                    $hidden[0],
                ],
            ],
            'shell cannot start' => [
                false,
                $visible,
                [
                    $hidden[0],
                    $hidden[0],
                ],
            ],
        ];
    }
}
