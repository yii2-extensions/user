<?php

declare(strict_types=1);

use yii\helpers\Html;
use yii2\extensions\user\session\AccountForm;

/**
 * @var string $actionUrl URL of this page.
 * @var string|null $adminUrl Host-authorized directory.
 * @var string|null $codesUrl Recovery code replacement form.
 * @var string|null $disableUrl Factor removal form.
 * @var string|null $emailUrl Address change form.
 * @var bool $enabled Whether the account requires a factor.
 * @var string $logoutUrl Session termination route.
 * @var bool $pending Whether setup is in progress.
 * @var string|null $profileUrl Profile editor.
 * @var int $remaining Number of unused recovery codes.
 * @var bool $replace Whether a recovery login permits device replacement.
 * @var string|null $setupUrl Enrollment or replacement route.
 * @var string $title Localized page title.
 */
?>
<h1><?= Html::encode($title) ?></h1>
<?php if ($replace): ?>
    <?= AccountForm::notice(Yii::t('app', 'Start replacing your authenticator within five minutes of using your recovery code.')) ?>
<?php endif; ?>
<section class="ua-section">
    <h2><?= Html::encode(Yii::t('app', 'Two-step verification')) ?></h2>
    <?php if ($enabled): ?>
        <p class="ua-hint">
            <?= Html::encode(Yii::t('app', 'On. Use your password and an authenticator code to sign in.')) ?>
        </p>
        <p class="ua-hint">
            <?= Html::encode(Yii::t('app', 'Unused recovery codes: {count}', ['count' => $remaining])) ?>
        </p>
    <?php else: ?>
        <p class="ua-hint"><?= Html::encode(Yii::t('app', 'Off. Your password is the only sign-in step.')) ?></p>
    <?php endif; ?>
    <?php if ($setupUrl !== null): ?>
        <?php
        $label = match (true) {
            $pending => Yii::t('app', 'Continue setup'),
            $replace => Yii::t('app', 'Replace your authenticator'),
            default => Yii::t('app', 'Set up an authenticator'),
        };
        ?>
        <?= Html::a(Html::encode($label), $setupUrl, ['class' => 'ua-primary']) ?>
    <?php endif; ?>
    <?php if ($codesUrl !== null): ?>
        <?= Html::a(Html::encode(Yii::t('app', 'Replace recovery codes')), $codesUrl, ['class' => 'ua-row']) ?>
    <?php endif; ?>
    <?php if ($disableUrl !== null): ?>
        <?= Html::a(Html::encode(Yii::t('app', 'Turn off two-step verification')), $disableUrl, ['class' => 'ua-row']) ?>
    <?php endif; ?>
</section>
<?php if ($emailUrl !== null || $profileUrl !== null): ?>
    <section class="ua-section">
        <h2><?= Html::encode(Yii::t('app', 'Account details')) ?></h2>
        <?php if ($emailUrl !== null): ?>
            <?= Html::a(Html::encode(Yii::t('app', 'Change email address')), $emailUrl, ['class' => 'ua-row']) ?>
        <?php endif; ?>
        <?php if ($profileUrl !== null): ?>
            <?= Html::a(Html::encode(Yii::t('app', 'Edit profile')), $profileUrl, ['class' => 'ua-row']) ?>
        <?php endif; ?>
    </section>
<?php endif; ?>
<?php if ($adminUrl !== null): ?>
    <?= Html::a(Html::encode(Yii::t('app', 'Manage accounts')), $adminUrl, ['class' => 'ua-row']) ?>
<?php endif; ?>
<?= Html::beginForm($logoutUrl, 'post', ['class' => 'ua-controls']) ?>
    <?= Html::submitButton(Html::encode(Yii::t('app', 'Sign out')), ['class' => 'ua-secondary']) ?>
<?= Html::endForm() ?>
