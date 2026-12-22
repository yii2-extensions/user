<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Override;
use yii\web\{NotFoundHttpException, Response};
use yii2\extensions\user\admin\Operation;

/**
 * Suspends the selected account and revokes outstanding credentials.
 */
final class AdminBlockAction extends AdminChangeAction
{
    /**
     * Presents the target and accepts a reauthenticated POST for this operation.
     *
     * @throws NotFoundHttpException if the requested target is unavailable for this operation.
     *
     * @return Response|string Staff review form or a redirect to the directory after blocking the account.
     */
    #[Override]
    public function run(): Response|string
    {
        return $this->review(Operation::BLOCK);
    }
}
