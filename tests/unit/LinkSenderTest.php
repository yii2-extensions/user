<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\unit;

use PHPUnit\Framework\Attributes\{Group, TestWith};
use PHPUnit\Framework\TestCase;
use SensitiveParameter;
use yii\base\InvalidConfigException;
use yii2\extensions\user\link\{LinkDelivery, LinkSender};

/**
 * Unit tests for {@see LinkSender} endpoint validation, link composition and token format.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
final class LinkSenderTest extends TestCase
{
    #[TestWith(['0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef'])]
    public function testAcceptTokenOfSixtyFourLowercaseHexDigits(string $token): void
    {
        self::assertTrue(
            LinkSender::valid($token),
            'A token of 32 bytes in lowercase hex must be accepted.',
        );
    }

    #[TestWith(['https://accounts.example.test/reset', 'https://accounts.example.test/reset?token='])]
    #[TestWith(['https://accounts.example.test/index.php?r=reset', 'https://accounts.example.test/index.php?r=reset&token='])]
    #[TestWith(['https://accounts.example.test/reset?tokens=1&mytoken=2', 'https://accounts.example.test/reset?tokens=1&mytoken=2&token='])]
    public function testAppendTheTokenToTheConfiguredEndpoint(string $endpoint, string $prefix): void
    {
        $delivery = new class implements LinkDelivery {
            /**
             * @var list<array{string, string}> Recipient and link of each delivery.
             */
            public array $sent = [];

            /**
             * Records the delivery instead of contacting a mail server.
             *
             * @param string $email Recipient of the link.
             * @param string $url Complete link built by the sender.
             */
            public function send(string $email, #[SensitiveParameter] string $url): void
            {
                $this->sent[] = [$email, $url];
            }
        };

        $token = str_repeat('0f', 32);

        (new LinkSender($endpoint, $delivery))->deliver('person@example.test', $token);

        self::assertSame(
            [['person@example.test', $prefix . $token]],
            $delivery->sent,
            'The link must extend the endpoint with a single token parameter.',
        );
    }

    #[TestWith([null])]
    #[TestWith([64])]
    #[TestWith([['0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef']])]
    #[TestWith([''])]
    #[TestWith(['0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcde'])]
    #[TestWith(['0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef0'])]
    #[TestWith(['0123456789ABCDEF0123456789ABCDEF0123456789ABCDEF0123456789ABCDEF'])]
    #[TestWith(['0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdeg'])]
    #[TestWith(["0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef\n"])]
    #[TestWith([' 0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef'])]
    public function testRejectTokenInAnotherRepresentation(mixed $token): void
    {
        self::assertFalse(
            LinkSender::valid($token),
            'Only 64 lowercase hex digits may be accepted.',
        );
    }

    #[TestWith(['http://accounts.example.test/reset'])]
    #[TestWith(['//accounts.example.test/reset'])]
    #[TestWith(['/reset'])]
    #[TestWith(['https:///reset'])]
    #[TestWith(['https://0/reset'])]
    #[TestWith(['https://person@accounts.example.test/reset'])]
    #[TestWith(['https://person:secret@accounts.example.test/reset'])]
    #[TestWith(['https://accounts.example.test/reset#form'])]
    #[TestWith(['https://accounts.example.test/re set'])]
    #[TestWith(["https://accounts.example.test/reset\n"])]
    #[TestWith(['https://accounts.example.test\\reset'])]
    #[TestWith(['https://accounts.example.test/reset?token=1'])]
    #[TestWith(['https://accounts.example.test/reset?token'])]
    #[TestWith(['https://accounts.example.test/reset?r=reset&token=1'])]
    #[TestWith(['https://accounts.example.test/reset?r=reset;token=1'])]
    #[TestWith(['https://accounts.example.test/reset?TOKEN=1'])]
    #[TestWith(['https://accounts.example.test/reset?token[]=1'])]
    #[TestWith(['https://accounts.example.test/reset?%74oken=1'])]
    #[TestWith(['https://accounts.example.test/reset?r=reset&token;x=1'])]
    public function testThrowInvalidConfigExceptionForUnsafeEndpoint(string $endpoint): void
    {
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage(
            'Configure a trusted HTTPS account URL without credentials, fragment or token.',
        );

        new LinkSender($endpoint, self::createStub(LinkDelivery::class));
    }
}
