<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Override;
use Yii;
use yii\web\{ForbiddenHttpException, NotFoundHttpException};
use yii2\extensions\user\admin\{AccountSearch, Administration};

use function is_array;

/**
 * Lists the accounts that match the filters, with only the actions the current operator may perform.
 */
final class AdminAction extends StaffAction
{
    /**
     * Renders the staff directory without credentials or authenticator data.
     *
     * @throws ForbiddenHttpException if the host denies directory access.
     * @throws NotFoundHttpException if the supplied page number is invalid.
     */
    #[Override]
    public function run(): string
    {
        $service = $this->administration();
        $app = $this->application();

        $this->requirePageNumber();

        $filter = new AccountSearch();

        $filter->load($app->getRequest()->get());

        $provider = $service->search($filter);

        $entries = [];

        foreach ($provider->getModels() as $row) {
            $account = Administration::summary(is_array($row) ? $row : []);

            $entries[] = [
                ...$account,
                'blocked' => $account['blockedAt'] !== null,
                'pending' => $account['confirmedAt'] === null,
                'viewUrl' => $this->url('admin-view', ['id' => $account['id']]),
                'actions' => $this->operations($service, $account),
            ];
        }

        return $this->page(
            Yii::t('app', 'Manage accounts'),
            [
                'entries' => $entries,
                ...$this->neighbours($provider),
                'receipt' => $this->outcome(),
                'securityUrl' => $this->url('security'),
                'dataProvider' => $provider,
                'filterModel' => $filter,
                'roles' => $service->roleNames(),
                'createUrl' => $service->allowsCreation() ? $this->url('admin-create') : null,
            ],
        );
    }
}
