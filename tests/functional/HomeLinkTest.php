<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\functional;

use PHPUnit\Framework\Attributes\{DataProviderExternal, Group, PreserveGlobalState, RunTestsInSeparateProcesses};
use Yii;
use yii2\extensions\user\AccountsModule;
use yii2\extensions\user\tests\provider\HomeLinkProvider;
use yii2\extensions\user\tests\support\{PageMarkup, WebTestCase};

use function dirname;

/**
 * Functional tests for {@see AccountsModule::$enableHomeLink} in the packaged layout and in a host layout.
 *
 * {@see HomeLinkProvider} for test case data providers.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class HomeLinkTest extends WebTestCase
{
    #[DataProviderExternal(HomeLinkProvider::class, 'homeUrls')]
    public function testGiveTheHomeUrlToAHostLayoutOnlyWhenEnabled(bool $enabled, string $homeUrl, string $text): void
    {
        Yii::setAlias('@hostLayout', dirname(__DIR__) . '/support/views');

        $this->app->setHomeUrl($homeUrl);

        $this->module->enableHomeLink = $enabled;
        $this->module->viewLayout = '@hostLayout/home-layout.php';

        self::assertSame(
            $text,
            $this->page('login'),
            'The host layout must be able to place the link itself.',
        );
    }

    #[DataProviderExternal(HomeLinkProvider::class, 'pages')]
    public function testLinkToTheHomePageAboveTheForm(string $route, string $name, string $homeUrl): void
    {
        $this->app->name = $name;

        $this->app->setHomeUrl($homeUrl);

        $this->module->enableHomeLink = true;

        $page = PageMarkup::document($this->page($route));

        $link = '//div[@class="ua-sheet"]/*[1][self::a[@class="ua-switch"]]';

        self::assertSame(
            $homeUrl,
            $page->evaluate("string({$link}/@href)"),
            'The first element of the card must link to the home page.',
        );
        self::assertSame(
            "\u{2190}\u{a0}{$name}",
            $page->evaluate("string({$link})"),
            'The link must show the application name as text.',
        );
        self::assertSame(
            "\u{2190}",
            $page->evaluate("string({$link}/span[@aria-hidden=\"true\"])"),
            'Assistive technology must skip the arrow.',
        );
        self::assertSame(
            1.0,
            $page->evaluate("count({$link}/following-sibling::h1)"),
            'The form must follow the link.',
        );
    }

    #[DataProviderExternal(HomeLinkProvider::class, 'pages')]
    public function testRenderTheCardUnchangedByDefault(string $route, string $name, string $homeUrl): void
    {
        $this->app->name = $name;

        $this->app->setHomeUrl($homeUrl);

        self::assertStringContainsString(
            "    <div class=\"ua-sheet\">\n        <h1>",
            $this->page($route),
            'The card must start with the form title.',
        );
    }
}
