<?php

declare(strict_types=1);

namespace yii2\extensions\user\storage;

use RuntimeException;

use function is_int;
use function is_resource;
use function is_string;
use function preg_match;
use function stream_get_contents;

/**
 * Reads typed values from an untyped database row and fails on a value the account schema cannot produce.
 */
final class Row
{
    /**
     * Reads a primary or foreign key as the driver returned it.
     *
     * @param array<array-key, mixed> $row Row fetched as an array.
     * @param string $column Selected column name.
     *
     * @throws RuntimeException if the column is missing or holds neither an integer nor a string.
     */
    public static function id(array $row, string $column): int|string
    {
        $value = $row[$column] ?? null;

        if (!is_int($value) && !is_string($value)) {
            throw new RuntimeException(
                'The account storage returned an unexpected value.',
            );
        }

        return $value;
    }

    /**
     * Reads an integer column. Drivers that return numbers as text must return a plain decimal string.
     *
     * @param array<array-key, mixed> $row Row fetched as an array.
     * @param string $column Selected column name.
     *
     * @throws RuntimeException if the column is missing or does not hold an integer.
     */
    public static function int(array $row, string $column): int
    {
        $value = $row[$column] ?? null;

        if (is_int($value)) {
            return $value;
        }

        if (!is_string($value) || preg_match('/\A-?[0-9]{1,18}\z/', $value) !== 1) {
            throw new RuntimeException(
                'The account storage returned an unexpected value.',
            );
        }

        return (int) $value;
    }

    /**
     * Reads a text column that the schema declares as not nullable.
     *
     * @param array<array-key, mixed> $row Row fetched as an array.
     * @param string $column Selected column name.
     *
     * @throws RuntimeException if the column is missing or does not hold a string.
     */
    public static function string(array $row, string $column): string
    {
        $value = $row[$column] ?? null;

        if (!is_string($value)) {
            throw new RuntimeException(
                'The account storage returned an unexpected value.',
            );
        }

        return $value;
    }

    /**
     * Reads optional text outside the account tables. Yii 2.0 returns a `CLOB` of Oracle as a stream.
     *
     * @param mixed $value Text, stream or `null`.
     *
     * @return string Text, empty for a missing value.
     */
    public static function text(mixed $value): string
    {
        if (is_resource($value)) {
            $value = stream_get_contents($value);
        }

        return is_string($value) ? $value : '';
    }

    /**
     * Reads a stored time.
     *
     * @param array<array-key, mixed> $row Row fetched as an array.
     * @param string $column Selected column name.
     *
     * @throws RuntimeException if the column does not hold an integer or `null`.
     *
     * @return int|null Unix time, or `null` when the column holds `null` or `0`.
     */
    public static function time(array $row, string $column): int|null
    {
        return ($row[$column] ?? null) === null || self::int($row, $column) === 0
            ? null
            : self::int($row, $column);
    }
}
