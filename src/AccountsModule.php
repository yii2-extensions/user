<?php

declare(strict_types=1);

namespace yii2\extensions\user;

use yii\base\Module;
use yii2\extensions\user\session\LoginAdmission;

/**
 * Mounts standalone account routes for a Yii 22 web application.
 */
final class AccountsModule extends Module
{
    /**
     * Namespace that Yii searches for the module's standalone account actions.
     */
    public string|null $actionNamespace = 'yii2\extensions\user\session\action';
    /**
     * @var string Route used when the module URL does not specify an action.
     */
    public $defaultRoute = 'login';
    /**
     * Whether a host with a disposable preview schema accepts guest registrations.
     */
    public bool $enableRegistration = false;
    /**
     * Policy consulted after password verification. Login requires a configured policy.
     */
    public LoginAdmission|null $loginAdmission = null;
    /**
     * PHP view file or Yii alias for the login form, or `null` to use the packaged form.
     * The view receives `$actionUrl`, `$failure` and `$registrationUrl` (null when registration is disabled).
     */
    public string|null $loginView = null;
    /**
     * PHP view file or Yii alias for registration, or `null` to use the packaged form.
     * The view receives `$actionUrl`, `$invalid`, `$receipt` and the local `$loginUrl`.
     */
    public string|null $registrationView = null;
    /**
     * Absolute Yii route for successful login. Set it in host configuration, not from request input.
     */
    public string $signedInRoute = '/site/index';
    /**
     * PHP layout file or Yii alias, or `null` to use the packaged layout.
     * The layout receives the rendered form in `$content` and the translated page title in `$title`.
     */
    public string|null $viewLayout = null;
}
