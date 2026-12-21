<?php

declare(strict_types=1);

use yii\helpers\Html;
use yii2\extensions\user\session\AccountForm;

/**
 * @var string $actionUrl Address change request route.
 * @var bool $invalid Whether the address or password was rejected.
 * @var bool $receipt Whether a request was submitted.
 * @var string $securityUrl Account security route.
 * @var string $title Localized heading.
 */
?>
<h1><?= Html::encode($title) ?></h1>
<?php if ($receipt): ?>
    <?= AccountForm::notice(Yii::t('app', 'If the address is available, follow the link sent to your new inbox.')) ?>
<?php elseif ($invalid): ?>
    <?= AccountForm::notice(Yii::t('app', 'Check your email address and current password.'), true) ?>
<?php endif; ?>
<?= Html::beginForm($actionUrl, 'post', ['class' => 'ua-form']) ?>
    <?= AccountForm::email(Yii::t('app', 'New email address')) ?>
    <?= AccountForm::password() ?>
    <?= AccountForm::submit(Yii::t('app', 'Send verification link')) ?>
<?= Html::endForm() ?>
<?= Html::a(Html::encode(Yii::t('app', 'Account security')), $securityUrl, ['class' => 'ua-switch']) ?>
