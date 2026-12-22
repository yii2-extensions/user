<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\unit;

use PHPUnit\Framework\Attributes\{Group, TestWith};
use PHPUnit\Framework\TestCase;
use yii2\extensions\user\registration\Credentials;

/**
 * Unit tests for {@see Credentials} address canonicalization, username and password rules and password hashing.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
final class CredentialsTest extends TestCase
{
    public function testAcceptAnAddressOfExactlyTheMaximumSubmittedLength(): void
    {
        $address = 'person@example.test';

        self::assertSame(
            $address,
            Credentials::email(str_pad($address, 254)),
            'A submission of 254 bytes must stay within the limit.',
        );
        self::assertNull(
            Credentials::email(str_pad($address, 255)),
            'A submission of 255 bytes must be rejected before trimming.',
        );
    }

    #[TestWith(['abc'])]
    #[TestWith(['a_1'])]
    #[TestWith(['abcdefghijklmnopqrstuvwxyz_01234'])]
    public function testAcceptCanonicalUsername(string $username): void
    {
        self::assertTrue(
            Credentials::validUsername($username),
            'A lowercase name of 3 to 32 characters must be accepted.',
        );
    }

    #[TestWith([15])]
    #[TestWith([1024])]
    public function testAcceptPasswordAtTheLengthBoundary(int $bytes): void
    {
        self::assertTrue(
            Credentials::validPassword(str_repeat('p', $bytes)),
            'A password at the boundary length must be accepted.',
        );
    }

    public function testCanonicalizeTheSubmittedAddress(): void
    {
        self::assertSame(
            'person@example.test',
            Credentials::email(" \tPerson@Example.TEST\r\n"),
            'The address must be trimmed and lowercased.',
        );
    }

    public function testHashWithArgon2idWithoutChangingThePassword(): void
    {
        $password = " leading space and trailing tab\t";

        $hash = Credentials::hash($password);

        self::assertSame(
            'argon2id',
            password_get_info($hash)['algoName'],
            'The digest must use Argon2id.',
        );
        self::assertTrue(
            password_verify($password, $hash),
            'The digest must verify the original bytes.',
        );
        self::assertFalse(
            password_verify(trim($password), $hash),
            'The digest must not verify a trimmed password.',
        );
    }

    #[TestWith([null])]
    #[TestWith([42])]
    #[TestWith([['person@example.test']])]
    #[TestWith([''])]
    #[TestWith(['person.example.test'])]
    #[TestWith(['person@example.test, other@example.test'])]
    #[TestWith(['"quoted\\ space"@example.test'])]
    #[TestWith(["\"control\x7f\"@example.test"])]
    #[TestWith(["pers\u{00f6}n@example.test"])]
    public function testRejectMalformedAddress(mixed $address): void
    {
        self::assertNull(
            Credentials::email($address),
            "A malformed address must yield 'null'.",
        );
    }

    #[TestWith([null])]
    #[TestWith([12345])]
    #[TestWith([['abc']])]
    #[TestWith(['ab'])]
    #[TestWith(['abcdefghijklmnopqrstuvwxyz_012345'])]
    #[TestWith(['Abc'])]
    #[TestWith(['ab-c'])]
    #[TestWith(['ab c'])]
    #[TestWith(["abc\n"])]
    #[TestWith([' abc'])]
    public function testRejectNonCanonicalUsername(mixed $username): void
    {
        self::assertFalse(
            Credentials::validUsername($username),
            'A name outside the canonical form must be rejected.',
        );
    }

    public function testRejectPasswordLongerThanTheLimit(): void
    {
        self::assertFalse(
            Credentials::validPassword(str_repeat('p', 1025)),
            'A password of 1,025 bytes must be rejected.',
        );
    }

    #[TestWith([null])]
    #[TestWith([123456789012345])]
    #[TestWith([['fifteen bytes ok']])]
    #[TestWith(['fourteen bytes'])]
    #[TestWith(["fifteen bytes \0 with a NUL"])]
    public function testRejectUnusablePassword(mixed $password): void
    {
        self::assertFalse(
            Credentials::validPassword($password),
            'An unusable password must be rejected.',
        );
    }
}
