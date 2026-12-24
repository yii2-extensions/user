<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\provider;

use yii2\extensions\user\tests\functional\HomeLinkTest;

/**
 * Data provider for {@see HomeLinkTest} test cases.
 */
final class HomeLinkProvider
{
    /**
     * Module option, home page of the application and text rendered by the host layout.
     *
     * @phpstan-return array<string, array{bool, string, string}>
     */
    public static function homeUrls(): array
    {
        return [
            'enabled with the root' => [true, '/', 'home: /'],
            'enabled with a route' => [true, '/site/home', 'home: /site/home'],
            'disabled with the root' => [false, '/', 'home: none'],
            'disabled with a route' => [false, '/site/home', 'home: none'],
        ];
    }

    /**
     * Account route, application name and home page of the application.
     *
     * @phpstan-return array<string, array{string, string, string}>
     */
    public static function pages(): array
    {
        return [
            'sign-in' => ['login', 'Example', '/'],
            'registration with a subdirectory' => ['register', 'Example', '/shop/'],
            'recovery with markup in the name' => ['recover', '<b>R&D</b> "shop"', '/'],
            'resend with a query in the home page' => ['resend', 'Example', '/index.php?r=site%2Fhome&lang=es'],
        ];
    }
}
