<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Override;
use Yii;
use yii\web\{NotFoundHttpException, Response, UnauthorizedHttpException};
use yii2\extensions\user\profile\Profile;

use function array_filter;
use function array_intersect_key;
use function is_array;
use function is_string;

/**
 * Displays and updates the signed-in owner's public profile.
 */
final class ProfileAction extends FormAction
{
    /**
     * Renders the stored fields, redirects after an accepted update or redisplays a rejected submission.
     *
     * @throws NotFoundHttpException if profile editing is disabled.
     * @throws UnauthorizedHttpException if the session has no active owner.
     *
     * @return Response|string Profile editor or a redirect after saving the signed-in owner's changes.
     */
    #[Override]
    public function run(): Response|string
    {
        if (!$this->accountsModule()->enableProfile) {
            throw new NotFoundHttpException();
        }

        $owner = $this->owner();
        $app = $this->application();

        $request = $app->getRequest();

        $rejected = [];

        if ($request->getIsPost()) {
            $submitted = $request->post('profile');

            if (Profile::saveForOwner($app->getDb(), $owner, $submitted)) {
                return $this->accepted();
            }

            $app->getResponse()->setStatusCode(422);

            // Redisplay only allowlisted text so a rejected submission keeps the owner's edits.
            $rejected = array_filter(
                array_intersect_key(is_array($submitted) ? $submitted : [], Profile::FIELDS),
                is_string(...),
            );
        }

        return $this->page(
            Yii::t('app', 'Your profile'),
            [
                'fields' => [
                    ...Profile::forOwner($app->getDb(), $owner),
                    ...$rejected,
                ],
                'invalid' => $request->getIsPost(),
                'receipt' => !$request->getIsPost() && $this->receipt(),
                'securityUrl' => $this->url('security'),
            ],
        );
    }
}
