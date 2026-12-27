<?php

declare(strict_types=1);

use yii\data\{ActiveDataProvider, Pagination, Sort};
use yii\helpers\Html;
use yii2\extensions\user\admin\AccountSearch;
use yii2\extensions\user\session\{AccountForm, AccountGrid};

/**
 * @var string $actionUrl URL of the directory, which receives the filters.
 * @var string|null $createUrl Creation form, if permitted.
 * @var ActiveDataProvider $dataProvider Filtered, sorted and paged accounts as array rows.
 * @var list<array{
 *   id: int|string,
 *   username: string,
 *   email: string,
 *   status: 'active'|'blocked'|'pending',
 *   confirmedAt: int|null,
 *   blockedAt: int|null,
 *   registeredAt: int|null,
 *   lastLoginAt: int|null,
 *   twoFactor: bool,
 *   blocked: bool,
 *   pending: bool,
 *   viewUrl: string,
 *   actions: array<'admin-block'|'admin-reset'|'admin-unblock', string>,
 * }> $entries Page rows, in the order of the data provider.
 * @var AccountSearch $filterModel Current filters and their errors.
 * @var string|null $nextUrl Next page, if available.
 * @var string|null $previousUrl Previous page, if available.
 * @var string|null $receipt Completed operation.
 * @var list<string> $roles Roles to filter by, empty without an authorization manager.
 * @var string $securityUrl Operator's account security.
 * @var string $title Localized heading.
 */
$notice = match ($receipt) {
    'admin-create' => Yii::t('app', 'Account created. Its owner can sign in now.'),
    'admin-block' => Yii::t('app', 'Account blocked. Its sessions and outstanding links have expired.'),
    'admin-unblock' => Yii::t('app', 'Account unblocked. Its usual verification steps still apply.'),
    'admin-reset' => Yii::t('app', 'Reset link issued for the registered address.'),
    default => null,
};
$labels = [
    'admin-block' => Yii::t('app', 'Block'),
    'admin-unblock' => Yii::t('app', 'Unblock'),
    'admin-reset' => Yii::t('app', 'Send reset link'),
];
$statuses = [
    'active' => Yii::t('app', 'Active'),
    'pending' => Yii::t('app', 'Awaiting confirmation'),
    'blocked' => Yii::t('app', 'Blocked'),
];
$texts = [
    'username',
    'email',
];
$choices = ['status' => $statuses];

if ($roles !== []) {
    $choices['role'] = array_combine($roles, $roles);
}

$sort = $dataProvider->getSort();
$sort = $sort instanceof Sort ? $sort : null;
$pagination = $dataProvider->getPagination();
// The browser replaces the query string of a GET form, so the order and the page size travel as fields.
$kept = [];

if ($sort !== null && $sort->getAttributeOrders() !== $sort->defaultOrder) {
    foreach ($sort->getAttributeOrders() as $name => $direction) {
        $kept['sort'] = ($direction === SORT_DESC ? '-' : '') . $name;
    }
}

if ($pagination instanceof Pagination && $pagination->getPageSize() !== $pagination->defaultPageSize) {
    $kept['per-page'] = (string) $pagination->getPageSize();
}

$filtered = $filterModel->username . $filterModel->email . $filterModel->status . $filterModel->role !== '';
?>
<h1><?= Html::encode($title) ?></h1>
<?php if ($notice !== null): ?>
    <?= AccountForm::notice($notice) ?>
<?php endif; ?>
<?= Html::beginForm($actionUrl, 'get', ['class' => 'ua-filters', 'role' => 'search']) ?>
    <?php foreach ($kept as $name => $value): ?>
        <?= Html::hiddenInput($name, $value) ?>
    <?php endforeach; ?>
    <?php foreach ($texts as $name): ?>
        <?= AccountForm::field(
            Html::getInputId($filterModel, $name),
            $filterModel->getAttributeLabel($name),
            Html::activeTextInput($filterModel, $name),
        ) ?>
    <?php endforeach; ?>
    <?php foreach ($choices as $name => $items): ?>
        <?= AccountForm::field(
            Html::getInputId($filterModel, $name),
            $filterModel->getAttributeLabel($name),
            Html::activeDropDownList($filterModel, $name, $items, ['prompt' => Yii::t('app', 'Any')]),
        ) ?>
    <?php endforeach; ?>
    <?= AccountForm::submit(Yii::t('app', 'Search')) ?>
<?= Html::endForm() ?>
<?php foreach ($filterModel->getFirstErrors() as $error): ?>
    <?= AccountForm::notice($error, true) ?>
<?php endforeach; ?>
<div class="ua-tools">
    <span class="ua-hint">
        <?= Html::encode(Yii::t('app', 'Accounts: {count}', ['count' => $dataProvider->getTotalCount()])) ?>
    </span>
    <?php if ($filtered): ?>
        <?= Html::a(Html::encode(Yii::t('app', 'Clear filters')), $actionUrl, ['class' => 'ua-row']) ?>
    <?php endif; ?>
    <?php if ($createUrl !== null): ?>
        <?= Html::a(Html::encode(Yii::t('app', 'Create account')), $createUrl, ['class' => 'ua-row']) ?>
    <?php endif; ?>
</div>
<?= AccountGrid::widget(
    [
        'dataProvider' => $dataProvider,
        'emptyText' => Html::encode(Yii::t('app', 'No accounts on this page.')),
        'label' => Yii::t('app', 'Account pages'),
        'columns' => [
            [
                'attribute' => 'username',
                'format' => 'raw',
                'value' => AccountGrid::cell($entries, static fn(array $entry): string => Html::a(
                    Html::encode($entry['username']),
                    $entry['viewUrl'],
                )),
            ],
            'email',
            [
                'label' => $filterModel->getAttributeLabel('status'),
                'format' => 'raw',
                'value' => AccountGrid::cell($entries, static fn(array $entry): string => Html::tag(
                    'span',
                    Html::encode($statuses[$entry['status']]),
                    ['class' => 'ua-status'],
                )),
            ],
            [
                'attribute' => 'registered_at',
                'format' => 'raw',
                'value' => AccountGrid::cell($entries, static fn(array $entry): string => AccountForm::time(
                    $entry['registeredAt'],
                    Yii::t('app', 'Unknown'),
                )),
            ],
            [
                'attribute' => 'last_login_at',
                'format' => 'raw',
                'value' => AccountGrid::cell($entries, static fn(array $entry): string => AccountForm::time(
                    $entry['lastLoginAt'],
                    Yii::t('app', 'Not recorded'),
                )),
            ],
            [
                'label' => Yii::t('app', 'Actions'),
                'format' => 'raw',
                'value' => AccountGrid::cell($entries, static function (array $entry) use ($labels): string {
                    $links = '';

                    foreach ($entry['actions'] as $id => $url) {
                        $links .= Html::a(
                            Html::encode($labels[$id]),
                            $url,
                            [
                                'class' => 'ua-row',
                                'aria-label' => Yii::t(
                                    'app',
                                    '{action} for {name}',
                                    ['action' => $labels[$id], 'name' => $entry['username']],
                                ),
                            ],
                        );
                    }

                    return $links;
                }),
            ],
        ],
    ],
) ?>
<?php if ($entries === [] && $previousUrl !== null): ?>
    <?= Html::a(Html::encode(Yii::t('app', 'Previous')), $previousUrl, ['class' => 'ua-row']) ?>
<?php endif; ?>
<?= Html::a(Html::encode(Yii::t('app', 'Account security')), $securityUrl, ['class' => 'ua-switch']) ?>
