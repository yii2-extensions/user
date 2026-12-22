<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\provider;

use yii2\extensions\user\tests\unit\LinkSenderTest;

/**
 * Data provider for {@see LinkSenderTest} test cases.
 */
final class LinkSenderProvider
{
    /**
     * @phpstan-return array<string, array{string}>
     */
    public static function acceptedTokens(): array
    {
        return [
            '64 lowercase hex digits' => ['0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef'],
        ];
    }

    /**
     * @phpstan-return array<string, array{string, string}>
     */
    public static function endpoints(): array
    {
        return [
            'HTTPS path' => [
                'https://accounts.example.test/reset',
                'https://accounts.example.test/reset?token=',
            ],
            'HTTPS query route' => [
                'https://accounts.example.test/index.php?r=reset',
                'https://accounts.example.test/index.php?r=reset&token=',
            ],
            'parameters whose names contain token' => [
                'https://accounts.example.test/reset?tokens=1&mytoken=2',
                'https://accounts.example.test/reset?tokens=1&mytoken=2&token=',
            ],
            'loopback name' => [
                'http://localhost/reset',
                'http://localhost/reset?token=',
            ],
            'loopback name with port' => [
                'http://localhost:8080/reset',
                'http://localhost:8080/reset?token=',
            ],
            'loopback IPv4' => [
                'http://127.0.0.1/reset',
                'http://127.0.0.1/reset?token=',
            ],
            'loopback IPv4 with port' => [
                'http://127.0.0.1:8080/reset',
                'http://127.0.0.1:8080/reset?token=',
            ],
            'loopback IPv6' => [
                'http://[::1]/reset',
                'http://[::1]/reset?token=',
            ],
            'loopback IPv6 with port' => [
                'http://[::1]:8080/reset',
                'http://[::1]:8080/reset?token=',
            ],
        ];
    }

    /**
     * @phpstan-return array<string, array{mixed}>
     */
    public static function rejectedTokens(): array
    {
        return [
            'null' => [null],
            'integer' => [64],
            'array holding a valid token' => [['0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef']],
            'empty string' => [''],
            '63 digits' => ['0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcde'],
            '65 digits' => ['0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef0'],
            'uppercase digits' => ['0123456789ABCDEF0123456789ABCDEF0123456789ABCDEF0123456789ABCDEF'],
            'non-hex digit' => ['0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdeg'],
            'trailing newline' => ["0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef\n"],
            'leading space' => [' 0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef'],
        ];
    }

    /**
     * @phpstan-return array<string, array{string}>
     */
    public static function unsafeEndpoints(): array
    {
        return [
            'HTTP on a public host' => ['http://accounts.example.test/reset'],
            'HTTP on another public host' => ['http://example.com/reset'],
            'look-alike: localhost as a subdomain' => ['http://localhost.example.com/reset'],
            'look-alike: subdomain of localhost' => ['http://accounts.localhost/reset'],
            'look-alike: name ending in localhost' => ['http://mylocalhost/reset'],
            'look-alike: localhost with a trailing dot' => ['http://localhost./reset'],
            'look-alike: uppercase localhost' => ['http://LOCALHOST/reset'],
            'look-alike: another 127.x address' => ['http://127.0.0.2/reset'],
            'look-alike: address starting with 127.0.0.1' => ['http://127.0.0.10/reset'],
            'look-alike: 127.0.0.1 as a subdomain' => ['http://127.0.0.1.example.com/reset'],
            'look-alike: unspecified IPv4 address' => ['http://0.0.0.0/reset'],
            'HTTP on host zero' => ['http://0/reset'],
            'look-alike: another IPv6 address' => ['http://[::2]/reset'],
            'HTTP without a host' => ['http:///reset'],
            'loopback with a user' => ['http://user@localhost/reset'],
            'look-alike: localhost as the user' => ['http://localhost@example.com/reset'],
            'loopback with a fragment' => ['http://localhost/reset#form'],
            'loopback with a token' => ['http://localhost/reset?token=1'],
            'loopback with another scheme' => ['ftp://localhost/reset'],
            'loopback without a scheme' => ['//localhost/reset'],
            'host without a scheme' => ['//accounts.example.test/reset'],
            'path only' => ['/reset'],
            'HTTPS without a host' => ['https:///reset'],
            'HTTPS on host zero' => ['https://0/reset'],
            'user' => ['https://person@accounts.example.test/reset'],
            'user and password' => ['https://person:secret@accounts.example.test/reset'],
            'fragment' => ['https://accounts.example.test/reset#form'],
            'space in the path' => ['https://accounts.example.test/re set'],
            'trailing newline' => ["https://accounts.example.test/reset\n"],
            'backslash in the path' => ['https://accounts.example.test\\reset'],
            'token parameter' => ['https://accounts.example.test/reset?token=1'],
            'token parameter without a value' => ['https://accounts.example.test/reset?token'],
            'token after an ampersand' => ['https://accounts.example.test/reset?r=reset&token=1'],
            'token after a semicolon' => ['https://accounts.example.test/reset?r=reset;token=1'],
            'uppercase token parameter' => ['https://accounts.example.test/reset?TOKEN=1'],
            'token array parameter' => ['https://accounts.example.test/reset?token[]=1'],
            'percent-encoded token parameter' => ['https://accounts.example.test/reset?%74oken=1'],
            'token followed by a semicolon' => ['https://accounts.example.test/reset?r=reset&token;x=1'],
        ];
    }
}
