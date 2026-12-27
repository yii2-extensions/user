<?php

declare(strict_types=1);

use UIAwesome\Html\Form\{Button, InputEmail};
use UIAwesome\Html\Form\Values\ButtonType;
use UIAwesome\Html\Phrasing\Label;
use yii\helpers\Html;

/**
 * @var string $actionUrl Local URL for submitting a confirmation email request.
 * @var string $loginUrl Local URL for the sign-in form.
 * @var bool $receipt Whether to display the neutral receipt after a submission.
 * @var string $title Localized heading.
 */
?>
<h1><?= Html::encode($title) ?></h1>
<?php if ($receipt): ?>
    <p class="ua-receipt" role="status" tabindex="-1" autofocus>
        <?= Html::encode(Yii::t('app', 'If your account is awaiting confirmation, check your inbox for a confirmation link.')) ?>
    </p>
<?php endif; ?>
<?= Html::beginForm($actionUrl, 'post', ['class' => 'ua-form']) ?>
    <div class="ua-field">
        <?= Label::tag()->for('resend-email')->content(Yii::t('app', 'Registration email address'))->render() ?>
        <?= InputEmail::tag()
            ->id('resend-email')
            ->name('email')
            ->autocomplete('email')
            ->maxlength(254)
            ->required(true)
            ->render() ?>
    </div>
    <?= Button::tag()
        ->type(ButtonType::SUBMIT)
        ->class('ua-submit')
        ->content(Yii::t('app', 'Send confirmation email'))
        ->render() ?>
<?= Html::endForm() ?>
<?= Html::a(Html::encode(Yii::t('app', 'Sign in')), $loginUrl, ['class' => 'ua-switch']) ?>
