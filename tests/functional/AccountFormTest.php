<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\functional;

use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use yii2\extensions\user\session\AccountForm;

use function ksort;

/**
 * Unit tests for the accessible form controls rendered by {@see AccountForm}.
 */
#[Group(YII_USER_TEST_DRIVER)]
final class AccountFormTest extends TestCase
{
    public function testAnnounceAReceiptAsStatusAndAFailureAsAlert(): void
    {
        $text = '<b>Saved</b> & "done"';

        $receipt = AccountForm::notice($text);

        self::assertSame(
            ['autofocus' => '', 'class' => 'ua-receipt', 'role' => 'status', 'tabindex' => '-1'],
            self::attributes($receipt, '//p'),
            'A receipt must be a focusable status message.',
        );
        self::assertSame(
            $text,
            self::text($receipt, '//p'),
            'The message must stay plain text.',
        );
        self::assertSame(
            0.0,
            self::document($receipt)->evaluate('count(//b)'),
            'Markup in the message must be encoded.',
        );
        self::assertSame(
            ['autofocus' => '', 'class' => 'ua-feedback', 'role' => 'alert', 'tabindex' => '-1'],
            self::attributes(AccountForm::notice($text, true), '//p'),
            'A failure must be a focusable alert.',
        );
    }

    public function testAssociateTheLabelWithItsFieldAndKeepTheControlMarkup(): void
    {
        $markup = AccountForm::field('host-field', 'Host <label>', '<input id="host-field" name="host">');

        self::assertSame(
            ['class' => 'ua-field'],
            self::attributes($markup, '//div'),
            'The wrapper must carry the field class.',
        );
        self::assertSame(
            ['for' => 'host-field'],
            self::attributes($markup, '//div/label'),
            'The label must point to the control.',
        );
        self::assertSame(
            'Host <label>',
            self::text($markup, '//div/label'),
            'The label must stay plain text.',
        );
        self::assertSame(
            ['id' => 'host-field', 'name' => 'host'],
            self::attributes($markup, '//div/label/following-sibling::input'),
            'The control must follow its label unchanged.',
        );
    }

    public function testRenderAnEmailFieldLimitedToTheStoredAddressLength(): void
    {
        $markup = AccountForm::email('Work <email>');

        self::assertSame(
            [
                'autocomplete' => 'email',
                'id' => 'account-email',
                'maxlength' => '254',
                'name' => 'email',
                'required' => '',
                'type' => 'email',
            ],
            self::attributes($markup, '//input'),
            'The email control must be required and bounded.',
        );
        self::assertSame(
            'Work <email>',
            self::text($markup, '//label[@for="account-email"]'),
            'The label must stay plain text.',
        );
    }

    public function testRenderARecoveryCodeFieldWithoutTheDigitConstraints(): void
    {
        $markup = AccountForm::code(true);

        self::assertSame(
            [
                'autocapitalize' => 'off',
                'autocomplete' => 'one-time-code',
                'id' => 'account-code',
                'name' => 'code',
                'required' => '',
                'spellcheck' => 'false',
                'type' => 'text',
            ],
            self::attributes($markup, '//input'),
            'The recovery code control must accept the printed format.',
        );
        self::assertSame(
            'Recovery code',
            self::text($markup, '//label[@for="account-code"]'),
            'The label must name the recovery code.',
        );
    }

    public function testRenderASixDigitCodeFieldByDefault(): void
    {
        $markup = AccountForm::code();

        self::assertSame(
            [
                'autocapitalize' => 'off',
                'autocomplete' => 'one-time-code',
                'id' => 'account-code',
                'inputmode' => 'numeric',
                'maxlength' => '6',
                'name' => 'code',
                'pattern' => '[0-9]{6}',
                'required' => '',
                'spellcheck' => 'false',
                'type' => 'text',
            ],
            self::attributes($markup, '//input'),
            'The device code control must accept exactly six digits.',
        );
        self::assertSame(
            'Six-digit code',
            self::text($markup, '//label[@for="account-code"]'),
            'The label must name the device code.',
        );
    }

    public function testRenderASubmitButtonWithAnEncodedLabel(): void
    {
        $markup = AccountForm::submit('Save <now>');

        self::assertSame(
            ['class' => 'ua-submit', 'type' => 'submit'],
            self::attributes($markup, '//button'),
            'The primary control must submit its form.',
        );
        self::assertSame(
            'Save <now>',
            self::text($markup, '//button'),
            'The label must stay plain text.',
        );
    }

    public function testRequestTheCurrentPasswordByDefaultAndANewPasswordOnDemand(): void
    {
        $current = AccountForm::password();
        $new = AccountForm::password(true);

        self::assertSame(
            [
                'autocomplete' => 'current-password',
                'id' => 'account-password',
                'name' => 'password',
                'required' => '',
                'type' => 'password',
            ],
            self::attributes($current, '//input'),
            'The default control must ask for the current password without a value.',
        );
        self::assertSame(
            'Current password',
            self::text($current, '//label[@for="account-password"]'),
            'The default label must name the current password.',
        );
        self::assertSame(
            [
                'autocomplete' => 'new-password',
                'id' => 'account-password',
                'name' => 'password',
                'required' => '',
                'type' => 'password',
            ],
            self::attributes($new, '//input'),
            'The control must hint a new password without a value.',
        );
        self::assertSame(
            'New password',
            self::text($new, '//label[@for="account-password"]'),
            'The label must name the new password.',
        );
    }

    /**
     * Returns the decoded attributes of the single element matched by the expression, sorted by name.
     *
     * A boolean attribute is reported with an empty value.
     *
     * @param string $markup HTML fragment returned by the form helper.
     * @param string $expression XPath expression that must match exactly one element.
     *
     * @return array<string, string> Attribute values keyed by attribute name.
     */
    private static function attributes(string $markup, string $expression): array
    {
        $nodes = self::document($markup)->query($expression);

        self::assertNotFalse(
            $nodes,
            'The expression must be valid XPath.',
        );
        self::assertCount(
            1,
            $nodes,
            'The fragment must contain exactly one matching element.',
        );

        $element = $nodes->item(0);

        self::assertInstanceOf(
            DOMElement::class,
            $element,
            'The expression must select an element.',
        );

        $attributes = [];

        foreach ($element->attributes as $attribute) {
            // libxml reports a boolean attribute either as empty or as its own name, depending on the version.
            $attributes[$attribute->name] = $attribute->value === $attribute->name ? '' : $attribute->value;
        }

        ksort($attributes);

        return $attributes;
    }

    /**
     * Parses a rendered fragment for assertions on decoded text and attribute values.
     *
     * @param string $markup HTML fragment returned by the form helper.
     */
    private static function document(string $markup): DOMXPath
    {
        $document = new DOMDocument();

        self::assertNotSame(
            '',
            $markup,
            'The rendered fragment must not be empty.',
        );
        self::assertTrue(
            $document->loadHTML($markup, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING),
            'The rendered fragment must be parseable as HTML.',
        );

        return new DOMXPath($document);
    }

    /**
     * Returns the decoded text of the element matched by the expression.
     *
     * @param string $markup HTML fragment returned by the form helper.
     * @param string $expression XPath expression that selects the element.
     */
    private static function text(string $markup, string $expression): string
    {
        $text = self::document($markup)->evaluate("string($expression)");

        self::assertIsString(
            $text,
            'The expression must evaluate to text.',
        );

        return $text;
    }
}
