<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\support;

use ArrayObject;
use php_user_filter;
use RuntimeException;

use function in_array;
use function is_string;
use function stream_bucket_make_writeable;
use function stream_filter_append;
use function stream_filter_register;
use function stream_filter_remove;
use function stream_get_filters;
use function strlen;

use const PSFS_FEED_ME;
use const STREAM_FILTER_WRITE;

/**
 * Collects what a console command writes to a standard stream and keeps it out of the test report.
 */
final class StreamCapture extends php_user_filter
{
    /**
     * Moves every written chunk to the collector supplied by {@see start()}.
     *
     * @param resource $in Chunks written to the stream.
     * @param resource $out Chunks passed on, always empty.
     * @param int $consumed Number of bytes taken from the stream.
     * @param bool $closing Whether the stream is closing.
     */
    public function filter($in, $out, &$consumed, bool $closing): int
    {
        while (($bucket = stream_bucket_make_writeable($in)) !== null) {
            $data = is_string($bucket->data) ? $bucket->data : '';
            $consumed += strlen($data);

            if ($this->params instanceof ArrayObject) {
                $this->params->append($data);
            }
        }

        return PSFS_FEED_ME;
    }

    /**
     * Starts collecting on a stream.
     *
     * @param resource $stream Standard output or standard error.
     * @param ArrayObject<int, string> $chunks Collector that receives the written text.
     *
     * @throws RuntimeException if the filter cannot be attached.
     *
     * @return resource Filter to detach with `stream_filter_remove()`.
     */
    public static function start($stream, ArrayObject $chunks)
    {
        if (!in_array(self::class, stream_get_filters(), true)) {
            stream_filter_register(self::class, self::class);
        }

        $filter = stream_filter_append($stream, self::class, STREAM_FILTER_WRITE, $chunks);

        return $filter === false
            ? throw new RuntimeException('The stream cannot be captured.')
            : $filter;
    }
}
