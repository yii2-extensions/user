<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\support;

use Yii;
use yii\rbac\DbManager;
use yii\web\{Application, User};
use yii2\extensions\user\admin\Administration;
use yii2\extensions\user\session\AccountIdentity;

use function is_scalar;
use function is_string;

/**
 * Stores real roles in the account database, next to the account tables.
 */
abstract class RoleTestCase extends DatabaseTestCase
{
    protected DbManager $auth;
    protected User $user;

    private bool $installed = false;

    /**
     * Assigns one fixture role.
     */
    final protected function assign(AccountIdentity $account, string $name): void
    {
        $role = $this->auth->getRole($name);

        self::assertNotNull(
            $role,
            "The fixture role '{$name}' must exist.",
        );

        $this->auth->assign($role, $account->getId());
    }

    /**
     * Reads the audited changes of one account.
     *
     * @return list<array{string, string|null, string}> Operation, subject and actor ID in alphabetical order.
     */
    final protected function events(AccountIdentity $account): array
    {
        $events = [];

        $rows = $this
            ->rows('account_event')
            ->where(['account_id' => $account->getId()])
            ->orderBy(['operation' => SORT_ASC])
            ->all($this->db);

        foreach ($rows as $row) {
            self::assertIsArray(
                $row,
                'An event must be readable.',
            );

            $subject = $row['subject'] ?? null;
            $actor = $row['actor_id'] ?? null;
            $operation = $row['operation'] ?? null;

            self::assertTrue(
                is_string($operation) && is_scalar($actor) && ($subject === null || is_string($subject)),
                'An event must name its operation and actor.',
            );

            $events[] = [$operation, $subject, (string) $actor];
        }

        return $events;
    }

    /**
     * Builds the service for the current fixture operator.
     */
    final protected function service(): Administration
    {
        return new Administration($this->db, $this->user, null, $this->auth);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->auth = new DbManager(['db' => $this->db]);

        new Application(
            [
                'id' => 'roles',
                'basePath' => __DIR__,
                'components' => [
                    'authManager' => $this->auth,
                    'db' => $this->db,
                    'request' => [
                        'scriptFile' => __FILE__,
                        'scriptUrl' => '/index.php',
                    ],
                ],
            ],
        );

        RbacTables::install($this->db);

        $this->installed = true;

        StaffRoles::install($this->auth);

        $this->user = new User(
            [
                'accessChecker' => $this->auth,
                'enableSession' => false,
                'identityClass' => AccountIdentity::class,
            ],
        );
    }

    protected function tearDown(): void
    {
        try {
            if ($this->installed) {
                RbacTables::remove($this->db);
            }
        } finally {
            Yii::$app = null;

            parent::tearDown();
        }
    }
}
