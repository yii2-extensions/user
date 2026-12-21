<?php

declare(strict_types=1);

use yii\helpers\Html;
use yii2\extensions\user\session\AccountForm;

/**
 * @var string $actionUrl Recovery request route.
 * @var string $loginUrl Sign-in route.
 * @var bool $receipt Whether the request was submitted.
 * @var string $title Localized heading.
 */
?>
<h1><?= Html::encode($title) ?></h1>
<?php if ($receipt): ?>
    <?= AccountForm::notice(Yii::t('app', 'If your account is eligible, check your inbox for a password reset link.')) ?>
<?php endif; ?>
<?= Html::beginForm($actionUrl, 'post', ['class' => 'ua-form']) ?>
    <?= AccountForm::email(Yii::t('app', 'Account email address')) ?>
    <?= AccountForm::submit(Yii::t('app', 'Send reset link')) ?>
<?= Html::endForm() ?>
<?= Html::a(Html::encode(Yii::t('app', 'Back to sign in')), $loginUrl, ['class' => 'ua-switch']) ?>
