<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Yii;
use yii\base\InvalidConfigException;
use yii\web\{ConflictHttpException, Response};
use yii2\extensions\user\session\{LoginDecision, PasswordAuthentication};

/**
 * Serves the login form and establishes a session only after admission.
 */
final class LoginAction extends AccountAction
{
    /**
     * Renders the form for guests and admits a valid login only after the host policy allows it.
     *
     * @throws ConflictHttpException if a signed-in visitor submits another login.
     * @throws InvalidConfigException if the action or host application is misconfigured.
     *
     * @return Response|string A 303 redirect for a signed-in visitor or form markup for a guest. A failed
     * submission renders the form with status 422 and does not start an authenticated session.
     */
    public function run(): Response|string
    {
        $module = $this->accountsModule();
        $app = $this->application();

        $admission = $module->loginAdmission;
        $route = $module->signedInRoute;

        if ($admission === null || !str_starts_with($route, '/') || str_starts_with($route, '//')) {
            throw new InvalidConfigException(
                'Configure an account login admission policy and a local signed-in route.',
            );
        }

        $request = $app->getRequest();
        $response = $app->getResponse();
        $user = $app->getUser();

        $failure = false;

        if (!$user->getIsGuest()) {
            if ($request->getIsPost()) {
                throw new ConflictHttpException(
                    'Sign out before signing in with another account.',
                );
            }

            return $response->redirect(
                $app->getUrlManager()->createUrl([$route]),
                303,
                false,
            );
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
                return $response->redirect(
                    $app->getUrlManager()->createUrl([$route]),
                    303,
                    false,
                );
            }

            $failure = true;

            $response->setStatusCode(422);
        }

        $view = $app->getView();
        $form = $view->renderFile(
            Yii::getAlias($module->loginView ?? __DIR__ . '/../views/login.php'),
            [
                'actionUrl' => $app->getUrlManager()->createUrl(['/' . $this->getUniqueId()]),
                'failure' => $failure,
                'registrationUrl' => $module->enableRegistration
                    ? $app->getUrlManager()->createUrl(['/' . $module->getUniqueId() . '/register'])
                    : null,
            ],
            $this,
        );

        return $view->renderFile(
            Yii::getAlias($module->viewLayout ?? __DIR__ . '/../views/layout.php'),
            [
                'content' => $form,
                'title' => Yii::t('app', 'Sign in'),
            ],
            $this,
        );
    }

    /**
     * @return list<string> The browser methods accepted by login.
     */
    protected function methods(): array
    {
        return [
            'GET',
            'POST',
        ];
    }
}
