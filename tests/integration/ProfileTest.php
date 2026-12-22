<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\integration;

use PHPUnit\Framework\Attributes\{Group, TestWith};
use yii2\extensions\user\profile\Profile;
use yii2\extensions\user\tests\support\DatabaseTestCase;

use function array_keys;
use function str_repeat;

/**
 * Integration tests for {@see Profile} validating and storing the public fields of an account.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
final class ProfileTest extends DatabaseTestCase
{
    /**
     * Checks that each field accepts exactly its documented number of bytes.
     *
     * @param string $field Editable profile field.
     * @param int $limit Maximum number of bytes that the field stores.
     */
    #[TestWith(['first_name', 255])]
    #[TestWith(['last_name', 255])]
    #[TestWith(['location', 255])]
    #[TestWith(['bio', 1000])]
    public function testAcceptAFieldUpToItsByteLimit(string $field, int $limit): void
    {
        $longest = str_repeat('a', $limit);

        self::assertSame(
            [$field => $longest],
            Profile::normalize([$field => $longest]),
            'A value at the limit must be accepted unchanged.',
        );
        self::assertNull(
            Profile::normalize([$field => $longest . 'a']),
            'A value one byte over the limit must be rejected.',
        );
        self::assertNull(
            Profile::normalize([$field => str_repeat('é', (int) ($limit / 2)) . 'aa']),
            'The limit must count bytes, not characters.',
        );
    }

    public function testClearAFieldSubmittedAsNullAndKeepNormalizingTheRest(): void
    {
        self::assertSame(
            ['first_name' => null, 'last_name' => 'Rivera', 'bio' => null],
            Profile::normalize(['first_name' => null, 'last_name' => 'Rivera', 'bio' => null]),
            'A cleared field must not stop the remaining fields.',
        );
    }

    public function testKeepEachOwnerProfileSeparate(): void
    {
        $first = $this->member('first');
        $second = $this->member('second');

        self::assertTrue(
            Profile::saveForOwner($this->db, $first, ['first_name' => 'Ada', 'location' => 'London']),
            'The first owner must create a profile.',
        );
        self::assertTrue(
            Profile::saveForOwner($this->db, $second, ['first_name' => 'Grace']),
            'The second owner must create a profile of their own.',
        );
        self::assertSame(
            2,
            (int) $this->rows('profile')->count('*', $this->db),
            'Each owner must have a profile row.',
        );
        self::assertTrue(
            Profile::saveForOwner($this->db, $first, ['first_name' => 'Augusta']),
            'The first owner must update the existing profile.',
        );
        self::assertSame(
            [
                'first_name' => 'Augusta',
                'last_name' => null,
                'public_email' => null,
                'location' => 'London',
                'timezone' => null,
                'bio' => null,
            ],
            Profile::forOwner($this->db, $first),
            'An update must change only the submitted fields of its owner.',
        );
        self::assertSame(
            'Grace',
            Profile::forOwner($this->db, $second)['first_name'] ?? null,
            'An update must leave the profile of another owner unchanged.',
        );
        self::assertSame(
            2,
            (int) $this->rows('profile')->count('*', $this->db),
            'An update must not add a profile row.',
        );
    }

    public function testNormalizeSurroundingWhitespaceAndEmptyText(): void
    {
        self::assertSame(
            [
                'first_name' => 'Sam',
                'last_name' => null,
                'public_email' => null,
                'location' => 'San José',
                'timezone' => null,
                'bio' => null,
            ],
            Profile::normalize(
                [
                    'first_name' => "  Sam\t",
                    'last_name' => '   ',
                    'public_email' => '',
                    'location' => ' San José ',
                    'timezone' => ' ',
                    'bio' => '',
                ],
            ),
            'Values must be trimmed and blank text must clear the field.',
        );
        self::assertSame(
            [],
            Profile::normalize([]),
            'An empty submission has nothing to normalize.',
        );
    }

    public function testReadNoFieldsBeforeAProfileExists(): void
    {
        self::assertSame(
            [],
            Profile::forOwner($this->db, $this->member()),
            'A new owner must have no stored fields.',
        );
    }

    /**
     * Checks that one invalid value rejects the whole submission.
     *
     * @param array<array-key, mixed> $input Submission that the profile must not accept.
     */
    #[TestWith([['id' => '9']])]
    #[TestWith([['id' => null]])]
    #[TestWith([['first_name' => 'Sam', 'password_hash' => 'x']])]
    #[TestWith([['Sam']])]
    #[TestWith([['first_name' => 7]])]
    #[TestWith([['first_name' => ['Sam']]])]
    #[TestWith([['first_name' => true]])]
    #[TestWith([['first_name' => "Sam\0Smith"]])]
    #[TestWith([['first_name' => "Sam\xC3\x28"]])]
    #[TestWith([['public_email' => 'not-an-address']])]
    #[TestWith([['first_name' => 'Sam', 'public_email' => 'sam@']])]
    #[TestWith([['timezone' => 'Nowhere/Invalid']])]
    #[TestWith([['timezone' => 'europe/madrid']])]
    public function testRejectASubmissionWithAnInvalidValue(array $input): void
    {
        self::assertNull(
            Profile::normalize($input),
            'An invalid value must reject the whole submission.',
        );
    }

    public function testSaveNothingForAnInvalidSubmissionOrARevokedOwner(): void
    {
        $owner = $this->member();

        self::assertFalse(
            Profile::saveForOwner($this->db, $owner, ['first_name' => 'Sam', 'timezone' => 'Nowhere/Invalid']),
            'One invalid field must refuse the whole submission.',
        );

        $this
            ->db
            ->createCommand()
            ->update('{{%identity}}', ['auth_key' => str_repeat('r', 32)], ['id' => $owner->getId()])
            ->execute();

        self::assertFalse(
            Profile::saveForOwner($this->db, $owner, ['first_name' => 'Sam']),
            'A revoked session key must not change the profile.',
        );
        self::assertFalse(
            $this->rows('profile')->exists($this->db),
            'A refused submission must not create a profile.',
        );
    }

    /**
     * Checks that only a non-empty list of fields reaches storage.
     *
     * @param mixed $input Submission that carries no profile fields.
     */
    #[TestWith([null])]
    #[TestWith(['first_name'])]
    #[TestWith([7])]
    #[TestWith([[]])]
    public function testSaveNothingForASubmissionWithoutFields(mixed $input): void
    {
        self::assertFalse(
            Profile::saveForOwner($this->db, $this->member(), $input),
            'A submission without fields must be refused.',
        );
        self::assertFalse(
            $this->rows('profile')->exists($this->db),
            'A refused submission must not create a profile.',
        );
    }

    public function testStoreAValidPublicEmailAndTimeZone(): void
    {
        $owner = $this->member();

        self::assertSame(
            ['public_email' => 'sam@example.test', 'timezone' => 'Europe/Madrid'],
            Profile::normalize(['public_email' => ' sam@example.test ', 'timezone' => ' Europe/Madrid ']),
            'A valid address and time zone must be kept after trimming.',
        );
        self::assertTrue(
            Profile::saveForOwner(
                $this->db,
                $owner,
                ['public_email' => 'sam@example.test', 'timezone' => 'Europe/Madrid'],
            ),
            'A valid submission must be stored.',
        );

        $fields = Profile::forOwner($this->db, $owner);

        self::assertSame(
            array_keys(Profile::FIELDS),
            array_keys($fields),
            'A stored profile must expose every editable field.',
        );
        self::assertSame(
            'sam@example.test',
            $fields['public_email'] ?? null,
            'The public address must round-trip.',
        );
        self::assertSame(
            'Europe/Madrid',
            $fields['timezone'] ?? null,
            'The time zone must round-trip.',
        );
    }
}
