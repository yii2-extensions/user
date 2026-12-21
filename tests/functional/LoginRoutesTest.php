<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\functional;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\{Group, PreserveGlobalState, RunTestsInSeparateProcesses, TestWith};
use Yii;
use yii\base\InvalidConfigException;
use yii\helpers\FileHelper;
use yii\web\{ConflictHttpException, TooManyRequestsHttpException};
use yii2\extensions\user\factor\AccountFactors;
use yii2\extensions\user\session\action\LoginAction;
use yii2\extensions\user\session\LoginDecision;
use yii2\extensions\user\storage\Row;
use yii2\extensions\user\tests\support\{FactorClock, WebTestCase};

use function hash;
use function time;

/**
 * Functional tests for {@see LoginAction} and the request limit shared by the account actions.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class LoginRoutesTest extends WebTestCase
{
    private const array LOGIN = ['username' => 'member', 'password' => self::PASSWORD];

    public function testChargeEachSubmissionToTheWindowOfItsRouteAndClient(): void
    {
        $before = time();

        $this->page('login', ['username' => '', 'password' => '']);

        $after = time();

        self::assertSame(
            1,
            (int) $this->rows('account_attempt')->count('*', $this->db),
            'One submission must charge exactly one counter.',
        );

        $counter = $this
            ->rows('account_attempt')
            ->one($this->db);

        self::assertIsArray(
            $counter,
            'The charged counter must be readable.',
        );
        self::assertSame(
            hash('sha256', 'yii-user:browser:login:127.0.0.1'),
            Row::string($counter, 'bucket'),
            'The counter must be keyed by the browser scope, the route and the client address.',
        );
        self::assertSame(
            1,
            Row::int($counter, 'attempts'),
            'The first submission must count once.',
        );

        $expires = Row::int($counter, 'expires_at');

        self::assertGreaterThanOrEqual(
            $before + 60,
            $expires,
            'The window must last at least 60 seconds.',
        );
        self::assertLessThanOrEqual(
            $after + 60,
            $expires,
            'The window must last at most 60 seconds.',
        );
    }

    public function testClearAPendingChallengeWhenTheGuestReturnsToTheForm(): void
    {
        $this->enroll();

        $this->expectRoute(
            $this->dispatch('login', self::LOGIN),
            'challenge',
        );

        $session = $this
            ->app
            ->getSession();

        self::assertTrue(
            $session->has('yii2-user.factor:people'),
            'A verified password must leave a pending challenge.',
        );

        $this->page('login');

        self::assertFalse(
            $session->has('yii2-user.factor:people'),
            'Returning to the form must discard the pending challenge.',
        );

        $this->expectRoute(
            $this->dispatch('challenge'),
            'login',
        );
    }

    public function testDenyAnEnrolledAccountWithoutStartingAChallenge(): void
    {
        $this->enroll();

        $this->decision = LoginDecision::DENY;

        $markup = $this->page('login', self::LOGIN);

        self::assertStringContainsString(
            'Unable to sign in with those credentials.',
            $markup,
            'A denied account must see the generic failure.',
        );
        self::assertSame(
            422,
            $this->app->getResponse()->getStatusCode(),
            'A denied account must receive a validation failure.',
        );
        self::assertFalse(
            $this->app->getSession()->has('yii2-user.factor:people'),
            'A denied account must not reach the second factor.',
        );
        self::assertTrue(
            $this->app->getUser()->getIsGuest(),
            'A denied account must stay signed out.',
        );
    }

    public function testRedirectAnAjaxSignInWithAStandardLocation(): void
    {
        $this->member();

        $this
            ->app
            ->getRequest()
            ->getHeaders()
            ->set('X-Requested-With', 'XMLHttpRequest');

        $this->expectRoute(
            $this->dispatch('login', self::LOGIN),
            'security',
        );
        $this->expectRoute(
            $this->dispatch('login'),
            'security',
        );
        $this->expectRoute(
            $this->dispatch('logout', []),
            'login',
        );
    }

    public function testRedirectASignedInVisitorToTheSignedInRoute(): void
    {
        $this
            ->app
            ->getUser()
            ->switchIdentity($this->member());

        $this->expectRoute(
            $this->dispatch('login'),
            'security',
        );

        self::assertFalse(
            $this->app->getUser()->getIsGuest(),
            'Opening the form must keep the visitor signed in.',
        );
    }

    public function testRefuseAnUnenrolledAccountWhenTheHostRequiresASecondFactor(): void
    {
        $this->member();

        $this->decision = LoginDecision::REQUIRES_SECOND_FACTOR;

        $this->page('login', self::LOGIN);

        self::assertSame(
            422,
            $this->app->getResponse()->getStatusCode(),
            'A missing enrollment must fail like wrong credentials.',
        );
        self::assertTrue(
            $this->app->getUser()->getIsGuest(),
            'A password alone must not satisfy a required second factor.',
        );
    }

    public function testRenderAHostLoginViewInsideTheHostLayout(): void
    {
        $directory = sys_get_temp_dir() . '/user-host-login-' . bin2hex(random_bytes(12));

        FileHelper::createDirectory($directory, 0o700);

        try {
            file_put_contents(
                $directory . '/login.php',
                '<form id="host-login" action="<?= yii\helpers\Html::encode($actionUrl) ?>"></form>',
            );
            file_put_contents(
                $directory . '/layout.php',
                '<main id="host-layout" data-title="<?= yii\helpers\Html::encode($title) ?>"><?= $content ?></main>',
            );

            Yii::setAlias('@hostLogin', $directory);

            $this->module->loginView = '@hostLogin/login.php';
            $this->module->viewLayout = '@hostLogin/layout.php';

            $page = self::document($this->page('login'));
        } finally {
            FileHelper::removeDirectory($directory);
        }

        self::assertSame(
            '/people/login',
            $page->evaluate('string(//main[@id="host-layout"]/form[@id="host-login"]/@action)'),
            'The host view must render inside the host layout with the form route.',
        );
        self::assertSame(
            'Sign in',
            $page->evaluate('string(//main/@data-title)'),
            'The host layout must receive the page title.',
        );
        self::assertSame(
            0.0,
            $page->evaluate('count(//*[@class="ua-folio"] | //input)'),
            'Packaged markup must not render.',
        );
    }

    public function testRenderTheFormWithoutAnAlertAndOnlyTheEnabledLinks(): void
    {
        $page = self::document($this->page('login'));

        self::assertSame(
            200,
            $this->app->getResponse()->getStatusCode(),
            'Opening the form must succeed.',
        );
        self::assertSame(
            0.0,
            $page->evaluate('count(//*[@role="alert"])'),
            'A form that was not submitted must not announce a failure.',
        );
        self::assertSame(
            '/people/login',
            $page->evaluate('string(//form[@method="post"]/@action)'),
            'The form must post to its own route.',
        );
        self::assertSame(
            1.0,
            $page->evaluate('count(//a[@href="/people/register"]) * count(//a[@href="/people/recover"])'),
            'Enabled registration and recovery must each be linked once.',
        );

        $this->module->enableRegistration = false;
        $this->module->passwordReset = null;

        self::assertSame(
            0.0,
            self::document($this->page('login'))->evaluate('count(//a[contains(@href, "/people/")])'),
            'Disabled registration and recovery must not be linked.',
        );
    }

    public function testRenderTheGenericAlertForAWrongPassword(): void
    {
        $this->member();

        $page = self::document($this->page('login', ['username' => 'member', 'password' => self::PASSWORD . 'x']));

        self::assertSame(
            422,
            $this->app->getResponse()->getStatusCode(),
            'A wrong password must report a validation failure.',
        );
        $alert = $page->evaluate('string(//*[@role="alert"])');

        self::assertIsString(
            $alert,
            'The alert must be text.',
        );
        self::assertStringContainsString(
            'Unable to sign in with those credentials.',
            $alert,
            'A wrong password must announce the generic failure.',
        );
        self::assertTrue(
            $this->app->getUser()->getIsGuest(),
            'A wrong password must leave the visitor signed out.',
        );
    }

    public function testThrowConflictHttpExceptionWhenASignedInVisitorSubmitsTheForm(): void
    {
        $this
            ->app
            ->getUser()
            ->switchIdentity($this->member());

        $this->expectException(ConflictHttpException::class);
        $this->expectExceptionMessage('Sign out before signing in with another account.');

        $this->dispatch('login', self::LOGIN);
    }

    /**
     * Checks that only a local path of plain segments is accepted as the landing route.
     *
     * @param string $route Landing route configured by the host.
     */
    #[TestWith([''])]
    #[TestWith(['/'])]
    #[TestWith(['site/index'])]
    #[TestWith(['//evil.example.test'])]
    #[TestWith(['/site//index'])]
    #[TestWith(['/site/index/'])]
    #[TestWith(['https://evil.example.test/site'])]
    #[TestWith(['/site/index?next=1'])]
    #[TestWith(["/site/index\n"])]
    #[TestWith(['x/site/index'])]
    #[TestWith(['/site/index.php'])]
    public function testThrowInvalidConfigExceptionForANonLocalSignedInRoute(string $route): void
    {
        $this->module->signedInRoute = $route;

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('Configure an account login admission policy and a local signed-in route.');

        $this->dispatch('login');
    }

    public function testThrowInvalidConfigExceptionWhenNoAdmissionPolicyIsConfigured(): void
    {
        $this->module->loginAdmission = null;

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('Configure an account login admission policy and a local signed-in route.');

        $this->dispatch('login');
    }

    public function testThrowTooManyRequestsHttpExceptionAfterThirtySubmissionsFromOneClient(): void
    {
        for ($attempt = 1; $attempt <= 30; ++$attempt) {
            $this->page('login', ['username' => '', 'password' => '']);
        }

        self::assertSame(
            422,
            $this->app->getResponse()->getStatusCode(),
            'The thirtieth submission must still be evaluated.',
        );

        $this->switchClient('127.0.0.2');
        $this->page('login', ['username' => '', 'password' => '']);

        self::assertSame(
            422,
            $this->app->getResponse()->getStatusCode(),
            'Another client must keep its own window.',
        );

        $this->switchClient('127.0.0.1');

        self::assertStringContainsString(
            'name="username"',
            $this->page('login'),
            'Opening the form must not be limited.',
        );

        $this->expectException(TooManyRequestsHttpException::class);
        $this->expectExceptionMessage('Please wait before trying again.');

        $this->dispatch('login', ['username' => '', 'password' => '']);
    }

    public function testUseANestedLocalSignedInRoute(): void
    {
        $this->member();

        $this->module->signedInRoute = '/people/Account_area/security-2';

        $this->expectRoute(
            $this->dispatch('login', self::LOGIN),
            'Account_area/security-2',
        );
    }

    /**
     * Parses a rendered page for assertions on decoded text and attribute values.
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
     * Registers the fixture member and activates an authenticator for it, leaving the visitor signed out.
     */
    private function enroll(): void
    {
        $clock = new FactorClock();
        $device = $clock->device();
        $owner = $this->member();

        $this->module->authenticator = $device;

        $service = new AccountFactors($this->db, $device);
        $ticket = $service->begin($owner, self::PASSWORD);

        self::assertNotNull(
            $ticket,
            'The setup ticket must be issued.',
        );

        $setup = $service->provisioning($owner, $ticket);

        self::assertNotNull(
            $setup,
            'The setup key must be available.',
        );
        self::assertIsArray(
            $service->activate($owner, $ticket, $clock->code($setup['secret'])),
            'The test authenticator must be active.',
        );
    }
}
