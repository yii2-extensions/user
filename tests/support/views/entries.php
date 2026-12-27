<?php

declare(strict_types=1);

use yii\helpers\Html;

/**
 * @var list<array{username: string, status: string, blocked: bool, pending: bool, ...}> $entries Page rows.
 */
foreach ($entries as $entry) {
    $values = [$entry['username'], $entry['status'], $entry['blocked'], $entry['pending']];

    echo Html::tag('li', Html::encode(json_encode($values, JSON_THROW_ON_ERROR)));
}
