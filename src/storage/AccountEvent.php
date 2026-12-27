<?php

declare(strict_types=1);

namespace yii2\extensions\user\storage;

use RuntimeException;
use yii2\extensions\user\registration\RegistrationRecord;

use function bin2hex;
use function random_bytes;
use function time;

/**
 * Records successful account operations in the same transaction as the state change.
 */
final class AccountEvent extends RegistrationRecord
{
    /**
     * Stores the operation and participant IDs. The event has no free-form payload.
     *
     * @param string $operation Name chosen by the account service.
     * @param int|string $accountId ID of the affected account.
     * @param int|string|null $actorId Staff ID, or `null` for an action performed by the owner.
     * @param string|null $subject Name of the role that changed, or `null` for other operations.
     *
     * @throws RuntimeException if the audit event cannot be persisted.
     */
    public static function record(
        string $operation,
        int|string $accountId,
        int|string|null $actorId = null,
        string|null $subject = null,
    ): void {
        if (!(new self())->insertOn(
            self::getDb(),
            [
                'id' => bin2hex(random_bytes(16)),
                'operation' => $operation,
                'account_id' => $accountId,
                'actor_id' => $actorId ?? $accountId,
                'occurred_at' => time(),
                'subject' => $subject,
            ],
        )) {
            throw new RuntimeException('Unable to record the account event.');
        }
    }

    /**
     * Returns the account audit table.
     */
    public static function tableName(): string
    {
        return '{{%account_event}}';
    }
}
