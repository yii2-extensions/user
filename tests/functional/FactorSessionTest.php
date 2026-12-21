<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\functional;

use PHPUnit\Framework\Attributes\{Group, PreserveGlobalState, RunTestsInSeparateProcesses};
use yii2\extensions\user\factor\{AccountFactors, Authenticator, FactorSession};
use yii2\extensions\user\session\AccountIdentity;
use yii2\extensions\user\tests\support\{FactorClock, StaffAccounts, WebTestCase};

/**
 * Functional tests for {@see FactorSession} using a real Yii session and a controlled authenticator clock.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FactorSessionTest extends WebTestCase
{
    private const string NAME = 'yii2-user.factor:people';

    private FactorClock $clock;
    private Authenticator $device;
    private AccountIdentity $identity;
    private FactorSession $state;

    public function testAllowExactlyFiveSubmissionsPerChallenge(): void
    {
        $this->state->challenge($this->identity, $this->device);

        for ($view = 1; $view <= 6; ++$view) {
            self::assertNotNull(
                $this->state->pending($this->device, false),
                'Viewing the form must not spend a submission.',
            );
        }

        for ($submission = 1; $submission <= 5; ++$submission) {
            $pending = $this->state->pending($this->device, true);

            self::assertNotNull(
                $pending,
                "Submission {$submission} of five must reach verification.",
            );
            self::assertSame(
                (string) $this->identity->getId(),
                (string) $pending->getId(),
                'The challenge must resolve the password-verified account.',
            );
        }

        self::assertNull(
            $this->state->pending($this->device, true),
            'A sixth submission must not reach verification.',
        );
        self::assertFalse(
            $this->app->getSession()->has(self::NAME),
            'An exhausted challenge must be discarded.',
        );
    }

    public function testBindTheChallengeToMountSessionAccountAndKey(): void
    {
        $session = $this->app->getSession();

        $this->state->challenge($this->identity, $this->device);

        $state = $session->get(self::NAME);

        self::assertIsArray(
            $state,
            'The challenge must be stored under its mount.',
        );
        self::assertSame(
            hash(
                'sha256',
                self::NAME . "\0" . $session->getId() . "\0" . $this->identity->getId() . "\0"
                . $this->identity->getAuthKey(),
            ),
            $state['binding'] ?? null,
            'The binding must cover the mount, session, account and key as separate fields.',
        );
        self::assertStringNotContainsString(
            $this->identity->getAuthKey(),
            serialize($state),
            'The challenge must not store the session key.',
        );

        $session->set('yii2-user.factor:other', $state);

        $other = new FactorSession($this->app, 'other');

        self::assertNull(
            $other->pending($this->device, false),
            'Another mount must not accept the challenge.',
        );
        self::assertFalse(
            $session->has('yii2-user.factor:other'),
            'A foreign challenge must be discarded.',
        );
        self::assertNotNull(
            $this->state->pending($this->device, false),
            'The original mount must keep its challenge.',
        );

        $session->regenerateID(false);

        self::assertNull(
            $this->state->pending($this->device, false),
            'A challenge must not follow its data to another session ID.',
        );
        self::assertFalse(
            $session->has(self::NAME),
            'A challenge from another session ID must be discarded.',
        );
    }

    public function testDiscardTheChallengeWhenTheAccountChanges(): void
    {
        $session = $this->app->getSession();
        $account = ['id' => $this->identity->getId()];

        $this->state->challenge($this->identity, $this->device);

        $this
            ->db
            ->createCommand()
            ->update('{{%identity}}', ['auth_key' => bin2hex(random_bytes(16))], $account)
            ->execute();

        self::assertNull(
            $this->state->pending($this->device, true),
            'A rotated session key must invalidate the challenge.',
        );
        self::assertFalse(
            $session->has(self::NAME),
            'A superseded challenge must be discarded.',
        );

        $current = AccountIdentity::load($this->db, $this->identity->getId());

        self::assertNotNull(
            $current,
            'The account must stay active after its key rotates.',
        );

        $this->state->challenge($current, $this->device);

        $this
            ->db
            ->createCommand()
            ->update('{{%account}}', ['blocked_at' => time()], $account)
            ->execute();

        self::assertNull(
            $this->state->pending($this->device, true),
            'A blocked account must lose its challenge.',
        );
        self::assertFalse(
            $session->has(self::NAME),
            'The challenge of a blocked account must be discarded.',
        );
    }

    public function testExpireTheChallengeExactlyAtItsLifetime(): void
    {
        $this->state->challenge($this->identity, $this->device);

        $this->clock->timestamp += AccountFactors::LIFETIME - 1;

        self::assertNotNull(
            $this->state->pending($this->device, false),
            'The challenge must last until its final second.',
        );

        ++$this->clock->timestamp;

        self::assertNull(
            $this->state->pending($this->device, false),
            'The challenge must end when its lifetime elapses.',
        );
        self::assertFalse(
            $this->app->getSession()->has(self::NAME),
            'An expired challenge must be discarded.',
        );
    }

    public function testKeepSetupRecoveryAndChallengeStatesApart(): void
    {
        $session = $this->app->getSession();

        self::assertNull(
            $this->state->setup(),
            'A new session has no setup ticket.',
        );
        self::assertNull(
            $this->state->recovery(),
            'A new session has no recovery ticket.',
        );

        $this->state->startSetup('sealed-setup');

        self::assertSame(
            'sealed-setup',
            $this->state->setup(),
            'The setup ticket must be readable in its session.',
        );
        self::assertNull(
            $this->state->recovery(),
            'A setup ticket must not act as a recovery ticket.',
        );
        self::assertNull(
            (new FactorSession($this->app, 'other'))->setup(),
            'Another mount must not read the setup ticket.',
        );

        $this->state->recovered('sealed-recovery');

        self::assertSame(
            'sealed-recovery',
            $this->state->recovery(),
            'The recovery ticket must be readable in its session.',
        );
        self::assertNull(
            $this->state->setup(),
            'A recovery login must replace any earlier setup ticket.',
        );

        $this->state->challenge($this->identity, $this->device);

        self::assertNull(
            $this->state->recovery(),
            'A guest challenge must replace any earlier recovery ticket.',
        );

        $session->set(self::NAME, ['setup' => ['sealed-setup'], 'recovery' => 7]);

        self::assertNull(
            $this->state->setup(),
            'Only text can be a setup ticket.',
        );
        self::assertNull(
            $this->state->recovery(),
            'Only text can be a recovery ticket.',
        );

        $session->set(self::NAME, 'sealed-setup');

        self::assertNull(
            $this->state->setup(),
            'A malformed session value must not be read as a ticket.',
        );

        $this->state->startSetup('sealed-setup');
        $this->state->clear();

        self::assertNull(
            $this->state->setup(),
            'Clearing must remove the setup ticket.',
        );
        self::assertFalse(
            $session->has(self::NAME),
            'Clearing must remove the whole mount state.',
        );
    }

    public function testRejectChallengeStateWithUnexpectedTypes(): void
    {
        $session = $this->app->getSession();
        $id = $this->identity->getId();

        foreach ([(int) $id, (string) $id] as $accepted) {
            $this->state->challenge($this->identity, $this->device);

            $state = $session->get(self::NAME);

            self::assertIsArray(
                $state,
                'The challenge must be stored under its mount.',
            );

            $session->set(self::NAME, [...$state, 'id' => $accepted]);

            self::assertNotNull(
                $this->state->pending($this->device, false),
                'An account ID may be stored as an integer or as text.',
            );
        }

        $rejected = [
            'a fractional account ID' => ['id' => 1.5],
            'a missing account ID' => ['id' => null],
            'a numeric binding' => ['binding' => 7],
            'a textual expiry' => ['expires' => (string) ($this->clock->timestamp + AccountFactors::LIFETIME)],
            'a textual submission count' => ['remaining' => '5'],
        ];

        foreach ($rejected as $case => $override) {
            $this->state->challenge($this->identity, $this->device);

            $state = $session->get(self::NAME);

            self::assertIsArray(
                $state,
                'The challenge must be stored under its mount.',
            );

            $session->set(self::NAME, [...$state, ...$override]);

            self::assertNull(
                $this->state->pending($this->device, true),
                "A challenge with {$case} must be rejected.",
            );
            self::assertFalse(
                $session->has(self::NAME),
                "A challenge with {$case} must be discarded.",
            );
        }

        $session->set(self::NAME, 'challenge');

        self::assertNull(
            $this->state->pending($this->device, true),
            'A malformed session value must not resolve an account.',
        );
    }

    public function testReplaceTheGuestSessionIdAndDestroyItsData(): void
    {
        $session = $this->app->getSession();

        $session->open();
        $session->set('visitor', 'guest');

        $known = $session->getId();

        $session->close();

        self::assertFileExists(
            $session->getSavePath() . '/sess_' . $known,
            'The fixture must store a guest session under a known ID.',
        );
        self::assertFalse(
            $session->getIsActive(),
            'The fixture must leave the stored session closed.',
        );

        $this->state->challenge($this->identity, $this->device);

        self::assertNotSame(
            $known,
            $session->getId(),
            'A password proof must not continue under the ID known before it.',
        );
        self::assertFileDoesNotExist(
            $session->getSavePath() . '/sess_' . $known,
            'The data stored under the previous session ID must be destroyed.',
        );
        self::assertNotNull(
            $this->state->pending($this->device, false),
            'The challenge must be available under the new session ID.',
        );
    }

    public function testRotateTheCsrfTokenWithTheChallenge(): void
    {
        $request = $this->app->getRequest();
        $session = $this->app->getSession();

        $request->getCsrfToken();

        $before = $session->get($request->csrfParam);

        self::assertIsString(
            $before,
            'The fixture needs a token from before the password proof.',
        );

        $this->state->challenge($this->identity, $this->device);

        $after = $session->get($request->csrfParam);

        self::assertIsString(
            $after,
            'The challenge session must hold a token.',
        );
        self::assertFalse(
            hash_equals($before, $after),
            'A password proof must replace the token issued to the guest.',
        );
    }

    /**
     * Prepares a confirmed account and an unopened guest session on the test mount.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->clock = new FactorClock();
        $this->device = $this->clock->device();
        $this->identity = StaffAccounts::enroll($this->db, 'member', self::PASSWORD);
        $this->state = new FactorSession($this->app, 'people');
    }
}
