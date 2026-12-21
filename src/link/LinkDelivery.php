<?php

declare(strict_types=1);

namespace yii2\extensions\user\link;

use SensitiveParameter;

/**
 * Host transport for a particular kind of account link.
 */
interface LinkDelivery
{
    /**
     * Delivers a committed link without retaining it in diagnostics.
     *
     * @param string $email Canonical recipient.
     * @param string $url Trusted HTTPS URL containing a one-time token.
     */
    public function send(string $email, #[SensitiveParameter] string $url): void;
}
