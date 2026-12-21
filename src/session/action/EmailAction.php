<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Override;
use Yii;
use yii\web\{NotFoundHttpException, Response, TooManyRequestsHttpException, UnauthorizedHttpException};
use yii2\extensions\user\link\AccountLinks;

/**
 * Requests verification of the owner's proposed address after password reauthentication.
 */
final class EmailAction extends FormAction
{
    /**
     * Keeps the present mailbox active until the new address is verified.
     *
     * @throws NotFoundHttpException if the host has disabled address changes.
     * @throws TooManyRequestsHttpException if the request exceeds the route limit.
     * @throws UnauthorizedHttpException if the session has no active owner.
     *
     * @return Response|string Address form or a redirect to the neutral receipt.
     */
    #[Override]
    public function run(): Response|string
    {
        $sender = $this->accountsModule()->emailChange ?? throw new NotFoundHttpException();
        $owner = $this->owner();
        $app = $this->application();

        $request = $app->getRequest();

        if ($request->getIsPost()) {
            $this->limitRequests();

            if (
                (new AccountLinks($app->getDb()))->requestEmail(
                    $owner,
                    $request->post('password'),
                    $request->post('email'),
                    $sender,
                )
            ) {
                return $this->accepted();
            }

            $app->getResponse()->setStatusCode(422);
        }

        return $this->page(
            Yii::t('app', 'Change email address'),
            [
                'invalid' => $request->getIsPost(),
                'receipt' => !$request->getIsPost() && $this->receipt(),
                'securityUrl' => $this->url('security'),
            ],
        );
    }
}
