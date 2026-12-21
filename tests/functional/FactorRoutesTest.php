<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\functional;

use PHPUnit\Framework\Attributes\{Group, PreserveGlobalState, RunTestsInSeparateProcesses};
use yii\web\{ForbiddenHttpException, User};
use yii2\extensions\user\factor\AccountFactors;
use yii2\extensions\user\session\{AccountIdentity, LoginDecision};
use yii2\extensions\user\session\action\ChallengeAction;
use yii2\extensions\user\tests\support\{FactorClock, WebTestCase};

/**
 * Functional tests for {@see ChallengeAction} and the owner-only authenticator forms.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FactorRoutesTest extends WebTestCase
{
    private const array LOGIN = ['username' => 'member', 'password' => self::PASSWORD];

    private FactorClock $clock;
    private int $logins = 0;

    public function testEnrollAndCompleteLoginOnlyAfterFreshProof(): void
    {
        $user = $this->app->getUser();

        $security = $this->page('security');

        self::assertStringContainsString(
            '/people/setup',
            $security,
            'A new owner must be offered setup.',
        );
        self::assertStringContainsString(
            'current-password',
            $this->page('setup'),
            'Setup must start with a password.',
        );

        $this->expectRoute(
            $this->dispatch('setup', ['operation' => 'begin', 'password' => self::PASSWORD]),
            'setup',
        );

        $form = $this->page('setup');

        self::assertStringContainsString(
            'data:image/svg+xml;base64,',
            $form,
            'The QR image must use an inline data URL.',
        );
        self::assertSame(
            1,
            preg_match('/<code[^>]*>([A-Z2-7]{32})<\/code>/', $form, $key),
            'The manual key is required.',
        );

        $secret = $key[1];

        self::assertStringNotContainsString(
            $secret,
            serialize($_SESSION),
            'The session must not hold the plaintext seed.',
        );

        $initial = $this->clock->code($secret);

        $result = $this->page(
            'setup',
            [
                'operation' => 'verify',
                'code' => $initial,
            ],
        );

        self::assertSame(
            8,
            substr_count($result, '<li><code>'),
            'The first receipt must show eight recovery codes.',
        );
        self::assertStringNotContainsString(
            $secret,
            $this->page('security'),
            'Setup must close after activation.',
        );
        self::assertSame(
            'no-store',
            $this->app->getResponse()->getHeaders()->get('Cache-Control'),
            'Do not cache account pages.',
        );

        $user->logout(false);

        $user->on(
            User::EVENT_AFTER_LOGIN,
            function (): void {
                ++$this->logins;
            }
        );

        $before = $this
            ->app
            ->getSession()
            ->getId();

        $this->expectRoute(
            $this->dispatch('login', self::LOGIN),
            'challenge',
        );

        $pending = $this->app->getSession()->getId();

        self::assertFalse(
            hash_equals($before, $pending),
            'A password proof must rotate the guest session ID.',
        );
        self::assertTrue(
            $user->getIsGuest(),
            'Password verification must leave the identity unset.',
        );
        self::assertFalse(
            $this->app->getSession()->has($user->idParam),
            'The pending session must have no user ID.',
        );
        self::assertFalse(
            $this->app->getSession()->has($user->authKeyParam),
            'The guest must have no session auth key.',
        );
        self::assertFalse(
            $this->app->getResponse()->getCookies()->has('_identity'),
            'No remember cookie may be issued.',
        );
        self::assertSame(
            0,
            $this->logins,
            'Authentication must not fire a success event yet.',
        );

        $challenge = $this->page('challenge');

        self::assertStringContainsString(
            'autocomplete="one-time-code"',
            $challenge,
            'Mobile autofill must be available.',
        );
        self::assertStringContainsString(
            'inputmode="numeric"',
            $challenge,
            'Device codes must use a numeric keyboard.',
        );

        $this->dispatch(
            'challenge',
            ['code' => $initial],
        );

        self::assertSame(
            422,
            $this->app->getResponse()->getStatusCode(),
            'A consumed setup code must fail.',
        );
        self::assertTrue(
            $user->getIsGuest(),
            'Failed verification must leave the visitor signed out.',
        );

        $this->clock->timestamp += 30;

        $this->expectRoute(
            $this->dispatch('challenge', ['code' => $this->clock->code($secret)]),
            'security',
        );

        self::assertSame(
            1,
            $this->logins,
            'The accepted proof must fire a single success event.',
        );
        self::assertFalse(
            $user->getIsGuest(),
            'Successful proof must create the identity.',
        );
        self::assertFalse(
            hash_equals($pending, $this->app->getSession()->getId()),
            'Full login must rotate the session again.',
        );
        self::assertFalse(
            $this->app->getSession()->has('yii2-user.factor:people'),
            'No challenge may survive login.',
        );

        $this->clock->timestamp += 30;

        $this->dispatch('codes');

        $new = $this->page(
            'codes',
            [
                'password' => self::PASSWORD,
                'code' => $this->clock->code($secret),
            ],
        );

        self::assertSame(
            8,
            substr_count($new, '<li><code>'),
            'Regeneration must replace all recovery codes.',
        );

        $this->clock->timestamp += 30;

        $this->dispatch('disable');

        $this->expectRoute(
            $this->dispatch('disable', ['password' => self::PASSWORD, 'code' => $this->clock->code($secret)]),
            'security',
        );

        self::assertFalse(
            $this->rows('account_code')->exists($this->db),
            'Disabling must revoke every recovery code.',
        );
        $owner = $user->getIdentity();

        self::assertInstanceOf(
            AccountIdentity::class,
            $owner,
            'The owner must stay signed in.',
        );
        self::assertFalse(
            AccountFactors::enrolled($this->db, $owner),
            'The owner must see the new state.',
        );
    }

    public function testOfferContinuationOnlyWhileTheSetupTicketIsCurrent(): void
    {
        $this->expectRoute(
            $this->dispatch('setup', ['operation' => 'begin', 'password' => self::PASSWORD]),
            'setup',
        );

        self::assertStringContainsString(
            'Continue setup',
            $this->page('security'),
            'A current ticket can continue.',
        );

        $this->clock->timestamp += AccountFactors::LIFETIME;

        $overview = $this->page('security');

        self::assertStringNotContainsString(
            'Continue setup',
            $overview,
            'An expired ticket cannot continue.',
        );
        self::assertStringContainsString(
            'Set up an authenticator',
            $overview,
            'The owner must be able to start again.',
        );
    }

    public function testOfferReplacementOnlyToTheRecoverySession(): void
    {
        [, $code] = $this->enroll();

        $this
            ->app
            ->getUser()
            ->logout(false);

        $this->expectRoute(
            $this->dispatch('login', self::LOGIN),
            'challenge',
        );

        $page = $this->page(
            'challenge',
            query: ['mode' => 'recovery'],
        );

        self::assertStringContainsString(
            'Recovery code',
            $page,
            'Visitors must be able to choose a printed code.',
        );

        $this->expectRoute(
            $this->dispatch('challenge', ['code' => $code, 'mode' => 'recovery']),
            'security',
        );

        $overview = $this->page('security');

        self::assertStringContainsString(
            'Replace your authenticator',
            $overview,
            'Recovery must explain the next step.',
        );
        self::assertStringNotContainsString(
            $code,
            serialize($_SESSION),
            'Recovery codes must stay outside session storage.',
        );

        $this->expectRoute(
            $this->dispatch('setup', ['operation' => 'begin', 'password' => self::PASSWORD]),
            'setup',
        );

        self::assertStringContainsString(
            'Setup key',
            $this->page('setup'),
            'Replacement must require a new device.',
        );

        $this->expectRoute(
            $this->dispatch('setup', ['operation' => 'cancel']),
            'security',
        );

        $owner = $this->app->getUser()->getIdentity();

        self::assertInstanceOf(
            AccountIdentity::class,
            $owner,
            'The owner must stay signed in.',
        );
        self::assertTrue(
            AccountFactors::enrolled($this->db, $owner),
            'The old factor must survive cancellation.',
        );
    }

    public function testRequireConfiguredKeysAndRecheckAdmissionAndExpiry(): void
    {
        [$seed] = $this->enroll();

        $user = $this->app->getUser();

        $user->logout(false);

        $device = $this->module->authenticator;

        $this->module->authenticator = null;

        $this->dispatch('login', self::LOGIN);

        self::assertTrue(
            $user->getIsGuest(),
            'An unavailable key ring must never downgrade an enrollment.',
        );

        $this->module->authenticator = $device;

        $this->decision = LoginDecision::REQUIRES_SECOND_FACTOR;

        $this->expectRoute(
            $this->dispatch('login', self::LOGIN),
            'challenge',
        );

        $this->clock->timestamp += AccountFactors::LIFETIME;

        $this->expectRoute(
            $this->dispatch('challenge', ['code' => $this->clock->code($seed)]),
            'login',
        );

        self::assertTrue(
            $user->getIsGuest(),
            'An expired challenge must not admit a current code.',
        );

        $this->expectRoute(
            $this->dispatch('login', self::LOGIN),
            'challenge',
        );

        $this->decision = LoginDecision::DENY;

        $this->expectRoute(
            $this->dispatch('challenge', ['code' => $this->clock->code($seed)]),
            'login',
        );

        self::assertTrue(
            $user->getIsGuest(),
            'A changed admission decision must take effect immediately.',
        );
    }

    public function testThrowForbiddenHttpExceptionWhenHostRequiresTheFactor(): void
    {
        $this->enroll();

        $this->decision = LoginDecision::REQUIRES_SECOND_FACTOR;

        $this->expectException(ForbiddenHttpException::class);

        $this->dispatch('disable');
    }

    /**
     * Starts each flow with a confirmed signed-in owner and a private key ring.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->clock = new FactorClock();

        $this->module->authenticator = $this->clock->device();

        $this
            ->app
            ->getUser()
            ->switchIdentity($this->member());
    }

    /**
     * Completes setup through the mounted actions for the signed-in owner.
     *
     * @return array{string, string} Device seed and first printable code.
     */
    private function enroll(): array
    {
        $owner = $this->app->getUser()->getIdentity();

        self::assertInstanceOf(
            AccountIdentity::class,
            $owner,
            'The account setup needs a signed-in owner.',
        );

        $device = $this->module->authenticator;

        self::assertNotNull(
            $device,
            'The module must have an authenticator.',
        );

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

        $seed = $setup['secret'];
        $result = $service->activate($owner, $ticket, $this->clock->code($seed));

        self::assertIsArray(
            $result,
            'The test authenticator must be active.',
        );
        self::assertArrayHasKey(
            0,
            $result['codes'],
            'A first recovery code must be printed.',
        );

        $this
            ->app
            ->getUser()
            ->switchIdentity($result['identity']);

        return [
            $seed,
            $result['codes'][0],
        ];
    }
}
