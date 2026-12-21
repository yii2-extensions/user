<?php

declare(strict_types=1);

use UIAwesome\Html\Form\InputText;
use yii\helpers\Html;
use yii2\extensions\user\profile\Profile;
use yii2\extensions\user\session\AccountForm;

/**
 * @var string $actionUrl Profile update route.
 * @var array<string, string|null> $fields Saved public fields, overlaid with a rejected submission.
 * @var bool $invalid Whether validation failed.
 * @var bool $receipt Whether the profile was saved.
 * @var string $securityUrl Account security route.
 * @var string $title Localized heading.
 */
$labels = [
    'first_name' => Yii::t('app', 'First name'),
    'last_name' => Yii::t('app', 'Last name'),
    'public_email' => Yii::t('app', 'Public email address'),
    'location' => Yii::t('app', 'Location'),
    'timezone' => Yii::t('app', 'Time zone'),
    'bio' => Yii::t('app', 'About you'),
];
?>
<h1><?= Html::encode($title) ?></h1>
<?php if ($invalid): ?>
    <?= AccountForm::notice(Yii::t('app', 'Check the field lengths, public email and time zone.'), true) ?>
<?php elseif ($receipt): ?>
    <?= AccountForm::notice(Yii::t('app', 'Profile saved.')) ?>
<?php endif; ?>
<?= Html::beginForm($actionUrl, 'post', ['class' => 'ua-form']) ?>
    <?php foreach ($labels as $name => $label): ?>
        <?php
        $id = 'profile-' . $name;
        $value = $fields[$name] ?? '';
        $input = $name === 'bio'
            ? Html::textarea("profile[$name]", $value, ['id' => $id, 'rows' => 4, 'maxlength' => Profile::FIELDS[$name]])
            : InputText::tag()->name("profile[$name]")->id($id)->maxlength(Profile::FIELDS[$name])->value($value)->render();
        ?>
        <?= AccountForm::field($id, $label, $input) ?>
        <?php if ($name === 'timezone'): ?>
            <p class="ua-hint"><?= Html::encode(Yii::t('app', 'Use a time zone such as Europe/Madrid.')) ?></p>
        <?php endif; ?>
    <?php endforeach; ?>
    <?= AccountForm::submit(Yii::t('app', 'Save profile')) ?>
<?= Html::endForm() ?>
<?= Html::a(Html::encode(Yii::t('app', 'Account security')), $securityUrl, ['class' => 'ua-switch']) ?>
