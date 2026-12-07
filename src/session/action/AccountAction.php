<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Yii;
use yii\base\InvalidConfigException;
use yii\filters\VerbFilter;
use yii\web\{Action, Application, BadRequestHttpException};
use yii2\extensions\user\AccountsModule;
use yii2\extensions\user\session\AccountIdentity;

use function in_array;

/**
 * Applies shared host, HTTP method, and CSRF checks to standalone account actions.
 */
abstract class AccountAction extends Action
{
    /**
     * @return list<string> The method allowlist for this standalone action.
     */
    abstract protected function methods(): array;

    /**
     * Configures Yii to allow only the action's browser methods.
     *
     * @return array<string, mixed> Configuration for the attached verb filter.
     */
    final public function behaviors(): array
    {
        return ['verbs' => ['class' => VerbFilter::class, 'actions' => ['*' => $this->methods()]]];
    }

    /**
     * Resolves the module that owns the standalone route.
     *
     * @throws InvalidConfigException if the action is not dispatched directly by an accounts module.
     *
     * @return AccountsModule The module that owns this action.
     */
    final protected function accountsModule(): AccountsModule
    {
        $owner = $this->getModule();

        if (!$owner instanceof AccountsModule || $this->controller !== null) {
            throw new InvalidConfigException(
                'Mount account actions within the AccountsModule namespace.',
            );
        }

        return $owner;
    }

    /**
     * Resolves the application for the current dispatch.
     *
     * @throws InvalidConfigException if the current host is not a Yii web application.
     *
     * @return Application The current web application.
     */
    final protected function application(): Application
    {
        if (!Yii::$app instanceof Application) {
            throw new InvalidConfigException(
                'Account actions require a Yii web application.',
            );
        }

        return Yii::$app;
    }

    /**
     * Validates the host's session settings and enforces standard CSRF tokens on POST requests.
     *
     * @throws InvalidConfigException if the action is not mounted correctly or host settings are incompatible.
     * @throws BadRequestHttpException if a POST request fails CSRF validation.
     *
     * @return bool Whether dispatch can continue.
     */
    final protected function beforeRun(): bool
    {
        $this->accountsModule();

        $app = $this->application();

        $request = $app->getRequest();
        $user = $app->getUser();

        $app
            ->getResponse()
            ->getHeaders()
            ->set('Cache-Control', 'no-store');

        if (
            !$user->enableSession
            || $user->enableAutoLogin
            || $user->identityClass !== AccountIdentity::class
        ) {
            throw new InvalidConfigException(
                'Configure the account Identity and session-only Yii User component.',
            );
        }

        if (
            !$request->enableCsrfValidation
            || $request->validateCsrfHeaderOnly
            || in_array('POST', $request->csrfTokenSafeMethods, true)
        ) {
            throw new InvalidConfigException(
                'Configure standard Yii CSRF token validation for account POST requests.',
            );
        }

        if ($request->getIsPost() && !$request->validateCsrfToken()) {
            throw new BadRequestHttpException(
                'Unable to verify your data submission.',
            );
        }

        return parent::beforeRun();
    }
}
