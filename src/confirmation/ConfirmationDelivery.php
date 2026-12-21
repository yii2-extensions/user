<?php

declare(strict_types=1);

namespace yii2\extensions\user\confirmation;

use SensitiveParameter;
use yii2\extensions\user\link\LinkDelivery;

/**
 * Delivers account confirmation links through the host's mail transport.
 */
interface ConfirmationDelivery extends LinkDelivery
{
    /**
     * Sends the link after the confirmation digest has been committed.
     *
     * @param string $email Normalized address of the pending account.
     * @param string $url Absolute, expiring confirmation link. Keep it out of transport diagnostics.
     */
    public function send(string $email, #[SensitiveParameter] string $url): void;
}
