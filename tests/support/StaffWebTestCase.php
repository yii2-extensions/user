<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\support;

use yii\helpers\FileHelper;
use yii\rbac\PhpManager;
use yii2\extensions\user\session\AccountIdentity;

/**
 * Starts administration route tests with a signed-in administrator, a distinct member and real RBAC roles.
 *
 * The roles are `administrator` with every staff permission, `manager` with `accounts.view`, `accounts.roles` and
 * `accounts.create`, `support` with `accounts.view`, and `editor` without a staff permission.
 */
abstract class StaffWebTestCase extends WebTestCase
{
    protected PhpManager $auth;
    protected AccountIdentity $member;
    protected AccountIdentity $operator;

    private string $rbac;

    /**
     * Replaces every role of an account.
     *
     * @param AccountIdentity $account Account that receives the roles.
     * @param string ...$roles Names of the new roles.
     */
    final protected function grant(AccountIdentity $account, string ...$roles): void
    {
        $this->auth->revokeAll($account->getId());

        foreach ($roles as $name) {
            $role = $this->auth->getRole($name);

            self::assertNotNull(
                $role,
                "The fixture role '{$name}' must exist.",
            );

            $this->auth->assign($role, $account->getId());
        }
    }

    /**
     * Writes account columns directly, as a committed change from another request would.
     *
     * @param AccountIdentity $account Account to update.
     * @param array<string, int|string|null> $columns New column values.
     */
    final protected function mark(AccountIdentity $account, array $columns): void
    {
        $this
            ->db
            ->createCommand()
            ->update(
                '{{%account}}',
                $columns,
                ['id' => $account->getId()],
            )
            ->execute();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->rbac = sys_get_temp_dir() . '/user-rbac-' . bin2hex(random_bytes(12));

        FileHelper::createDirectory($this->rbac, 0o700);

        $this->auth = new PhpManager(
            [
                'assignmentFile' => "{$this->rbac}/assignments.php",
                'itemFile' => "{$this->rbac}/items.php",
                'ruleFile' => "{$this->rbac}/rules.php",
            ],
        );

        StaffRoles::install($this->auth);

        $this->app->set('authManager', $this->auth);

        $this->module->enableAdministration = true;

        $this->operator = StaffAccounts::enroll($this->db, 'operator', self::PASSWORD);
        $this->member = StaffAccounts::enroll($this->db, 'member', self::PASSWORD);

        $this->grant($this->operator, 'administrator');

        $this->app->getUser()->switchIdentity($this->operator);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->rbac)) {
                FileHelper::removeDirectory($this->rbac);
            }
        } finally {
            parent::tearDown();
        }
    }

    /**
     * Returns the text of every node that matches an expression.
     *
     * @param string $markup Rendered page.
     * @param string $expression XPath expression.
     *
     * @return list<string> Text in document order.
     */
    final protected static function texts(string $markup, string $expression): array
    {
        return PageMarkup::texts($markup, $expression);
    }
}
