<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Override;
use Yii;
use yii\web\{ForbiddenHttpException, NotFoundHttpException, Response, TooManyRequestsHttpException};
use yii2\extensions\user\registration\Registration;

/**
 * Serves the opt-in registration form and accepts guest submissions without signing in.
 */
final class RegisterAction extends FormAction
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
    #[Override]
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
        $confirmation = $module->createConfirmation($app);
        $invalid = $request->getIsPost();

        if ($invalid) {
            $this->limitRequests();
            $accepted = (new Registration($app->getDb(), $confirmation))->accept(
                $request->post('username'),
                $request->post('email'),
                $request->post('password'),
            );

            if ($accepted) {
                return $this->accepted();
            }

            $app->getResponse()->setStatusCode(422);
        }

        return $this->renderAccountPage(
            $module->registrationView ?? __DIR__ . '/../views/register.php',
            [
                'actionUrl' => $this->url($this->actionId()),
                'invalid' => $invalid,
                'loginUrl' => $this->url('login'),
                'receipt' => !$invalid && $this->receipt(),
                'resendUrl' => $confirmation === null ? null : $this->url('resend'),
            ],
            Yii::t('app', 'Create account'),
        );
    }
}
