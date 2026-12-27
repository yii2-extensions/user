<?php

declare(strict_types=1);

use yii\helpers\Html;
use yii2\extensions\user\session\AccountForm;

/**
 * @var string $accountUrl Details of the account.
 * @var string $actionUrl URL of this page, without the account ID.
 * @var string $adminUrl Account directory.
 * @var string $id Canonical target ID.
 * @var string|null $receipt Completed change.
 * @var list<array{
 *   name: string,
 *   description: string,
 *   assigned: bool,
 *   changeUrl: string|null,
 * }> $roles Roles with the review form of the possible change, or `null` when it is not permitted.
 * @var string $title Localized heading.
 * @var string $username Target username.
 */
$notice = match ($receipt) {
    'admin-role-assign' => Yii::t('app', 'Role assigned.'),
    'admin-role-revoke' => Yii::t('app', 'Role revoked.'),
    default => null,
};
?>
<h1><?= Html::encode($title) ?></h1>
<?php if ($notice !== null): ?>
    <?= AccountForm::notice($notice) ?>
<?php endif; ?>
<p class="ua-hint"><?= Html::encode(Yii::t('app', 'Roles of {name}', ['name' => $username])) ?></p>
<?php if ($roles === []): ?>
    <p class="ua-hint"><?= Html::encode(Yii::t('app', 'The application defines no roles.')) ?></p>
<?php else: ?>
    <ul class="ua-directory">
        <?php foreach ($roles as $role): ?>
            <?php $label = $role['assigned'] ? Yii::t('app', 'Revoke') : Yii::t('app', 'Assign'); ?>
            <li>
                <div class="ua-summary">
                    <strong><?= Html::encode($role['name']) ?></strong>
                    <span class="ua-hint">
                        <?= Html::encode($role['assigned'] ? Yii::t('app', 'Assigned') : Yii::t('app', 'Not assigned')) ?>
                    </span>
                </div>
                <?php if ($role['description'] !== ''): ?>
                    <p class="ua-hint"><?= Html::encode($role['description']) ?></p>
                <?php endif; ?>
                <?php if ($role['changeUrl'] !== null): ?>
                    <?= Html::a(
                        Html::encode($label),
                        $role['changeUrl'],
                        [
                            'class' => 'ua-row',
                            'aria-label' => Yii::t(
                                'app',
                                '{action} role {name}',
                                ['action' => $label, 'name' => $role['name']],
                            ),
                        ],
                    ) ?>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
<?= Html::a(Html::encode(Yii::t('app', 'Account details')), $accountUrl, ['class' => 'ua-switch']) ?>
