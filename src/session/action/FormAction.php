<?php

declare(strict_types=1);

namespace yii2\extensions\user\session\action;

use yii\web\Response;

/**
 * Shared GET and POST handling for forms with a clean, single-use receipt.
 */
abstract class FormAction extends AccountAction
{
    /**
     * Redirects to the form without retaining submitted data in the URL.
     */
    final protected function accepted(): Response
    {
        $this->application()->getSession()->setFlash('yii2-user.receipt:' . $this->route(), true);

        return $this->redirectTo($this->actionId());
    }

    /**
     * Reads the clean receipt once after redirection.
     */
    final protected function receipt(): bool
    {
        return $this->application()->getSession()->getFlash('yii2-user.receipt:' . $this->route(), false, true) === true;
    }
}
