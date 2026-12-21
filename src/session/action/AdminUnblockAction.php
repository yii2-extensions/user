<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Override;
use yii\web\{NotFoundHttpException, Response};
use yii2\extensions\user\admin\Operation;

/**
 * Restores the selected account without confirming it or removing its authenticator.
 */
final class AdminUnblockAction extends AdminChangeAction
{
    /**
     * Presents the target and accepts a reauthenticated POST for this operation.
     *
     * @throws NotFoundHttpException if the requested target is unavailable for this operation.
     *
     * @return Response|string Staff review form or a redirect to the directory after restoring access.
     */
    #[Override]
    public function run(): Response|string
    {
        return $this->review(Operation::UNBLOCK);
    }
}
