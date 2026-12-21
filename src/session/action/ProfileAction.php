<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Yii;
use yii\web\{NotFoundHttpException, Response, UnauthorizedHttpException};
use yii2\extensions\user\profile\Profile;

/**
 * Displays and updates the signed-in owner's public profile.
 */
final class ProfileAction extends FormAction
{
    /**
     * Renders the stored fields or redirects after an accepted profile update.
     *
     * @throws NotFoundHttpException if profile editing is disabled.
     * @throws UnauthorizedHttpException if the session has no active owner.
     *
     * @return Response|string Profile editor or a redirect after saving the signed-in owner's changes.
     */
    public function run(): Response|string
    {
        if (!$this->accountsModule()->enableProfile) {
            throw new NotFoundHttpException();
        }

        $owner = $this->owner();
        $app = $this->application();
        $request = $app->getRequest();

        if ($request->getIsPost()) {
            if (Profile::saveForOwner($app->getDb(), $owner, $request->post('profile'))) {
                return $this->accepted();
            }

            $app->getResponse()->setStatusCode(422);
        }

        return $this->page(
            Yii::t('app', 'Your profile'),
            [
                'fields' => Profile::forOwner($app->getDb(), $owner),
                'invalid' => $request->getIsPost(),
                'receipt' => !$request->getIsPost() && $this->receipt(),
                'securityUrl' => $this->url('security'),
            ],
        );
    }
}
