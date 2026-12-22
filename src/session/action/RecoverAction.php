<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Override;
use Yii;
use yii\web\{ForbiddenHttpException, NotFoundHttpException, Response, TooManyRequestsHttpException};
use yii2\extensions\user\link\AccountLinks;

/**
 * Accepts guest password-recovery requests with a neutral response.
 */
final class RecoverAction extends FormAction
{
    /**
     * Sends an eligible account a password link after the digest is committed.
     *
     * @throws ForbiddenHttpException if a visitor is already signed in.
     * @throws NotFoundHttpException if password recovery is disabled.
     * @throws TooManyRequestsHttpException if the request exceeds the route limit.
     *
     * @return Response|string Recovery form or neutral receipt, or a redirect after submission.
     */
    #[Override]
    public function run(): Response|string
    {
        $sender = $this->accountsModule()->passwordReset ?? throw new NotFoundHttpException();

        $this->requireGuest();

        $app = $this->application();

        $request = $app->getRequest();

        if ($request->getIsPost()) {
            $this->limitRequests();
            (new AccountLinks($app->getDb()))->requestReset($request->post('email'), $sender);

            return $this->accepted();
        }

        return $this->page(
            Yii::t('app', 'Forgot your password?'),
            [
                'receipt' => $this->receipt(),
                'loginUrl' => $this->url('login'),
            ],
        );
    }
}
