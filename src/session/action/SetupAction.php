<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Override;
use Yii;
use yii\web\{ForbiddenHttpException, NotFoundHttpException, Response, UnauthorizedHttpException};
use yii2\extensions\user\factor\AccountFactors;

/**
 * Serves the two-step enrollment form and verifies the first code from the new device.
 */
final class SetupAction extends FactorAction
{
    /**
     * Requires a current password before revealing the setup key. An existing factor remains active until replacement.
     *
     * @throws ForbiddenHttpException if replacement requires a recent recovery login.
     * @throws NotFoundHttpException if the host has no authenticator.
     * @throws UnauthorizedHttpException if the session has no active owner.
     *
     * @return Response|string Enrollment form, one-time recovery codes or a redirect to the next setup step.
     */
    #[Override]
    public function run(): Response|string
    {
        $owner = $this->owner();
        $service = $this->factors();
        $app = $this->application();

        $request = $app->getRequest();

        $session = $this->factorSession();

        $setup = $session->setup();

        $enabled = AccountFactors::enrolled($app->getDb(), $owner);

        $provisioning = $service->provisioning($owner, $setup);

        if ($setup !== null && $provisioning === null) {
            $session->clear();

            return $this->redirectTo('security');
        }

        if ($enabled === null || ($enabled && $setup === null && !$service->canReplace($owner, $session->recovery()))) {
            throw new ForbiddenHttpException();
        }

        if ($request->getIsPost()) {
            $operation = $request->post('operation');

            if ($operation === 'cancel') {
                $session->clear();

                return $this->redirectTo('security');
            }

            if ($setup === null && $operation === 'begin') {
                $ticket = $service->begin($owner, $request->post('password'), $session->recovery());

                if ($ticket !== null) {
                    $session->startSetup($ticket);

                    return $this->redirectTo('setup');
                }
            } elseif ($setup !== null && $operation === 'verify') {
                $result = $service->activate($owner, $setup, $request->post('code'));

                if ($result !== false) {
                    return $this->updated($result);
                }
            }

            $app->getResponse()->setStatusCode(422);
        }

        return $this->page(
            $enabled ? Yii::t('app', 'Replace your authenticator') : Yii::t('app', 'Set up your authenticator'),
            [
                'invalid' => $request->getIsPost(),
                'provisioning' => $provisioning,
                'securityUrl' => $this->url('security'),
            ],
        );
    }
}
