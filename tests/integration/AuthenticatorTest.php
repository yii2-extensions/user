<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\integration;

use PHPUnit\Framework\Attributes\{Group, TestWith};
use PHPUnit\Framework\TestCase;
use yii\base\{InvalidArgumentException, InvalidConfigException};
use yii2\extensions\user\factor\Authenticator;
use yii2\extensions\user\tests\support\FactorClock;

/**
 * Unit tests for {@see Authenticator} validating its key ring, sealed envelopes and provisioning input.
 */
#[Group(YII_USER_TEST_DRIVER)]
final class AuthenticatorTest extends TestCase
{
    /**
     * Synthetic 32-byte keys. Repeated letters keep secret scanners from reading them as credentials.
     */
    private const string KEY = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const string OTHER_KEY = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private const string SEED = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    public function testAcceptIssuerAndKeyIdentifiersAtTheirLengthLimits(): void
    {
        $issuer = str_repeat('i', 80);
        $name = str_repeat('k', 30) . '_-';
        $device = new Authenticator($issuer, $name, [$name => self::KEY, 7 => self::KEY], new FactorClock());

        self::assertStringStartsWith(
            "v1:{$name}:",
            $device->seal('context', 'value'),
            'The envelope must name the active key.',
        );
        self::assertStringStartsWith(
            'data:image/svg+xml;base64,',
            $device->image(self::SEED, 'member'),
            'A valid issuer must render the provisioning image.',
        );
    }

    public function testGenerateIndependentBase32Seeds(): void
    {
        $device = (new FactorClock())->device();

        $first = $device->generate();

        self::assertSame(
            1,
            preg_match('/\A[A-Z2-7]{32}\z/', $first),
            'A seed must hold 32 Base32 symbols.',
        );
        self::assertNotSame(
            $first,
            $device->generate(),
            'Each seed must be drawn independently.',
        );
    }

    public function testOpenOnlyIntactEnvelopesOfAKnownKey(): void
    {
        $clock = new FactorClock();

        $device = new Authenticator('Example', 'active', ['active' => self::KEY], $clock);

        $sealed = $device->seal('purpose:1', 'secret');

        self::assertSame(
            'secret',
            $device->open('purpose:1', $sealed),
            'The original purpose must open the envelope.',
        );
        self::assertNotSame(
            $sealed,
            $device->seal('purpose:1', 'secret'),
            'Each envelope must use a fresh nonce.',
        );
        self::assertSame(
            '',
            $device->open('purpose:1', $device->seal('purpose:1', '')),
            'An empty value must survive the envelope.',
        );
        self::assertNull(
            $device->open('purpose:2', $sealed),
            'Another purpose must not open the envelope.',
        );
        self::assertNull(
            $device->open('purpose:1', ['v1', 'active']),
            'Only text can be an envelope.',
        );

        $payload = substr($sealed, strlen('v1:active:'));

        $tampered = [
            'another version' => "v2:active:{$payload}",
            'an unknown key' => "v1:retired:{$payload}",
            'a missing payload' => 'v1:active',
            'invalid Base64' => "v1:active:*{$payload}",
            'a truncated payload' => 'v1:active:' . base64_encode(substr((string) base64_decode($payload, true), 0, 39)),
            'a payload shorter than its nonce' => 'v1:active:' . base64_encode('short'),
            'a modified payload' => 'v1:active:' . base64_encode(strrev((string) base64_decode($payload, true))),
        ];

        foreach ($tampered as $case => $envelope) {
            self::assertNull(
                $device->open('purpose:1', $envelope),
                "An envelope with {$case} must not open.",
            );
        }

        $other = new Authenticator('Example', 'active', ['active' => self::OTHER_KEY], $clock);

        self::assertNull(
            $other->open('purpose:1', $sealed),
            'A different key under the same identifier must not open the envelope.',
        );

        $rotated = new Authenticator('Example', 'next', ['next' => self::OTHER_KEY, 'active' => self::KEY], $clock);

        self::assertSame(
            'secret',
            $rotated->open('purpose:1', $sealed),
            'A retained key must still open its envelopes.',
        );
        self::assertNull(
            $device->open('purpose:1', $rotated->seal('purpose:1', 'secret')),
            'A key ring without the newer key must not open its envelopes.',
        );
    }

    public function testReadTheConfiguredAndTheSystemClock(): void
    {
        $clock = new FactorClock();

        self::assertSame(
            $clock->timestamp,
            $clock->device()->now(),
            'The configured clock must supply the instant.',
        );

        $before = time();
        $now = (new Authenticator('Example', 'active', ['active' => self::KEY]))->now();

        self::assertGreaterThanOrEqual(
            $before,
            $now,
            'The default clock must not run behind the system.',
        );
        self::assertLessThanOrEqual(
            time(),
            $now,
            'The default clock must not run ahead of the system.',
        );
    }

    public function testRejectCodesThatAreNotSixDigits(): void
    {
        $clock = new FactorClock();

        $device = $clock->device();
        $code = $clock->code(self::SEED);

        self::assertSame(
            intdiv($clock->timestamp, 30),
            $device->step(self::SEED, $code),
            'The current code must resolve to the current step.',
        );

        foreach ([(int) $code, " {$code}", "{$code}\n", substr($code, 0, 5), "{$code}0", null] as $input) {
            self::assertNull(
                $device->step(self::SEED, $input),
                'Only a six-digit text code can match a step.',
            );
        }

        self::assertNull(
            $device->step('', $code),
            'An empty seed must not match any code.',
        );
    }

    #[TestWith(['', 'member'])]
    #[TestWith([self::SEED, ''])]
    public function testThrowInvalidArgumentExceptionForImageWithoutSecretOrAccountName(
        string $secret,
        string $username,
    ): void {
        $device = (new FactorClock())->device();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A provisioning image requires a secret and an account name.');

        $device->image($secret, $username);
    }

    #[TestWith([''])]
    #[TestWith(['   '])]
    #[TestWith(['Example: accounts'])]
    #[TestWith(['Example%20accounts'])]
    #[TestWith(["Example\naccounts"])]
    #[TestWith(["Example\x7f"])]
    #[TestWith(['iiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiii'])]
    public function testThrowInvalidConfigExceptionForInvalidIssuer(string $issuer): void
    {
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('Provide an authenticator issuer and a current encryption key.');

        new Authenticator($issuer, 'active', ['active' => self::KEY]);
    }

    #[TestWith(['bad id', self::KEY])]
    #[TestWith(['', self::KEY])]
    #[TestWith(["retired\n", self::KEY])]
    #[TestWith(['kkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkk', self::KEY])]
    #[TestWith(['retired', '0123456789abcdef0123456789abcde'])]
    #[TestWith(['retired', '0123456789abcdef0123456789abcdef0'])]
    #[TestWith(['retired', 32])]
    public function testThrowInvalidConfigExceptionForMalformedKeyRing(string $name, int|string $key): void
    {
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('Each authenticator key requires a short ID and 32 raw bytes.');

        new Authenticator('Example', 'active', ['active' => self::KEY, $name => $key]);
    }

    public function testThrowInvalidConfigExceptionWhenTheActiveKeyIsMissing(): void
    {
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('Provide an authenticator issuer and a current encryption key.');

        new Authenticator('Example', 'active', ['retired' => self::KEY]);
    }
}
