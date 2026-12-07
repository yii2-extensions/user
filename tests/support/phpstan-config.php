<?php

declare(strict_types=1);

use yii\base\Application;

/**
 * Describes the host application for static analysis without bootstrapping it.
 *
 * Uses the base application type so the package's runtime web application check remains visible to PHPStan.
 */
return [
    'phpstan' => ['application_type' => Application::class],
];
