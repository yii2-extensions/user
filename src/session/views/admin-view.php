<?php

declare(strict_types=1);

use yii\data\ActiveDataProvider;
use yii\helpers\Html;
use yii\widgets\DetailView;
use yii2\extensions\user\session\{AccountForm, AccountGrid};

/**
 * @var array{
 *   id: int|string,
 *   username: string,
 *   email: string,
 *   status: 'active'|'blocked'|'pending',
 *   confirmedAt: int|null,
 *   blockedAt: int|null,
 *   registeredAt: int|null,
 *   lastLoginAt: int|null,
 *   twoFactor: bool,
 *   profile: array<string, string|null>,
 *   roles: list<string>|null,
 * } $account Account values. `roles` is `null` without an authorization manager.
 * @var string $actionUrl URL of this page, without the account ID.
 * @var array<'admin-block'|'admin-reset'|'admin-unblock', string> $actions Permitted review forms.
 * @var string $adminUrl Account directory.
 * @var ActiveDataProvider $dataProvider Audit events as array rows, newest first.
 * @var list<array{
 *   operation: string,
 *   subject: string|null,
 *   actor: string|null,
 *   occurredAt: int,
 * }> $events Audit events of this page, in the order of the data provider.
 * @var string|null $nextUrl Older events, if available.
 * @var string|null $previousUrl Newer events, if available.
 * @var string|null $receipt Completed operation.
 * @var string|null $rolesUrl Roles of the account, if permitted.
 * @var string $title Localized heading.
 */
$labels = [
    'admin-block' => Yii::t('app', 'Block'),
    'admin-unblock' => Yii::t('app', 'Unblock'),
    'admin-reset' => Yii::t('app', 'Send reset link'),
];
$operations = [
    'admin-block' => Yii::t('app', 'Blocked by staff'),
    'admin-create' => Yii::t('app', 'Created by staff'),
    'admin-reset' => Yii::t('app', 'Reset link issued by staff'),
    'admin-role-assign' => Yii::t('app', 'Role assigned'),
    'admin-role-revoke' => Yii::t('app', 'Role revoked'),
    'admin-unblock' => Yii::t('app', 'Unblocked by staff'),
    'codes-replaced' => Yii::t('app', 'Recovery codes replaced'),
    'email-change' => Yii::t('app', 'Email address changed'),
    'factor-disabled' => Yii::t('app', 'Two-step verification turned off'),
    'factor-enabled' => Yii::t('app', 'Two-step verification turned on'),
    'factor-recovered' => Yii::t('app', 'Signed in with a recovery code'),
    'password-reset' => Yii::t('app', 'Password reset'),
];
$status = match ($account['status']) {
    'active' => Yii::t('app', 'Active'),
    'blocked' => Yii::t('app', 'Blocked'),
    'pending' => Yii::t('app', 'Awaiting confirmation'),
};
$text = static fn(string $label, string $value): array => ['label' => $label, 'value' => $value];
$date = static fn(string $label, int|null $time, string $missing = ''): array => [
    'label' => $label,
    'format' => 'raw',
    'value' => AccountForm::time($time, $missing),
];
$details = [
    $text(Yii::t('app', 'Username'), $account['username']),
    $text(Yii::t('app', 'Email address'), $account['email']),
    $text(Yii::t('app', 'Status'), $status),
    $date(Yii::t('app', 'Registered'), $account['registeredAt'], Yii::t('app', 'Unknown')),
    $date(Yii::t('app', 'Confirmed'), $account['confirmedAt'], Yii::t('app', 'No')),
    $date(Yii::t('app', 'Last sign-in'), $account['lastLoginAt'], Yii::t('app', 'Not recorded')),
    $text(Yii::t('app', 'Two-step verification'), $account['twoFactor'] ? Yii::t('app', 'On') : Yii::t('app', 'Off')),
];

if ($account['blockedAt'] !== null) {
    $details[] = $date(Yii::t('app', 'Blocked since'), $account['blockedAt']);
}

if ($account['roles'] !== null) {
    $details[] = $text(
        Yii::t('app', 'Roles'),
        $account['roles'] === [] ? Yii::t('app', 'None') : implode(', ', $account['roles']),
    );
}

$fields = [
    'first_name' => Yii::t('app', 'First name'),
    'last_name' => Yii::t('app', 'Last name'),
    'public_email' => Yii::t('app', 'Public email address'),
    'location' => Yii::t('app', 'Location'),
    'timezone' => Yii::t('app', 'Time zone'),
    'bio' => Yii::t('app', 'About'),
];

foreach ($fields as $name => $label) {
    $value = $account['profile'][$name] ?? null;

    if ($value !== null) {
        $details[] = [...$text($label, $value), 'format' => 'ntext'];
    }
}
?>
<h1><?= Html::encode($title) ?></h1>
<?php if ($receipt === 'admin-create'): ?>
    <?= AccountForm::notice(Yii::t('app', 'Account created. Its owner can sign in now.')) ?>
<?php endif; ?>
<?= DetailView::widget(
    [
        'attributes' => $details,
        'model' => $account,
        'options' => ['class' => 'ua-table ua-details'],
    ],
) ?>
<?php if ($actions !== [] || $rolesUrl !== null): ?>
    <div class="ua-tools">
        <?php foreach ($actions as $id => $url): ?>
            <?= Html::a(Html::encode($labels[$id]), $url, ['class' => 'ua-row']) ?>
        <?php endforeach; ?>
        <?php if ($rolesUrl !== null): ?>
            <?= Html::a(Html::encode(Yii::t('app', 'Manage roles')), $rolesUrl, ['class' => 'ua-row']) ?>
        <?php endif; ?>
    </div>
<?php endif; ?>
<h2><?= Html::encode(Yii::t('app', 'History')) ?></h2>
<?= AccountGrid::widget(
    [
        'dataProvider' => $dataProvider,
        'emptyText' => Html::encode(Yii::t('app', 'No recorded events.')),
        'label' => Yii::t('app', 'History pages'),
        'columns' => [
            [
                'label' => Yii::t('app', 'Date'),
                'format' => 'raw',
                'value' => AccountGrid::cell($events, static fn(array $event): string => AccountForm::time(
                    $event['occurredAt'],
                    '',
                )),
            ],
            [
                'label' => Yii::t('app', 'Event'),
                'value' => AccountGrid::cell($events, static function (array $event) use ($operations): string {
                    $label = $operations[$event['operation']] ?? $event['operation'];

                    return $event['subject'] === null ? $label : "{$label}: {$event['subject']}";
                }),
            ],
            [
                'label' => Yii::t('app', 'By'),
                'value' => AccountGrid::cell($events, static fn(array $event): string => $event['actor']
                    ?? Yii::t('app', 'Deleted account')),
            ],
        ],
    ],
) ?>
<?= Html::a(Html::encode(Yii::t('app', 'Manage accounts')), $adminUrl, ['class' => 'ua-switch']) ?>
