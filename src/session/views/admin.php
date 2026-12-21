<?php

declare(strict_types=1);

use yii\helpers\Html;
use yii2\extensions\user\session\AccountForm;

/**
 * @var list<array{
 *   username: string,
 *   blocked: bool,
 *   pending: bool,
 *   actions: array<'admin-block'|'admin-reset'|'admin-unblock', string>,
 * }> $entries Page rows.
 * @var string|null $nextUrl Next page, if available.
 * @var string|null $previousUrl Previous page, if available.
 * @var string|null $receipt Completed operation.
 * @var string $securityUrl Operator's account security.
 * @var string $title Localized heading.
 */
$notice = match ($receipt) {
    'admin-block' => Yii::t('app', 'Account blocked. Its sessions and outstanding links have expired.'),
    'admin-unblock' => Yii::t('app', 'Account unblocked. Its usual verification steps still apply.'),
    'admin-reset' => Yii::t('app', 'Reset link issued for the registered address.'),
    default => null,
};
$labels = [
    'admin-block' => Yii::t('app', 'Block'),
    'admin-unblock' => Yii::t('app', 'Unblock'),
    'admin-reset' => Yii::t('app', 'Send reset link'),
];
?>
<h1><?= Html::encode($title) ?></h1>
<?php if ($notice !== null): ?>
    <?= AccountForm::notice($notice) ?>
<?php endif; ?>
<?php if ($entries === []): ?>
    <p class="ua-hint"><?= Html::encode(Yii::t('app', 'No accounts on this page.')) ?></p>
<?php else: ?>
    <ul class="ua-directory">
        <?php foreach ($entries as $entry): ?>
            <?php
            $status = match (true) {
                $entry['blocked'] => Yii::t('app', 'Blocked'),
                $entry['pending'] => Yii::t('app', 'Awaiting confirmation'),
                default => Yii::t('app', 'Active'),
            };
            ?>
            <li>
                <div class="ua-summary">
                    <strong><?= Html::encode($entry['username']) ?></strong>
                    <span class="ua-hint"><?= Html::encode($status) ?></span>
                </div>
                <?php if ($entry['actions'] !== []): ?>
                    <div class="ua-tools">
                        <?php foreach ($entry['actions'] as $id => $url): ?>
                            <?= Html::a(
                                Html::encode($labels[$id]),
                                $url,
                                [
                                    'class' => 'ua-row',
                                    'aria-label' => Yii::t(
                                        'app',
                                        '{action} for {name}',
                                        ['action' => $labels[$id], 'name' => $entry['username']],
                                    ),
                                ],
                            ) ?>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
<?php if ($nextUrl !== null || $previousUrl !== null): ?>
    <nav class="ua-tools" aria-label="<?= Html::encode(Yii::t('app', 'Account pages')) ?>">
        <?php if ($previousUrl !== null): ?>
            <?= Html::a(Html::encode(Yii::t('app', 'Previous')), $previousUrl, ['class' => 'ua-row']) ?>
        <?php endif; ?>
        <?php if ($nextUrl !== null): ?>
            <?= Html::a(Html::encode(Yii::t('app', 'Next')), $nextUrl, ['class' => 'ua-row']) ?>
        <?php endif; ?>
    </nav>
<?php endif; ?>
<?= Html::a(Html::encode(Yii::t('app', 'Account security')), $securityUrl, ['class' => 'ua-switch']) ?>
