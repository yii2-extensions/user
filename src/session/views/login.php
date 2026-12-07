<?php

declare(strict_types=1);

use UIAwesome\Html\Form\{Button, InputPassword, InputText};
use UIAwesome\Html\Form\Values\ButtonType;
use UIAwesome\Html\Phrasing\Label;
use yii\helpers\Html;

/**
 * @var string $actionUrl Local URL that handles the form's POST request.
 * @var bool $failure Whether a previous submission could not complete login.
 */
?>
<h1>Sign in</h1>
<?php if ($failure): ?>
    <p role="alert">Unable to sign in with those credentials.</p>
<?php endif; ?>
<?= Html::beginForm($actionUrl, 'post') ?>
    <p>
        <?= Label::tag()
            ->for('account-username')
            ->content('Username')
            ->render()
        ?>
        <?= InputText::tag()
            ->id('account-username')
            ->name('username')
            ->autocomplete('username')
            ->required(true)
            ->render()
        ?>
    </p>
    <p>
        <?= Label::tag()->for('account-password')->content('Password')->render() ?>
        <?= InputPassword::tag()
            ->id('account-password')
            ->name('password')
            ->autocomplete('current-password')
            ->required(true)
            ->render()
        ?>
    </p>
    <?= Button::tag()
        ->type(ButtonType::SUBMIT)
        ->content('Sign in')
        ->render()
    ?>
<?= Html::endForm();
