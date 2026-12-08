<?php

declare(strict_types=1);

use Symplify\EasyCodingStandard\Config\ECSConfig;

return ECSConfig::configure()
    ->withSets(
        [
            __DIR__ . '/vendor/php-forge/coding-standard/src/ecs-83.php',
        ],
    )
    ->withPaths(
        [
            __DIR__ . '/src',
            __DIR__ . '/tests',
        ],
    )
    ->withSkip(
        [
            __DIR__ . '/src/session/views',
        ],
    );
