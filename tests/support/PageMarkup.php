<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\support;

use DOMDocument;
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
}
