<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\integration;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\{DataProviderExternal, Group, PreserveGlobalState, RunTestsInSeparateProcesses, TestWith};
use Yii;
use yii\base\{InvalidConfigException, InvalidRouteException};
use yii\console\Application as ConsoleApplication;
use yii\helpers\{FileHelper, Url};
use yii\i18n\PhpMessageSource;
use yii\log\{Logger, Target};
use yii\web\{Application, Controller, MethodNotAllowedHttpException, NotFoundHttpException, Response};
use yii2\extensions\user\AccountsModule;
use yii2\extensions\user\confirmation\ConfirmationDelivery;
use yii2\extensions\user\session\{AccountController, AccountIdentity, LoginAdmission, LoginDecision};
use yii2\extensions\user\session\action\LoginAction;
use yii2\extensions\user\session\assets\AccountAsset;
use yii2\extensions\user\tests\provider\AccountLoginProvider;
use yii2\extensions\user\tests\support\DatabaseTestCase;

use function defined;

/**
 * Integration tests for {@see AccountsModule} and the routes of its {@see AccountController} through the Yii router.
 *
 * {@see AccountLoginProvider} for test case data providers.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AccountLoginTest extends DatabaseTestCase
{
    private string $assetsPath;

    public function testOfferConfirmationWithoutQueryingStorage(): void
    {
        $app = $this->application(
            'members',
            confirmationDelivery: self::createStub(ConfirmationDelivery::class),
        );

        $token = bin2hex(random_bytes(32));

        $request = $app->getRequest();

        $request->setQueryParams(['token' => $token]);

        $previousLogger = Yii::getLogger();

        $logger = new Logger(['flushInterval' => 0]);

        Yii::setLogger($logger);

        try {
            $document = self::document(self::render($app, 'members/confirm'));
        } finally {
            Yii::setLogger($previousLogger);
        }

        self::assertSame(
            '/members/confirm',
            $document->evaluate('string(//form[@method="post"]/@action)'),
            'The confirmation form must post to the mounted route without the token in its URL.',
        );
        self::assertTrue(
            $token === $document->evaluate('string(//form/input[@type="hidden" and @name="token"]/@value)'),
            'The confirmation form must submit the token from the email link in the request body.',
        );
        self::assertNotSame(
            '',
            $document->evaluate('string(//form/input[@type="hidden" and @name="_csrf"]/@value)'),
            'The mounted confirmation form must include a Yii CSRF token.',
        );
        self::assertSame(
            'no-referrer',
            $app->getResponse()->getHeaders()->get('Referrer-Policy'),
            'Navigation from the confirmation page must suppress the referrer.',
        );
        self::assertSame(
            [],
            Target::filterMessages($logger->messages, 0, ['yii\\db\\*']),
            'Opening a confirmation link must leave account storage untouched.',
        );

        $request->setQueryParams([]);

        $landing = self::document(self::render($app, 'members/confirm'));

        self::assertSame(
            200,
            $app->getResponse()->getStatusCode(),
            'The clean confirmation URL must remain usable.',
        );
        self::assertSame(
            0.0,
            $landing->evaluate('count(//*[@role="alert"] | //form)'),
            'The clean URL must give guidance without an error or a confirmation form.',
        );
        self::assertNotSame(
            '',
            $landing->evaluate('normalize-space(//a[@href="/members/resend"])'),
            'The clean confirmation URL must offer a fresh email.',
        );

        $request->setQueryParams(['token' => 'incomplete']);

        $invalid = self::document(self::render($app, 'members/confirm'));

        self::assertSame(
            422,
            $app->getResponse()->getStatusCode(),
            'A malformed confirmation token must return 422.',
        );
        self::assertNotSame(
            '',
            $invalid->evaluate('normalize-space(//*[@role="alert"]//a[@href="/members/resend"])'),
            'The generic confirmation error must link to the mounted resend form.',
        );
    }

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

        $assetManager = $app->getAssetManager();

        self::assertIsArray(
            $assetManager->bundles,
            'The asset manager must accept bundle overrides.',
        );

        $assetManager->bundles[AccountAsset::class] = [
            'sourcePath' => $theme,
            'css' => ['host.css'],
        ];

        $document = self::document(self::render($app, 'account/login'));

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

        self::assertIsString(
            $css,
            'The stylesheet URL must be text.',
        );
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

    /**
     * Checks that Yii resolves the login action and renders a POST form with CSRF protection.
     */
    public function testRenderLoginForm(): void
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

        self::assertIsString(
            $css,
            'The stylesheet URL must be text.',
        );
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

    public function testRenderRegistrationAndSignInLinksForTheMountedModule(): void
    {
        $app = $this->application(
            'members',
            true,
        );

        $login = self::document(self::render($app, 'members/login'));
        $register = self::document(self::render($app, 'members/register'));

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

            self::assertIsString(
                $description,
                'The help text reference must be text.',
            );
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

    public function testResendRedirectsToNeutralReceiptForUnknownEmail(): void
    {
        $app = $this->application(
            'members',
            confirmationDelivery: self::createStub(ConfirmationDelivery::class),
        );

        $request = $app->getRequest();

        $request->setHostInfo('https://accounts.example.test');

        $document = self::document(self::render($app, 'members/resend'));

        self::assertSame(
            '/members/resend',
            $document->evaluate('string(//form[@method="post"]/@action)'),
            'Guests must be able to request another email while registration is closed.',
        );

        $_SERVER['REQUEST_METHOD'] = 'POST';

        $request->setBodyParams([
            $request->csrfParam => $document->evaluate('string(//form/input[@name="_csrf"]/@value)'),
            'email' => 'unknown@example.test',
        ]);

        $response = $app->runAction('members/resend');

        self::assertInstanceOf(
            Response::class,
            $response,
            'A resend submission must return a response.',
        );
        self::assertSame(
            303,
            $response->getStatusCode(),
            'A resend submission must redirect to its receipt.',
        );
        self::assertSame(
            'https://accounts.example.test/members/resend',
            $response->getHeaders()->get('Location'),
            'The receipt URL must omit the submitted email address.',
        );

        $_SERVER['REQUEST_METHOD'] = 'GET';

        $response->clear();

        $receipt = self::document(self::render($app, 'members/resend'));

        self::assertSame(
            'If your account is awaiting confirmation, check your inbox for a confirmation link.',
            $receipt->evaluate('normalize-space(//*[@role="status"])'),
            'An unknown address must receive the neutral resend receipt.',
        );
    }

    public function testResolveTheDefaultRouteAndRelativeUrlsUnderTheModuleMount(): void
    {
        $app = $this->application('members');

        self::assertIsString(
            $app->runAction('members'),
            'The default route must render a page.',
        );
        self::assertInstanceOf(
            LoginAction::class,
            $app->requestedAction,
            "Default route must be 'login'.",
        );
        self::assertSame(
            'members/login',
            $app->requestedAction->getUniqueId(),
            'The action route must omit the controller segment.',
        );
        self::assertSame(
            '/members/register',
            Url::to(['register']),
            'Relative routes must stay under the mount.',
        );
    }

    /**
     * Checks that the user component must keep sessions, skip automatic login and use the account identity.
     *
     * @param string $property User component property that the host changed.
     * @param mixed $value Incompatible value of the property.
     */
    #[TestWith(['enableSession', false])]
    #[TestWith(['enableAutoLogin', true])]
    #[TestWith(['identityClass', 'app\\models\\User'])]
    public function testThrowInvalidConfigExceptionForAnIncompatibleUserComponent(
        string $property,
        mixed $value,
    ): void {
        $app = $this->application();

        Yii::configure($app->getUser(), [$property => $value]);

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage(
            'Configure the account Identity and session-only Yii User component.',
        );

        $app->runAction('account/login');
    }

    /**
     * Checks that every non-standard CSRF setting of the request stops the action.
     *
     * @param string $property Request property that the host changed.
     * @param mixed $value Incompatible value of the property.
     */
    #[TestWith(['enableCsrfValidation', false])]
    #[TestWith(['validateCsrfHeaderOnly', true])]
    #[TestWith(['csrfTokenSafeMethods', ['GET', 'HEAD', 'OPTIONS', 'POST']])]
    public function testThrowInvalidConfigExceptionForNonStandardRequestCsrfSettings(
        string $property,
        mixed $value,
    ): void {
        $app = $this->application();

        $request = $app->getRequest();

        Yii::configure($request, [$property => $value]);

        // Header-only validation lets a request reach the action only when it carries the header.
        $request->getHeaders()->set('X-CSRF-Token', 'present');

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage(
            'Configure standard Yii CSRF token validation for account POST requests.',
        );

        $app->runAction('account/login');
    }

    public function testThrowInvalidConfigExceptionWhenActionIsHostedOutsideTheAccountController(): void
    {
        $app = $this->application();
        $action = new LoginAction('login', new Controller('site', $app));

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('Host account actions in the AccountController of an AccountsModule.');

        $action->runWithParams([]);
    }

    public function testThrowInvalidConfigExceptionWhenActionRunsOutsideAWebApplication(): void
    {
        new ConsoleApplication(['id' => 'account-console-test', 'basePath' => dirname(__DIR__)]);

        $action = new LoginAction('login', new AccountController('account', new AccountsModule('account')));

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('Account actions require a Yii web application.');

        $action->runWithParams([]);
    }

    public function testThrowInvalidConfigExceptionWhenControllerCsrfValidationIsDisabled(): void
    {
        $app = $this->application();

        Yii::$container->set(AccountController::class, ['enableCsrfValidation' => false]);

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage(
            'Configure standard Yii CSRF token validation for account POST requests.',
        );

        $app->runAction('account/login');
    }

    /**
     * Checks that unknown action IDs and internal controller segments end in Yii's standard routing failure.
     *
     * @param string $route Application route that names no account action.
     */
    #[TestWith(['account/unknown'])]
    #[TestWith(['account/account/login'])]
    #[TestWith(['account/login/extra'])]
    public function testThrowInvalidRouteExceptionForUnknownAccountRoute(string $route): void
    {
        $app = $this->application();

        $this->expectException(InvalidRouteException::class);

        $app->runAction($route);
    }

    /**
     * Checks the HTTP method allow-list of the account controller.
     *
     * @param string $route Account route requested with the given method.
     * @param string $method Request method that the route does not accept.
     * @param string $allowed Expected value of the 'Allow' response header.
     */
    #[DataProviderExternal(AccountLoginProvider::class, 'unsupportedMethods')]
    public function testThrowMethodNotAllowedHttpExceptionForUnsupportedMethod(
        string $route,
        string $method,
        string $allowed,
    ): void {
        $app = $this->application();
        $_SERVER['REQUEST_METHOD'] = $method;

        try {
            $this->expectException(MethodNotAllowedHttpException::class);

            $app->runAction($route);
        } finally {
            self::assertSame(
                $allowed,
                $app->getResponse()->getHeaders()->get('Allow'),
                'Allow header mismatch.',
            );
        }
    }

    /**
     * Checks that confirmation routes remain unavailable without a delivery service.
     *
     * @param string $route Local confirmation action requested by the guest.
     */
    #[TestWith(['confirm'])]
    #[TestWith(['resend'])]
    public function testThrowNotFoundWhenConfirmationIsDisabled(string $route): void
    {
        $app = $this->application('members', true);

        $this->expectException(NotFoundHttpException::class);

        $app->runAction("members/$route");
    }

    protected function setUp(): void
    {
        defined('YII_ENABLE_ERROR_HANDLER') || define('YII_ENABLE_ERROR_HANDLER', false);

        parent::setUp();

        $this->assetsPath = sys_get_temp_dir() . '/yii-user-views-' . bin2hex(random_bytes(12));

        FileHelper::createDirectory($this->assetsPath, 0o700);
    }

    protected function tearDown(): void
    {
        try {
            if (Yii::$app instanceof Application) {
                Yii::$app->getSession()->close();
            }

            if (isset($this->assetsPath)) {
                FileHelper::removeDirectory($this->assetsPath);
            }
        } finally {
            parent::tearDown();
        }
    }

    /**
     * Mounts the account module in a fresh web application with the requested host options.
     *
     * @param string $mount Module ID to resolve through the Yii router.
     * @param bool $enableRegistration Whether the application accepts public sign-ups.
     * @param ConfirmationDelivery|null $confirmationDelivery Test adapter, or `null` to omit confirmation.
     */
    private function application(
        string $mount = 'account',
        bool $enableRegistration = false,
        ConfirmationDelivery|null $confirmationDelivery = null,
    ): Application {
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
                        'confirmationDelivery' => $confirmationDelivery,
                        'confirmationUrl' => $confirmationDelivery === null
                            ? null
                            : "https://accounts.example.test/$mount/confirm",
                        'loginAdmission' => new class implements LoginAdmission {
                            /**
                             * Keeps this fixture unauthenticated while it checks the form.
                             *
                             * @param AccountIdentity $identity Account considered for admission.
                             *
                             * @return LoginDecision The denied admission outcome.
                             */
                            public function decide(AccountIdentity $identity): LoginDecision
                            {
                                return LoginDecision::DENY;
                            }
                        },
                    ],
                ],
                'components' => [
                    'assetManager' => [
                        'basePath' => $this->assetsPath,
                        'baseUrl' => '/test-assets',
                    ],
                    'db' => $this->db,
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
                    'user' => [
                        'identityClass' => AccountIdentity::class,
                        'enableAutoLogin' => false,
                    ],
                ],
            ],
        );
    }

    /**
     * Parses the rendered page for structural and accessibility assertions.
     *
     * @param string $markup HTML returned by the action.
     */
    private static function document(string $markup): DOMXPath
    {
        $document = new DOMDocument();

        self::assertNotSame(
            '',
            $markup,
            'The rendered account page must not be empty.',
        );
        self::assertTrue(
            $document->loadHTML($markup, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING),
            'The rendered account page must be parseable as HTML.',
        );

        return new DOMXPath($document);
    }

    /**
     * Runs a route that must render a page instead of returning a response.
     *
     * @param Application $app Application that mounts the account module.
     * @param string $route Application route to run.
     *
     * @return string Page markup from the mounted action.
     */
    private static function render(Application $app, string $route): string
    {
        $markup = $app->runAction($route);

        self::assertIsString(
            $markup,
            'The route must render a page.',
        );

        return $markup;
    }
}
