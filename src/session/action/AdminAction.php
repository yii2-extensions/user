<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use Override;
use Yii;
use yii\web\NotFoundHttpException;
use yii2\extensions\user\admin\{Administration, Operation};

use function array_pop;
use function count;
use function is_string;
use function preg_match;

/**
 * Lists a bounded page of accounts with only the actions the current operator may perform.
 */
final class AdminAction extends AccountAction
{
    /**
     * Renders the staff directory, avoiding credential and email fields in the list.
     *
     * @throws NotFoundHttpException if the supplied page number is invalid.
     */
    #[Override]
    public function run(): string
    {
        $service = $this->administration();
        $app = $this->application();
        $page = $app->getRequest()->get('page', '1');

        if (!is_string($page) || preg_match('/\A[1-9][0-9]{0,5}\z/', $page) !== 1) {
            throw new NotFoundHttpException();
        }

        $page = (int) $page;
        $rows = $service->page($page);
        $next = count($rows) > Administration::PAGE_SIZE;

        if ($next) {
            array_pop($rows);
        }

        $entries = [];

        foreach ($rows as $row) {
            $actions = [];

            foreach (Operation::cases() as $operation) {
                if ($operation->applies($row) && $service->allows($operation, $row['id'])) {
                    $actions[$operation->route()] = $this->url($operation->route(), ['id' => $row['id']]);
                }
            }

            $entries[] = [
                'username' => $row['username'],
                'blocked' => $row['blocked_at'] > 0,
                'pending' => (int) $row['confirmed_at'] === 0,
                'actions' => $actions,
            ];
        }

        return $this->page(
            Yii::t('app', 'Manage accounts'),
            [
                'entries' => $entries,
                'previousUrl' => $page > 1 ? $this->url('admin', ['page' => $page - 1]) : null,
                'nextUrl' => $next ? $this->url('admin', ['page' => $page + 1]) : null,
                'receipt' => $app->getSession()->getFlash('yii2-user.staff:' . $this->route(), null, true),
                'securityUrl' => $this->url('security'),
            ],
        );
    }
}
