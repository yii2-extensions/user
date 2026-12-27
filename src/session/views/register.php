<?php

declare(strict_types=1);

use UIAwesome\Html\Form\{Button, InputEmail, InputPassword, InputText};
use UIAwesome\Html\Form\Values\ButtonType;
use UIAwesome\Html\Phrasing\Label;
use yii\helpers\Html;

/**
 * @var string $actionUrl URL that accepts the form's POST.
 * @var bool $invalid Whether the submitted registration fields are invalid.
 * @var string|null $loginUrl Optional URL for the sign-in form.
 * @var bool $receipt Whether to display the neutral receipt.
 * @var string|null $resendUrl Optional URL for requesting another confirmation email.
 * @var string $title Localized heading.
 */
?>
<h1><?= Html::encode($title) ?></h1>
<?php if ($receipt): ?>
    <p class="ua-receipt" role="status" tabindex="-1" autofocus>
        <?= Html::encode(Yii::t('app', 'Registration received. Sign-in is unavailable until the account is confirmed.')) ?>
    </p>
    <?php if (isset($resendUrl)): ?>
        <p><?= Html::a(Html::encode(Yii::t('app', 'Resend confirmation email')), $resendUrl, ['class' => 'ua-switch']) ?></p>
    <?php endif; ?>
<?php endif; ?>
<?php if ($invalid): ?>
    <p class="ua-feedback" role="alert" tabindex="-1" autofocus>
        <?= Html::encode(Yii::t('app', 'Check the username, email address, and password and try again.')) ?>
        <a href="#register-username"><?= Html::encode(Yii::t('app', 'Return to the form')) ?></a>
    </p>
<?php endif; ?>
<?= Html::beginForm($actionUrl, 'post', ['class' => 'ua-form']) ?>
    <div class="ua-field">
        <?= Label::tag()->for('register-username')->content(Yii::t('app', 'Username'))->render() ?>
        <?= InputText::tag()
            ->id('register-username')
            ->name('username')
            ->autocomplete('username')
            ->pattern('[a-z0-9_]{3,32}')
            ->addAriaAttribute('describedby', 'register-username-hint')
            ->required(true)
            ->render() ?>
        <small class="ua-hint" id="register-username-hint">
            <?= Html::encode(Yii::t('app', 'Use 3 to 32 lowercase letters, numbers or underscores.')) ?>
        </small>
    </div>
    <div class="ua-field">
        <?= Label::tag()->for('register-email')->content(Yii::t('app', 'Email address'))->render() ?>
        <?= InputEmail::tag()
            ->id('register-email')
            ->name('email')
            ->autocomplete('email')
            ->maxlength(254)
            ->required(true)
            ->render() ?>
    </div>
    <div class="ua-field">
        <?= Label::tag()->for('register-password')->content(Yii::t('app', 'Password'))->render() ?>
        <?= InputPassword::tag()
            ->id('register-password')
            ->name('password')
            ->autocomplete('new-password')
            ->addAriaAttribute('describedby', 'register-password-hint')
            ->required(true)
            ->render() ?>
        <small class="ua-hint" id="register-password-hint">
            <?= Html::encode(Yii::t('app', 'Use at least 15 bytes and no more than 1,024 bytes.')) ?>
        </small>
    </div>
    <?= Button::tag()
        ->type(ButtonType::SUBMIT)
        ->class('ua-submit')
        ->content(Yii::t('app', 'Create account'))
        ->render() ?>
<?= Html::endForm() ?>
<?php if (isset($loginUrl)): ?>
    <?= Html::a(Html::encode(Yii::t('app', 'Sign in')), $loginUrl, ['class' => 'ua-switch']) ?>
<?php endif; ?>
