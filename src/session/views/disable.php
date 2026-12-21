<?php

declare(strict_types=1);

use yii\helpers\Html;
use yii2\extensions\user\session\AccountForm;

/**
 * @var string $actionUrl Verified account operation.
 * @var bool $invalid Whether the credential check failed.
 * @var string $securityUrl Account security overview.
 * @var string $title Localized page title.
 */
?>
<h1><?= Html::encode($title) ?></h1>
<?php if ($invalid): ?>
    <?= AccountForm::notice(Yii::t('app', 'Check your password and enter a fresh code.'), true) ?>
<?php endif; ?>
<?= Html::beginForm($actionUrl, 'post', ['class' => 'ua-form']) ?>
    <p class="ua-hint"><?= Html::encode(Yii::t('app', 'This removes the authenticator and all recovery codes. Other devices will be signed out.')) ?></p>
    <?= AccountForm::password() ?>
    <?= AccountForm::code() ?>
    <?= AccountForm::submit(Yii::t('app', 'Turn off two-step verification')) ?>
<?= Html::endForm() ?>
<?= Html::a(Html::encode(Yii::t('app', 'Cancel')), $securityUrl, ['class' => 'ua-switch']) ?>
