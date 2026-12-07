<?php

declare(strict_types=1);

namespace yii2\extensions\user\session;

/**
 * Represents what a verified password permits under the host login policy.
 */
enum LoginDecision
{
    /**
     * Allows Yii to establish the authenticated session.
     */
    case Complete;
    /**
     * Leaves the visitor unauthenticated.
     */
    case Deny;
    /**
     * Leaves the visitor unauthenticated pending a second factor. This package does not serve a challenge yet.
     */
    case RequiresSecondFactor;
}
