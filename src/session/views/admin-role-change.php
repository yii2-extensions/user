<?php

declare(strict_types=1);

use yii\helpers\Html;
use yii2\extensions\user\admin\RoleChange;
use yii2\extensions\user\session\AccountForm;

/**
 * @var string $actionUrl Current staff operation.
 * @var RoleChange::ASSIGN|RoleChange::REVOKE $change Fixed change under review.
 * @var string $id Canonical target ID.
 * @var bool $invalid Whether the change was rejected.
 * @var string $role Name of the role.
 * @var string $rolesUrl Roles of the account.
 * @var string $title Localized action label.
 * @var string $username Target username.
 */
$hint = match ($change) {
    RoleChange::ASSIGN => Yii::t(
        'app',
        'This gives {name} every permission of the role {role}.',
        ['name' => $username, 'role' => $role],
    ),
    RoleChange::REVOKE => Yii::t(
        'app',
        'This removes the role {role} from {name}. The last active administrator keeps the role.',
        ['name' => $username, 'role' => $role],
    ),
};
?>
<h1><?= Html::encode($title) ?></h1>
<?php if ($invalid): ?>
    <?= AccountForm::notice(Yii::t('app', 'Check your password and the current roles, or try again later.'), true) ?>
<?php endif; ?>
<?= Html::beginForm($actionUrl, 'post', ['class' => 'ua-form']) ?>
    <?= Html::hiddenInput('id', $id) ?>
    <?= Html::hiddenInput('role', $role) ?>
    <p class="ua-hint"><?= Html::encode($hint) ?></p>
    <?= AccountForm::password() ?>
    <?= AccountForm::submit($title) ?>
<?= Html::endForm() ?>
<?= Html::a(Html::encode(Yii::t('app', 'Cancel')), $rolesUrl, ['class' => 'ua-switch']) ?>
