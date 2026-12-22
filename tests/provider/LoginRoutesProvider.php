<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\provider;

use yii2\extensions\user\tests\functional\LoginRoutesTest;

/**
 * Data provider for {@see LoginRoutesTest} test cases.
 */
final class LoginRoutesProvider
{
    /**
     * @phpstan-return array<string, array{string}>
     */
    public static function nonLocalRoutes(): array
    {
        return [
            'empty string' => [''],
            'lone slash' => ['/'],
            'relative route' => ['site/index'],
            'protocol-relative URL' => ['//evil.example.test'],
            'empty segment' => ['/site//index'],
            'trailing slash' => ['/site/index/'],
            'absolute URL' => ['https://evil.example.test/site'],
            'query string' => ['/site/index?next=1'],
            'trailing newline' => ["/site/index\n"],
            'slash after a prefix' => ['x/site/index'],
            'file extension' => ['/site/index.php'],
        ];
    }
}
