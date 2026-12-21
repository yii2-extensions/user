<?php

declare(strict_types=1);

use yii\helpers\Html;
use yii2\extensions\user\admin\Operation;
use yii2\extensions\user\session\AccountForm;

/**
 * @var string $actionUrl Current staff operation.
 * @var string $adminUrl Account directory.
 * @var string $id Canonical target ID.
 * @var bool $invalid Whether the operation was rejected.
 * @var Operation::BLOCK|Operation::RESET|Operation::UNBLOCK $operation Fixed change under review.
 * @var string $title Localized action label.
 * @var string $username Target username.
 */
$hint = match ($operation) {
    Operation::BLOCK => Yii::t('app', 'This signs {name} out and expires all account links.', ['name' => $username]),
    Operation::UNBLOCK => Yii::t('app', 'This restores access for {name} without changing verification.', ['name' => $username]),
    Operation::RESET => Yii::t('app', 'Only the registered email address for {name} will receive the link.', ['name' => $username]),
};
?>
<h1><?= Html::encode($title) ?></h1>
<?php if ($invalid): ?>
    <?= AccountForm::notice(Yii::t('app', 'Check your password and the account status, or try again later.'), true) ?>
<?php endif; ?>
<?= Html::beginForm($actionUrl, 'post', ['class' => 'ua-form']) ?>
    <?= Html::hiddenInput('id', $id) ?>
    <p class="ua-hint"><?= Html::encode($hint) ?></p>
    <?= AccountForm::password() ?>
    <?= AccountForm::submit($title) ?>
<?= Html::endForm() ?>
<?= Html::a(Html::encode(Yii::t('app', 'Cancel')), $adminUrl, ['class' => 'ua-switch']) ?>
