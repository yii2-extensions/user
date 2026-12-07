<?php

declare(strict_types=1);

namespace yii2\extensions\user\session;

/**
 * Decides whether a visitor may complete login after password verification.
 */
interface LoginAdmission
{
    /**
     * Evaluates the host policy without establishing an authenticated session.
     *
     * @param AccountIdentity $identity Account whose password was verified.
     *
     * @return LoginDecision The admission outcome for this login attempt.
     */
    public function decide(AccountIdentity $identity): LoginDecision;
}
