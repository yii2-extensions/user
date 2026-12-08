<?php

declare(strict_types=1);

use yii\helpers\Html;

/**
 * @var string $content Already-rendered form markup.
 * @var string|null $title Optional document title. Defaults to the login title.
 */
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= Html::encode($title ?? 'Sign in') ?></title>
</head>
<body>
<main>
    <?= $content ?>
</main>
</body>
</html>
