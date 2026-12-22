<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Override;
use Yii;
use yii\web\{ForbiddenHttpException, NotFoundHttpException, Response, TooManyRequestsHttpException};

/**
 * Accepts guest requests for a fresh confirmation email and returns a neutral receipt.
 */
final class ResendAction extends FormAction
{
    /**
     * Offers the guest request form and redirects every valid submission to a neutral receipt.
     *
     * @throws ForbiddenHttpException if the visitor is already signed in.
     * @throws NotFoundHttpException if confirmation is disabled.
     * @throws TooManyRequestsHttpException if the request exceeds the route limit.
     *
     * @return Response|string Request form or neutral receipt, or a redirect after submission.
     */
    #[Override]
    public function run(): Response|string
    {
        $confirmation = $this->guestConfirmation();
        $request = $this->application()->getRequest();

        if ($request->getIsPost()) {
            $this->limitRequests();

            $confirmation->resend($request->post('email'));

            return $this->accepted();
        }

        return $this->renderAccountPage(
            $this->accountsModule()->resendView ?? __DIR__ . '/../views/resend.php',
            [
                'actionUrl' => $this->url($this->actionId()),
                'loginUrl' => $this->url('login'),
                'receipt' => $this->receipt(),
            ],
            Yii::t('app', 'Resend confirmation email'),
        );
    }
}
