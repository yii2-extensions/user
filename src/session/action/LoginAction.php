<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Override;
use Yii;
use yii\base\InvalidConfigException;
use yii\web\{ConflictHttpException, Response, TooManyRequestsHttpException};
use yii2\extensions\user\factor\AccountFactors;
use yii2\extensions\user\session\{LoginDecision, PasswordAuthentication};

/**
 * Serves the login form and establishes a session only after admission.
 */
final class LoginAction extends AccountAction
{
    /**
     * Renders the form for guests and admits a valid login only after the host policy allows it.
     *
     * @throws ConflictHttpException if a signed-in visitor submits another login.
     * @throws InvalidConfigException if the action or host application is misconfigured.
     * @throws TooManyRequestsHttpException if the request exceeds the route limit.
     *
     * @return Response|string Form markup or a redirect to the next challenge or local destination.
     * A failed submission renders the form with status 422 and leaves the visitor unauthenticated.
     */
    #[Override]
    public function run(): Response|string
    {
        $module = $this->accountsModule();
        $app = $this->application();
        $route = $this->signedInUrl();

        $request = $app->getRequest();
        $response = $app->getResponse();
        $user = $app->getUser();

        $failure = false;

        if (!$user->getIsGuest()) {
            if ($request->getIsPost()) {
                throw new ConflictHttpException(
                    'Sign out before signing in with another account.',
                );
            }

            return $response->redirect($route, 303, false);
        }

        $session = $this->factorSession();
        $session->clear();

        if ($request->getIsPost()) {
            $this->limitRequests();

            $identity = (new PasswordAuthentication())->verify(
                $request->post('username'),
                $request->post('password'),
            );

            $admission = $module->loginAdmission;
            $decision = $identity === null || $admission === null
                ? LoginDecision::DENY
                : $admission->decide($identity);

            if ($identity !== null && $decision !== LoginDecision::DENY) {
                $enrolled = AccountFactors::enrolled($app->getDb(), $identity);

                if ($enrolled === true && $module->authenticator !== null) {
                    $session->challenge($identity, $module->authenticator);

                    return $this->redirectTo('challenge');
                }

                if ($enrolled === false && $decision === LoginDecision::COMPLETE && $this->signIn($identity)) {
                    return $response->redirect($this->returnUrl($route), 303, false);
                }
            }

            $failure = true;

            $response->setStatusCode(422);
        }

        return $this->renderAccountPage(
            $module->loginView ?? __DIR__ . '/../views/login.php',
            [
                'actionUrl' => $this->url($this->actionId()),
                'failure' => $failure,
                'recoverUrl' => $module->passwordReset === null ? null : $this->url('recover'),
                'registrationUrl' => $module->enableRegistration ? $this->url('register') : null,
            ],
            Yii::t('app', 'Sign in'),
        );
    }
}
