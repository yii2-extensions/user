<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\provider;

use yii2\extensions\user\tests\integration\RegistrationTest;

/**
 * Data provider for {@see RegistrationTest} test cases.
 */
final class RegistrationProvider
{
    /**
     * @phpstan-return array<string, array{string, list<int|string>}>
     */
    public static function duplicateKeyErrors(): array
    {
        return [
            'MySQL duplicate entry' => [
                'mysql',
                [
                    '23000',
                    1062,
                    'Duplicate entry',
                ],
            ],
            'MySQL duplicate entry with a text code' => [
                'mysql',
                [
                    '23000',
                    '1062',
                    'Duplicate entry',
                ],
            ],
            'PostgreSQL unique violation' => [
                'pgsql',
                [
                    '23505',
                    7,
                    'ERROR: duplicate key value violates unique constraint',
                ],
            ],
            'SQL Server duplicate row in a unique index' => [
                'sqlsrv',
                [
                    '23000',
                    2601,
                    'Cannot insert duplicate key row',
                ],
            ],
            'SQL Server unique constraint violation' => [
                'sqlsrv',
                [
                    '23000',
                    2627,
                    'Violation of UNIQUE KEY constraint',
                ],
            ],
            'Oracle unique constraint violation' => [
                'oci',
                [
                    'HY000',
                    1,
                    'ORA-00001: unique constraint violated',
                ],
            ],
        ];
    }

    /**
     * @phpstan-return array<string, array{string, string, string}>
     */
    public static function invalidConfirmedAccounts(): array
    {
        return [
            'username too short' => [
                'ab',
                'person@example.test',
                'synthetic registration phrase',
            ],
            'malformed email' => [
                'test_person',
                'person.example.test',
                'synthetic registration phrase',
            ],
            'password too short' => [
                'test_person',
                'person@example.test',
                'short phrase',
            ],
        ];
    }

    /**
     * @phpstan-return array<string, array{mixed, mixed, mixed}>
     */
    public static function invalidSubmissions(): array
    {
        return [
            'username too short' => [
                'ab',
                'person@example.test',
                'synthetic registration phrase',
            ],
            'uppercase username' => [
                'Test_Person',
                'person@example.test',
                'synthetic registration phrase',
            ],
            'malformed email' => [
                'test_person',
                'person.example.test',
                'synthetic registration phrase',
            ],
            'null email' => [
                'test_person',
                null,
                'synthetic registration phrase',
            ],
            'password too short' => [
                'test_person',
                'person@example.test',
                'short phrase',
            ],
            'null password' => [
                'test_person',
                'person@example.test',
                null,
            ],
        ];
    }

    /**
     * @phpstan-return array<string, array{string, list<int|string>}>
     */
    public static function otherDriverErrors(): array
    {
        return [
            'MySQL deadlock' => [
                'mysql',
                [
                    '40001',
                    1213,
                    'Deadlock found when trying to get lock',
                ],
            ],
            'MySQL without error information' => [
                'mysql',
                [],
            ],
            'PostgreSQL foreign key violation' => [
                'pgsql',
                [
                    '23503',
                    7,
                    'ERROR: insert or update violates foreign key constraint',
                ],
            ],
            'SQL Server deadlock' => [
                'sqlsrv',
                [
                    '40001',
                    1205,
                    'Transaction was deadlocked',
                ],
            ],
            'Oracle deadlock' => [
                'oci',
                [
                    'HY000',
                    60,
                    'ORA-00060: deadlock detected',
                ],
            ],
            'Oracle without a driver code' => [
                'oci',
                ['HY000'],
            ],
            'SQLite constraint failure' => [
                'sqlite',
                [
                    '23000',
                    19,
                    'UNIQUE constraint failed',
                ],
            ],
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
                'different@example.test',
            ],
            'taken email in another case' => [
                'different',
                'PERSON@example.test',
            ],
        ];
    }
}
