<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Override;
use yii\web\{NotFoundHttpException, Response};
use yii2\extensions\user\admin\Operation;

/**
 * Issues a password reset link to the verified account mailbox.
 */
final class AdminResetAction extends AdminChangeAction
{
    /**
     * Presents the target and accepts a reauthenticated POST for this operation.
     *
     * @throws NotFoundHttpException if the requested target is unavailable for this operation.
     *
     * @return Response|string Staff review form or a redirect after requesting a reset for the stored address.
     */
    #[Override]
    public function run(): Response|string
    {
        return $this->review(Operation::RESET);
    }
}
