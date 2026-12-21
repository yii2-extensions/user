<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Override;
use Yii;
use yii\web\UnauthorizedHttpException;
use yii2\extensions\user\admin\Administration;
use yii2\extensions\user\factor\{AccountFactors, RecoveryCode};
use yii2\extensions\user\registration\RegistrationCommand;
use yii2\extensions\user\session\LoginDecision;

use function count;

/**
 * Shows the current owner's protection status and available account operations.
 */
final class SecurityAction extends AccountAction
{
    /**
     * Presents enrolled, pending, recovery or password-only status without revealing secrets.
     *
     * @throws UnauthorizedHttpException if the owner no longer has an active session.
     */
    #[Override]
    public function run(): string
    {
        $owner = $this->owner();
        $app = $this->application();
        $module = $this->accountsModule();

        $db = $app->getDb();

        $enabled = AccountFactors::enrolled($db, $owner) ?? throw new UnauthorizedHttpException();

        $device = $module->authenticator;

        $session = $this->factorSession();

        $factors = $device !== null ? new AccountFactors($db, $device) : null;

        $replace = $enabled && $factors?->canReplace($owner, $session->recovery()) === true;
        // An expired ticket cannot continue: the setup route would clear it and redirect back here.

        $pending = $factors?->provisioning($owner, $session->setup()) !== null;

        $canManage = $device !== null && $enabled;
        // Recovery codes exist only while a factor is enrolled, so the count needs no separate guard.
        $remaining = count(
            RecoveryCode::find()
                ->select('digest')
                ->where(['account_id' => $owner->getId()])
                ->column(RegistrationCommand::connectionFor($db)),
        );

        return $this->page(
            Yii::t('app', 'Account security'),
            [
                'adminUrl' => $module->enableAdministration && Administration::canView($app->getUser())
                    ? $this->url('admin') : null,
                'enabled' => $enabled,
                'pending' => $pending,
                'replace' => $replace,
                'remaining' => $remaining,
                'setupUrl' => $device !== null && (!$enabled || $replace || $pending) ? $this->url('setup') : null,
                'codesUrl' => $canManage ? $this->url('codes') : null,
                'disableUrl' => $canManage && $module->loginAdmission?->decide($owner) === LoginDecision::COMPLETE
                    ? $this->url('disable') : null,
                'profileUrl' => $module->enableProfile ? $this->url('profile') : null,
                'emailUrl' => $module->emailChange !== null ? $this->url('email') : null,
                'logoutUrl' => $this->url('logout'),
            ],
        );
    }
}
