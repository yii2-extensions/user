<?php

declare(strict_types=1);

use yii\helpers\Html;
use yii2\extensions\user\session\AccountForm;

/**
 * @var string $actionUrl Password reset route without a token.
 * @var bool $invalid Whether the submission was rejected.
 * @var string $loginUrl Sign-in route.
 * @var bool $receipt Whether the password was replaced.
 * @var string $recoverUrl Link request route.
 * @var string $title Localized heading.
 * @var string|null $token Well-formed bearer token.
 */
?>
<h1><?= Html::encode($title) ?></h1>
<?php if ($receipt): ?>
    <?= AccountForm::notice(Yii::t('app', 'Password updated. Sign in with your new password.')) ?>
<?php else: ?>
    <?php if ($invalid): ?>
        <?= AccountForm::notice(Yii::t('app', 'Check your new password or request a fresh link.'), true) ?>
    <?php endif; ?>
    <?php if ($token !== null): ?>
        <?= Html::beginForm($actionUrl, 'post', ['class' => 'ua-form']) ?>
            <?= Html::hiddenInput('token', $token) ?>
            <?= AccountForm::password(true) ?>
            <p class="ua-hint"><?= Html::encode(Yii::t('app', 'Use at least 15 bytes and no more than 1,024 bytes.')) ?></p>
            <?= AccountForm::submit(Yii::t('app', 'Set new password')) ?>
        <?= Html::endForm() ?>
    <?php endif; ?>
    <?= Html::a(Html::encode(Yii::t('app', 'Request a new link')), $recoverUrl, ['class' => 'ua-switch']) ?>
<?php endif; ?>
<?= Html::a(Html::encode(Yii::t('app', 'Sign in')), $loginUrl, ['class' => 'ua-switch']) ?>
