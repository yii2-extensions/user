<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\support;

use RuntimeException;

use function basename;
use function dirname;
use function file_get_contents;
use function glob;
use function preg_match_all;
use function sort;
use function strstr;

/**
 * Reads the view variables that the configuration guide promises and the ones that a packaged template declares.
 */
final class ViewContract
{
    /**
     * Returns the variables in the `@var` tags of a packaged template.
     *
     * @param string $template File name of the template.
     *
     * @return list<string> Names in alphabetical order.
     */
    public static function declared(string $template): array
    {
        // The tag of a multi-line type ends on the line that closes the type.
        $header = strstr(self::read("src/session/views/{$template}"), '*/', true);

        preg_match_all('/^ \* (?:@var|\}).*? \$(\w+)/m', (string) $header, $matches);

        $names = $matches[1];

        sort($names);

        return $names;
    }

    /**
     * Returns the documented template and variables of every page.
     *
     * @return array<string, array{template: string, variables: list<string>}> Contract keyed by page.
     */
    public static function documented(): array
    {
        preg_match_all(
            '/^\| (`[^|]+`) +\| `([\w-]+\.php)` +\| `\w+` +\| ([^|]+) \|$/m',
            self::read('docs/configuration.md'),
            $rows,
            PREG_SET_ORDER,
        );

        $contract = [];

        foreach ($rows as [, $pages, $template, $variables]) {
            preg_match_all('/`([\w-]+)`/', $pages, $names);
            preg_match_all('/`\$(\w+)`/', $variables, $matches);

            $list = $matches[1];

            sort($list);

            foreach ($names[1] as $page) {
                $contract[$page] = ['template' => $template, 'variables' => $list];
            }
        }

        return $contract;
    }

    /**
     * Returns the packaged templates of the pages, without the layout.
     *
     * @return list<string> File names in alphabetical order.
     */
    public static function templates(): array
    {
        $files = glob(dirname(__DIR__, 2) . '/src/session/views/*.php');

        $names = [];

        if ($files === false) {
            throw new RuntimeException('The packaged templates must be readable.');
        }

        foreach ($files as $file) {
            $name = basename($file);

            if ($name !== 'layout.php') {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Returns the documented variables of one page.
     *
     * @param string $page Action ID, or `recovery-codes`.
     *
     * @throws RuntimeException if the guide does not list the page.
     *
     * @return list<string> Names in alphabetical order.
     */
    public static function variables(string $page): array
    {
        return self::documented()[$page]['variables']
            ?? throw new RuntimeException("The configuration guide must list the page '{$page}'.");
    }

    /**
     * Reads a file of the package.
     */
    private static function read(string $file): string
    {
        $text = file_get_contents(dirname(__DIR__, 2) . "/{$file}");

        return $text !== false
            ? $text
            : throw new RuntimeException(
                "Unable to read '{$file}'.",
            );
    }
}
