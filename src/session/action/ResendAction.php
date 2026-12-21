<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Yii;
use yii\web\{ForbiddenHttpException, NotFoundHttpException, Response, TooManyRequestsHttpException};

/**
 * Accepts guest requests for a fresh confirmation email and returns a neutral receipt.
 */
final class ResendAction extends AccountAction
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
    public function run(): Response|string
    {
        $app = $this->application();
        $module = $this->accountsModule();
        $confirmation = $this->guestConfirmation();
        $request = $app->getRequest();
        $urlManager = $app->getUrlManager();
        $url = $urlManager->createUrl(['/' . $this->route()]);
        $flashKey = 'yii2-user.resend:' . $module->getUniqueId();

        if ($request->getIsPost()) {
            $this->limitRequests();
            $confirmation->resend($request->post('email'));
            $app->getSession()->setFlash($flashKey, true);

            return $app->getResponse()->redirect($url, 303, false);
        }

        return $this->renderAccountPage(
            $module->resendView ?? __DIR__ . '/../views/resend.php',
            [
                'actionUrl' => $url,
                'loginUrl' => $urlManager->createUrl(['/' . $this->route('login')]),
                'receipt' => $app->getSession()->getFlash($flashKey, false, true) === true,
            ],
            Yii::t('app', 'Resend confirmation email'),
        );
    }
}
