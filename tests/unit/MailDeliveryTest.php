<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\unit;

use PHPUnit\Framework\Attributes\{DataProviderExternal, Group};
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Yii;
use yii\console\Application;
use yii\mail\{MailerInterface, MessageInterface};
use yii2\extensions\user\link\MailDelivery;
use yii2\extensions\user\tests\provider\MailDeliveryProvider;

use function sys_get_temp_dir;

/**
 * Unit tests for {@see MailDelivery} message composition and rejected messages.
 *
 * {@see MailDeliveryProvider} for test case data providers.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
final class MailDeliveryTest extends TestCase
{
    private const string URL = 'https://accounts.example.test/confirm?token=synthetic';

    /**
     * @param array<string, string>|string|null $from Configured sender.
     * @param list<array<string, string>|string> $senders Senders set on the message.
     */
    #[DataProviderExternal(MailDeliveryProvider::class, 'messages')]
    public function testSendTheLinkThroughTheApplicationMailer(
        string $subject,
        array|string|null $from,
        array $senders,
        string $text,
    ): void {
        $sent = [];

        $message = $this->createMock(MessageInterface::class);

        $message
            ->method('setFrom')
            ->willReturnCallback(
                static function (mixed $sender) use (&$sent, $message): MessageInterface {
                    $sent[] = $sender;

                    return $message;
                },
            );
        $message
            ->expects(self::once())
            ->method('setTo')
            ->with('person@example.test')
            ->willReturnSelf();
        $message
            ->expects(self::once())
            ->method('setSubject')
            ->with($subject)
            ->willReturnSelf();
        $message
            ->expects(self::once())
            ->method('setTextBody')
            ->with($text)
            ->willReturnSelf();

        $this->mailer($message, true);

        (new MailDelivery($subject, $from))->send('person@example.test', 'https://accounts.example.test/link');

        self::assertSame(
            $senders,
            $sent,
            'Only a configured sender may replace the one of the mailer.',
        );
    }

    public function testThrowRuntimeExceptionWhenTheMailerRejectsTheMessage(): void
    {
        $message = self::createStub(MessageInterface::class);

        foreach (['setTo', 'setSubject', 'setTextBody'] as $method) {
            $message
                ->method($method)
                ->willReturnSelf();
        }

        $this->mailer($message, false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches(
            '/\AThe mailer did not accept the account link\.\z/',
        );

        (new MailDelivery('Reset your password'))->send('person@example.test', self::URL);
    }

    protected function setUp(): void
    {
        parent::setUp();

        new Application(['id' => 'mail-delivery', 'basePath' => sys_get_temp_dir()]);
    }

    protected function tearDown(): void
    {
        Yii::$app = null;

        parent::tearDown();
    }

    /**
     * Installs a mailer that must receive the message once.
     *
     * @param MessageInterface $message Message composed by the mailer.
     * @param bool $accepted Result of the delivery.
     */
    private function mailer(MessageInterface $message, bool $accepted): void
    {
        $mailer = $this->createMock(MailerInterface::class);

        $mailer
            ->method('compose')
            ->willReturn($message);
        $mailer
            ->expects(self::once())
            ->method('send')
            ->with(self::identicalTo($message))
            ->willReturn($accepted);

        Yii::$app->set('mailer', $mailer);
    }
}
