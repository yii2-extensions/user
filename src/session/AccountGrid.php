<?php

declare(strict_types=1);

namespace yii2\extensions\user\session;

use Closure;
use Yii;
use yii\data\Sort;
use yii\grid\{DataColumn, GridView};
use yii\helpers\Html;
use yii\widgets\BaseListView;

/**
 * Renders a packaged account list as a `GridView` that sorts and pages with plain links.
 *
 * It registers no asset and no script, so the page works without jQuery. Search with a separate form instead of the
 * filter row, which needs the script.
 */
final class AccountGrid extends GridView
{
    /**
     * Localized accessible name of the scrollable table and of its pages.
     */
    public string $label = '';

    /**
     * Adapts a cell to the row of the view variable that has the position of the provider's row.
     *
     * @template T
     *
     * @param list<T> $entries View variable with one entry per row.
     * @param Closure(T): string $render Function that returns the content of the cell.
     *
     * @return Closure(mixed, mixed, int): string Value of a data column.
     */
    public static function cell(array $entries, Closure $render): Closure
    {
        return static fn(mixed $row, mixed $key, int $index): string => isset($entries[$index])
            ? $render($entries[$index])
            : '';
    }

    /**
     * Prepares the layout and the pager, and announces the sorted column to assistive technology.
     */
    public function init(): void
    {
        parent::init();

        $this->emptyTextOptions = ['class' => 'ua-hint'];
        $this->tableOptions = ['class' => 'ua-table'];

        Html::addCssClass($this->options, 'ua-grid');

        $region = ['class' => 'ua-wide', 'role' => 'region', 'aria-label' => $this->label, 'tabindex' => 0];

        $this->layout = Html::tag('div', '{items}', $region) . '{pager}';
        $this->pager = [
            'nextPageLabel' => Html::encode(Yii::t('app', 'Next')),
            'options' => [
                'class' => 'ua-pager',
                'aria-label' => $this->label,
            ],
            'prevPageLabel' => Html::encode(Yii::t('app', 'Previous')),
        ];

        $sort = $this->dataProvider->getSort();
        $orders = $sort instanceof Sort ? $sort->getAttributeOrders() : [];

        foreach ($this->columns as $column) {
            if ($column instanceof DataColumn) {
                $column->headerOptions = ['scope' => 'col'];

                foreach ($orders as $name => $direction) {
                    if ($column->attribute === $name) {
                        $column->headerOptions['aria-sort'] = $direction === SORT_ASC ? 'ascending' : 'descending';
                    }
                }
            }
        }
    }

    /**
     * Renders the list without the client script that Yii 2.0 always registers and Yii 22 can be configured to use.
     */
    public function run(): void
    {
        BaseListView::run();
    }
}
