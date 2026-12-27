<?php

declare(strict_types=1);

namespace yii2\extensions\user\admin;

/**
 * Lists the reasons why {@see Administration::create()} stores no account.
 */
enum CreationFailure: string
{
    /**
     * The operator's password is wrong or its attempt window is exhausted.
     */
    case DENIED = 'denied';

    /**
     * The username, the email address or the initial password breaks the registration rules.
     */
    case INVALID = 'invalid';

    /**
     * Another account has the username or the email address.
     */
    case TAKEN = 'taken';
}
