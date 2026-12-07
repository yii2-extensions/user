<?php

declare(strict_types=1);

namespace Yii\User\Session\Action;

use Yii;
use yii\base\InvalidConfigException;
use yii\web\ConflictHttpException;
use yii\web\Response;
use Yii\User\Session\LoginDecision;
use Yii\User\Session\PasswordAuthentication;

/**
 * Serves the login form and establishes a session only after admission.
 */
final class LoginAction extends AccountAction
{
    /** @return list<string> The browser methods accepted by login. */
    protected function methods(): array
    {
        return ['GET', 'POST'];
    }

    /** @return Response|string A local post-login redirect or the form. */
    public function run(): Response|string
    {
        $module = $this->accountsModule();
        $app = $this->application();
        $admission = $module->loginAdmission;
        $route = $module->signedInRoute;

        if ($admission === null || !str_starts_with($route, '/') || str_starts_with($route, '//')) {
            throw new InvalidConfigException('Configure an account login admission policy and a local signed-in route.');
        }

        $request = $app->getRequest();
        $response = $app->getResponse();
        $user = $app->getUser();
        $failure = false;

        if (!$user->getIsGuest()) {
            if ($request->getIsPost()) {
                throw new ConflictHttpException('Sign out before signing in with another account.');
            }

            return $response->redirect($app->getUrlManager()->createUrl([$route]), 303, false);
        }

        if ($request->getIsPost()) {
            $identity = (new PasswordAuthentication())->verify(
                $request->post('username'),
                $request->post('password'),
            );

            if (
                $identity !== null
                && $admission->decide($identity) === LoginDecision::Complete
                && $user->login($identity, 0)
            ) {
                return $response->redirect($app->getUrlManager()->createUrl([$route]), 303, false);
            }

            $failure = true;
            $response->setStatusCode(422);
        }

        $view = $app->getView();
        $form = $view->renderFile(
            Yii::getAlias($module->loginView ?? __DIR__ . '/../views/login.php'),
            ['actionUrl' => $app->getUrlManager()->createUrl(['/' . $this->getUniqueId()]), 'failure' => $failure],
            $this,
        );

        return $view->renderFile(
            Yii::getAlias($module->viewLayout ?? __DIR__ . '/../views/layout.php'),
            ['content' => $form],
            $this,
        );
    }
}
