<?php

declare(strict_types=1);

namespace Yii\User\Session;

/**
 * Only Complete permits creating an authenticated session. Stage 1A serves no challenge.
 */
enum LoginDecision
{
    case Complete;
    case Deny;
    case RequiresSecondFactor;
}
