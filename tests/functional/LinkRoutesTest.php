<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\functional;

use PHPUnit\Framework\Attributes\{Group, PreserveGlobalState, RunTestsInSeparateProcesses, TestWith};
use yii\web\{ForbiddenHttpException, NotFoundHttpException, TooManyRequestsHttpException};
use yii2\extensions\user\AccountsModule;
use yii2\extensions\user\factor\FactorSession;
use yii2\extensions\user\tests\support\{PageMarkup, WebTestCase};

/**
 * Functional tests for the password recovery and email change routes of {@see AccountsModule}.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class LinkRoutesTest extends WebTestCase
{
    public function testEmailChangeShowsTheReceiptOnlyAfterAnAcceptedRequest(): void
    {
        $this
            ->app
            ->getUser()
            ->switchIdentity($this->member());

        $form = PageMarkup::document($this->page('email'));

        self::assertSame(
            200,
            $this->app->getResponse()->getStatusCode(),
            'The empty form must be an ordinary page.',
        );
        self::assertSame(
            0.0,
            $form->evaluate('count(//*[@role="status"] | //*[@role="alert"])'),
            'The first visit must not announce a result.',
        );

        $refused = PageMarkup::document(
            $this->page('email', ['email' => 'new@example.test', 'password' => 'incorrect password']),
        );

        self::assertSame(
            422,
            $this->app->getResponse()->getStatusCode(),
            'A wrong password must not report success.',
        );
        self::assertSame(
            1.0,
            $refused->evaluate('count(//*[@role="alert"])'),
            'The page must announce the refused request.',
        );
        self::assertSame(
            0.0,
            $refused->evaluate('count(//*[@role="status"])'),
            'A refused request must not show the receipt.',
        );
        self::assertSame(
            [],
            $this->mail->messages,
            'A refused request must not send a link.',
        );

        $this->expectRoute(
            $this->dispatch('email', ['email' => 'new@example.test', 'password' => self::PASSWORD]),
            'email',
        );

        $receipt = PageMarkup::document($this->page('email'));

        self::assertSame(
            200,
            $this->app->getResponse()->getStatusCode(),
            'The receipt must be an ordinary page.',
        );
        self::assertSame(
            1.0,
            $receipt->evaluate('count(//*[@role="status"])'),
            'The redirect must land on the neutral receipt.',
        );
        self::assertSame(
            0.0,
            $receipt->evaluate('count(//*[@role="alert"])'),
            'The receipt must not announce an error.',
        );
        self::assertSame(
            '/people/security',
            $receipt->evaluate('string(//a[@class="ua-switch"]/@href)'),
            'The page must link back to account security.',
        );
        self::assertSame(
            0.0,
            PageMarkup::document($this->page('email'))->evaluate('count(//*[@role="status"])'),
            'The receipt must be shown once.',
        );
    }

    public function testResetShowsEachLinkStateWithItsStatus(): void
    {
        $this->member();

        $missing = PageMarkup::document($this->page('reset'));

        self::assertSame(
            422,
            $this->app->getResponse()->getStatusCode(),
            'A visit without a link must not report success.',
        );
        self::assertSame(
            1.0,
            $missing->evaluate('count(//*[@role="alert"])'),
            'A visit without a link must announce the invalid state.',
        );
        self::assertSame(
            0.0,
            $missing->evaluate('count(//form)'),
            'A visit without a link must not offer the password form.',
        );
        self::assertSame(
            '/people/recover',
            $missing->evaluate('string(//a[@class="ua-switch"][1]/@href)'),
            'The invalid state must offer a new link.',
        );

        $this->expectRoute(
            $this->dispatch('recover', ['email' => 'member@example.test']),
            'recover',
        );

        $token = $this->mail->message()['token'];

        $opened = PageMarkup::document($this->page('reset', query: ['token' => $token]));

        self::assertSame(
            200,
            $this->app->getResponse()->getStatusCode(),
            'A well-formed link must open normally.',
        );
        self::assertSame(
            $token,
            $opened->evaluate('string(//form/input[@type="hidden" and @name="token"]/@value)'),
            'The form must carry the token in its body.',
        );
        self::assertSame(
            0.0,
            $opened->evaluate('count(//*[@role="alert"] | //*[@role="status"])'),
            'Opening the link must not announce a result.',
        );

        $unknown = PageMarkup::document(
            $this->page('reset', ['token' => str_repeat('a', 64), 'password' => 'replacement test password']),
        );

        self::assertSame(
            422,
            $this->app->getResponse()->getStatusCode(),
            'An unknown link must not report success.',
        );
        self::assertSame(
            1.0,
            $unknown->evaluate('count(//*[@role="alert"])'),
            'An unknown link must announce the refusal.',
        );

        $this->page('reset', ['token' => $token, 'password' => 'short phrase']);

        self::assertSame(
            422,
            $this->app->getResponse()->getStatusCode(),
            'A weak password must not report success.',
        );

        $this->expectRoute(
            $this->dispatch('reset', ['token' => $token, 'password' => 'replacement test password']),
            'reset',
        );

        $receipt = PageMarkup::document($this->page('reset'));

        self::assertSame(
            200,
            $this->app->getResponse()->getStatusCode(),
            'The receipt must be an ordinary page.',
        );
        self::assertSame(
            1.0,
            $receipt->evaluate('count(//*[@role="status"])'),
            'The redirect must land on the receipt.',
        );
        self::assertSame(
            0.0,
            $receipt->evaluate('count(//*[@role="alert"] | //form)'),
            'The receipt must not show an error or the form.',
        );
    }

    #[TestWith(['recover'])]
    #[TestWith(['reset'])]
    public function testThrowForbiddenHttpExceptionForSignedInRecovery(string $route): void
    {
        $this
            ->app
            ->getUser()
            ->switchIdentity($this->member());

        $this->expectException(ForbiddenHttpException::class);

        $this->dispatch($route);
    }

    #[TestWith(['email'])]
    #[TestWith(['verify-email'])]
    public function testThrowNotFoundHttpExceptionWhenEmailChangeIsDisabled(string $route): void
    {
        $this->module->emailChange = null;

        $this
            ->app
            ->getUser()
            ->switchIdentity($this->member());

        $this->expectException(NotFoundHttpException::class);

        $this->dispatch($route);
    }

    #[TestWith(['recover'])]
    #[TestWith(['reset'])]
    public function testThrowNotFoundHttpExceptionWhenRecoveryIsDisabled(string $route): void
    {
        $this->module->passwordReset = null;

        $this->expectException(NotFoundHttpException::class);

        $this->dispatch($route);
    }

    /**
     * @param array<string, string> $refused Submission that the route refuses without verifying a password.
     */
    #[TestWith(['reset', ['token' => 'incomplete']])]
    #[TestWith(['email', ['email' => 'new.example.test']])]
    public function testThrowTooManyRequestsHttpExceptionWhenTheRouteLimitIsExhausted(
        string $route,
        array $refused,
    ): void {
        if ($route === 'email') {
            $this
                ->app
                ->getUser()
                ->switchIdentity($this->member());
        }

        for ($attempt = 1; $attempt <= 30; ++$attempt) {
            $this->dispatch($route, $refused);
        }

        self::assertSame(
            422,
            $this->app->getResponse()->getStatusCode(),
            'The thirtieth submission must still be served.',
        );

        $this->expectException(TooManyRequestsHttpException::class);

        $this->dispatch($route, $refused);
    }

    public function testVerifyEmailRefusesABadLinkAndRenewsSessionStateOnSuccess(): void
    {
        $this
            ->app
            ->getUser()
            ->switchIdentity($this->member());

        foreach ([null, ['token' => str_repeat('a', 64)]] as $submission) {
            $refused = PageMarkup::document($this->page('verify-email', $submission));

            self::assertSame(
                422,
                $this->app->getResponse()->getStatusCode(),
                'A missing or unknown link must not report success.',
            );
            self::assertSame(
                1.0,
                $refused->evaluate('count(//*[@role="alert"])'),
                'A missing or unknown link must announce the invalid state.',
            );
            self::assertSame(
                '/people/email',
                $refused->evaluate('string(//a[@class="ua-switch"]/@href)'),
                'The invalid state must offer a new request.',
            );
            self::assertSame(
                0.0,
                $refused->evaluate('count(//form)'),
                'The invalid state must not offer the verification form.',
            );
        }

        $this->expectRoute(
            $this->dispatch('email', ['email' => 'new@example.test', 'password' => self::PASSWORD]),
            'email',
        );

        $link = ['token' => $this->mail->message()['token']];

        $this->page('verify-email', query: $link);

        self::assertSame(
            200,
            $this->app->getResponse()->getStatusCode(),
            'A well-formed link must open normally.',
        );

        $factor = new FactorSession($this->app, $this->module->getUniqueId());

        $factor->startSetup('synthetic setup ticket');

        $csrf = $this
            ->app
            ->getRequest()
            ->getCsrfToken();

        $this->expectRoute(
            $this->dispatch('verify-email', $link),
            'login',
        );

        self::assertNull(
            $factor->setup(),
            'The changed address must discard pending second-factor state.',
        );
        self::assertNotSame(
            $csrf,
            $this->app->getRequest()->getCsrfToken(),
            'The signed-out session must receive a new CSRF token.',
        );
        self::assertSame(
            'new@example.test',
            $this->rows('account')->select('email')->scalar($this->db),
            'The verified address must replace the mailbox.',
        );
    }
}
