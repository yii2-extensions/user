<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\support;

use yii\rbac\ManagerInterface;
use yii2\extensions\user\admin\StaffPermission;

/**
 * Installs the roles that the administration tests assign.
 */
final class StaffRoles
{
    /**
     * Permissions of every role. `editor` belongs to the application and carries no staff permission.
     */
    private const array ROLES = [
        'administrator' => [
            'accounts.administrator',
            'accounts.block',
            'accounts.create',
            'accounts.reset',
            'accounts.roles',
            'accounts.unblock',
            'accounts.view',
        ],
        'editor' => ['posts.edit'],
        'manager' => [
            'accounts.create',
            'accounts.roles',
            'accounts.view',
        ],
        'support' => ['accounts.view'],
    ];

    /**
     * Adds the permissions and the roles.
     *
     * @param ManagerInterface $auth Empty authorization manager.
     */
    public static function install(ManagerInterface $auth): void
    {
        $names = [
            'posts.edit',
            ...array_column(StaffPermission::cases(), 'value'),
        ];

        $permissions = [];

        foreach ($names as $name) {
            $permissions[$name] = $auth->createPermission($name);

            $auth->add($permissions[$name]);
        }

        foreach (self::ROLES as $name => $children) {
            $role = $auth->createRole($name);

            $role->description = "Role {$name}";

            $auth->add($role);

            foreach ($children as $child) {
                $auth->addChild($role, $permissions[$child]);
            }
        }
    }
}
