<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Override;
use Yii;
use yii\web\{ForbiddenHttpException, Response};
use yii2\extensions\user\admin\CreationFailure;

use function is_string;

/**
 * Creates a confirmed account with a first password chosen by the operator.
 */
final class AdminCreateAction extends StaffAction
{
    /**
     * Renders the form and accepts a reauthenticated POST.
     *
     * @throws ForbiddenHttpException if the operator cannot create accounts.
     *
     * @return Response|string Creation form or a redirect to the new account, or to the directory when the host
     * denies its details.
     */
    #[Override]
    public function run(): Response|string
    {
        $service = $this->administration();
        $app = $this->application();

        if (!$service->allowsCreation()) {
            throw new ForbiddenHttpException();
        }

        $request = $app->getRequest();

        $failure = null;

        $username = $request->post('username');
        $email = $request->post('email');

        if ($request->getIsPost()) {
            $result = $service->create(
                $username,
                $email,
                $request->post('new_password'),
                $request->post('password'),
            );

            if (!$result instanceof CreationFailure) {
                return $service->allowsView($result)
                    ? $this->completed('admin-view', ['id' => $result])
                    : $this->completed('admin');
            }

            $failure = $result->value;

            $app->getResponse()->setStatusCode(422);
        }

        return $this->page(
            Yii::t('app', 'Create account'),
            [
                'adminUrl' => $this->url('admin'),
                'email' => is_string($email) ? $email : '',
                'failure' => $failure,
                'username' => is_string($username) ? $username : '',
            ],
        );
    }
}
