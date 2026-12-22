<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\support;

use yii2\extensions\user\console\AccountController;

use function strlen;

/**
 * Captures the output of {@see AccountController} and can simulate the terminal that prompts for the password.
 */
final class ConsoleAccountController extends AccountController
{
    /**
     * @var list<string> Arguments of each `stty` call.
     */
    public array $commands = [];
    public string $errors = '';
    /**
     * Terminal mode reported by `stty -g`, empty for a terminal that cannot hide its input.
     */
    public string $mode = 'saved-mode';
    public string $output = '';
    public bool $terminal = false;

    public function stderr($string): int
    {
        $this->errors .= $string;

        return strlen($string);
    }

    public function stdout($string): int
    {
        $this->output .= $string;

        return strlen($string);
    }

    protected function prompts(): bool
    {
        return $this->terminal || parent::prompts();
    }

    protected function stty(string $argument): string
    {
        $this->commands[] = $argument;

        return $argument === '-g' ? $this->mode : '';
    }
}
