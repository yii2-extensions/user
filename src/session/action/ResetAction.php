<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Override;
use Yii;
use yii\web\{ForbiddenHttpException, NotFoundHttpException, Response, TooManyRequestsHttpException};
use yii2\extensions\user\link\{AccountLinks, LinkSender};

/**
 * Resets a password only on a guest's verified POST. Opening the link has no account side effect.
 */
final class ResetAction extends FormAction
{
    /**
     * Shows the password form, a neutral invalid-link state, or a signed-out success receipt.
     *
     * @throws ForbiddenHttpException if a visitor is already signed in.
     * @throws NotFoundHttpException if password recovery is disabled.
     * @throws TooManyRequestsHttpException if the request exceeds the route limit.
     *
     * @return Response|string Reset form or result, or a redirect to a token-free receipt.
     */
    #[Override]
    public function run(): Response|string
    {
        if ($this->accountsModule()->passwordReset === null) {
            throw new NotFoundHttpException();
        }

        $this->requireGuest();
        $app = $this->application();

        $request = $app->getRequest();
        $receipt = !$request->getIsPost() && $this->receipt();
        $token = $request->getIsPost() ? $request->post('token') : $request->get('token');

        $invalid = !$receipt && !LinkSender::valid($token);

        if ($request->getIsPost()) {
            $this->limitRequests();

            if ((new AccountLinks($app->getDb()))->resetPassword($token, $request->post('password'))) {
                return $this->accepted();
            }

            $invalid = true;
        }

        if ($invalid) {
            $app->getResponse()->setStatusCode(422);
        }

        return $this->page(
            Yii::t('app', 'Reset your password'),
            [
                'invalid' => $invalid,
                'receipt' => $receipt,
                'token' => LinkSender::valid($token) ? $token : null,
                'recoverUrl' => $this->url('recover'),
                'loginUrl' => $this->url('login'),
            ],
        );
    }
}
