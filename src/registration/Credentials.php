<?php

declare(strict_types=1);

namespace yii2\extensions\user\registration;

use SensitiveParameter;
use yii\base\InvalidConfigException;

use function filter_var;
use function in_array;
use function is_string;
use function password_algos;
use function password_hash;
use function preg_match;
use function str_contains;
use function strlen;
use function strtolower;
use function trim;

use const FILTER_VALIDATE_EMAIL;

/**
 * Canonical identifiers and password rules shared by registration, adoption and account changes.
 */
final class Credentials
{
    /**
     * Checks the submitted length before trimming and validating the ASCII mailbox.
     *
     * @param mixed $value Submitted address before normalization.
     *
     * @return string|null Lowercase, trimmed address, or `null` for malformed input.
     */
    public static function email(mixed $value): string|null
    {
        if (!is_string($value) || strlen($value) > 254) {
            return null;
        }

        $email = strtolower(trim($value));

        return preg_match('/\A[!-~]+\z/', $email) === 1 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false
            ? $email
            : null;
    }

    /**
     * Hashes an accepted new password with Argon2id.
     *
     * @param string $password Validated password in its original byte representation.
     *
     * @throws InvalidConfigException if the runtime cannot provide Argon2id.
     */
    public static function hash(#[SensitiveParameter] string $password): string
    {
        if (!in_array('argon2id', password_algos(), true)) {
            throw new InvalidConfigException('Account passwords require Argon2id support in PHP.');
        }

        return password_hash($password, 'argon2id');
    }

    /**
     * Checks a new password without changing its bytes.
     *
     * @param mixed $password Proposed password before hashing.
     *
     * @phpstan-assert-if-true string $password
     */
    public static function validPassword(#[SensitiveParameter] mixed $password): bool
    {
        return is_string($password) && strlen($password) >= 15 && strlen($password) <= 1024
            && !str_contains($password, "\0");
    }

    /**
     * Checks the canonical account name accepted at registration and import.
     *
     * @param mixed $username Proposed ASCII account name.
     *
     * @phpstan-assert-if-true =string $username
     */
    public static function validUsername(mixed $username): bool
    {
        return is_string($username) && preg_match('/\A[a-z0-9_]{3,32}\z/', $username) === 1;
    }
}
