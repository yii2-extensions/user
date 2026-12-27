<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\support;

use DOMDocument;
use DOMNode;
use DOMXPath;
use PHPUnit\Framework\Assert;

/**
 * Parses a rendered account page for assertions on decoded text and attribute values.
 */
final class PageMarkup
{
    /**
     * Loads the page and fails when it is empty or cannot be parsed.
     *
     * @param string $markup HTML returned by the action.
     */
    public static function document(string $markup): DOMXPath
    {
        $document = new DOMDocument();

        Assert::assertNotSame(
            '',
            $markup,
            'The rendered account page must not be empty.',
        );
        Assert::assertTrue(
            $document->loadHTML($markup, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING),
            'The rendered account page must be parseable as HTML.',
        );

        return new DOMXPath($document);
    }

    /**
     * Returns the trimmed text of every node that matches an expression, with inner whitespace collapsed.
     *
     * @param string $markup Rendered page.
     * @param string $expression XPath expression.
     *
     * @return list<string> Text in document order.
     */
    public static function texts(string $markup, string $expression): array
    {
        $nodes = self::document($markup)->query($expression);

        Assert::assertNotFalse(
            $nodes,
            'The expression must be valid.',
        );

        $texts = [];

        foreach ($nodes as $node) {
            if ($node instanceof DOMNode) {
                $texts[] = trim((string) preg_replace('/\s+/', ' ', $node->textContent));
            }
        }

        return $texts;
    }
}
