<?php

declare(strict_types=1);

namespace Yii\User\Session\Action;

use Yii;
use yii\base\InvalidConfigException;
use yii\filters\VerbFilter;
use yii\web\Action;
use yii\web\Application;
use yii\web\BadRequestHttpException;
use Yii\User\AccountsModule;
use Yii\User\Session\AccountIdentity;

/**
 * Shared admission, method and browser request checks for standalone account actions.
 */
abstract class AccountAction extends Action
{
    /**
     * @return list<string> The method allowlist for this standalone action.
     */
    abstract protected function methods(): array;

    /** @return array<string, mixed> The Yii behavior configuration. */
    final public function behaviors(): array
    {
        return ['verbs' => ['class' => VerbFilter::class, 'actions' => ['*' => $this->methods()]]];
    }

    /** @return bool Whether dispatch can continue. */
    final protected function beforeRun(): bool
    {
        $this->accountsModule();
        $app = $this->application();
        $request = $app->getRequest();
        $user = $app->getUser();
        $app->getResponse()->getHeaders()->set('Cache-Control', 'no-store');

        if (
            !$user->enableSession
            || $user->enableAutoLogin
            || $user->identityClass !== AccountIdentity::class
        ) {
            throw new InvalidConfigException('Configure the account Identity and session-only Yii User component.');
        }

        if (
            !$request->enableCsrfValidation
            || $request->validateCsrfHeaderOnly
            || in_array('POST', $request->csrfTokenSafeMethods, true)
        ) {
            throw new InvalidConfigException('Configure standard Yii CSRF token validation for account POST requests.');
        }

        if ($request->getIsPost() && !$request->validateCsrfToken()) {
            throw new BadRequestHttpException('Unable to verify your data submission.');
        }

        return parent::beforeRun();
    }

    /**
     * @return Application The application whose components belong to this dispatch.
     */
    final protected function application(): Application
    {
        if (!Yii::$app instanceof Application) {
            throw new InvalidConfigException('Account actions require a Yii web application.');
        }

        return Yii::$app;
    }

    /**
     * @return AccountsModule The configured standalone module owner, never a controller or application map.
     */
    final protected function accountsModule(): AccountsModule
    {
        $owner = $this->getModule();

        if (!$owner instanceof AccountsModule || $this->controller !== null) {
            throw new InvalidConfigException('Mount account actions within the AccountsModule namespace.');
        }

        return $owner;
    }
}
