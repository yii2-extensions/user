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
     * Permits creating confirmed accounts from the staff directory.
     */
    case CREATE = 'accounts.create';

    /**
     * Permits {@see Operation::RESET}.
     */
    case RESET = 'accounts.reset';

    /**
     * Permits every {@see RoleChange}. A role that carries staff permissions also needs {@see self::ADMINISTRATOR}.
     */
    case ROLES = 'accounts.roles';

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
            self::CREATE => 'Create accounts',
            self::RESET => 'Send password reset links to accounts',
            self::ROLES => 'Assign and revoke the roles of accounts',
            self::UNBLOCK => 'Unblock accounts',
            self::VIEW => 'View the account directory',
        };
    }
}
