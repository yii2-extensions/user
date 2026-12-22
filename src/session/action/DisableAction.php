<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Override;
use yii\web\{ForbiddenHttpException, NotFoundHttpException, Response, UnauthorizedHttpException};

/**
 * Removes a device only when host admission permits password-only access.
 */
final class DisableAction extends FactorAction
{
    /**
     * Verifies both credentials and returns to the security overview on success.
     *
     * @throws ForbiddenHttpException if the account cannot perform this factor change.
     * @throws NotFoundHttpException if the host has no authenticator.
     * @throws UnauthorizedHttpException if the session has no active owner.
     *
     * @return Response|string Verification form or a redirect to the security overview.
     */
    #[Override]
    public function run(): Response|string
    {
        return $this->manage(true);
    }
}
