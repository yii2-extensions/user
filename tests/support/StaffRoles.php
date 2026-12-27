<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\support;

use yii\db\Connection;
use yii\di\Instance;
use yii\rbac\{DbManager, ManagerInterface, PhpManager};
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
     * Returns the data that an application gives to an item without data: Yii 2.0 cannot store a `null` on SQL Server.
     */
    public static function emptyData(ManagerInterface $auth): string|null
    {
        return $auth instanceof DbManager
            && Instance::ensure($auth->db, Connection::class)->getDriverName() === 'sqlsrv'
                ? ''
                : null;
    }

    /**
     * Opens the authorization files of a directory.
     *
     * @param string $directory Private directory of the test.
     */
    public static function files(string $directory): PhpManager
    {
        return new PhpManager(
            [
                'assignmentFile' => "{$directory}/assignments.php",
                'itemFile' => "{$directory}/items.php",
                'ruleFile' => "{$directory}/rules.php",
            ],
        );
    }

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
            $permissions[$name]->description = "Permission {$name}";
            $permissions[$name]->data = self::emptyData($auth);

            $auth->add($permissions[$name]);
        }

        foreach (self::ROLES as $name => $children) {
            $role = $auth->createRole($name);

            $role->description = "Role {$name}";
            $role->data = self::emptyData($auth);

            $auth->add($role);

            foreach ($children as $child) {
                $auth->addChild($role, $permissions[$child]);
            }
        }
    }
}
