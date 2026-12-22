<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\unit;

use PHPUnit\Framework\Attributes\{DataProviderExternal, Group};
use PHPUnit\Framework\TestCase;
use SensitiveParameter;
use yii\base\InvalidConfigException;
use yii2\extensions\user\link\{LinkDelivery, LinkSender};
use yii2\extensions\user\tests\provider\LinkSenderProvider;

/**
 * Unit tests for {@see LinkSender} endpoint validation, link composition and token format.
 *
 * {@see LinkSenderProvider} for test case data providers.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
final class LinkSenderTest extends TestCase
{
    #[DataProviderExternal(LinkSenderProvider::class, 'acceptedTokens')]
    public function testAcceptTokenOfSixtyFourLowercaseHexDigits(string $token): void
    {
        self::assertTrue(
            LinkSender::valid($token),
            'A token of 32 bytes in lowercase hex must be accepted.',
        );
    }

    #[DataProviderExternal(LinkSenderProvider::class, 'endpoints')]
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

    #[DataProviderExternal(LinkSenderProvider::class, 'rejectedTokens')]
    public function testRejectTokenInAnotherRepresentation(mixed $token): void
    {
        self::assertFalse(
            LinkSender::valid($token),
            'Only 64 lowercase hex digits may be accepted.',
        );
    }

    #[DataProviderExternal(LinkSenderProvider::class, 'unsafeEndpoints')]
    public function testThrowInvalidConfigExceptionForUnsafeEndpoint(string $endpoint): void
    {
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage(
            'Configure a trusted HTTPS account URL, or HTTP on a loopback host, without credentials, fragment or token.',
        );

        new LinkSender($endpoint, self::createStub(LinkDelivery::class));
    }
}
