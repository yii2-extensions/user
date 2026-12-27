<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use yii\data\ActiveDataProvider;
use yii\web\{NotFoundHttpException, Response};
use yii2\extensions\user\admin\{AccountStatus, Administration, Operation};

use function is_string;
use function preg_match;

/**
 * Shares the target, paging and receipt handling of the administration pages.
 */
abstract class StaffAction extends FormAction
{
    /**
     * Stores the single-use receipt of a completed change and redirects to the page that shows it.
     *
     * @param string $route Local action ID of the page.
     * @param array<string, int|string> $params Query parameters of the page.
     */
    final protected function completed(string $route, array $params = []): Response
    {
        $this
            ->application()
            ->getSession()
            ->setFlash($this->receiptKey($route, $params['id'] ?? ''), $this->actionId());

        return $this->redirectTo($route, $params);
    }

    /**
     * Returns the links to the previous and next page, which keep the filters and the order.
     *
     * @param ActiveDataProvider $provider Provider with a prepared page.
     *
     * @return array{previousUrl: string|null, nextUrl: string|null} View variables, `null` for a page without a link.
     */
    final protected function neighbours(ActiveDataProvider $provider): array
    {
        $pagination = $provider->getPagination();

        if ($pagination === false) {
            return ['previousUrl' => null, 'nextUrl' => null];
        }

        $page = $pagination->getPage();

        return [
            'previousUrl' => $page > 0 ? $pagination->createUrl($page - 1) : null,
            'nextUrl' => $page + 1 < $pagination->getPageCount() ? $pagination->createUrl($page + 1) : null,
        ];
    }

    /**
     * Returns the review URLs of the operations that apply to an account and that the operator may perform.
     *
     * @param Administration $service Administration service of the current operator.
     * @param array{id: int|string, status: string, ...} $account Account values.
     *
     * @return array<'admin-block'|'admin-reset'|'admin-unblock', string> URLs keyed by action ID.
     */
    final protected function operations(Administration $service, array $account): array
    {
        $status = AccountStatus::from($account['status']);

        $actions = [];

        foreach (Operation::cases() as $operation) {
            if ($operation->fits($status) && $service->allows($operation, $account['id'])) {
                $actions[$operation->route()] = $this->url($operation->route(), ['id' => $account['id']]);
            }
        }

        return $actions;
    }

    /**
     * Reads the receipt of the last completed change once.
     *
     * @param string $id Account that the page shows, or an empty string for the directory.
     *
     * @return string|null Action ID of the change.
     */
    final protected function outcome(string $id = ''): string|null
    {
        $receipt = $this
            ->application()
            ->getSession()
            ->getFlash($this->receiptKey($this->actionId(), $id), null, true);

        return is_string($receipt) ? $receipt : null;
    }

    /**
     * Rejects a page number that the pager cannot produce.
     *
     * @throws NotFoundHttpException if the supplied page number is invalid.
     */
    final protected function requirePageNumber(): void
    {
        $page = $this->application()->getRequest()->get('page', '1');

        if (!is_string($page) || preg_match('/\A[1-9][0-9]{0,5}\z/', $page) !== 1) {
            throw new NotFoundHttpException();
        }
    }

    /**
     * Reads a text parameter from the submitted form, or from the URL when the page is opened.
     *
     * @param string $name Parameter name.
     *
     * @throws NotFoundHttpException if the parameter is missing or is not text.
     */
    final protected function target(string $name = 'id'): string
    {
        $request = $this->application()->getRequest();

        $value = $request->getIsPost() ? $request->post($name) : $request->get($name);

        return is_string($value)
            ? $value
            : throw new NotFoundHttpException();
    }

    /**
     * Names the receipt of one page, so the page of another account never shows it.
     *
     * @param string $route Local action ID of the page.
     * @param int|string $id Account that the page shows, or an empty string for the directory.
     */
    private function receiptKey(string $route, int|string $id): string
    {
        return 'yii2-user.staff:' . $this->route($route) . ":{$id}";
    }
}
