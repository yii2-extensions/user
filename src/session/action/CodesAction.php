<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Override;
use yii\web\{ForbiddenHttpException, NotFoundHttpException, Response, UnauthorizedHttpException};

/**
 * Replaces all unused recovery codes for the signed-in owner.
 */
final class CodesAction extends FactorAction
{
    /**
     * Verifies fresh credentials before showing newly generated codes.
     *
     * @throws ForbiddenHttpException if the account cannot perform this factor change.
     * @throws NotFoundHttpException if the host has no authenticator.
     * @throws UnauthorizedHttpException if the session has no active owner.
     *
     * @return Response|string Verification form or the newly issued codes shown only once.
     */
    #[Override]
    public function run(): Response|string
    {
        return $this->manage(false);
    }
}
