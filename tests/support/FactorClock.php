<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\support;

use DateTimeImmutable;
use InvalidArgumentException;
use OTPHP\TOTP;
use Psr\Clock\ClockInterface;
use SensitiveParameter;
use yii2\extensions\user\factor\Authenticator;

/**
 * Supplies an adjustable PSR clock and an independent simulated authenticator for deterministic boundaries.
 */
final class FactorClock implements ClockInterface
{
    public int $timestamp = 1_700_000_010;

    /**
     * Returns the code at a controlled offset from the server clock.
     *
     * @param string $secret Provisioning key held by the simulated device.
     * @param int $offset Number of seconds before or after the test instant.
     */
    public function code(#[SensitiveParameter] string $secret, int $offset = 0): string
    {
        if ($secret === '') {
            throw new InvalidArgumentException('The simulated device needs a provisioning key.');
        }

        return TOTP::createFromSecret($secret, $this)->at(max(0, $this->timestamp + $offset));
    }

    /**
     * Creates an independent ephemeral key ring for this test.
     */
    public function device(): Authenticator
    {
        return new Authenticator('Example', 'active', ['active' => random_bytes(32)], $this);
    }

    /**
     * Reads the test instant.
     */
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('@' . $this->timestamp);
    }
}
