<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\provider;

use yii2\extensions\user\tests\functional\ReturnUrlTest;

/**
 * Data provider for {@see ReturnUrlTest} test cases.
 */
final class ReturnUrlProvider
{
    /**
     * @phpstan-return array<string, array{string, string}>
     */
    public static function addresses(): array
    {
        $default = '/people/security';

        return [
            'local path' => ['/invoice/view?id=7&back=//x', '/invoice/view?id=7&back=//x'],
            'root' => ['/', '/'],
            'address of this host' => ['https://accounts.example.test/invoice', '/invoice'],
            'another host' => ['https://evil.example.test/', $default],
            'host with the same beginning' => ['https://accounts.example.test.evil.test/', $default],
            'user info before another host' => ['https://accounts.example.test@evil.test/', $default],
            'this host over HTTP' => ['http://accounts.example.test/', $default],
            'address relative to the scheme' => ['//evil.example.test', $default],
            'this host and a second slash' => ['https://accounts.example.test//evil.test', $default],
            'backslash after the slash' => ['/\\evil.example.test', $default],
            'tab between slashes' => ["/\t/evil.example.test", $default],
            'line break' => ["/invoice\nLocation: x", $default],
            'trailing line break' => ["/invoice\n", $default],
            'delete character' => ["/invoice\x7F", $default],
            'relative path' => ['invoice', $default],
            'script' => ['javascript:alert(1)', $default],
            'empty' => ['', $default],
        ];
    }

    /**
     * @phpstan-return array<string, array{string, array<string, string>, string}>
     */
    public static function pages(): array
    {
        return [
            'security' => ['security', [], '/people/security'],
            'profile' => ['profile', [], '/people/profile'],
            'email' => ['email', [], '/people/email'],
            'new address' => ['verify-email', ['token' => 'a b'], '/people/verify-email?token=a+b'],
            'setup' => ['setup', [], '/people/setup'],
            'recovery codes' => ['codes', [], '/people/codes'],
            'turn off' => ['disable', [], '/people/disable'],
            'directory' => ['admin', ['status' => 'blocked', 'page' => '2'], '/people/admin?status=blocked&page=2'],
            'details' => ['admin-view', ['id' => '1'], '/people/admin-view?id=1'],
            'creation' => ['admin-create', [], '/people/admin-create'],
            'block' => ['admin-block', ['id' => '1'], '/people/admin-block?id=1'],
        ];
    }

    /**
     * @phpstan-return array<string, array{array<string, string>, array<string, string>|null}>
     */
    public static function requestsWithoutRedirect(): array
    {
        return [
            'submission' => [[], ['profile' => 'x']],
            'script request' => [['X-Requested-With' => 'XMLHttpRequest'], null],
            'JSON client' => [['Accept' => 'application/json'], null],
            'image' => [['Accept' => 'image/png'], null],
        ];
    }
}
