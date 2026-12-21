<?php

declare(strict_types=1);

use yii\helpers\Html;
use yii2\extensions\user\session\AccountForm;

/**
 * @var string $actionUrl Mounted second-factor route.
 * @var bool $invalid Whether the last proof failed.
 * @var string $loginUrl Sign-in route for restarting the flow.
 * @var bool $recovery Whether the visitor chose a printed code.
 * @var string $recoveryUrl Local recovery mode of the challenge.
 * @var string $title Localized heading.
 */
?>
<h1><?= Html::encode($title) ?></h1>
<?php if ($invalid): ?>
    <?= AccountForm::notice(Yii::t('app', 'Check the code and try again.'), true) ?>
<?php endif; ?>
<?= Html::beginForm($actionUrl, 'post', ['class' => 'ua-form']) ?>
    <p class="ua-hint"><?= Html::encode(
        $recovery
            ? Yii::t('app', 'Use one of your unused recovery codes, including the hyphens.')
            : Yii::t('app', 'Enter the current code from your authenticator app.'),
    ) ?></p>
    <?= Html::hiddenInput('mode', $recovery ? 'recovery' : 'device') ?>
    <?= AccountForm::code($recovery) ?>
    <?= AccountForm::submit(Yii::t('app', 'Sign in')) ?>
<?= Html::endForm() ?>
<?= Html::a(
    Html::encode($recovery ? Yii::t('app', 'Use the authenticator app') : Yii::t('app', 'Use a recovery code')),
    $recovery ? $actionUrl : $recoveryUrl,
    ['class' => 'ua-row'],
) ?>
<?= Html::a(Html::encode(Yii::t('app', 'Start over')), $loginUrl, ['class' => 'ua-row']) ?>
