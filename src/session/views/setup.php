<?php

declare(strict_types=1);

use yii\helpers\Html;
use yii2\extensions\user\session\AccountForm;

/**
 * @var string $actionUrl Local setup endpoint.
 * @var bool $invalid Whether the password or setup code failed.
 * @var array{secret: string, image: string}|null $provisioning Temporary manual seed and local QR.
 * @var string $securityUrl Security overview.
 * @var string $title Localized heading.
 */
?>
<h1><?= Html::encode($title) ?></h1>
<?php if ($invalid): ?>
    <?= AccountForm::notice(
        $provisioning === null
            ? Yii::t('app', 'Check your password or try again later.')
            : Yii::t('app', 'Enter a fresh code from your new authenticator.'),
        true,
    ) ?>
<?php endif; ?>
<?= Html::beginForm($actionUrl, 'post', ['class' => 'ua-form']) ?>
    <?php if ($provisioning === null): ?>
        <?= Html::hiddenInput('operation', 'begin') ?>
        <p class="ua-hint">
            <?= Html::encode(Yii::t('app', 'Confirm your password to get a setup key for your authenticator app.')) ?>
        </p>
        <?= AccountForm::password() ?>
        <?= AccountForm::submit(Yii::t('app', 'Continue')) ?>
    <?php else: ?>
        <?= Html::hiddenInput('operation', 'verify') ?>
        <p class="ua-hint">
            <?= Html::encode(Yii::t('app', 'Scan this QR code with your authenticator app or enter the setup key manually.')) ?>
        </p>
        <?= Html::img($provisioning['image'], ['class' => 'ua-qr', 'alt' => Yii::t('app', 'Authenticator setup QR code')]) ?>
        <div>
            <p class="ua-hint"><?= Html::encode(Yii::t('app', 'Setup key. Keep it private.')) ?></p>
            <code class="ua-key" dir="ltr"><?= Html::encode($provisioning['secret']) ?></code>
        </div>
        <?= AccountForm::code() ?>
        <?= AccountForm::submit(Yii::t('app', 'Verify and enable')) ?>
    <?php endif; ?>
<?= Html::endForm() ?>
<?php if ($provisioning === null): ?>
    <?= Html::a(Html::encode(Yii::t('app', 'Cancel')), $securityUrl, ['class' => 'ua-switch']) ?>
<?php else: ?>
    <?= Html::beginForm($actionUrl, 'post', ['class' => 'ua-controls']) ?>
        <?= Html::hiddenInput('operation', 'cancel') ?>
        <?= Html::submitButton(Html::encode(Yii::t('app', 'Cancel setup')), ['class' => 'ua-secondary']) ?>
    <?= Html::endForm() ?>
<?php endif; ?>
