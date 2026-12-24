<?php

declare(strict_types=1);

namespace yii2\extensions\user\link;

use RuntimeException;
use SensitiveParameter;
use Yii;
use yii2\extensions\user\confirmation\ConfirmationDelivery;

/**
 * Sends account links as plain text messages through the application's `mailer` component.
 *
 * Create one instance per kind of link. The component is resolved on delivery, so the instance can be part of the
 * application configuration.
 */
final readonly class MailDelivery implements ConfirmationDelivery
{
    /**
     * Describes the messages that carry one kind of link.
     *
     * @param string $subject Subject of the message, repeated as the first sentence of its text.
     * @param array<string, string>|string|null $from Sender address, or a map of address to name. `null` keeps the
     * sender configured on the mailer.
     */
    public function __construct(
        private string $subject,
        private array|string|null $from = null,
    ) {}

    /**
     * Sends the link to a single recipient.
     *
     * @param string $email Address of the account.
     * @param string $url Absolute link containing a one-time token.
     *
     * @throws RuntimeException if the mailer does not accept the message. The exception omits the address and the link.
     */
    public function send(string $email, #[SensitiveParameter] string $url): void
    {
        $mailer = Yii::$app->getMailer();

        $message = $mailer->compose()
            ->setTo($email)
            ->setSubject($this->subject)
            ->setTextBody("{$this->subject}. Open this link to continue:\n\n{$url}\n");

        if ($this->from !== null) {
            $message->setFrom($this->from);
        }

        if (!$mailer->send($message)) {
            throw new RuntimeException(
                'The mailer did not accept the account link.',
            );
        }
    }
}
