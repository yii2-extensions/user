<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\support;

use function stream_wrapper_register;
use function stream_wrapper_unregister;

/**
 * Stream wrapper for a device without free space: files open, but no byte is written.
 */
final class FullDevice
{
    public const string PATH = 'full-device://project/keys/totp.key';
    private const string PROTOCOL = 'full-device';

    /**
     * @var resource|null Context assigned by PHP.
     */
    public $context;

    /**
     * @var list<string> Operations on the opened file, in order.
     */
    private static array $operations = [];

    /**
     * Accepts every directory.
     */
    public function mkdir(): bool
    {
        return true;
    }

    /**
     * Mounts the device with an empty history.
     */
    public static function mount(): void
    {
        self::$operations = [];

        stream_wrapper_register(self::PROTOCOL, self::class);
    }

    public function stream_close(): void
    {
        self::$operations[] = 'close';
    }

    public function stream_open(): bool
    {
        self::$operations[] = 'open';

        return true;
    }

    /**
     * Writes nothing.
     */
    public function stream_write(): int
    {
        return 0;
    }

    public function unlink(): bool
    {
        self::$operations[] = 'unlink';

        return true;
    }

    /**
     * Removes the device.
     *
     * @return list<string> Operations on the opened file, in order.
     */
    public static function unmount(): array
    {
        stream_wrapper_unregister(self::PROTOCOL);

        return self::$operations;
    }

    /**
     * Reports that no file exists.
     */
    public function url_stat(): false
    {
        return false;
    }
}
