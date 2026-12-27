<?php

declare(strict_types=1);

namespace yii2\extensions\user\admin;

/**
 * Lists the account states shown and filtered in the staff directory.
 */
enum AccountStatus: string
{
    /**
     * Confirmed account that can sign in.
     */
    case ACTIVE = 'active';

    /**
     * Account suspended by staff, whether or not its mailbox was confirmed.
     */
    case BLOCKED = 'blocked';

    /**
     * Account whose mailbox is not confirmed yet.
     */
    case PENDING = 'pending';

    /**
     * Returns the query condition that selects the accounts in this state.
     *
     * @return list<array<array-key, int|string>|string> Condition over the columns of the account table.
     */
    public function condition(): array
    {
        return match ($this) {
            self::ACTIVE => ['and', ['blocked_at' => 0], ['>', 'confirmed_at', 0]],
            self::BLOCKED => ['and', ['>', 'blocked_at', 0]],
            self::PENDING => ['and', ['blocked_at' => 0, 'confirmed_at' => 0]],
        };
    }

    /**
     * Returns the state that the stored status timestamps describe.
     *
     * @param int|null $confirmedAt Confirmation time, or `null` for a pending account.
     * @param int|null $blockedAt Suspension time, or `null` for an account that is not blocked.
     */
    public static function of(int|null $confirmedAt, int|null $blockedAt): self
    {
        return match (true) {
            $blockedAt !== null => self::BLOCKED,
            $confirmedAt !== null => self::ACTIVE,
            default => self::PENDING,
        };
    }
}
