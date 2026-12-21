<?php

declare(strict_types=1);

namespace yii2\extensions\user\session;

/**
 * Represents what a verified password permits under the host login policy.
 */
enum LoginDecision
{
    /**
     * Allows sign-in. An enrolled authenticator still requires a valid second factor.
     */
    case COMPLETE;
    /**
     * Leaves the visitor unauthenticated.
     */
    case DENY;
    /**
     * Requires proof from an enrolled factor. An account without an enrollment cannot sign in.
     */
    case REQUIRES_SECOND_FACTOR;
}
