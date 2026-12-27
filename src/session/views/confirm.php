<?php

declare(strict_types=1);

use UIAwesome\Html\Form\Button;
use UIAwesome\Html\Form\Values\ButtonType;
use yii\helpers\Html;

/**
 * @var string $actionUrl Local confirmation URL without the token.
 * @var bool $confirmed Whether to display the success receipt after confirmation.
 * @var bool $invalid Whether the link or submission could not be accepted.
 * @var string $loginUrl Local URL for the sign-in form.
 * @var string $resendUrl Local URL for requesting another confirmation email.
 * @var string $title Localized heading.
 * @var string|null $token Confirmation token from a well-formed link.
 */
?>
<h1><?= Html::encode($title) ?></h1>
<?php if ($confirmed): ?>
    <p class="ua-receipt" role="status" tabindex="-1" autofocus>
        <?= Html::encode(Yii::t('app', 'Your email address is confirmed.')) ?>
    </p>
<?php elseif ($invalid): ?>
    <p class="ua-feedback" role="alert" tabindex="-1" autofocus>
        <?= Html::encode(Yii::t('app', 'This confirmation link is invalid or has expired.')) ?>
        <?= Html::a(Html::encode(Yii::t('app', 'Request a new confirmation email')), $resendUrl) ?>
    </p>
<?php elseif ($token === null): ?>
    <p>
        <?= Html::encode(Yii::t('app', 'Open the confirmation link in your email to confirm your address.')) ?>
        <?= Html::a(Html::encode(Yii::t('app', 'Request a new confirmation email')), $resendUrl) ?>
    </p>
<?php else: ?>
    <?= Html::beginForm($actionUrl, 'post', ['class' => 'ua-form']) ?>
        <?= Html::hiddenInput('token', $token) ?>
        <?= Button::tag()
            ->type(ButtonType::SUBMIT)
            ->class('ua-submit')
            ->content(Yii::t('app', 'Confirm email address'))
            ->render() ?>
    <?= Html::endForm() ?>
<?php endif; ?>
<?= Html::a(Html::encode(Yii::t('app', 'Sign in')), $loginUrl, ['class' => 'ua-switch']) ?>
