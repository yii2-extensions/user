<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Yii;
use yii\web\{NotFoundHttpException, Response};
use yii2\extensions\user\admin\Operation;

/**
 * Serves a single staff review form. The action fixes the operation independently of request fields.
 */
abstract class AdminChangeAction extends StaffAction
{
    /**
     * Checks current permissions and state before displaying the target or accepting a change.
     *
     * @param Operation $operation The only change this action can authorize.
     *
     * @throws NotFoundHttpException if the target is unknown or unavailable for this change.
     *
     * @return Response|string Review page or a redirect once the authorized operation succeeds.
     */
    final protected function review(Operation $operation): Response|string
    {
        $service = $this->administration();
        $app = $this->application();

        $request = $app->getRequest();

        $id = $this->target();

        $row = $service->entry($operation, $id) ?? throw new NotFoundHttpException();

        if ($request->getIsPost()) {
            if ($service->change($operation, $id, $request->post('password'))) {
                return $this->completed('admin');
            }

            $app->getResponse()->setStatusCode(422);
        }

        $title = match ($operation) {
            Operation::BLOCK => Yii::t('app', 'Block account'),
            Operation::RESET => Yii::t('app', 'Send reset link'),
            Operation::UNBLOCK => Yii::t('app', 'Unblock account'),
        };

        return $this->renderAccountPage(
            $this->accountsModule()->views[$this->actionId()] ?? __DIR__ . '/../views/admin-change.php',
            [
                'id' => $id,
                'username' => $row['username'],
                'operation' => $operation,
                'actionUrl' => $this->url($this->actionId()),
                'adminUrl' => $this->url('admin'),
                'invalid' => $request->getIsPost(),
            ],
            $title,
        );
    }
}
