<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Yii;
use yii\web\{ForbiddenHttpException, NotFoundHttpException, Response, TooManyRequestsHttpException};
use yii2\extensions\user\confirmation\Confirmation;

/**
 * Presents an email confirmation link and consumes it only on a guest's CSRF-validated submission.
 */
final class ConfirmAction extends AccountAction
{
    /**
     * Shows the link without consuming it on GET and redirects to a clean receipt after confirmation.
     *
     * @throws ForbiddenHttpException if the visitor is already signed in.
     * @throws NotFoundHttpException if confirmation is disabled.
     * @throws TooManyRequestsHttpException if the request exceeds the route limit.
     *
     * @return Response|string Confirmation form or result page, or a redirect that removes the submitted token.
     */
    public function run(): Response|string
    {
        $app = $this->application();
        $module = $this->accountsModule();
        $response = $app->getResponse();
        $response->getHeaders()->set('Referrer-Policy', 'no-referrer');

        $confirmation = $this->guestConfirmation();
        $request = $app->getRequest();
        $urlManager = $app->getUrlManager();
        $url = $urlManager->createUrl(['/' . $this->route()]);
        $flashKey = 'yii2-user.confirmed:' . $module->getUniqueId();

        $token = null;
        $confirmed = false;
        $invalid = true;

        if ($request->getIsPost()) {
            $this->limitRequests();
            if ($confirmation->confirm($request->post('token'))) {
                $app->getSession()->setFlash($flashKey, true);

                return $response->redirect($url, 303, false);
            }
        } else {
            $candidate = $request->get('token');
            $receipt = $app->getSession()->getFlash($flashKey, false, true);
            $confirmed = $candidate === null && $receipt === true;

            if (Confirmation::isValidToken($candidate)) {
                $token = $candidate;
            }

            $invalid = $candidate !== null && $token === null;
        }

        if ($invalid) {
            $response->setStatusCode(422);
        }

        return $this->renderAccountPage(
            $module->confirmationView ?? __DIR__ . '/../views/confirm.php',
            [
                'actionUrl' => $url,
                'confirmed' => $confirmed,
                'invalid' => $invalid,
                'loginUrl' => $urlManager->createUrl(['/' . $this->route('login')]),
                'resendUrl' => $urlManager->createUrl(['/' . $this->route('resend')]),
                'token' => $token,
            ],
            Yii::t('app', 'Confirm your email address'),
        );
    }
}
