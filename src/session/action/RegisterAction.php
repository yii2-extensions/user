<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Yii;
use yii\web\{ForbiddenHttpException, NotFoundHttpException, Response};
use yii2\extensions\user\registration\Registration;

/**
 * Serves the opt-in registration form and accepts guest submissions without signing in.
 */
final class RegisterAction extends AccountAction
{
    /**
     * Handles guest registration under the mounted accounts module.
     *
     * @throws ForbiddenHttpException if the visitor is already signed in.
     * @throws NotFoundHttpException if the host has not enabled registration.
     *
     * @return Response|string A local receipt redirect or rendered form. Invalid submissions return status 422.
     */
    public function run(): Response|string
    {
        $module = $this->accountsModule();

        if (!$module->enableRegistration) {
            throw new NotFoundHttpException(
                'Registration is not available.',
            );
        }

        $app = $this->application();

        if (!$app->getUser()->getIsGuest()) {
            throw new ForbiddenHttpException(
                'Registration is only available to guests.',
            );
        }

        $request = $app->getRequest();
        $response = $app->getResponse();
        $url = $app->getUrlManager()->createUrl(['/' . $this->getUniqueId()]);

        $flashKey = 'yii2-user.registration:' . $module->getUniqueId();

        $receipt = false;
        $invalid = false;

        if ($request->getIsPost()) {
            $accepted = (new Registration($app->getDb()))->accept(
                $request->post('username'),
                $request->post('email'),
                $request->post('password'),
            );

            if ($accepted) {
                $app->getSession()->setFlash($flashKey, true);

                return $response->redirect($url, 303, false);
            }

            $invalid = true;

            $response->setStatusCode(422);
        } else {
            $receipt = $app->getSession()->getFlash($flashKey, false, true) === true;
        }

        $view = $app->getView();
        $form = $view->renderFile(
            Yii::getAlias($module->registrationView ?? __DIR__ . '/../views/register.php'),
            [
                'actionUrl' => $url,
                'invalid' => $invalid,
                'loginUrl' => $app->getUrlManager()->createUrl(['/' . $module->getUniqueId() . '/login']),
                'receipt' => $receipt,
            ],
            $this,
        );

        return $view->renderFile(
            Yii::getAlias($module->viewLayout ?? __DIR__ . '/../views/layout.php'),
            [
                'content' => $form,
                'title' => Yii::t('app', 'Create account'),
            ],
            $this,
        );
    }

    /**
     * @return list<string> HTTP methods allowed for registration.
     */
    protected function methods(): array
    {
        return [
            'GET',
            'POST',
        ];
    }
}
