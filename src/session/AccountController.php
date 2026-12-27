<?php

declare(strict_types=1);

namespace yii2\extensions\user\session;

use yii\base\Action;
use yii\filters\VerbFilter;
use yii\web\Controller;
use yii2\extensions\user\AccountsModule;
use yii2\extensions\user\session\action\{
    AccountAction,
    AdminAction,
    AdminBlockAction,
    AdminCreateAction,
    AdminResetAction,
    AdminRoleAssignAction,
    AdminRoleRevokeAction,
    AdminRolesAction,
    AdminUnblockAction,
    AdminViewAction,
    ChallengeAction,
    CodesAction,
    ConfirmAction,
    DisableAction,
    EmailAction,
    LoginAction,
    LogoutAction,
    ProfileAction,
    RecoverAction,
    RegisterAction,
    ResendAction,
    ResetAction,
    SecurityAction,
    SetupAction,
    VerifyEmailAction,
};

/**
 * Hosts the account actions of an {@see AccountsModule} under `<module>/<action>` routes.
 *
 * Yii's standard {@see Controller::beforeAction()} validates the CSRF token of every unsafe request, and a single
 * {@see VerbFilter} restricts each action to its HTTP methods.
 *
 * @template T of AccountsModule = AccountsModule
 *
 * @extends Controller<T>
 */
final class AccountController extends Controller
{
    /**
     * Binds the controller to the accounts module whose routes it serves.
     *
     * @param string $id Controller ID.
     * @param T $module Module that owns the account routes.
     * @param array<string, mixed> $config Name-value pairs that initialize the object properties.
     */
    public function __construct(string $id, AccountsModule $module, array $config = [])
    {
        parent::__construct($id, $module, $config);
    }

    /**
     * Returns the action class of every account route, keyed by the action ID used in the URL.
     *
     * @return array<string, class-string<AccountAction>> Action classes keyed by action ID.
     */
    public function actions(): array
    {
        return [
            'admin' => AdminAction::class,
            'admin-block' => AdminBlockAction::class,
            'admin-create' => AdminCreateAction::class,
            'admin-reset' => AdminResetAction::class,
            'admin-role-assign' => AdminRoleAssignAction::class,
            'admin-role-revoke' => AdminRoleRevokeAction::class,
            'admin-roles' => AdminRolesAction::class,
            'admin-unblock' => AdminUnblockAction::class,
            'admin-view' => AdminViewAction::class,
            'challenge' => ChallengeAction::class,
            'codes' => CodesAction::class,
            'confirm' => ConfirmAction::class,
            'disable' => DisableAction::class,
            'email' => EmailAction::class,
            'login' => LoginAction::class,
            'logout' => LogoutAction::class,
            'profile' => ProfileAction::class,
            'recover' => RecoverAction::class,
            'register' => RegisterAction::class,
            'resend' => ResendAction::class,
            'reset' => ResetAction::class,
            'security' => SecurityAction::class,
            'setup' => SetupAction::class,
            'verify-email' => VerifyEmailAction::class,
        ];
    }

    /**
     * Marks every account response, including method and CSRF rejections, as non-cacheable and referrer-free.
     *
     * @param Action $action Account action about to run.
     *
     * @return bool Whether the action should continue to run.
     */
    public function beforeAction($action): bool
    {
        $this->response
            ->getHeaders()
            ->set('Cache-Control', 'no-store')
            ->set('Referrer-Policy', 'no-referrer');

        return parent::beforeAction($action);
    }

    /**
     * Allows only `POST` for logout, only `GET` for the read-only overview pages and `GET` or `POST` elsewhere.
     *
     * @return array{verbs: array{class: class-string, actions: array<string, list<string>>}} Behavior configurations
     * keyed by name.
     */
    public function behaviors(): array
    {
        return [
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => [
                    'admin' => ['GET'],
                    'admin-roles' => ['GET'],
                    'admin-view' => ['GET'],
                    'logout' => ['POST'],
                    'security' => ['GET'],
                    '*' => ['GET', 'POST'],
                ],
            ],
        ];
    }

    /**
     * Returns the module's unique ID, so that actions resolve to `<module>/<action>` routes.
     *
     * Relative routes in {@see \yii\helpers\Url} and host filters that match {@see \yii\base\Action::getUniqueId()}
     * therefore address the public route instead of an internal controller segment.
     */
    public function getUniqueId(): string
    {
        return $this->module->getUniqueId();
    }
}
