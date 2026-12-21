<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Override;
use Yii;
use yii\web\{NotFoundHttpException, Response, UnauthorizedHttpException};
use yii2\extensions\user\link\{AccountLinks, LinkSender};

/**
 * Confirms a new mailbox while signed in to the account that requested it.
 */
final class VerifyEmailAction extends FormAction
{
    /**
     * Revokes all account sessions and redirects to login after changing the email address.
     *
     * @throws NotFoundHttpException if the host has disabled address changes.
     * @throws UnauthorizedHttpException if the session has no active owner.
     *
     * @return Response|string Verification page or a redirect to sign in again after the address changes.
     */
    #[Override]
    public function run(): Response|string
    {
        if ($this->accountsModule()->emailChange === null) {
            throw new NotFoundHttpException();
        }

        $owner = $this->owner();
        $app = $this->application();

        $request = $app->getRequest();
        $token = $request->get('token');

        if ($request->getIsPost()) {
            if ((new AccountLinks($app->getDb()))->confirmEmail($owner, $request->post('token'))) {
                $this->factorSession()->clear();

                $app->getUser()->switchIdentity(null);
                $request->getCsrfToken(true);

                return $this->redirectTo('login');
            }

            $token = null;
        }

        if (!LinkSender::valid($token)) {
            $app->getResponse()->setStatusCode(422);

            $token = null;
        }

        return $this->page(
            Yii::t('app', 'Verify your new address'),
            [
                'token' => $token,
                'emailUrl' => $this->url('email'),
            ],
        );
    }
}
