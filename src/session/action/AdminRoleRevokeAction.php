<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Override;
use yii\web\{ForbiddenHttpException, NotFoundHttpException, Response};
use yii2\extensions\user\admin\RoleChange;

/**
 * Revokes one role from the selected account.
 */
final class AdminRoleRevokeAction extends AdminRoleChangeAction
{
    /**
     * Presents the target and accepts a reauthenticated POST for this change.
     *
     * @throws ForbiddenHttpException if the operator cannot change this role for the account.
     * @throws NotFoundHttpException if the account or role is unknown, or the change does not apply.
     *
     * @return Response|string Staff review form or a redirect to the roles of the account.
     */
    #[Override]
    public function run(): Response|string
    {
        return $this->review(RoleChange::REVOKE);
    }
}
