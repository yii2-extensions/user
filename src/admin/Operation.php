<?php

declare(strict_types=1);

namespace yii2\extensions\user\admin;

/**
 * Lists the only staff changes accepted by the account module and their corresponding Yii RBAC permissions.
 */
enum Operation: string
{
    /**
     * Suspends an account and revokes its live sessions and links.
     */
    case BLOCK = StaffPermission::BLOCK->value;

    /**
     * Issues a reset link to the stored address of an active account.
     */
    case RESET = StaffPermission::RESET->value;

    /**
     * Restores access without changing the account's confirmation or factor requirements.
     */
    case UNBLOCK = StaffPermission::UNBLOCK->value;

    /**
     * Checks whether the requested transition is possible for a public directory entry.
     *
     * @param array{confirmed_at: int|string, blocked_at: int|string, ...} $row Account state under consideration.
     */
    public function applies(array $row): bool
    {
        return match ($this) {
            self::BLOCK => (int) $row['blocked_at'] === 0,
            self::UNBLOCK => $row['blocked_at'] > 0,
            self::RESET => (int) $row['blocked_at'] === 0 && $row['confirmed_at'] > 0,
        };
    }

    /**
     * Checks whether the requested transition is possible for an account status.
     *
     * @param AccountStatus $status Current status of the target.
     */
    public function fits(AccountStatus $status): bool
    {
        return match ($this) {
            self::BLOCK => $status !== AccountStatus::BLOCKED,
            self::UNBLOCK => $status === AccountStatus::BLOCKED,
            self::RESET => $status === AccountStatus::ACTIVE,
        };
    }

    /**
     * Returns the account action ID for this operation.
     *
     * @return 'admin-block'|'admin-reset'|'admin-unblock'
     */
    public function route(): string
    {
        return match ($this) {
            self::BLOCK => 'admin-block',
            self::RESET => 'admin-reset',
            self::UNBLOCK => 'admin-unblock',
        };
    }
}
