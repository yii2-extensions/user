<?php

declare(strict_types=1);

use yii\helpers\Html;

/**
 * @var list<string> $codes Newly issued recovery codes, shown once.
 * @var string $securityUrl Security overview.
 * @var string $title Localized page title.
 */
?>
<h1><?= Html::encode($title) ?></h1>
<p class="ua-hint">
    <?= Html::encode(Yii::t('app', 'Store these codes somewhere safe. Each works once, and this is the only time you can see them.')) ?>
</p>
<ul class="ua-codes" dir="ltr">
    <?php foreach ($codes as $code): ?>
        <li><code><?= Html::encode($code) ?></code></li>
    <?php endforeach; ?>
</ul>
<?= Html::a(Html::encode(Yii::t('app', 'I saved my codes')), $securityUrl, ['class' => 'ua-primary']) ?>
