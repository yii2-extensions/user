<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\integration;

use PHPUnit\Framework\Attributes\Group;
use Yii;
use yii\console\ExitCode;
use yii\rbac\DbManager;
use yii2\extensions\user\console\AccountController;
use yii2\extensions\user\tests\support\{ConsoleRun, RoleTestCase};

/**
 * Integration tests for the `create-admin-role` command of {@see AccountController} with {@see DbManager} on the
 * configured engine.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
final class AdminRoleStorageTest extends RoleTestCase
{
    public function testStoreTheRoleAndEveryPermission(): void
    {
        $this->auth->removeAll();

        $controller = new AccountController('account', Yii::$app);

        $run = ConsoleRun::of($controller, 'create-admin-role', []);

        self::assertSame(
            [
                ExitCode::OK,
                '',
            ],
            [
                $run->code,
                $run->errors,
            ],
            'The command must work with the RBAC tables of Yii.',
        );
        $data = $this->db->getDriverName() === 'sqlsrv'
            ? ''
            : null;

        self::assertSame(
            [
                $data,
                $data,
            ],
            [
                $this->auth->getRole('administrator')?->data,
                $this->auth->getPermission('accounts.view')?->data,
            ],
            'Only SQL Server needs a value for an item without data.',
        );
        self::assertCount(
            7,
            (new DbManager(['db' => $this->db]))->getPermissionsByRole('administrator'),
            'The role must hold every staff permission.',
        );
    }
}
