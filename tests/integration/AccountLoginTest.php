<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\integration;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\{PreserveGlobalState, RunTestsInSeparateProcesses};
use PHPUnit\Framework\TestCase;
use Yii;
use yii\helpers\FileHelper;
use yii\i18n\PhpMessageSource;
use yii\web\Application;
use yii2\extensions\user\AccountsModule;
use yii2\extensions\user\session\{AccountIdentity, LoginAdmission, LoginDecision};
use yii2\extensions\user\session\action\LoginAction;
use yii2\extensions\user\session\assets\AccountAsset;

/**
 * Integration tests for {@see LoginAction} through the Yii application router.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AccountLoginTest extends TestCase
{
    private string $assetsPath;

    public function testRenderHostMessagesAndStylesheet(): void
    {
        $app = $this->application();

        $app->language = 'es';

        $messages = "{$this->assetsPath}/messages";

        FileHelper::createDirectory("{$messages}/es");

        file_put_contents(
            $messages . '/es/app.php',
            "<?php return ['Sign in' => 'Iniciar sesión', 'Username' => 'Usuario'];",
        );

        $app->getI18n()->translations['app'] = [
            'class' => PhpMessageSource::class,
            'basePath' => $messages,
        ];

        $theme = $this->assetsPath . '/theme';

        FileHelper::createDirectory($theme);

        file_put_contents(
            "{$theme}/host.css",
            '.ua-account { color: navy; }',
        );

        $app->getAssetManager()->bundles[AccountAsset::class] = [
            'sourcePath' => $theme,
            'css' => ['host.css'],
        ];

        $document = self::document($app->runAction('account/login'));

        self::assertSame(
            'es',
            $document->evaluate('string(/html/@lang)'),
            'The sign-in page must declare Spanish as the document language when the host selects it.',
        );
        self::assertSame(
            'Iniciar sesión',
            $document->evaluate('normalize-space(//title)'),
            'The sign-in page title must use the Spanish translation supplied by the host.',
        );
        self::assertSame(
            'Usuario',
            $document->evaluate('normalize-space(//label[@for=//input[@name="username"]/@id])'),
            'The username label must use the Spanish translation supplied by the host.',
        );
        self::assertSame(
            1.0,
            $document->evaluate('count(//link[@rel="stylesheet"])'),
            'The sign-in page must link to exactly one stylesheet when the host overrides the account theme.',
        );
        $css = $document->evaluate('string(//link[@rel="stylesheet"]/@href)');
        self::assertStringStartsWith(
            '/test-assets/',
            $css,
            'The host stylesheet URL must start with the configured asset base URL.',
        );
        self::assertStringEndsWith(
            '/host.css',
            $css,
            'The host theme must supply host.css as the sign-in stylesheet.',
        );
        self::assertFileEquals(
            $theme . '/host.css',
            $this->assetsPath . substr($css, strlen('/test-assets')),
            'The published stylesheet must match the contents of the host theme file.',
        );
    }

    public function testRenderRegistrationAndSignInLinksForTheMountedModule(): void
    {
        $app = $this->application(
            'members',
            true,
        );

        $login = self::document($app->runAction('members/login'));
        $register = self::document($app->runAction('members/register'));

        self::assertNotSame(
            '',
            $login->evaluate('normalize-space(//a[@href="/members/register"])'),
            'The sign-in page must show a link to registration under the members module.',
        );
        self::assertNotSame(
            '',
            $register->evaluate('normalize-space(//a[@href="/members/login"])'),
            'The registration page must show a link back to sign-in under the members module.',
        );
        self::assertSame(
            '/members/register',
            $register->evaluate('string(//form[@method="post"]/@action)'),
            'The registration form must post to the register route under the members module.',
        );

        $fields = [
            'username',
            'email',
            'password',
        ];

        foreach ($fields as $field) {
            self::assertNotSame(
                '',
                $register->evaluate("normalize-space(//label[@for = //input[@name='$field']/@id])"),
                "The $field input must have a visible label.",
            );
        }

        foreach (['username', 'password'] as $field) {
            $description = $register->evaluate("string(//input[@name='$field']/@aria-describedby)");

            self::assertNotSame(
                '',
                $description,
                "The registration $field input must reference its help text with aria-describedby.",
            );

            foreach (explode(' ', $description) as $id) {
                self::assertNotSame(
                    '',
                    $register->evaluate("normalize-space(//*[@id='$id'])"),
                    "The help element '$id' referenced by the registration $field input must contain text.",
                );
            }
        }
    }

    /**
     * Checks that Yii resolves the standalone action and renders a POST form with CSRF protection.
     */
    public function testRenderStandaloneLoginForm(): void
    {
        $app = $this->application();

        $markup = $app->runAction('account/login');

        self::assertInstanceOf(
            LoginAction::class,
            $app->requestedAction,
            'The route must resolve to the package action.',
        );
        self::assertIsString(
            $markup,
            'The response body must be HTML.',
        );

        $markers = [
            'action="/account/login"' => 'The form must submit to the mounted module.',
            'method="post"' => "The form must submit with 'POST'.",
            'name="_csrf"' => 'The form must include the CSRF field.',
            'name="username"' => 'The username field must have a name.',
            'name="password"' => 'The password field must have a name.',
            'type="password"' => 'The password field must mask typed input.',
            'type="submit"' => 'The button must submit the form.',
        ];

        foreach ($markers as $marker => $message) {
            self::assertStringContainsString(
                $marker,
                $markup,
                $message,
            );
        }

        $document = self::document($markup);

        self::assertSame(
            'en-GB',
            $document->evaluate('string(/html/@lang)'),
            'The default sign-in page must declare the configured en-GB language.',
        );
        self::assertSame(
            0.0,
            $document->evaluate('count(//a[@href="/account/register"])'),
            'The sign-in page must omit the registration link when registration is disabled.',
        );

        $css = $document->evaluate('string(//head/link[@rel="stylesheet"]/@href)');

        self::assertStringStartsWith(
            '/test-assets/',
            $css,
            'The default sign-in stylesheet URL must start with the configured asset base URL.',
        );
        self::assertFileExists(
            $this->assetsPath . substr($css, strlen('/test-assets')),
            'The asset manager must publish the default sign-in stylesheet at the path linked by the page.',
        );
    }

    protected function setUp(): void
    {
        define('YII_ENABLE_ERROR_HANDLER', false);

        $this->assetsPath = sys_get_temp_dir() . '/yii-user-views-' . bin2hex(random_bytes(12));

        FileHelper::createDirectory($this->assetsPath, 0o700);
    }

    protected function tearDown(): void
    {
        Yii::$app?->getSession()->close();

        FileHelper::removeDirectory($this->assetsPath);
    }

    private function application(string $mount = 'account', bool $enableRegistration = false): Application
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';

        return new Application(
            [
                'id' => 'account-login-test',
                'basePath' => dirname(__DIR__),
                'sourceLanguage' => 'en-GB',
                'language' => 'en-GB',
                'vendorPath' => dirname(__DIR__, 2) . '/vendor',
                'modules' => [
                    $mount => [
                        'class' => AccountsModule::class,
                        'enableRegistration' => $enableRegistration,
                        'loginAdmission' => new class () implements LoginAdmission {
                            /**
                             * Keeps this fixture unauthenticated while it checks the form.
                             *
                             * @param AccountIdentity $identity Account considered for admission.
                             *
                             * @return LoginDecision The denied admission outcome.
                             */
                            public function decide(AccountIdentity $identity): LoginDecision
                            {
                                return LoginDecision::Deny;
                            }
                        },
                    ],
                ],
                'components' => [
                    'assetManager' => ['basePath' => $this->assetsPath, 'baseUrl' => '/test-assets'],
                    'session' => ['savePath' => $this->assetsPath],
                    'request' => [
                        'cookieValidationKey' => bin2hex(random_bytes(32)),
                        'scriptFile' => __FILE__,
                        'scriptUrl' => '/index.php',
                    ],
                    'urlManager' => [
                        'enablePrettyUrl' => true,
                        'showScriptName' => false,
                        'scriptUrl' => '/index.php',
                        'baseUrl' => '',
                    ],
                    'user' => ['identityClass' => AccountIdentity::class, 'enableAutoLogin' => false],
                ],
            ],
        );
    }

    private static function document(string $markup): DOMXPath
    {
        $document = new DOMDocument();
        self::assertTrue(
            $document->loadHTML($markup, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING),
            'The rendered account page must be parseable as HTML.',
        );

        return new DOMXPath($document);
    }
}
