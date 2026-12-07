<?php

declare(strict_types=1);

namespace Yii\User\Session\Action;

use yii\web\ForbiddenHttpException;
use yii\web\Response;
use yii\web\UnauthorizedHttpException;

/**
 * Ends the current authenticated browser session.
 */
final class LogoutAction extends AccountAction
{
    /** @return list<string> The browser methods accepted by logout. */
    protected function methods(): array
    {
        return ['POST'];
    }

    /** @return Response A local redirect back to the module login. */
    public function run(): Response
    {
        $app = $this->application();
        $user = $app->getUser();

        if ($user->getIsGuest()) {
            throw new UnauthorizedHttpException('Sign in first.');
        }

        if (!$user->logout()) {
            throw new ForbiddenHttpException('Unable to sign out.');
        }

        return $app->getResponse()->redirect(
            $app->getUrlManager()->createUrl(['/' . $this->accountsModule()->getUniqueId() . '/login']),
            303,
            false,
        );
    }
}
