<?php

declare(strict_types=1);

namespace yii2\extensions\user\profile;

use DateTimeZone;
use yii\db\Connection;
use yii2\extensions\user\registration\{AccountRecord, Credentials, RegistrationCommand, RegistrationRecord};
use yii2\extensions\user\session\AccountIdentity;
use yii2\extensions\user\storage\AccountStorage;

use function array_keys;
use function in_array;
use function is_array;
use function is_string;
use function preg_match;
use function str_contains;
use function strlen;
use function trim;

/**
 * Persists public profile fields belonging to the current account.
 */
final class Profile extends RegistrationRecord
{
    /**
     * Maximum UTF-8 byte lengths for editable fields on every supported driver.
     */
    public const array FIELDS = [
        'first_name' => 255,
        'last_name' => 255,
        'public_email' => 254,
        'location' => 255,
        'timezone' => 64,
        'bio' => 1000,
    ];

    /**
     * Reads only editable fields of an account. The caller authorizes the access.
     *
     * @param Connection $db Account database connection for the current application.
     * @param int|string $id Account whose editable profile fields are requested.
     *
     * @return array<string, string|null> Existing fields, or an empty array for an account without a profile.
     */
    public static function forAccount(Connection $db, int|string $id): array
    {
        $row = self::find()
            ->select(array_keys(self::FIELDS))
            ->where(['id' => $id])
            ->asArray()
            ->one(RegistrationCommand::connectionFor($db));

        if ($row === null) {
            return [];
        }

        $fields = [];

        foreach (array_keys(self::FIELDS) as $name) {
            $value = $row[$name] ?? null;
            $fields[$name] = is_string($value) ? $value : null;
        }

        return $fields;
    }

    /**
     * Reads only editable fields for the current owner.
     *
     * @param Connection $db Account database connection for the current application.
     * @param AccountIdentity $owner Account whose editable profile fields are requested.
     *
     * @return array<string, string|null> Existing fields, or an empty array for a new profile.
     */
    public static function forOwner(Connection $db, AccountIdentity $owner): array
    {
        return self::forAccount($db, $owner->getId());
    }

    /**
     * Applies the field allowlist and length limits to profile form submissions.
     *
     * @param array<array-key, mixed> $input Proposed profile values.
     *
     * @return array<string, string|null>|null Normalized fields, or `null` on a validation failure.
     */
    public static function normalize(array $input): array|null
    {
        $values = [];

        foreach ($input as $field => $value) {
            if ($value === null && isset(self::FIELDS[$field])) {
                $values[$field] = null;

                continue;
            }

            if (
                !isset(self::FIELDS[$field]) || !is_string($value) || strlen($value) > self::FIELDS[$field]
                || str_contains($value, "\0") || preg_match('//u', $value) !== 1
            ) {
                return null;
            }

            $value = trim($value);

            if ($value !== '' && $field === 'public_email' && Credentials::email($value) === null) {
                return null;
            }

            if ($value !== '' && $field === 'timezone' && !in_array($value, DateTimeZone::listIdentifiers(), true)) {
                return null;
            }

            $values[$field] = $value === '' ? null : $value;
        }

        return $values;
    }

    /**
     * Applies only approved profile fields. Ownership and authentication attributes cannot be assigned.
     *
     * @param Connection $db Account database connection for the current application.
     * @param AccountIdentity $owner Signed-in account whose session key must still be current.
     * @param mixed $input Submitted profile form values.
     */
    public static function saveForOwner(Connection $db, AccountIdentity $owner, mixed $input): bool
    {
        if (!is_array($input) || $input === []) {
            return false;
        }

        $values = self::normalize($input);

        if ($values === null) {
            return false;
        }

        return (new AccountStorage($db))->transaction(static function () use ($owner, $values): bool {
            $id = $owner->getId();

            if (!AccountRecord::lockActive($id, $owner)) {
                return false;
            }

            if (!self::find()->where(['id' => $id])->exists()) {
                return (new self())->insertOn(self::getDb(), ['id' => $id, ...$values]);
            }

            self::updateAll($values, ['id' => $id]);

            return true;
        });
    }

    /**
     * Returns the prefixed public profile table.
     */
    public static function tableName(): string
    {
        return '{{%profile}}';
    }
}
