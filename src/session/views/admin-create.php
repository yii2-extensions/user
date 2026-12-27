<?php

declare(strict_types=1);

use UIAwesome\Html\Form\{InputEmail, InputPassword, InputText};
use yii\helpers\Html;
use yii2\extensions\user\session\AccountForm;

/**
 * @var string $actionUrl URL that accepts the form's POST.
 * @var string $adminUrl Account directory.
 * @var string $email Submitted email address, empty in a fresh form.
 * @var 'denied'|'invalid'|'taken'|null $failure Reason why nothing was stored.
 * @var string $title Localized heading.
 * @var string $username Submitted username, empty in a fresh form.
 */
$notice = match ($failure) {
    'denied' => Yii::t('app', 'Check your current password, or try again later.'),
    'invalid' => Yii::t('app', 'Check the username, email address, and new password and try again.'),
    'taken' => Yii::t('app', 'Another account has this username or email address.'),
    null => null,
};
?>
<h1><?= Html::encode($title) ?></h1>
<?php if ($notice !== null): ?>
    <?= AccountForm::notice($notice, true) ?>
<?php endif; ?>
<?= Html::beginForm($actionUrl, 'post', ['class' => 'ua-form']) ?>
    <p class="ua-hint">
        <?= Html::encode(Yii::t('app', 'The account is confirmed at once. Check that the email address belongs to its owner.')) ?>
    </p>
    <?= AccountForm::field(
        'create-username',
        Yii::t('app', 'Username'),
        InputText::tag()
            ->id('create-username')
            ->name('username')
            ->autocomplete('off')
            ->pattern('[a-z0-9_]{3,32}')
            ->required(true)
            ->value($username)
            ->render(),
    ) ?>
    <p class="ua-hint">
        <?= Html::encode(Yii::t('app', 'Use 3 to 32 lowercase letters, digits or underscores.')) ?>
    </p>
    <?= AccountForm::field(
        'create-email',
        Yii::t('app', 'Email address'),
        InputEmail::tag()
            ->id('create-email')
            ->name('email')
            ->autocomplete('off')
            ->maxlength(254)
            ->required(true)
            ->value($email)
            ->render(),
    ) ?>
    <?= AccountForm::field(
        'create-password',
        Yii::t('app', 'Password of the new account'),
        InputPassword::tag()
            ->id('create-password')
            ->name('new_password')
            ->autocomplete('new-password')
            ->required(true)
            ->render(),
    ) ?>
    <p class="ua-hint"><?= Html::encode(Yii::t('app', 'Use at least 15 bytes and no more than 1,024 bytes.')) ?></p>
    <?= AccountForm::password() ?>
    <?= AccountForm::submit($title) ?>
<?= Html::endForm() ?>
<?= Html::a(Html::encode(Yii::t('app', 'Cancel')), $adminUrl, ['class' => 'ua-switch']) ?>
