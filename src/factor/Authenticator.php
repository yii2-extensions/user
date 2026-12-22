<?php

declare(strict_types=1);

namespace yii2\extensions\user\factor;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use OTPHP\TOTP;
use Psr\Clock\ClockInterface;
use SensitiveParameter;
use SensitiveParameterValue;
use yii\base\{InvalidArgumentException, InvalidConfigException};

use function base64_decode;
use function base64_encode;
use function explode;
use function hash_equals;
use function intdiv;
use function is_string;
use function max;
use function preg_match;
use function random_bytes;
use function random_int;
use function sodium_crypto_aead_xchacha20poly1305_ietf_decrypt;
use function sodium_crypto_aead_xchacha20poly1305_ietf_encrypt;
use function strlen;
use function substr;
use function trim;

use const SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES;
use const SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES;
use const SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;

/**
 * Manages the host's key ring, local provisioning images and bounded TOTP verification.
 */
final readonly class Authenticator
{
    /**
     * @var non-empty-string Validated host name shown in the authenticator application.
     */
    private string $issuer;

    private SensitiveParameterValue $keys;

    /**
     * Validates the issuer and key ring before sealing any authenticator state.
     *
     * @param string $issuer Host name shown in the authenticator application.
     * @param string $active Key ID for new ciphertext. Keep old keys available during rotation.
     * @param array<array-key, mixed> $keys Host configuration mapping key IDs to raw 32-byte strings.
     * @param ClockInterface $clock Clock shared by provisioning, verification and pending sessions.
     *
     * @throws InvalidConfigException if the issuer, active ID or a key is invalid.
     */
    public function __construct(
        string $issuer,
        private string $active,
        #[SensitiveParameter]
        array $keys,
        private ClockInterface $clock = new SystemClock(),
    ) {
        if (
            trim($issuer) === '' || strlen($issuer) > 80 || preg_match('/[:%\x00-\x1f\x7f]/u', $issuer) !== 0
            || !isset($keys[$active])
        ) {
            throw new InvalidConfigException('Provide an authenticator issuer and a current encryption key.');
        }

        foreach ($keys as $name => $key) {
            if (
                preg_match('/\A[A-Za-z0-9_-]{1,32}\z/', (string) $name) !== 1
                || !is_string($key) || strlen($key) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES
            ) {
                throw new InvalidConfigException(
                    'Each authenticator key requires a short ID and 32 raw bytes.',
                );
            }
        }

        $this->issuer = $issuer;
        $this->keys = new SensitiveParameterValue($keys);
    }

    /**
     * Generates an independent Base32 secret with 160 bits of entropy.
     *
     * Draws each symbol directly instead of encoding random bytes: the tracing JIT of PHP 8.3 miscompiles the Base32
     * encoder of `paragonie/constant_time_encoding` and occasionally returns a malformed seed.
     */
    public function generate(): string
    {
        $secret = '';

        for ($i = 0; $i < 32; ++$i) {
            $secret .= 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'[random_int(0, 31)];
        }

        return $secret;
    }

    /**
     * Returns a locally rendered SVG data URL. No network request carries the provisioning URI.
     *
     * @param string $secret Pending authenticator seed.
     * @param string $username Canonical account name displayed by the device.
     */
    public function image(#[SensitiveParameter] string $secret, string $username): string
    {
        if ($secret === '' || $username === '') {
            throw new InvalidArgumentException(
                'A provisioning image requires a secret and an account name.',
            );
        }

        $otp = TOTP::createFromSecret($secret, $this->clock);

        $otp->setLabel($username);
        $otp->setIssuer($this->issuer);

        $writer = new Writer(new ImageRenderer(new RendererStyle(240), new SvgImageBackEnd()));

        return 'data:image/svg+xml;base64,' . base64_encode($writer->writeString($otp->getProvisioningUri()));
    }

    /**
     * Returns the verification clock's Unix timestamp.
     */
    public function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }

    /**
     * Opens a sealed value only for its original purpose and owner.
     *
     * @param string $context Authenticated purpose and owner binding.
     * @param mixed $sealed Versioned ciphertext from the account or session.
     *
     * @return string|null Plaintext, or `null` when the envelope, binding or key is invalid.
     */
    public function open(string $context, #[SensitiveParameter] mixed $sealed): string|null
    {
        if (!is_string($sealed)) {
            return null;
        }

        $parts = explode(':', $sealed, 3);

        $name = $parts[1] ?? '';

        $key = $this->keys->getValue()[$name] ?? null;

        $packed = base64_decode($parts[2] ?? '', true);

        $size = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;

        if (
            $parts[0] !== 'v1' || $key === null || $packed === false
            || strlen($packed) < $size + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES
        ) {
            return null;
        }

        $value = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($packed, $size),
            'yii-user:v1:' . $name . ':' . $context,
            substr($packed, 0, $size),
            $key,
        );

        return $value === false
            ? null
            : $value;
    }

    /**
     * Encrypts and authenticates a secret with the active key and a fresh random nonce.
     *
     * @param string $context Authenticated purpose and owner binding.
     * @param string $value Secret to encrypt.
     */
    public function seal(string $context, #[SensitiveParameter] string $value): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            $value,
            'yii-user:v1:' . $this->active . ':' . $context,
            $nonce,
            $this->activeKey(),
        );

        return "v1:{$this->active}:" . base64_encode("$nonce$cipher");
    }

    /**
     * Checks the current 30-second slot and its two neighbors, preserving leading zeroes.
     *
     * @param string $secret Decrypted Base32 seed.
     * @param mixed $code Submitted six-digit string.
     *
     * @return int|null Newest matching step, or `null` if the input falls outside the allowed window.
     */
    public function step(#[SensitiveParameter] string $secret, #[SensitiveParameter] mixed $code): int|null
    {
        if ($secret === '' || !is_string($code) || preg_match('/\A[0-9]{6}\z/', $code) !== 1) {
            return null;
        }

        $otp = TOTP::createFromSecret($secret, $this->clock);
        $period = $otp->getPeriod();
        $current = intdiv($this->now(), $period);
        $match = null;

        for ($candidate = $current - 1; $candidate <= $current + 1; ++$candidate) {
            if ($candidate >= 0 && hash_equals($otp->at(max(0, $candidate * $period)), $code)) {
                $match = $candidate;
            }
        }

        return $match;
    }

    /**
     * Returns the key that the constructor verified under the active ID.
     *
     * @throws InvalidConfigException if the key ring no longer holds the active key.
     */
    private function activeKey(): string
    {
        $key = $this->keys->getValue()[$this->active] ?? null;

        return is_string($key)
            ? $key
            : throw new InvalidConfigException(
                'The active authenticator key is unavailable.',
            );
    }
}
