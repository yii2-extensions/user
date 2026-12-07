<?php

declare(strict_types=1);

namespace Yii\User\Session;

/**
 * A session-free decision after the password is verified and before Yii authenticates the visitor.
 */
interface LoginAdmission
{
    /**
     * @param AccountIdentity $identity The account whose password was verified.
     *
     * @return LoginDecision Whether this account may complete login at this point.
     */
    public function decide(AccountIdentity $identity): LoginDecision;
}
