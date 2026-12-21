<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\functional;

use PHPUnit\Framework\Attributes\{Group, PreserveGlobalState, RunTestsInSeparateProcesses};
use yii\base\InvalidConfigException;
use yii\web\{ForbiddenHttpException, NotFoundHttpException, Response, User, UserEvent};
use yii2\extensions\user\session\action\ChallengeAction;
use yii2\extensions\user\session\LoginDecision;
use yii2\extensions\user\tests\support\FactorWebTestCase;

/**
 * Functional tests for {@see ChallengeAction} covering attempt limits, host policy and redirects.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ChallengeRoutesTest extends FactorWebTestCase
{
    public function testAnswerScriptedSubmissionsWithAStandardRedirect(): void
    {
        ['seed' => $seed] = $this->enroll();

        $this->passwordStep();

        $this
            ->app
            ->getRequest()
            ->getHeaders()
            ->set('X-Requested-With', 'XMLHttpRequest');

        $this->clock->timestamp += 30;

        $this->expectRoute(
            $this->dispatch('challenge', ['code' => $this->clock->code($seed)]),
            'security',
        );
    }

    public function testDiscardTheChallengeWhenTheHostDeniesAdmission(): void
    {
        ['seed' => $seed] = $this->enroll();

        $this->passwordStep();

        $this->decision = LoginDecision::DENY;
        $this->clock->timestamp += 30;

        $this->expectRoute(
            $this->dispatch('challenge', ['code' => $this->clock->code($seed)]),
            'login',
        );

        self::assertFalse(
            $this->app->getSession()->has(self::STATE),
            'A denied challenge must be discarded.',
        );

        $this->decision = LoginDecision::COMPLETE;

        $this->expectRoute(
            $this->dispatch('challenge', ['code' => $this->clock->code($seed)]),
            'login',
        );

        self::assertTrue(
            $this->app->getUser()->getIsGuest(),
            'A later admission must not revive the denied challenge.',
        );
    }

    public function testKeepTheVisitorSignedOutWhenTheHostVetoesTheLogin(): void
    {
        ['seed' => $seed] = $this->enroll();

        $this->passwordStep();

        $user = $this->app->getUser();

        $user->on(
            User::EVENT_BEFORE_LOGIN,
            static function (UserEvent $event): void {
                $event->isValid = false;
            },
        );

        $this->clock->timestamp += 30;

        $this->expectRoute(
            $this->dispatch('challenge', ['code' => $this->clock->code($seed)]),
            'login',
        );

        self::assertTrue(
            $user->getIsGuest(),
            'A vetoed login must leave the visitor signed out.',
        );
        self::assertFalse(
            $this->app->getSession()->has(self::STATE),
            'A consumed proof must end the challenge.',
        );
    }

    public function testRedirectDeviceAndRecoveryProofsToTheirOwnDestinations(): void
    {
        ['seed' => $seed, 'codes' => $codes] = $this->enroll();

        self::assertArrayHasKey(
            0,
            $codes,
            'A first recovery code must be printed.',
        );

        $this->module->signedInRoute = '/landing';

        $this->passwordStep();

        $form = $this->page('challenge');

        self::assertStringContainsString(
            '<h1>Verify sign-in</h1>',
            $form,
            'The device form must carry its own heading.',
        );
        self::assertStringContainsString(
            'name="mode" value="device"',
            $form,
            'The device form must submit the device mode.',
        );
        self::assertStringContainsString(
            'href="/people/challenge?mode=recovery"',
            $form,
            'The device form must link to the recovery mode of the same route.',
        );
        self::assertStringContainsString(
            'href="/people/login"',
            $form,
            'The visitor must be able to start over.',
        );
        self::assertStringNotContainsString(
            'role="alert"',
            $form,
            'An unsubmitted form must not report a failure.',
        );

        $this->clock->timestamp += 30;

        $result = $this->dispatch('challenge', ['code' => $this->clock->code($seed)]);

        self::assertInstanceOf(
            Response::class,
            $result,
            'A device proof must redirect.',
        );
        self::assertSame(
            303,
            $result->getStatusCode(),
            'The landing page must be requested with GET.',
        );
        self::assertSame(
            'https://accounts.example.test/landing',
            $result->getHeaders()->get('Location'),
            'A device proof must lead to the host landing route.',
        );

        $this->passwordStep();

        $recovery = $this->page(
            'challenge',
            query: ['mode' => 'recovery'],
        );

        self::assertStringContainsString(
            '<h1>Use a recovery code</h1>',
            $recovery,
            'The recovery form must carry its own heading.',
        );
        self::assertStringContainsString(
            'name="mode" value="recovery"',
            $recovery,
            'The recovery form must submit the recovery mode.',
        );
        self::assertStringContainsString(
            'href="/people/challenge"',
            $recovery,
            'The recovery form must link back to the device mode.',
        );

        $failed = $this->page(
            'challenge',
            ['code' => 'not-a-printed-code', 'mode' => 'recovery'],
        );

        self::assertSame(
            422,
            $this->app->getResponse()->getStatusCode(),
            'A rejected recovery code must be reported as unprocessable.',
        );
        self::assertStringContainsString(
            '<h1>Use a recovery code</h1>',
            $failed,
            'A rejected recovery code must keep the recovery form.',
        );
        self::assertStringContainsString(
            'Check the code and try again.',
            $failed,
            'A rejected recovery code must be explained.',
        );

        $this->expectRoute(
            $this->dispatch('challenge', ['code' => $codes[0], 'mode' => 'recovery']),
            'security',
        );

        self::assertNotNull(
            $this->app->getSession()->get(self::STATE),
            'A recovery login must leave its replacement ticket in the session.',
        );
    }

    public function testRestartTheChallengeAfterFiveRejectedCodes(): void
    {
        ['seed' => $seed] = $this->enroll();

        $consumed = $this->clock->code($seed);

        $this->passwordStep();

        for ($attempt = 1; $attempt <= 4; ++$attempt) {
            $form = $this->page('challenge', ['code' => $consumed]);

            self::assertSame(
                422,
                $this->app->getResponse()->getStatusCode(),
                "Rejected code {$attempt} of five must be reported as unprocessable.",
            );
            self::assertStringContainsString(
                'Check the code and try again.',
                $form,
                "Rejected code {$attempt} of five must offer another try.",
            );
            self::assertStringContainsString(
                '<h1>Verify sign-in</h1>',
                $form,
                'A rejected device code must keep the device form.',
            );
        }

        $this->expectRoute(
            $this->dispatch('challenge', ['code' => $consumed]),
            'login',
        );

        self::assertFalse(
            $this->app->getSession()->has(self::STATE),
            'The fifth rejected code must end the challenge.',
        );

        $this->clock->timestamp += 30;

        $this->expectRoute(
            $this->dispatch('challenge', ['code' => $this->clock->code($seed)]),
            'login',
        );

        self::assertTrue(
            $this->app->getUser()->getIsGuest(),
            'A valid code must not revive an exhausted challenge.',
        );

        $this->expectRoute(
            $this->dispatch('challenge'),
            'login',
        );
    }

    public function testThrowForbiddenHttpExceptionWhenASignedInOwnerOpensTheChallenge(): void
    {
        $this->expectException(ForbiddenHttpException::class);

        $this->dispatch('challenge');
    }

    public function testThrowInvalidConfigExceptionWhenTheAdmissionPolicyIsRemovedDuringTheChallenge(): void
    {
        ['seed' => $seed] = $this->enroll();

        $this->passwordStep();

        $this->module->loginAdmission = null;
        $this->clock->timestamp += 30;

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('Configure an account login admission policy and a local signed-in route.');

        $this->dispatch('challenge', ['code' => $this->clock->code($seed)]);
    }

    public function testThrowNotFoundHttpExceptionWhenTheChallengeHasNoAuthenticator(): void
    {
        $this
            ->app
            ->getUser()
            ->logout(false);

        $this->module->authenticator = null;

        $this->expectException(NotFoundHttpException::class);

        $this->dispatch('challenge');
    }
}
