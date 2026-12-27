<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Override;
use Yii;
use yii\web\{ForbiddenHttpException, NotFoundHttpException};
use yii2\extensions\user\storage\Row;

use function is_array;
use function is_string;

/**
 * Shows the state, profile, roles and audit history of one account.
 */
final class AdminViewAction extends StaffAction
{
    /**
     * Renders the account with the actions the current operator may perform.
     *
     * @throws ForbiddenHttpException if the host denies access to the account.
     * @throws NotFoundHttpException if the account is unknown or the supplied page number is invalid.
     */
    #[Override]
    public function run(): string
    {
        $service = $this->administration();
        $id = $this->target();

        $this->requirePageNumber();

        $account = $service->account($id) ?? throw new NotFoundHttpException();
        $history = $service->history($id);

        $events = [];

        foreach ($history->getModels() as $row) {
            $row = is_array($row) ? $row : [];
            $actor = $row['actor'] ?? null;
            $subject = $row['subject'] ?? null;

            $events[] = [
                'operation' => Row::string($row, 'operation'),
                'subject' => is_string($subject) ? $subject : null,
                'actor' => is_string($actor) ? $actor : null,
                'occurredAt' => Row::int($row, 'occurred_at'),
            ];
        }

        return $this->page(
            Yii::t('app', 'Account details'),
            [
                'account' => $account,
                'actions' => $this->operations($service, $account),
                'adminUrl' => $this->url('admin'),
                'dataProvider' => $history,
                'events' => $events,
                ...$this->neighbours($history),
                'receipt' => $this->outcome($id),
                'rolesUrl' => $service->allowsRoles($id) ? $this->url('admin-roles', ['id' => $id]) : null,
            ],
        );
    }
}
