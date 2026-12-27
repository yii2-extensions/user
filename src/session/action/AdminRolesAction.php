<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Override;
use Yii;
use yii\web\{ForbiddenHttpException, NotFoundHttpException};
use yii2\extensions\user\admin\RoleChange;

/**
 * Lists the roles of one account with the changes the current operator may review.
 */
final class AdminRolesAction extends StaffAction
{
    /**
     * Renders every role of the authorization manager.
     *
     * @throws ForbiddenHttpException if the operator cannot manage the roles of this account.
     * @throws NotFoundHttpException if the account is unknown.
     */
    #[Override]
    public function run(): string
    {
        $service = $this->administration();
        $id = $this->target();

        $account = $service->roles($id) ?? throw new NotFoundHttpException();

        $roles = [];

        foreach ($account['roles'] as $role) {
            $change = $role['assigned'] ? RoleChange::REVOKE : RoleChange::ASSIGN;

            $roles[] = [
                'name' => $role['name'],
                'description' => $role['description'],
                'assigned' => $role['assigned'],
                'changeUrl' => $role['changeable']
                    ? $this->url($change->value, ['id' => $id, 'role' => $role['name']])
                    : null,
            ];
        }

        return $this->page(
            Yii::t('app', 'Account roles'),
            [
                'id' => $id,
                'username' => $account['username'],
                'roles' => $roles,
                'receipt' => $this->outcome($id),
                'adminUrl' => $this->url('admin'),
                'accountUrl' => $this->url('admin-view', ['id' => $id]),
            ],
        );
    }
}
