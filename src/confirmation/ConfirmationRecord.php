<?php

declare(strict_types=1);

namespace yii2\extensions\user\confirmation;

use SensitiveParameter;
use yii\db\Expression;
use yii2\extensions\user\registration\{AccountRecord, RegistrationRecord};

/**
 * Stores the verification digest for one pending account on the scoped account connection.
 */
final class ConfirmationRecord extends RegistrationRecord
{
    /**
     * Locks the pending account first, then rechecks the proof before committing the change.
     *
     * @param int|string $id Candidate account selected before the transaction.
     * @param string $email Original recipient of the link.
     * @param string $digest Digest of the supplied confirmation token.
     */
    public static function consume(
        int|string $id,
        #[SensitiveParameter]
        string $email,
        #[SensitiveParameter]
        string $digest,
    ): bool {
        if (AccountRecord::updateAll(
            ['confirmed_at' => time()],
            ['id' => $id, 'email' => $email, 'blocked_at' => 0, 'confirmed_at' => 0],
        ) !== 1) {
            return false;
        }

        // Returning false rolls back confirmation if a concurrent resend replaced this link.
        return self::deleteAll(
            ['and', ['account_id' => $id, 'digest' => $digest, 'email' => $email], ['>', 'expires_at', time()]],
        ) === 1;
    }

    /**
     * Rotates an eligible account's digest or issues its first one in the caller's transaction.
     *
     * @param string $email Canonical mailbox of the pending account.
     * @param string $digest Purpose-bound digest of the new token.
     * @param int $lifetime Seconds until the link expires.
     * @param int $interval Minimum seconds between deliveries to the same mailbox.
     *
     * @return bool Whether the caller may deliver the new token after commit.
     */
    public static function issue(
        #[SensitiveParameter]
        string $email,
        #[SensitiveParameter]
        string $digest,
        int $lifetime,
        int $interval,
    ): bool {
        $now = time();
        $pending = AccountRecord::find()
            ->alias('account')
            ->select('account.id')
            ->where(['account.blocked_at' => 0, 'account.confirmed_at' => 0, 'account.email' => $email]);
        $values = ['email' => $email, 'digest' => $digest, 'issued_at' => $now, 'expires_at' => $now + $lifetime];

        // Write first so two SQLite resends serialize before deciding whether the account needs its first link.
        $rotated = self::updateAll(
            $values,
            [
                'and',
                ['in', 'account_id', $pending],
                ['or', ['<>', 'email', $email], ['<=', 'issued_at', $now - $interval]],
            ],
        );

        if ($rotated === 1) {
            return true;
        }

        $existing = self::find()->select('account_id')->where(['account_id' => new Expression('[[account.id]]')]);
        $id = $pending->andWhere(['not exists', $existing])->scalar(self::getDb());

        return $id !== false && (new self())->insertOn(self::getDb(), ['account_id' => $id, ...$values]);
    }

    /**
     * Returns the prefixed table holding the one active confirmation per account.
     */
    public static function tableName(): string
    {
        return '{{%account_confirmation}}';
    }
}
