<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Yii;
use yii\web\{NotFoundHttpException, Response};
use yii2\extensions\user\factor\AccountFactors;
use yii2\extensions\user\session\LoginDecision;

/**
 * Completes a password-verified guest challenge using a device or a single recovery code.
 */
final class ChallengeAction extends FormAction
{
    /**
     * Rechecks host admission and consumes a proof before firing any authenticated login event.
     *
     * @throws NotFoundHttpException if no authenticator is configured.
     *
     * @return Response|string Second-factor form or redirect determined by the proof and host admission policy.
     */
    public function run(): Response|string
    {
        $this->requireGuest();
        $module = $this->accountsModule();
        $app = $this->application();
        $request = $app->getRequest();
        $session = $this->factorSession();
        $device = $module->authenticator ?? throw new NotFoundHttpException();
        $identity = $session->pending($device, $request->getIsPost());

        if ($identity === null) {
            return $this->redirectTo('login');
        }

        $recovery = ($request->getIsPost() ? $request->post('mode') : $request->get('mode')) === 'recovery';

        if ($request->getIsPost()) {
            $route = $this->signedInUrl();

            if ($module->loginAdmission?->decide($identity) === LoginDecision::DENY) {
                $session->clear();

                return $this->redirectTo('login');
            }

            $proof = (new AccountFactors($app->getDb(), $device))->verify($identity, $request->post('code'), $recovery);

            if ($proof !== false) {
                $session->clear();

                if ($app->getUser()->login($proof['identity'], 0)) {
                    if ($proof['recovery'] !== null) {
                        $session->recovered($proof['recovery']);

                        return $this->redirectTo('security');
                    }

                    return $app->getResponse()->redirect($route, 303, false);
                }

                return $this->redirectTo('login');
            }

            if ($session->pending($device, false) === null) {
                return $this->redirectTo('login');
            }

            $app->getResponse()->setStatusCode(422);
        }

        return $this->page(
            $recovery ? Yii::t('app', 'Use a recovery code') : Yii::t('app', 'Verify sign-in'),
            [
                'recovery' => $recovery,
                'invalid' => $request->getIsPost(),
                'loginUrl' => $this->url('login'),
                'recoveryUrl' => $app->getUrlManager()->createUrl(['/' . $this->route(), 'mode' => 'recovery']),
            ],
        );
    }
}
