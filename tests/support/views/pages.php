<?php

declare(strict_types=1);

use yii\helpers\Html;

/**
 * @var string|null $nextUrl Next page.
 * @var string|null $previousUrl Previous page.
 */
echo Html::tag('li', Html::encode(json_encode([$previousUrl, $nextUrl], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)));
