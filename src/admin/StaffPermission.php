<?php

declare(strict_types=1);

namespace yii2\extensions\user\admin;

/**
 * Lists every Yii RBAC permission that the account administration checks.
 */
enum StaffPermission: string
{
    /**
     * Marks a full administrator, the only operator who may block another account.
     */
    case ADMINISTRATOR = 'accounts.administrator';

    /**
     * Permits {@see Operation::BLOCK}, together with {@see self::ADMINISTRATOR}.
     */
    case BLOCK = 'accounts.block';

    /**
     * Permits {@see Operation::RESET}.
     */
    case RESET = 'accounts.reset';

    /**
     * Permits {@see Operation::UNBLOCK}.
     */
    case UNBLOCK = 'accounts.unblock';

    /**
     * Opens the staff directory. Every operation requires it.
     */
    case VIEW = 'accounts.view';

    /**
     * Returns the description stored with a new permission.
     */
    public function description(): string
    {
        return match ($this) {
            self::ADMINISTRATOR => 'Act as a full account administrator',
            self::BLOCK => 'Block accounts',
            self::RESET => 'Send password reset links to accounts',
            self::UNBLOCK => 'Unblock accounts',
            self::VIEW => 'View the account directory',
        };
    }
}
