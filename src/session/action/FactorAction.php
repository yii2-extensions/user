<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use SensitiveParameter;
use Yii;
use yii\web\{ForbiddenHttpException, NotFoundHttpException, Response, UnauthorizedHttpException};
use yii2\extensions\user\factor\AccountFactors;
use yii2\extensions\user\session\{AccountIdentity, LoginDecision};

/**
 * Applies the shared credential checks and session rotation for changes to an enrolled factor.
 */
abstract class FactorAction extends FormAction
{
    /**
     * Requires host-owned encryption keys for all enrollment changes.
     *
     * @throws NotFoundHttpException if no authenticator is configured.
     */
    final protected function factors(): AccountFactors
    {
        $device = $this->accountsModule()->authenticator ?? throw new NotFoundHttpException();

        return new AccountFactors($this->application()->getDb(), $device);
    }

    /**
     * Changes an enrolled factor only with a fresh password and a new device proof.
     *
     * @param bool $disable Whether the operation removes the authenticator.
     *
     * @throws ForbiddenHttpException if host policy requires retaining the factor or no device is active.
     * @throws NotFoundHttpException if the host has no authenticator.
     * @throws UnauthorizedHttpException if the session has no active owner.
     *
     * @return Response|string Verification page, replacement codes or a security overview redirect.
     */
    final protected function manage(bool $disable): Response|string
    {
        $owner = $this->owner();
        $service = $this->factors();
        $app = $this->application();
        $request = $app->getRequest();

        if (
            AccountFactors::enrolled($app->getDb(), $owner) !== true
            || ($disable && $this->accountsModule()->loginAdmission?->decide($owner) !== LoginDecision::COMPLETE)
        ) {
            throw new ForbiddenHttpException();
        }

        if ($request->getIsPost()) {
            $result = $service->change($owner, $request->post('password'), $request->post('code'), $disable);

            if ($result !== false) {
                return $this->updated($result);
            }

            $app->getResponse()->setStatusCode(422);
        }

        return $this->page(
            $disable ? Yii::t('app', 'Turn off two-step verification') : Yii::t('app', 'Replace recovery codes'),
            [
                'invalid' => $request->getIsPost(),
                'securityUrl' => $this->url('security'),
            ],
        );
    }

    /**
     * Keeps only this session and displays the replacement codes once, outside the session and URL.
     *
     * @param array{identity: AccountIdentity, codes: list<string>} $result Committed factor change.
     *
     * @return Response|string One-time recovery code page, or a redirect if no codes were issued.
     */
    final protected function updated(#[SensitiveParameter] array $result): Response|string
    {
        $this->factorSession()->clear();
        $app = $this->application();
        $app->getUser()->switchIdentity($result['identity']);
        $app->getRequest()->getCsrfToken(true);

        if ($result['codes'] === []) {
            return $this->redirectTo('security');
        }

        $title = Yii::t('app', 'Save your recovery codes');

        return $this->renderAccountPage(
            $this->accountsModule()->views['recovery-codes'] ?? __DIR__ . '/../views/recovery-codes.php',
            [
                'codes' => $result['codes'],
                'securityUrl' => $this->url('security'),
            ],
            $title,
        );
    }
}
