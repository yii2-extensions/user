<?php

declare(strict_types=1);

use yii\helpers\Html;
use yii\web\View;
use yii2\extensions\user\session\assets\AccountAsset;

/**
 * @var View $this Current web view.
 * @var string $content Already-rendered form markup.
 * @var string|null $homeUrl Optional URL of the application's home page, linked above the form.
 * @var string|null $title Optional document title. Defaults to the login title.
 */
AccountAsset::register($this);

$homeLink = isset($homeUrl)
    ? Html::a(
        '<span aria-hidden="true">&larr;</span>&nbsp;' . Html::encode(Yii::$app->name),
        $homeUrl,
        ['class' => 'ua-switch'],
    ) . "\n"
    : '';

$this->beginPage();
?>
<!doctype html>
<html lang="<?= Html::encode(Yii::$app->language) ?>">
<head>
    <meta charset="<?= Html::encode(Yii::$app->charset) ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <title><?= Html::encode($title ?? Yii::t('app', 'Sign in')) ?></title>
    <?php $this->head() ?>
</head>
<body class="ua-account">
<?php $this->beginBody() ?>
<main class="ua-folio">
    <div class="ua-plate">
        <span class="ua-seal" aria-hidden="true"></span>
        <p class="ua-owner" dir="auto"><?= Html::encode(Yii::$app->name) ?></p>
    </div>
    <div class="ua-sheet">
        <?= $homeLink . $content ?>
    </div>
</main>
<?php $this->endBody() ?>
</body>
</html>
<?php $this->endPage() ?>
