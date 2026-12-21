<?php

declare(strict_types=1);

use yii\helpers\Html;
use yii2\extensions\user\session\AccountForm;

/**
 * @var string $actionUrl Verification route without the token.
 * @var string $emailUrl Request route for a new verification link.
 * @var string $title Localized heading.
 * @var string|null $token Well-formed verification token.
 */
?>
<h1><?= Html::encode($title) ?></h1>
<?php if ($token === null): ?>
    <?= AccountForm::notice(Yii::t('app', 'This verification link is invalid or has expired.'), true) ?>
    <?= Html::a(Html::encode(Yii::t('app', 'Request a new link')), $emailUrl, ['class' => 'ua-switch']) ?>
<?php else: ?>
    <p><?= Html::encode(Yii::t('app', 'After verifying your new email, sign in again on all devices.')) ?></p>
    <?= Html::beginForm($actionUrl, 'post', ['class' => 'ua-form']) ?>
        <?= Html::hiddenInput('token', $token) ?>
        <?= AccountForm::submit(Yii::t('app', 'Verify email and sign out')) ?>
    <?= Html::endForm() ?>
<?php endif; ?>
