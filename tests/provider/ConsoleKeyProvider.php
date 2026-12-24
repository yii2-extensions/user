<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\provider;

use yii2\extensions\user\tests\functional\ConsoleKeyTest;

use function str_repeat;

/**
 * Data provider for {@see ConsoleKeyTest} test cases.
 */
final class ConsoleKeyProvider
{
    /**
     * @phpstan-return array<string, array{string}>
     */
    public static function existingContents(): array
    {
        return [
            'key' => [str_repeat('k', 32)],
            'empty file' => [''],
            'shorter content' => ['short'],
            'longer content' => [str_repeat('k', 64)],
        ];
    }

    /**
     * @phpstan-return array<string, array{string, string}>
     */
    public static function locations(): array
    {
        return [
            'existing directory' => ['existing/totp.key', 'existing/totp.key'],
            'missing directory' => ['keys/totp.key', 'keys/totp.key'],
            'missing nested directories' => ['config/deep/keys/totp.key', 'config/deep/keys/totp.key'],
            'alias' => ['@keys/totp.key', 'aliased/totp.key'],
        ];
    }

    /**
     * Files with the expected modes of their parent directory and of their own directory, under the mask 022.
     *
     * @phpstan-return array<string, array{string, int, int}>
     */
    public static function modes(): array
    {
        return [
            'existing directory' => ['existing/totp.key', 0o750, 0o755],
            'missing directory' => ['keys/totp.key', 0o750, 0o700],
            'missing parent' => ['config/keys/totp.key', 0o755, 0o700],
            'missing nested directories' => ['config/deep/keys/totp.key', 0o755, 0o700],
        ];
    }

    /**
     * @phpstan-return array<string, array{string}>
     */
    public static function unavailableLocations(): array
    {
        return [
            'directory' => ['existing'],
            'file as the directory' => ['plain-file/totp.key'],
            'file as the parent directory' => ['plain-file/keys/totp.key'],
            'file as an ancestor' => ['plain-file/config/keys/totp.key'],
        ];
    }
}
