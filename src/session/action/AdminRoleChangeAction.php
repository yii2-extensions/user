<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Yii;
use yii\web\{ForbiddenHttpException, NotFoundHttpException, Response};
use yii2\extensions\user\admin\RoleChange;

/**
 * Serves the review form of a role change. The action fixes the change independently of request fields.
 */
abstract class AdminRoleChangeAction extends StaffAction
{
    /**
     * Checks current permissions and assignments before displaying the target or accepting the change.
     *
     * @param RoleChange $change The only change this action can authorize.
     *
     * @throws ForbiddenHttpException if the operator cannot change this role for the account.
     * @throws NotFoundHttpException if the account or role is unknown, or the change does not apply.
     *
     * @return Response|string Review page or a redirect to the roles once the change succeeds.
     */
    final protected function review(RoleChange $change): Response|string
    {
        $service = $this->administration();
        $app = $this->application();
        $id = $this->target();
        $name = $this->target('role');

        $account = $service->roles($id) ?? throw new NotFoundHttpException();

        $role = null;

        foreach ($account['roles'] as $candidate) {
            if ($candidate['name'] === $name) {
                $role = $candidate;
            }
        }

        if ($role === null || !$change->applies($role['assigned'])) {
            throw new NotFoundHttpException();
        }

        if (!$role['changeable']) {
            throw new ForbiddenHttpException();
        }

        $request = $app->getRequest();

        if ($request->getIsPost()) {
            if ($service->changeRole($change, $id, $name, $request->post('password'))) {
                return $this->completed('admin-roles', ['id' => $id]);
            }

            $app->getResponse()->setStatusCode(422);
        }

        $title = match ($change) {
            RoleChange::ASSIGN => Yii::t('app', 'Assign role'),
            RoleChange::REVOKE => Yii::t('app', 'Revoke role'),
        };

        return $this->renderAccountPage(
            $this->accountsModule()->views[$this->actionId()] ?? __DIR__ . '/../views/admin-role-change.php',
            [
                'id' => $id,
                'username' => $account['username'],
                'role' => $name,
                'change' => $change,
                'actionUrl' => $this->url($this->actionId()),
                'rolesUrl' => $this->url('admin-roles', ['id' => $id]),
                'invalid' => $request->getIsPost(),
            ],
            $title,
        );
    }
}
