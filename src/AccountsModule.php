<?php

declare(strict_types=1);

namespace Yii\User;

use yii\base\Module;
use Yii\User\Session\LoginAdmission;

/**
 * Standalone account routes for a host which opts into Yii 22 account sessions.
 */
final class AccountsModule extends Module
{
    /**
     * Package-owned standalone route namespace.
     */
    public string|null $actionNamespace = 'Yii\User\Session\Action';

    /**
     *  The login view is the default entry point.
     */
    public $defaultRoute = 'login';

    /**
     * An explicit policy is required before any login is completed.
     */
    public LoginAdmission|null $loginAdmission = null;

    /**
     *  Absolute Yii route to visit after login; never set from HTTP input.
     */
    public string $signedInRoute = '/site/index';

    /**
     *  An optional PHP view file or Yii alias for the login form.
     */
    public string|null $loginView = null;

    /**
     *  An optional PHP file or Yii alias to render with the $content variable.
     */
    public string|null $viewLayout = null;
}
