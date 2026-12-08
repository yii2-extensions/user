<?php

declare(strict_types=1);

use UIAwesome\Html\Form\{Button, InputEmail, InputPassword, InputText};
use UIAwesome\Html\Form\Values\ButtonType;
use UIAwesome\Html\Phrasing\Label;
use yii\helpers\Html;

/**
 * @var string $actionUrl URL that accepts the form's POST.
 * @var bool $invalid Whether the submitted registration fields are invalid.
 * @var bool $receipt Whether to display the neutral receipt.
 */
?>
<h1>Create account</h1>
<?php if ($receipt): ?>
    <p role="status">Registration received. Sign-in is unavailable until the account is confirmed.</p>
<?php endif; ?>
<?php if ($invalid): ?>
    <p role="alert">Check the username, email address, and password and try again.</p>
<?php endif; ?>
<?= Html::beginForm($actionUrl, 'post') ?>
<p>
    <?= Label::tag()->for('register-username')->content('Username')->render() ?>
    <?= InputText::tag()
        ->id('register-username')
        ->name('username')
        ->autocomplete('username')
        ->pattern('[a-z0-9_]{3,32}')
        ->required(true)
        ->render() ?>
    <small>Use 3 to 32 lowercase letters, numbers or underscores.</small>
</p>
<p>
    <?= Label::tag()->for('register-email')->content('Email address')->render() ?>
    <?= InputEmail::tag()
        ->id('register-email')
        ->name('email')
        ->autocomplete('email')
        ->maxlength(254)
        ->required(true)
        ->render() ?>
</p>
<p>
    <?= Label::tag()->for('register-password')->content('Password')->render() ?>
    <?= InputPassword::tag()
        ->id('register-password')
        ->name('password')
        ->autocomplete('new-password')
        ->required(true)
        ->render() ?>
    <small>Use at least 15 bytes and no more than 1,024 bytes.</small>
</p>
<?= Button::tag()->type(ButtonType::SUBMIT)->content('Create account')->render() ?>
<?= Html::endForm();
