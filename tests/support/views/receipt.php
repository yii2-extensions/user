<?php

declare(strict_types=1);

use yii\helpers\Html;

/**
 * @var list<string> $codes Newly issued recovery codes.
 * @var string $securityUrl Security overview.
 * @var string $title Localized page title.
 */
?>
<p id="host-receipt" data-codes="<?= count($codes) ?>" data-title="<?= Html::encode($title) ?>">
    <?= Html::a('Done', $securityUrl) ?>
</p>
