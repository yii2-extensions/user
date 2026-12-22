<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\functional;

use PHPUnit\Framework\Attributes\{Group, PreserveGlobalState, RunTestsInSeparateProcesses, TestWith};
use yii\base\InvalidConfigException;
use yii\db\Expression;
use yii\web\{ForbiddenHttpException, NotFoundHttpException, Response, TooManyRequestsHttpException};
use yii2\extensions\user\AccountsModule;
use yii2\extensions\user\tests\support\{PageMarkup, WebTestCase};

/**
 * Functional tests for the registration, confirmation and resend routes of {@see AccountsModule}.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RegistrationRoutesTest extends WebTestCase
{
    private const array REGISTRATION = [
        'username' => 'test_person',
        'email' => 'person@example.test',
        'password' => self::PASSWORD,
    ];

    public function testConfirmThePendingAccountOnlyOnPost(): void
    {
        $this->expectRoute(
            $this->dispatch('register', self::REGISTRATION),
            'register',
        );

        $link = ['token' => $this->mail->message()['token']];

        $opened = PageMarkup::document($this->page('confirm', query: $link));

        self::assertSame(
            200,
            $this->app->getResponse()->getStatusCode(),
            'A well-formed link must open normally.',
        );
        self::assertSame(
            'no-referrer',
            $this->app->getResponse()->getHeaders()->get('Referrer-Policy'),
            'The page that holds the token must suppress the referrer.',
        );
        self::assertSame(
            '/people/confirm',
            $opened->evaluate('string(//form[@method="post"]/@action)'),
            'The form must post to the confirmation route without the token.',
        );
        self::assertSame(
            $link['token'],
            $opened->evaluate('string(//form/input[@type="hidden" and @name="token"]/@value)'),
            'The form must carry the token in its body.',
        );
        self::assertSame(
            0.0,
            $opened->evaluate('count(//*[@role="status"] | //*[@role="alert"])'),
            'Opening the link must not announce a result.',
        );
        self::assertSame(
            0,
            $this->confirmedAccounts(),
            'Opening the link must leave the account pending.',
        );

        $result = $this->dispatch('confirm', $link);

        $this->expectRoute($result, 'confirm');

        self::assertInstanceOf(
            Response::class,
            $result,
            'A confirmed link must redirect.',
        );
        self::assertStringEndsWith(
            '/people/confirm',
            (string) $result->getHeaders()->get('Location'),
            'The redirect must drop the token.',
        );
        self::assertSame(
            1,
            $this->confirmedAccounts(),
            'The submitted link must confirm the account.',
        );
        self::assertTrue(
            $this->app->getUser()->getIsGuest(),
            'Confirmation must leave the visitor signed out.',
        );

        $receipt = PageMarkup::document($this->page('confirm'));

        self::assertSame(
            200,
            $this->app->getResponse()->getStatusCode(),
            'The receipt must be an ordinary page.',
        );
        self::assertSame(
            'Your email address is confirmed.',
            $receipt->evaluate('normalize-space(//*[@role="status"])'),
            'The clean URL must show the receipt after the redirect.',
        );
        self::assertSame(
            '/people/login',
            $receipt->evaluate('string(//a[@class="ua-switch"]/@href)'),
            'The receipt must link to the sign-in form.',
        );
        self::assertSame(
            0.0,
            $receipt->evaluate('count(//form | //*[@role="alert"])'),
            'The receipt must not offer the form or an error.',
        );

        $later = PageMarkup::document($this->page('confirm'));

        self::assertSame(
            0.0,
            $later->evaluate('count(//*[@role="status"])'),
            'The receipt must be shown once.',
        );
        self::assertSame(
            '/people/resend',
            $later->evaluate('string(//p/a/@href)'),
            'The clean URL must offer a fresh link.',
        );
    }

    public function testOmitTheResendLinkWhenConfirmationIsDisabled(): void
    {
        $this->module->confirmationDelivery = null;
        $this->module->confirmationUrl = null;

        self::assertNull(
            $this->module->createConfirmation($this->app),
            "A module without confirmation settings must yield 'null'.",
        );

        $this->expectRoute(
            $this->dispatch('register', self::REGISTRATION),
            'register',
        );

        $receipt = PageMarkup::document($this->page('register'));

        self::assertNotSame(
            '',
            $receipt->evaluate('normalize-space(//*[@role="status"])'),
            'The receipt must be shown without confirmation.',
        );
        self::assertSame(
            0.0,
            $receipt->evaluate('count(//a[contains(@href, "resend")])'),
            'The receipt must not link to a disabled route.',
        );
        self::assertSame(
            [],
            $this->mail->messages,
            'No confirmation link may be sent.',
        );
    }

    public function testRedirectEveryAcceptedRegistrationToTheSameSingleUseReceipt(): void
    {
        $form = PageMarkup::document($this->page('register'));

        self::assertSame(
            200,
            $this->app->getResponse()->getStatusCode(),
            'The empty form must be an ordinary page.',
        );
        self::assertSame(
            '/people/register',
            $form->evaluate('string(//form[@method="post"]/@action)'),
            'The form must post to the registration route.',
        );
        self::assertSame(
            '/people/login',
            $form->evaluate('string(//a[@class="ua-switch"]/@href)'),
            'The form must link to the sign-in form.',
        );
        self::assertSame(
            0.0,
            $form->evaluate('count(//*[@role="status"] | //*[@role="alert"])'),
            'The first visit must not announce a result.',
        );

        $this->expectRoute(
            $this->dispatch('register', self::REGISTRATION),
            'register',
        );

        self::assertTrue(
            $this->app->getUser()->getIsGuest(),
            'Registration must not sign the visitor in.',
        );
        self::assertSame(
            1,
            (int) $this->rows('account')->where(['confirmed_at' => 0])->count('*', $this->db),
            'The submission must store one pending account.',
        );
        self::assertSame(
            'person@example.test',
            $this->mail->message()['email'],
            'The new account must receive its confirmation link.',
        );

        $created = $this->page('register');

        self::assertSame(
            200,
            $this->app->getResponse()->getStatusCode(),
            'The receipt must be an ordinary page.',
        );

        $receipt = PageMarkup::document($created);

        self::assertSame(
            'Registration received. Sign-in is unavailable until the account is confirmed.',
            $receipt->evaluate('normalize-space(//*[@role="status"])'),
            'The redirect must land on the neutral receipt.',
        );
        self::assertSame(
            '/people/resend',
            $receipt->evaluate('string(//p/a[@class="ua-switch"]/@href)'),
            'The receipt must offer another confirmation email.',
        );
        self::assertSame(
            0.0,
            $receipt->evaluate('count(//*[@role="alert"])'),
            'The receipt must not announce an error.',
        );
        self::assertSame(
            0.0,
            PageMarkup::document($this->page('register'))->evaluate('count(//*[@role="status"])'),
            'The receipt must be shown once.',
        );

        $this->expectRoute(
            $this->dispatch('register', [...self::REGISTRATION, 'email' => 'different@example.test']),
            'register',
        );

        self::assertSame(
            $created,
            $this->page('register'),
            'A taken username must produce the same receipt page.',
        );
        self::assertSame(
            1,
            (int) $this->rows('account')->count('*', $this->db),
            'A duplicate must not store another account.',
        );
        self::assertCount(
            1,
            $this->mail->messages,
            'A duplicate must not send another link.',
        );
    }

    public function testRejectInvalidRegistrationWithStatus422(): void
    {
        $markup = $this->page('register', [...self::REGISTRATION, 'password' => 'short phrase']);

        self::assertSame(
            422,
            $this->app->getResponse()->getStatusCode(),
            'An invalid submission must not report success.',
        );

        $page = PageMarkup::document($markup);

        self::assertSame(
            1.0,
            $page->evaluate('count(//*[@role="alert"])'),
            'The page must announce the rejected submission.',
        );
        self::assertSame(
            0.0,
            $page->evaluate('count(//*[@role="status"])'),
            'A rejected submission must not show the receipt.',
        );
        self::assertSame(
            '/people/register',
            $page->evaluate('string(//form[@method="post"]/@action)'),
            'The form must remain available.',
        );
        self::assertSame(
            '',
            $page->evaluate('string(//input[@name="password"]/@value)'),
            'The password must not be echoed.',
        );
        self::assertSame(
            0,
            (int) $this->rows('identity')->count('*', $this->db),
            'A rejected submission must store nothing.',
        );
        self::assertSame(
            0.0,
            PageMarkup::document($this->page('register'))->evaluate('count(//*[@role="status"] | //*[@role="alert"])'),
            'The next visit must show a clean form.',
        );
    }

    public function testRejectUnknownOrMalformedConfirmationWithStatus422(): void
    {
        $this->expectRoute(
            $this->dispatch('register', self::REGISTRATION),
            'register',
        );

        foreach ([str_repeat('a', 64), 'incomplete', null] as $token) {
            $page = PageMarkup::document($this->page('confirm', ['token' => $token]));

            self::assertSame(
                422,
                $this->app->getResponse()->getStatusCode(),
                'A refused submission must not report success.',
            );
            self::assertSame(
                '/people/resend',
                $page->evaluate('string(//*[@role="alert"]/a/@href)'),
                'The error must offer a fresh link.',
            );
            self::assertSame(
                0.0,
                $page->evaluate('count(//*[@role="status"] | //form)'),
                'A refused submission must not show the receipt or the form.',
            );
        }

        PageMarkup::document($this->page('confirm', query: ['token' => 'incomplete']));

        self::assertSame(
            422,
            $this->app->getResponse()->getStatusCode(),
            'A malformed link must not open the form.',
        );
        self::assertSame(
            0,
            $this->confirmedAccounts(),
            'The account must remain pending.',
        );
    }

    public function testRenderHostViewsForTheGuestRoutes(): void
    {
        $directory = $this->app->getRuntimePath();

        foreach (['register', 'confirm', 'resend'] as $route) {
            file_put_contents(
                "{$directory}/host-{$route}.php",
                "<p id=\"host-{$route}\"><?= yii\\helpers\\Html::encode(\$actionUrl) ?></p>",
            );
        }

        $this->module->registrationView = "{$directory}/host-register.php";
        $this->module->confirmationView = "{$directory}/host-confirm.php";
        $this->module->resendView = "{$directory}/host-resend.php";

        foreach (['register', 'confirm', 'resend'] as $route) {
            $page = PageMarkup::document($this->page($route));

            self::assertSame(
                "/people/{$route}",
                $page->evaluate("string(//p[@id=\"host-{$route}\"])"),
                'The host view must render with the action URL of its route.',
            );
            self::assertSame(
                0.0,
                $page->evaluate('count(//form)'),
                'The packaged view must not render.',
            );
        }
    }

    public function testResendRotatesTheLinkAndShowsTheSameReceiptForAnyAddress(): void
    {
        $this->expectRoute(
            $this->dispatch('register', self::REGISTRATION),
            'register',
        );

        $form = PageMarkup::document($this->page('resend'));

        self::assertSame(
            '/people/resend',
            $form->evaluate('string(//form[@method="post"]/@action)'),
            'The form must post to the resend route.',
        );
        self::assertSame(
            '/people/login',
            $form->evaluate('string(//a[@class="ua-switch"]/@href)'),
            'The form must link to the sign-in form.',
        );
        self::assertSame(
            0.0,
            $form->evaluate('count(//*[@role="status"])'),
            'The first visit must not show a receipt.',
        );

        $this
            ->db
            ->createCommand()
            ->update('{{%account_confirmation}}', ['issued_at' => new Expression('[[issued_at]] - 61')])
            ->execute();

        $this->expectRoute(
            $this->dispatch('resend', ['email' => 'person@example.test']),
            'resend',
        );

        self::assertCount(
            2,
            $this->mail->messages,
            'The pending account must receive a replacement link.',
        );

        $pending = $this->page('resend');

        self::assertSame(
            200,
            $this->app->getResponse()->getStatusCode(),
            'The receipt must be an ordinary page.',
        );
        self::assertSame(
            'If your account is awaiting confirmation, check your inbox for a confirmation link.',
            PageMarkup::document($pending)->evaluate('normalize-space(//*[@role="status"])'),
            'The redirect must land on the neutral receipt.',
        );
        self::assertSame(
            0.0,
            PageMarkup::document($this->page('resend'))->evaluate('count(//*[@role="status"])'),
            'The receipt must be shown once.',
        );

        $this->expectRoute(
            $this->dispatch('resend', ['email' => 'unknown@example.test']),
            'resend',
        );

        self::assertSame(
            $pending,
            $this->page('resend'),
            'An unknown address must produce the same receipt page.',
        );
        self::assertCount(
            2,
            $this->mail->messages,
            'An unknown address must not receive a link.',
        );
    }

    public function testResolveModuleRoutesWithSurroundingSlashes(): void
    {
        self::assertSame(
            ['confirm', 'login', 'login'],
            [
                $this->module->createController('/confirm/')[1],
                $this->module->createController('/')[1],
                $this->module->createController('')[1],
            ],
            'Slashes must be trimmed and an empty route must select the default action.',
        );
    }

    #[TestWith(['confirm'])]
    #[TestWith(['resend'])]
    #[TestWith(['register'])]
    public function testThrowForbiddenHttpExceptionForSignedInVisitor(string $route): void
    {
        $this
            ->app
            ->getUser()
            ->switchIdentity($this->member());

        $this->expectException(ForbiddenHttpException::class);

        $this->dispatch($route);
    }

    #[TestWith(['confirmationDelivery'])]
    #[TestWith(['confirmationUrl'])]
    public function testThrowInvalidConfigExceptionWhenConfirmationIsHalfConfigured(string $missing): void
    {
        if ($missing === 'confirmationDelivery') {
            $this->module->confirmationDelivery = null;
        } else {
            $this->module->confirmationUrl = null;
        }

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage(
            'Configure both confirmationDelivery and confirmationUrl.',
        );

        $this
            ->module
            ->createConfirmation($this->app);
    }

    public function testThrowNotFoundHttpExceptionWhenRegistrationIsDisabled(): void
    {
        $this->module->enableRegistration = false;

        $this->expectException(NotFoundHttpException::class);

        $this->dispatch('register');
    }

    /**
     * @param array<string, string> $refused Submission that the route refuses without hashing a password.
     */
    #[TestWith(['register', ['username' => 'no']])]
    #[TestWith(['confirm', ['token' => 'incomplete']])]
    #[TestWith(['resend', ['email' => 'person.example.test']])]
    public function testThrowTooManyRequestsHttpExceptionWhenTheRouteLimitIsExhausted(
        string $route,
        array $refused,
    ): void {
        for ($attempt = 1; $attempt <= 30; ++$attempt) {
            $this->dispatch($route, $refused);
        }

        self::assertNotSame(
            429,
            $this->app->getResponse()->getStatusCode(),
            'The thirtieth submission must still be served.',
        );

        $this->expectException(TooManyRequestsHttpException::class);

        $this->dispatch($route, $refused);
    }

    /**
     * Counts the accounts whose address has been confirmed.
     */
    private function confirmedAccounts(): int
    {
        return (int) $this
            ->rows('account')
            ->where(['>', 'confirmed_at', 0])
            ->count('*', $this->db);
    }
}
