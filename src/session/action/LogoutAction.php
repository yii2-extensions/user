<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use yii\web\ForbiddenHttpException;
use yii\web\Response;
use yii\web\UnauthorizedHttpException;

/**
 * Ends the current authenticated browser session.
 */
final class LogoutAction extends AccountAction
{
    /**
     * Signs out the current account when the host allows logout.
     *
     * @throws ForbiddenHttpException if the host rejects logout.
     * @throws UnauthorizedHttpException if no account is signed in.
     *
     * @return Response A 303 redirect to the module's login route.
     */
    public function run(): Response
    {
        $app = $this->application();
        $user = $app->getUser();

        if ($user->getIsGuest()) {
            throw new UnauthorizedHttpException(
                'Sign in first.',
            );
        }

        if (!$user->logout()) {
            throw new ForbiddenHttpException(
                'Unable to sign out.',
            );
        }

        return $app->getResponse()->redirect(
            $app->getUrlManager()->createUrl(['/' . $this->route('login')]),
            303,
            false,
        );
    }
}
