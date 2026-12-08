<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\assets;

use yii\web\AssetBundle;

/**
 * Publishes the styles and illustration for the packaged account layout.
 */
final class AccountAsset extends AssetBundle
{
    public $css = ['account.css'];
    public $sourcePath = __DIR__ . '/account';
}
