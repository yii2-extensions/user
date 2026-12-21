<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\support;

use RuntimeException;
use SensitiveParameter;
use yii2\extensions\user\confirmation\ConfirmationDelivery;
use yii2\extensions\user\link\LinkSender;

/**
 * Captures links for synthetic accounts without contacting a mail server.
 */
final class Mailbox implements ConfirmationDelivery
{
    /**
     * @var list<array{email: string, token: string}> Links observed by this transport.
     */
    public array $messages = [];

    public bool $reject = false;

    /**
     * Records one configured HTTPS link and optionally simulates an unavailable mail service.
     *
     * @param string $email Synthetic recipient of the captured link.
     * @param string $url Complete link from the configured sender.
     *
     * @throws RuntimeException for an unexpected URL or a simulated delivery failure.
     */
    public function send(string $email, #[SensitiveParameter] string $url): void
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $params);

        if (parse_url($url, PHP_URL_HOST) !== 'accounts.example.test' || !LinkSender::valid($params['token'] ?? null)) {
            throw new RuntimeException('Unexpected test mailbox URL.');
        }

        $this->messages[] = ['email' => $email, 'token' => $params['token']];

        if ($this->reject) {
            throw new RuntimeException('Synthetic transport failure for ' . $url);
        }
    }

    /**
     * Returns a sender for this mailbox using a query-style application route.
     *
     * @param string $route Action ID relative to the test module.
     */
    public function sender(string $route): LinkSender
    {
        return new LinkSender('https://accounts.example.test/index.php?r=people%2F' . $route, $this);
    }
}
