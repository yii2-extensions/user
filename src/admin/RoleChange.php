<?php

declare(strict_types=1);

namespace yii2\extensions\user\admin;

/**
 * Lists the role changes accepted by the account module. The value is the audited operation and the action ID.
 */
enum RoleChange: string
{
    /**
     * Assigns a role that the account does not hold.
     */
    case ASSIGN = 'admin-role-assign';

    /**
     * Revokes a role assigned directly to the account.
     */
    case REVOKE = 'admin-role-revoke';

    /**
     * Checks whether the change is possible for the current assignment.
     *
     * @param bool $assigned Whether the account holds the role.
     */
    public function applies(bool $assigned): bool
    {
        return $assigned === ($this === self::REVOKE);
    }
}
