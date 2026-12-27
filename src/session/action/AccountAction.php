<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use RuntimeException;
use SensitiveParameter;
use Throwable;
use Yii;
use yii\base\{Action, InvalidConfigException};
use yii\web\{Application, ForbiddenHttpException, NotFoundHttpException, Response, TooManyRequestsHttpException, UnauthorizedHttpException};
use yii2\extensions\user\AccountsModule;
use yii2\extensions\user\admin\Administration;
use yii2\extensions\user\confirmation\Confirmation;
use yii2\extensions\user\factor\FactorSession;
use yii2\extensions\user\registration\AccountRecord;
use yii2\extensions\user\session\{AccountController, AccountIdentity};
use yii2\extensions\user\storage\{AccountStorage, Attempt};

use function in_array;
use function preg_match;
use function str_starts_with;
use function strlen;
use function strrpos;
use function substr;
use function time;

/**
 * Applies shared host checks to the account actions hosted by {@see AccountController}.
 *
 * The controller enforces the HTTP methods and Yii's standard CSRF validation before an action runs.
 */
abstract class AccountAction extends Action
{
    /**
     * Handles the request dispatched to this action.
     *
     * Yii invokes `run()` by name, so the declaration keeps every account action public and parameterless.
     *
     * @return Response|string Rendered page, or a response such as a redirect.
     */
    abstract public function run(): Response|string;

    /**
     * Runs the action, or sends a guest who opens a page of a signed-in account to the sign-in form.
     *
     * Only a `GET` request that accepts HTML is redirected; {@see returnUrl()} brings the visitor back to it. Any other
     * request keeps the 401 answer.
     *
     * @param array<array-key, mixed> $params Parameters bound to the action.
     *
     * @throws UnauthorizedHttpException if the request needs an account and cannot be redirected.
     *
     * @return mixed Result of the action, or the redirect.
     */
    public function runWithParams($params): mixed
    {
        try {
            return parent::runWithParams($params);
        } catch (Throwable $failure) {
            $app = $this->application();

            $request = $app->getRequest();
            $user = $app->getUser();

            if (
                !$failure instanceof UnauthorizedHttpException
                || !$user->getIsGuest()
                || !$request->getIsGet()
                || $request->getIsAjax()
                || !$user->checkRedirectAcceptable()
            ) {
                throw $failure;
            }

            $user->setReturnUrl($request->getUrl());

            return $this->redirectTo('login');
        }
    }

    /**
     * Resolves the module that owns the account route through the hosting controller.
     *
     * @throws InvalidConfigException if the action is not hosted by the account controller of an accounts module.
     *
     * @return AccountsModule The module that owns this action.
     */
    final protected function accountsModule(): AccountsModule
    {
        return $this->accountController()->module;
    }

    /**
     * Returns the module-local ID of this action.
     *
     * Yii 22.0 declares {@see \yii\base\Action::$id} as nullable, so the ID is read from the unique route, which is a
     * string on both supported Yii lines.
     */
    final protected function actionId(): string
    {
        $route = $this->getUniqueId();

        $separator = strrpos($route, '/');

        return $separator === false
            ? $route
            : substr($route, $separator + 1);
    }

    /**
     * Resolves the account operator and host RBAC component for opt-in staff actions.
     *
     * @throws NotFoundHttpException if the host has disabled staff access.
     */
    final protected function administration(): Administration
    {
        $module = $this->accountsModule();

        if (!$module->enableAdministration) {
            throw new NotFoundHttpException();
        }

        $this->owner();

        $app = $this->application();

        return new Administration(
            $app->getDb(),
            $app->getUser(),
            $module->passwordReset,
            $app->getAuthManager(),
        );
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
     * Validates the host's session and CSRF settings before the action runs.
     *
     * @throws InvalidConfigException if the action is not mounted correctly or host settings are incompatible.
     *
     * @return bool Whether dispatch can continue.
     */
    final protected function beforeRun(): bool
    {
        $controller = $this->accountController();

        $app = $this->application();

        $request = $app->getRequest();
        $user = $app->getUser();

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
            || !$controller->enableCsrfValidation
            || $request->validateCsrfHeaderOnly
            || in_array('POST', $request->csrfTokenSafeMethods, true)
        ) {
            throw new InvalidConfigException(
                'Configure standard Yii CSRF token validation for account POST requests.',
            );
        }

        return parent::beforeRun();
    }

    /**
     * Binds transient factor state to the current application and module mount.
     */
    final protected function factorSession(): FactorSession
    {
        return new FactorSession($this->application(), $this->accountsModule()->getUniqueId());
    }

    /**
     * Resolves the opt-in confirmation service for a guest using this module.
     *
     * @throws NotFoundHttpException if confirmation is disabled.
     * @throws ForbiddenHttpException if an authenticated user requests a guest route.
     */
    final protected function guestConfirmation(): Confirmation
    {
        $app = $this->application();
        $confirmation = $this->accountsModule()->createConfirmation($app);

        if ($confirmation === null) {
            throw new NotFoundHttpException(
                'Email confirmation is not available.',
            );
        }

        if (!$app->getUser()->getIsGuest()) {
            throw new ForbiddenHttpException(
                'Email confirmation is only available to guests.',
            );
        }

        return $confirmation;
    }

    /**
     * Limits requests to 30 per route and client IP in a 60-second window.
     *
     * @throws TooManyRequestsHttpException when the caller has exhausted the route's window.
     */
    final protected function limitRequests(): void
    {
        $app = $this->application();

        if (!Attempt::take($app->getDb(), "browser:{$this->id}:" . $app->getRequest()->getUserIP(), 30, 60)) {
            throw new TooManyRequestsHttpException(
                'Please wait before trying again.',
            );
        }
    }

