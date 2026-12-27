<?php

declare(strict_types=1);

namespace yii2\extensions\user;

use Yii;
use yii\base\{InvalidConfigException, Module};
use yii\web\Application;
use yii2\extensions\user\confirmation\{Confirmation, ConfirmationDelivery};
use yii2\extensions\user\factor\Authenticator;
use yii2\extensions\user\link\LinkSender;
use yii2\extensions\user\session\{AccountController, LoginAdmission, PasswordAdmission};

use function trim;

/**
 * Mounts the account routes of a Yii web application under `<module>/<action>`.
 *
 * Every module-local route resolves to an action of {@see AccountController}; an unknown action ID ends in Yii's
 * standard {@see \yii\base\InvalidRouteException}.
 */
final class AccountsModule extends Module
{
    /**
     * Host-managed TOTP keys and issuer. Enrolled accounts require a working key ring to sign in.
     */
    public Authenticator|null $authenticator = null;
    /**
     * Host transport for confirmation emails, paired with the trusted confirmation URL.
     */
    public ConfirmationDelivery|null $confirmationDelivery = null;
    /**
     * Absolute HTTPS URL of the mounted confirm action, or an HTTP URL on a loopback host during development.
     */
    public string|null $confirmationUrl = null;
    /**
     * Optional PHP template for the confirmation form, result and invalid-link states.
     */
    public string|null $confirmationView = null;
    /**
     * @var string Route used when the module URL does not specify an action.
     */
    public $defaultRoute = 'login';
    /**
     * Optional link sender for changing a signed-in user's email address.
     */
    public LinkSender|null $emailChange = null;
    /**
     * Exposes administration routes. Each operation additionally requires explicit host RBAC grants.
     */
    public bool $enableAdministration = false;
    /**
     * Shows a link to the application's home page, labeled with the application name, above every packaged form.
     */
    public bool $enableHomeLink = false;
    /**
     * Allows signed-in users to edit their public profile.
     */
    public bool $enableProfile = false;
    /**
     * Whether the application accepts guest registrations.
     */
    public bool $enableRegistration = false;
    /**
     * Policy consulted after password verification. Login requires a configured policy; {@see PasswordAdmission} is the
     * one for applications without a rule of their own.
     */
    public LoginAdmission|null $loginAdmission = null;
    /**
     * PHP view file or Yii alias for the login form, or `null` to use the packaged form.
     * The view receives `$title`, `$actionUrl`, `$failure`, and `$recoverUrl` and `$registrationUrl`, which are `null`
     * when recovery or registration is disabled.
     */
    public string|null $loginView = null;
    /**
     * Optional link sender for recovering the password of a confirmed account.
     */
    public LinkSender|null $passwordReset = null;
    /**
     * PHP view file or Yii alias for registration, or `null` to use the packaged form.
     * The view receives `$title`, `$actionUrl`, `$invalid`, `$receipt`, the local `$loginUrl` and the optional
     * `$resendUrl`.
     */
    public string|null $registrationView = null;
    /**
     * Optional PHP template for the resend form and its neutral receipt.
     */
    public string|null $resendView = null;
    /**
     * Absolute Yii route for a successful login that was not started by opening a protected page. Set it in host
     * configuration, not from request input.
     */
    public string $signedInRoute = '/site/index';
    /**
     * PHP layout file or Yii alias, or `null` to use the packaged layout.
     * The layout receives the rendered form in `$content`, the translated page title in `$title` and, in `$homeUrl`, the
     * home page URL or `null` when {@see $enableHomeLink} is off.
     */
    public string|null $viewLayout = null;
    /**
     * @var array<string, string> View aliases keyed by the local lifecycle, security or administration route.
     */
    public array $views = [];

    /**
     * Creates a confirmation service on the current application's connection when delivery is configured.
     *
     * @param Application $app Current web application providing the database.
     *
     * @throws InvalidConfigException if the confirmation settings are incomplete or the URL is invalid.
     *
     * @return Confirmation|null Configured service, or `null` when both settings are absent.
     */
    public function createConfirmation(Application $app): Confirmation|null
    {
        if ($this->confirmationDelivery === null && $this->confirmationUrl === null) {
            return null;
        }

        if ($this->confirmationDelivery === null || $this->confirmationUrl === null) {
            throw new InvalidConfigException(
                'Configure both confirmationDelivery and confirmationUrl.',
            );
        }

        return new Confirmation(
            $app->getDb(),
            $this->confirmationDelivery,
            $this->confirmationUrl,
        );
    }

    /**
     * Resolves every module-local route to an action of the account controller.
     *
     * @param string $route Route relative to this module. An empty route selects {@see $defaultRoute}.
     *
     * @return array{AccountController<static>, string} The account controller and the requested action ID.
     */
    public function createController($route): array
    {
        $route = trim($route, '/');

        return [
            Yii::createObject(AccountController::class, ['account', $this]),
            $route === '' ? $this->defaultRoute : $route,
        ];
    }
}
