<?php

declare(strict_types=1);

namespace yii2\extensions\user\link;

use SensitiveParameter;
use Throwable;
use Yii;
use yii\base\InvalidConfigException;

use function filter_var;
use function in_array;
use function is_string;
use function parse_url;
use function preg_match;
use function str_contains;
use function urldecode;

use const FILTER_VALIDATE_URL;

/**
 * Builds account links exclusively from the host's configured HTTPS endpoint.
 */
final readonly class LinkSender
{
    /**
     * Validates the host endpoint before a one-time token can be appended.
     *
     * @param string $url Absolute URL of the mounted action, including any query-style Yii route.
     * @param LinkDelivery $delivery Mail adapter for this action.
     *
     * @throws InvalidConfigException if the URL cannot safely receive a token.
     */
    public function __construct(private string $url, private LinkDelivery $delivery)
    {
        $parts = parse_url($url);

        if (
            $parts === false || ($parts['scheme'] ?? '') !== 'https' || in_array($parts['host'] ?? '', ['', '0'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || filter_var($url, FILTER_VALIDATE_URL) === false
            || preg_match('/[\\\\\x00-\x20\x7f]/', $url) === 1
            || preg_match('/(?:^|[&;])token(?:$|[=&;\[])/i', urldecode($parts['query'] ?? '')) === 1
        ) {
            throw new InvalidConfigException(
                'Configure a trusted HTTPS account URL without credentials, fragment or token.',
            );
        }
    }

    /**
     * Hands a committed token to the host. Transport errors leave the account eligible for another request.
     *
     * @param string $email Verified destination for this operation.
     * @param string $token Committed one-time token for the recipient.
     */
    public function deliver(string $email, #[SensitiveParameter] string $token): void
    {
        $separator = str_contains($this->url, '?') ? '&' : '?';

        try {
            $this->delivery->send($email, $this->url . $separator . 'token=' . $token);
        } catch (Throwable $failure) {
            Yii::warning(
                'Unable to deliver the account link. Failure: ' . $failure::class,
                __METHOD__,
            );
        }
    }

    /**
     * Checks a link's representation without consulting account state.
     *
     * @param mixed $token One-time value submitted by the browser.
     *
     * @phpstan-assert-if-true =string $token
     */
    public static function valid(#[SensitiveParameter] mixed $token): bool
    {
        return is_string($token) && preg_match('/\A[0-9a-f]{64}\z/', $token) === 1;
    }
}
