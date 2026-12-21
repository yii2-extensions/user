<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

// Yii defines this constant when its class loads; the suite never installs a global error handler.
defined('YII_ENABLE_ERROR_HANDLER') || define('YII_ENABLE_ERROR_HANDLER', false);

// Yii 2.0.x does not register the Yii class with Composer; Yii 22.0 autoloads it.
if (!class_exists(Yii::class)) {
    require_once dirname(__DIR__) . '/vendor/yiisoft/yii2/Yii.php';
}

// The portable cases belong only to the configured driver. An unmatched group must fail as an empty suite.
$dsn = getenv('YII_USER_TEST_DSN');
$dsn = is_string($dsn) && $dsn !== '' ? $dsn : 'sqlite::memory:';
define('YII_USER_TEST_DRIVER', strtolower(explode(':', $dsn, 2)[0]));
