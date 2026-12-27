<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\integration;

use PHPUnit\Framework\Attributes\{DataProviderExternal, Group};
use PHPUnit\Framework\TestCase;
use RuntimeException;
use yii2\extensions\user\storage\Row;
use yii2\extensions\user\tests\provider\RowProvider;

/**
 * Unit tests for {@see Row} reading typed values from untyped database rows.
 *
 * {@see RowProvider} for test case data providers.
 */
#[Group(YII_USER_TEST_DRIVER)]
final class RowTest extends TestCase
{
    public function testReadAnIntegerFromNativeAndDecimalTextValues(): void
    {
        $row = [
            'native' => -3,
            'text' => '42',
            'negative' => '-7',
            'padded' => '007',
            'widest' => '999999999999999999',
        ];

        self::assertSame(
            -3,
            Row::int($row, 'native'),
            'A native integer must be returned unchanged.',
        );
        self::assertSame(
            42,
            Row::int($row, 'text'),
            'Decimal text must convert to its integer.',
        );
        self::assertSame(
            -7,
            Row::int($row, 'negative'),
            'A leading minus sign must be preserved.',
        );
        self::assertSame(
            7,
            Row::int($row, 'padded'),
            'Leading zeroes must not change the number.',
        );
        self::assertSame(
            999_999_999_999_999_999,
            Row::int($row, 'widest'),
            'Eighteen digits must still be accepted.',
        );
    }

    public function testReadAnIntegerOrTextKeyAsReturnedByTheDriver(): void
    {
        self::assertSame(
            7,
            Row::id(['id' => 7], 'id'),
            'An integer key must keep its type.',
        );
        self::assertSame(
            '7',
            Row::id(['id' => '7'], 'id'),
            'A text key must keep its type.',
        );
    }

    public function testReadATextColumn(): void
    {
        self::assertSame(
            '',
            Row::string(['email' => ''], 'email'),
            'Empty text is still a text value.',
        );
        self::assertSame(
            'member@example.test',
            Row::string(['email' => 'member@example.test'], 'email'),
            'Text must be returned unchanged.',
        );
    }

    public function testReadATimeAndTreatNullAndZeroAsMissing(): void
    {
        self::assertSame(
            [
                1_700_000_000,
                1_700_000_000,
                null,
                null,
                null,
                null,
            ],
            [
                Row::time(['at' => 1_700_000_000], 'at'),
                Row::time(['at' => '1700000000'], 'at'),
                Row::time(['at' => 0], 'at'),
                Row::time(['at' => '0'], 'at'),
                Row::time(['at' => null], 'at'),
                Row::time([], 'at'),
            ],
            'Only a positive time is known.',
        );

        $this->expectException(RuntimeException::class);

        Row::time(['at' => 'yesterday'], 'at');
    }

    public function testReadOptionalTextFromAStream(): void
    {
        $stream = fopen('php://memory', 'r+');

        self::assertNotFalse(
            $stream,
            'The fixture stream must open.',
        );

        fwrite($stream, 'Role editor');
        rewind($stream);

        self::assertSame(
            [
                'Role editor',
                'Role editor',
                '',
            ],
            [
                Row::text($stream),
                Row::text('Role editor'),
                Row::text(null),
            ],
            'A stream must read like its text.',
        );
    }

    /**
     * Checks that only native integers and plain decimal text of at most eighteen digits are integers.
     *
     * @param array<array-key, mixed> $row Row that lacks a usable integer.
     */
    #[DataProviderExternal(RowProvider::class, 'unusableIntegers')]
    public function testThrowRuntimeExceptionForAnUnusableInteger(array $row): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'The account storage returned an unexpected value.',
        );

        Row::int($row, 'count');
    }

    /**
     * Checks that a key must be an integer or text.
     *
     * @param array<array-key, mixed> $row Row that lacks a usable key.
     */
    #[DataProviderExternal(RowProvider::class, 'unusableKeys')]
    public function testThrowRuntimeExceptionForAnUnusableKey(array $row): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'The account storage returned an unexpected value.',
        );

        Row::id($row, 'id');
    }

    /**
     * Checks that a text column rejects every other type.
     *
     * @param array<array-key, mixed> $row Row that lacks usable text.
     */
    #[DataProviderExternal(RowProvider::class, 'unusableTexts')]
    public function testThrowRuntimeExceptionForAnUnusableTextColumn(array $row): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'The account storage returned an unexpected value.',
        );

        Row::string($row, 'email');
    }
}
