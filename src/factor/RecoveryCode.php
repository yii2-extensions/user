<?php

declare(strict_types=1);

namespace yii2\extensions\user\factor;

use RuntimeException;
use SensitiveParameter;
use yii2\extensions\user\registration\RegistrationRecord;

use function bin2hex;
use function hash;
use function implode;
use function is_string;
use function preg_match;
use function random_bytes;
use function str_split;
use function strtoupper;
use function trim;

/**
 * Stores one-time recovery code digests under the owner's account lock.
 */
final class RecoveryCode extends RegistrationRecord
{
    /**
     * Deletes the matching single-use digest under the owning transaction.
     *
     * @param int|string $id Owner of the printed code.
     * @param mixed $input Pasted or typed code, including the printed separators.
     */
    public static function consume(int|string $id, #[SensitiveParameter] mixed $input): bool
    {
        if (!is_string($input)) {
            return false;
        }

        $code = strtoupper(trim($input));

        return preg_match('/\A[0-9A-F]{8}(?:-[0-9A-F]{8}){3}\z/', $code) === 1
            && self::deleteAll(['account_id' => $id, 'digest' => self::digest($id, $code)]) === 1;
    }

    /**
     * Replaces all codes for an owner. Only the immediate success response receives the printed values.
     *
     * @param int|string $id Enrolled account.
     *
     * @throws RuntimeException if a replacement code cannot be stored.
     *
     * @return list<string> Eight independent 128-bit recovery codes.
     */
    public static function replace(int|string $id): array
    {
        self::deleteAll(['account_id' => $id]);
        $codes = [];

        for ($i = 0; $i < 8; ++$i) {
            $code = implode('-', str_split(strtoupper(bin2hex(random_bytes(16))), 8));

            if (!(new self())->insertOn(self::getDb(), ['account_id' => $id, 'digest' => self::digest($id, $code)])) {
                throw new RuntimeException('Unable to save the recovery codes.');
            }

            $codes[] = $code;
        }

        return $codes;
    }

    /**
     * Returns the table of unused recovery codes.
     */
    public static function tableName(): string
    {
        return '{{%account_code}}';
    }

    /**
     * Binds the high-entropy code digest to one purpose and one account.
     *
     * @param int|string $id Account that owns the recovery code.
     * @param string $code Unhashed code to bind to this owner.
     */
    private static function digest(int|string $id, #[SensitiveParameter] string $code): string
    {
        return hash('sha256', "yii-user:recovery\0" . $id . "\0" . $code);
    }
}