    /**
     * Resolves the authenticated owner from this request.
     *
     * @throws UnauthorizedHttpException if the session has no active account.
     */
    final protected function owner(): AccountIdentity
    {
        $identity = $this->application()->getUser()->getIdentity();

        if (!$identity instanceof AccountIdentity) {
            throw new UnauthorizedHttpException(
                'Sign in first.',
            );
        }

        return $identity;
    }

    /**
     * Renders a server-side view using a host override when available.
     *
     * @param string $title Localized page title.
     * @param array<string, mixed> $values Additional view data.
     */
    final protected function page(string $title, #[SensitiveParameter] array $values): string
    {
        $module = $this->accountsModule();

        return $this->renderAccountPage(
            $module->views[$this->actionId()] ?? __DIR__ . '/../views/' . $this->actionId() . '.php',
            [
                'actionUrl' => $this->url($this->actionId()),
                ...$values,
            ],
            $title,
        );
    }

    /**
     * Redirects to a mounted action after a successful POST.
     *
     * @param string $route Local action ID in the same module.
     * @param array<string, int|string> $params Optional non-secret query parameters.
     */
    final protected function redirectTo(string $route, array $params = []): Response
    {
        return $this->application()->getResponse()->redirect($this->url($route, $params), 303, false);
    }

    /**
     * Renders the selected form inside the module's configured layout.
     *
     * @param string $file View file or configured Yii alias.
     * @param array<string, mixed> $params View variables for this response, besides `$title`.
     * @param string $title Localized page title.
     */
    final protected function renderAccountPage(string $file, #[SensitiveParameter] array $params, string $title): string
    {
        $app = $this->application();
        $module = $this->accountsModule();

        $view = $app->getView();
        $content = $view->renderFile(
            Yii::getAlias($file),
            [
                ...$params,
                'title' => $title,
            ],
            $this,
        );

        return $view->renderFile(
            Yii::getAlias($module->viewLayout ?? __DIR__ . '/../views/layout.php'),
            [
                'content' => $content,
                'homeUrl' => $module->enableHomeLink ? $app->getHomeUrl() : null,
                'title' => $title,
            ],
            $this,
        );
    }

    /**
     * Rejects authenticated requests to guest-only endpoints.
     *
     * @throws ForbiddenHttpException if a session already has an identity.
     */
    final protected function requireGuest(): void
    {
        if (!$this->application()->getUser()->getIsGuest()) {
            throw new ForbiddenHttpException(
                'Sign out before using this account link.',
            );
        }
    }

    /**
     * Takes the page that Yii's `user` component remembered for this visitor.
     *
     * The application can store any address there, so only one of this host is followed.
     *
     * @param string $default Trusted local URL for a visitor without a remembered page.
     */
    final protected function returnUrl(string $default): string
    {
        $app = $this->application();

        $user = $app->getUser();
        $url = $user->getReturnUrl($default);

        $app->getSession()->remove($user->returnUrlParam);

        $host = $app->getRequest()->getHostInfo() . '/';

        if (str_starts_with($url, $host)) {
            $url = '/' . substr($url, strlen($host));
        }

        // Browsers read `//` and `/\` as the start of another host, and drop control characters.
        return preg_match('~\A/(?!/)[^\\\\\x00-\x20\x7F]*\z~', $url) === 1
            ? $url
            : $default;
    }

    /**
     * Returns the application route `<module unique ID>/<action ID>` used in URLs and session keys.
     *
     * @param string|null $action Module-local action ID, or `null` for this action.
     */
    final protected function route(string|null $action = null): string
    {
        return $this->accountsModule()->getUniqueId() . '/' . ($action ?? $this->actionId());
    }

    /**
     * Resolves a trusted local landing page only when an admission policy is present.
     *
     * @throws InvalidConfigException if the host has no admission policy or local landing route.
     */
    final protected function signedInUrl(): string
    {
        $module = $this->accountsModule();

        if (
            $module->loginAdmission === null
            || preg_match('/\A\/[a-zA-Z0-9_-]+(?:\/[a-zA-Z0-9_-]+)*\z/', $module->signedInRoute) !== 1
        ) {
            throw new InvalidConfigException(
                'Configure an account login admission policy and a local signed-in route.',
            );
        }

        return $this->application()->getUrlManager()->createUrl([$module->signedInRoute]);
    }

    /**
     * Establishes the session once every required proof has passed and stores the time of the sign-in.
     *
     * @param AccountIdentity $identity Account admitted by the host policy.
     *
     * @throws RuntimeException if the sign-in time cannot be stored.
     *
     * @return bool Whether the visitor is signed in. A login event handler can refuse the session.
     */
    final protected function signIn(AccountIdentity $identity): bool
    {
        $app = $this->application();

        if (!$app->getUser()->login($identity)) {
            return false;
        }

        (new AccountStorage($app->getDb()))->transaction(
            static fn(): int => AccountRecord::updateAll(['last_login_at' => time()], ['id' => $identity->getId()]),
        );

        return true;
    }

    /**
     * Builds a local URL under the configured module mount.
     *
     * @param string $route Module-local action ID.
     * @param array<string, int|string> $params Optional non-secret query parameters.
     */
    final protected function url(string $route, array $params = []): string
    {
        return $this->application()->getUrlManager()->createUrl([$this->route($route), ...$params]);
    }

    /**
     * Resolves the account controller hosting this action.
     *
     * @throws InvalidConfigException if the action is not hosted by the account controller of an accounts module.
     */
    private function accountController(): AccountController
    {
        $controller = $this->controller;

        if (!$controller instanceof AccountController) {
            throw new InvalidConfigException(
                'Host account actions in the AccountController of an AccountsModule.',
            );
        }

        return $controller;
    }
}
