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
     * @phpstan-return array<string, array{string, string, list<string>}>
     */
    public static function terminals(): array
    {
        return [
            'hidden input' => [
                'saved-mode',
                "Password: \nRepeat password: \n",
                [
                    '-g',
                    '-echo',
                    'saved-mode',
                    '-g',
                    '-echo',
                    'saved-mode',
                ],
            ],
            'visible input' => [
                '',
                'Password (input is visible): Repeat password (input is visible): ',
                [
                    '-g',
                    '-g',
                ],
            ],
        ];
    }
}
