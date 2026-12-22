<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Override;
use Yii;
use yii\web\{ForbiddenHttpException, NotFoundHttpException, Response, TooManyRequestsHttpException};
use yii2\extensions\user\confirmation\Confirmation;

/**
 * Presents an email confirmation link and consumes it only on a guest's CSRF-validated submission.
 */
final class ConfirmAction extends FormAction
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
    #[Override]
    public function run(): Response|string
    {
        $app = $this->application();
        $confirmation = $this->guestConfirmation();
        $request = $app->getRequest();

        $token = null;
        $confirmed = false;
        $invalid = true;

        if ($request->getIsPost()) {
            $this->limitRequests();
            if ($confirmation->confirm($request->post('token'))) {
                return $this->accepted();
            }
        } else {
            $candidate = $request->get('token');
            $confirmed = $candidate === null && $this->receipt();

            if (Confirmation::isValidToken($candidate)) {
                $token = $candidate;
            }

            $invalid = $candidate !== null && $token === null;
        }

        if ($invalid) {
            $app->getResponse()->setStatusCode(422);
        }

        return $this->renderAccountPage(
            $this->accountsModule()->confirmationView ?? __DIR__ . '/../views/confirm.php',
            [
                'actionUrl' => $this->url($this->actionId()),
                'confirmed' => $confirmed,
                'invalid' => $invalid,
                'loginUrl' => $this->url('login'),
                'resendUrl' => $this->url('resend'),
                'token' => $token,
            ],
            Yii::t('app', 'Confirm your email address'),
        );
    }
}
