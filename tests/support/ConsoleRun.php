<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\support;

use ArrayObject;
use RuntimeException;
use yii2\extensions\user\console\AccountController;

use function implode;
use function is_int;
use function stream_filter_remove;

use const STDERR;
use const STDOUT;

/**
 * Exit code and captured text of one console command.
 */
final readonly class ConsoleRun
{
    private function __construct(
        public int $code,
        public string $output,
        public string $errors,
    ) {}

    /**
     * Runs a command and keeps its text out of the test report.
     *
     * @param AccountController $controller Controller that owns the action.
     * @param string $action Action ID.
     * @param list<string> $arguments Command arguments.
     *
     * @throws RuntimeException if the action does not return an exit code.
     */
    public static function of(AccountController $controller, string $action, array $arguments): self
    {
        /** @var ArrayObject<int, string> $output */
        $output = new ArrayObject();
        /** @var ArrayObject<int, string> $errors */
        $errors = new ArrayObject();

        $filters = [
            StreamCapture::start(STDOUT, $output),
            StreamCapture::start(STDERR, $errors),
        ];

        try {
            $code = $controller->runAction($action, $arguments);
        } finally {
            foreach ($filters as $filter) {
                stream_filter_remove($filter);
            }
        }

        return is_int($code)
            ? new self($code, implode('', $output->getArrayCopy()), implode('', $errors->getArrayCopy()))
            : throw new RuntimeException(
                'The command must return an exit code.',
            );
    }
}
