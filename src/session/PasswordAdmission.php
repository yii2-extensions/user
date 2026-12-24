<?php

declare(strict_types=1);

namespace yii2\extensions\user\session;

/**
 * Admits every active account whose password matches.
 *
 * The module still asks an account with an enrolled authenticator for its second factor.
 */
final class PasswordAdmission implements LoginAdmission
{
    /**
     * Completes the sign-in without a further condition.
     *
     * @param AccountIdentity $identity Account whose password was verified.
     */
    public function decide(AccountIdentity $identity): LoginDecision
    {
        return LoginDecision::COMPLETE;
    }
}
