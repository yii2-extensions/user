<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\assets;

use yii\web\AssetBundle;

/**
 * Publishes the styles and illustration for the packaged account layout.
 */
final class AccountAsset extends AssetBundle
{
    /**
     * @var list<string> Stylesheets loaded by the packaged account layout.
     */
    public $css = ['account.css'];
    /**
     * @var string Source directory published by Yii's asset manager.
     */
    public $sourcePath = __DIR__ . '/account';
}
