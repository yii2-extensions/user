<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\support;

use SensitiveParameter;
use yii\helpers\FileHelper;
use yii\web\{Application, Request, Response};
use yii2\extensions\user\AccountsModule;
use yii2\extensions\user\session\{AccountIdentity, LoginAdmission, LoginDecision};

use function defined;
use function http_build_query;

/**
 * Dispatches real Yii account routes against the migrated schema under a non-default module ID.
 */
abstract class WebTestCase extends DatabaseTestCase implements LoginAdmission
{
    protected Application $app;
    protected LoginDecision $decision = LoginDecision::COMPLETE;
    protected Mailbox $mail;
    protected AccountsModule $module;

    /**
     * @var array<string, mixed> Request component configuration shared by every simulated client.
     */
    private array $request;
    private string $runtime;

    /**
     * Returns the host policy selected by the current test.
     *
     * @param AccountIdentity $identity Password-verified account supplied to the host policy.
     */
    final public function decide(AccountIdentity $identity): LoginDecision
    {
        return $this->decision;
    }

    /**
     * Dispatches a request using Yii's router, filters, CSRF handling and current session.
     *
     * @param string $route Local action ID.
     * @param array<string, mixed>|null $body Form fields, or `null` for GET.
     * @param array<string, mixed> $query Query parameters in the request URL.
     * @param bool $csrf Whether to submit the session's CSRF token.
     *
     * @return Response|string Redirect response or page markup from the mounted action.
     */
    final protected function dispatch(
        string $route,
        #[SensitiveParameter]
        array|null $body = null,
        #[SensitiveParameter]
        array $query = [],
        bool $csrf = true,
    ): Response|string {
        $this
            ->app
            ->getResponse()
            ->clear();

        $request = $this
            ->app
            ->getRequest();

        $_SERVER['REQUEST_METHOD'] = $body === null ? 'GET' : 'POST';

        $request->setQueryParams($query);
        $request->setUrl("/people/{$route}" . ($query === [] ? '' : '?' . http_build_query($query)));

        if ($body !== null && $csrf) {
            $body[$request->csrfParam] = $request->getCsrfToken();
        }

        $request->setBodyParams($body ?? []);

        $result = $this
            ->app
            ->runAction("people/{$route}");

        if (!is_string($result) && !$result instanceof Response) {
            self::fail('The mounted action must return a page or a response.');
        }

        return $result;
    }

    /**
     * Checks a redirect without including response content in an assertion failure.
     *
     * @param Response|string $result Actual action response or rendered page.
     * @param string $route Expected redirection target in the test application.
     */
    final protected function expectRoute(#[SensitiveParameter] Response|string $result, string $route): void
    {
        self::assertInstanceOf(
            Response::class,
            $result,
            'The form must redirect after success.',
        );
        self::assertSame(
            303,
            $result->getStatusCode(),
            'Follow-up requests must use GET.',
        );
        $location = $result->getHeaders()->get('Location');

        self::assertIsString(
            $location,
            'The redirect must name its target.',
        );
        self::assertSame(
            '/people/' . $route,
            parse_url($location, PHP_URL_PATH),
            'The redirect must stay on the intended module route.',
        );
    }

    /**
     * Dispatches a request that must render a page instead of redirecting.
     *
     * @param string $route Local action ID.
     * @param array<string, mixed>|null $body Form fields, or `null` for GET.
     * @param array<string, mixed> $query Query parameters in the request URL.
     * @param bool $csrf Whether to submit the session's CSRF token.
     *
     * @return string Page markup from the mounted action.
     */
    final protected function page(
        string $route,
        #[SensitiveParameter]
        array|null $body = null,
        #[SensitiveParameter]
        array $query = [],
        bool $csrf = true,
    ): string {
        $result = $this->dispatch($route, $body, $query, $csrf);

        self::assertIsString(
            $result,
            'The mounted action must render a page.',
        );

        return $result;
    }

    /**
     * Mounts the module with a private session, asset directory and synthetic mail transport.
     */
    protected function setUp(): void
    {
        defined('YII_ENABLE_ERROR_HANDLER') || define('YII_ENABLE_ERROR_HANDLER', false);

        parent::setUp();

        $this->runtime = sys_get_temp_dir() . '/user-' . bin2hex(random_bytes(12));

        FileHelper::createDirectory($this->runtime, 0o700);

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        $this->mail = new Mailbox();

        $this->request = [
            'class' => Request::class,
            'cookieValidationKey' => bin2hex(random_bytes(32)),
            'enableCsrfCookie' => false,
            'scriptFile' => __FILE__,
            'scriptUrl' => '/index.php',
            'hostInfo' => 'https://accounts.example.test',
        ];

        $this->app = new Application(
            [
                'id' => 'web-test',
                'basePath' => dirname(__DIR__),
                'runtimePath' => $this->runtime,
                'vendorPath' => dirname(__DIR__, 2) . '/vendor',
                'sourceLanguage' => 'en-GB',
                'language' => 'en-GB',
                'modules' => [
                    'people' => [
                        'class' => AccountsModule::class,
                        'confirmationDelivery' => $this->mail,
                        'confirmationUrl' => 'https://accounts.example.test/people/confirm',
                        'emailChange' => $this->mail->sender('verify-email'),
                        'enableProfile' => true,
                        'enableRegistration' => true,
                        'loginAdmission' => $this,
                        'passwordReset' => $this->mail->sender('reset'),
                        'signedInRoute' => '/people/security',
                    ],
                ],
                'components' => [
                    'assetManager' => [
                        'basePath' => $this->runtime,
                        'baseUrl' => '/assets',
                    ],
                    'db' => $this->db,
                    'session' => ['savePath' => $this->runtime],
                    'request' => $this->request,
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

        $module = $this
            ->app
            ->getModule('people');

        self::assertInstanceOf(
            AccountsModule::class,
            $module,
            'The test application must mount the accounts module.',
        );

        $this->module = $module;
    }

    /**
     * Replaces the request component so that the next dispatch comes from another client address.
     *
     * Yii caches the client IP in the request component, so the address cannot change on the same instance. The
     * session, and with it the CSRF token, is preserved.
     *
     * @param string $address Remote IP address of the simulated client.
     */
    final protected function switchClient(string $address): void
    {
        $_SERVER['REMOTE_ADDR'] = $address;

        $this
            ->app
            ->set('request', $this->request);
    }

    /**
     * Closes the session and removes only this test's files and tables.
     */
    protected function tearDown(): void
    {
        try {
            if (isset($this->app)) {
                $this->app->getSession()->close();
            }

            if (isset($this->runtime)) {
                FileHelper::removeDirectory($this->runtime);
            }
        } finally {
            parent::tearDown();
        }
    }
}
