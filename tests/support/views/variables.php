<?php

declare(strict_types=1);

use yii\helpers\Html;

/**
 * Lists the names of the variables that the action supplies.
 */
$names = array_values(
    array_filter(
        array_keys(get_defined_vars()),
        static fn(string $name): bool => !str_starts_with($name, '_') && $name !== 'this',
    ),
);

sort($names);

foreach ($names as $name) {
    echo Html::tag('li', Html::encode($name));
}
