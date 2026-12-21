<?php

declare(strict_types=1);

namespace yii2\extensions\user\factor;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;

/**
 * Provides the local system clock for time-based account proofs.
 */
final class SystemClock implements ClockInterface
{
    /**
     * Reads the current instant on each call, including in persistent workers.
     */
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable();
    }
}
