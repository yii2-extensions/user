<?php

declare(strict_types=1);

use UIAwesome\Html\Form\{Button, InputPassword, InputText};
use UIAwesome\Html\Form\Values\ButtonType;
use UIAwesome\Html\Phrasing\Label;
use yii\helpers\Html;

/**
 * @var string $actionUrl Local URL that handles the form's POST request.
 * @var bool $failure Whether a previous submission could not complete login.
 * @var string|null $recoverUrl Optional URL to request a recovery email.
 * @var string|null $registrationUrl Optional URL for the enabled registration form.
 * @var string $title Localized heading.
 */
?>
<h1><?= Html::encode($title) ?></h1>
<?php if ($failure): ?>
    <p class="ua-feedback" role="alert" tabindex="-1" autofocus>
        <?= Html::encode(Yii::t('app', 'Unable to sign in with those credentials.')) ?>
        <a href="#account-username"><?= Html::encode(Yii::t('app', 'Return to the form')) ?></a>
    </p>
<?php endif; ?>
<?= Html::beginForm($actionUrl, 'post', ['class' => 'ua-form']) ?>
    <div class="ua-field">
        <?= Label::tag()->for('account-username')->content(Yii::t('app', 'Username'))->render() ?>
        <?= InputText::tag()
            ->id('account-username')
            ->name('username')
            ->autocomplete('username')
            ->required(true)
            ->render() ?>
    </div>
    <div class="ua-field">
        <?= Label::tag()->for('account-password')->content(Yii::t('app', 'Password'))->render() ?>
        <?= InputPassword::tag()
            ->id('account-password')
            ->name('password')
            ->autocomplete('current-password')
            ->required(true)
            ->render() ?>
    </div>
    <?= Button::tag()
        ->type(ButtonType::SUBMIT)
        ->class('ua-submit')
        ->content(Yii::t('app', 'Sign in'))
        ->render() ?>
<?= Html::endForm() ?>
<?php if (isset($registrationUrl)): ?>
    <?= Html::a(Html::encode(Yii::t('app', 'Create account')), $registrationUrl, ['class' => 'ua-switch']) ?>
<?php endif; ?>
<?php if (isset($recoverUrl)): ?>
    <?= Html::a(Html::encode(Yii::t('app', 'Forgot password?')), $recoverUrl, ['class' => 'ua-switch']) ?>
<?php endif; ?>
