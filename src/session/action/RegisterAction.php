<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Yii;
use yii\web\{ForbiddenHttpException, NotFoundHttpException, Response, TooManyRequestsHttpException};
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
     * @throws TooManyRequestsHttpException if the request exceeds the route limit.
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
        $url = $app->getUrlManager()->createUrl(['/' . $this->route()]);

        $confirmation = $module->createConfirmation($app);
        $flashKey = 'yii2-user.registration:' . $module->getUniqueId();

        $receipt = false;
        $invalid = false;

        if ($request->getIsPost()) {
            $this->limitRequests();
            $accepted = (new Registration($app->getDb(), $confirmation))->accept(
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

        return $this->renderAccountPage(
            $module->registrationView ?? __DIR__ . '/../views/register.php',
            [
                'actionUrl' => $url,
                'invalid' => $invalid,
                'loginUrl' => $app->getUrlManager()->createUrl(['/' . $this->route('login')]),
                'receipt' => $receipt,
                'resendUrl' => $confirmation === null
                    ? null
                    : $app->getUrlManager()->createUrl(['/' . $this->route('resend')]),
            ],
            Yii::t('app', 'Create account'),
        );
    }
}
