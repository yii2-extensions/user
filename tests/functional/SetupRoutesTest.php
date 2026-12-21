<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\functional;

use PHPUnit\Framework\Attributes\{Group, PreserveGlobalState, RunTestsInSeparateProcesses};
use yii\web\{ForbiddenHttpException, NotFoundHttpException};
use yii2\extensions\user\factor\AccountFactors;
use yii2\extensions\user\session\action\SetupAction;
use yii2\extensions\user\tests\support\FactorWebTestCase;

/**
 * Functional tests for {@see SetupAction} covering step order, ticket expiry and device replacement.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SetupRoutesTest extends FactorWebTestCase
{
    public function testCancelSetupAndForgetItsTicket(): void
    {
        $this->expectRoute(
            $this->dispatch('setup', ['operation' => 'begin', 'password' => self::PASSWORD]),
            'setup',
        );

        self::assertStringContainsString(
            'name="operation" value="cancel"',
            $this->page('setup'),
            'A pending setup must offer cancellation.',
        );

        $this->expectRoute(
            $this->dispatch('setup', ['operation' => 'cancel']),
            'security',
        );

        self::assertFalse(
            $this->app->getSession()->has(self::STATE),
            'Cancellation must forget the setup ticket.',
        );
        self::assertStringContainsString(
            'name="operation" value="begin"',
            $this->page('setup'),
            'A cancelled setup must start again with the password.',
        );
    }

    public function testContinueReplacementAfterTheRecoveryWindowCloses(): void
    {
        ['seed' => $old, 'codes' => $codes] = $this->enroll();

        self::assertArrayHasKey(
            0,
            $codes,
            'A first recovery code must be printed.',
        );

        $this->passwordStep();

        $this->expectRoute(
            $this->dispatch('challenge', ['code' => $codes[0], 'mode' => 'recovery']),
            'security',
        );

        self::assertStringContainsString(
            'Start replacing your authenticator within five minutes',
            $this->page('security'),
            'A recovery login must announce the replacement window.',
        );
        self::assertStringContainsString(
            '<h1>Replace your authenticator</h1>',
            $this->page('setup'),
            'An enrolled owner must be told that setup replaces the device.',
        );

        $this->clock->timestamp += 100;

        $this->expectRoute(
            $this->dispatch('setup', ['operation' => 'begin', 'password' => self::PASSWORD]),
            'setup',
        );

        $this->clock->timestamp += AccountFactors::LIFETIME - 100;

        $overview = $this->page('security');

        self::assertStringNotContainsString(
            'Start replacing your authenticator within five minutes',
            $overview,
            'The replacement notice must end with the recovery window.',
        );
        self::assertStringContainsString(
            'href="/people/setup"',
            $overview,
            'A setup started inside the window must stay reachable.',
        );
        self::assertStringContainsString(
            'Continue setup',
            $overview,
            'A setup started inside the window must be offered for continuation.',
        );

        $form = $this->page('setup');

        self::assertSame(
            1,
            preg_match('/<code[^>]*>([A-Z2-7]{32})<\/code>/', $form, $key),
            'The pending setup must still show its key.',
        );

        $new = $key[1];

        self::assertFalse(
            hash_equals($old, $new),
            'A replacement must use a new seed.',
        );

        $receipt = $this->page('setup', ['operation' => 'verify', 'code' => $this->clock->code($new)]);

        self::assertSame(
            8,
            substr_count($receipt, '<li><code>'),
            'The new device must come with eight new recovery codes.',
        );
        self::assertFalse(
            $this->app->getSession()->has(self::STATE),
            'A completed replacement must forget its ticket.',
        );
        self::assertStringNotContainsString(
            'href="/people/setup"',
            $this->page('security'),
            'A completed replacement must close setup.',
        );
    }

    public function testRejectSetupSubmissionsOutOfOrder(): void
    {
        $session = $this->app->getSession();

        self::assertStringContainsString(
            '<h1>Set up your authenticator</h1>',
            $this->page('setup'),
            'A first device must be announced as a new setup.',
        );
        self::assertSame(
            200,
            $this->app->getResponse()->getStatusCode(),
            'An unsubmitted form must not report a failure.',
        );

        $refused = $this->page('setup', ['operation' => 'begin', 'password' => 'incorrect']);

        self::assertSame(
            422,
            $this->app->getResponse()->getStatusCode(),
            'A wrong password must be reported as unprocessable.',
        );
        self::assertStringContainsString(
            'Check your password or try again later.',
            $refused,
            'A wrong password must be explained.',
        );
        self::assertFalse(
            $session->has(self::STATE),
            'A wrong password must not issue a ticket.',
        );

        $this->page('setup', ['operation' => 'verify', 'code' => '000000']);

        self::assertSame(
            422,
            $this->app->getResponse()->getStatusCode(),
            'A code without a ticket must be reported as unprocessable.',
        );

        $this->expectRoute(
            $this->dispatch('setup', ['operation' => 'begin', 'password' => self::PASSWORD]),
            'setup',
        );

        $ticket = $session->get(self::STATE);

        self::assertIsArray(
            $ticket,
            'The password must issue a setup ticket.',
        );

        self::assertSame(
            1,
            preg_match('/<code[^>]*>([A-Z2-7]{32})<\/code>/', $this->page('setup'), $key),
            'The pending setup must show its key.',
        );

        $this->page(
            'setup',
            ['operation' => 'begin', 'password' => self::PASSWORD, 'code' => $this->clock->code($key[1])],
        );

        self::assertSame(
            422,
            $this->app->getResponse()->getStatusCode(),
            'A second start must be reported as unprocessable, even with a valid code.',
        );
        self::assertSame(
            $ticket,
            $session->get(self::STATE),
            'A second start must not replace the pending ticket.',
        );

        $wrong = $this->page('setup', ['operation' => 'verify', 'code' => 'abcdef']);

        self::assertSame(
            422,
            $this->app->getResponse()->getStatusCode(),
            'A malformed code must be reported as unprocessable.',
        );
        self::assertStringContainsString(
            'Enter a fresh code from your new authenticator.',
            $wrong,
            'A rejected code must be explained.',
        );

        $this->page('setup', ['operation' => 'unknown']);

        self::assertSame(
            422,
            $this->app->getResponse()->getStatusCode(),
            'An unknown operation must be reported as unprocessable.',
        );
        self::assertSame(
            $ticket,
            $session->get(self::STATE),
            'Rejected submissions must keep the pending ticket.',
        );
        self::assertFalse(
            AccountFactors::enrolled($this->db, $this->owner()),
            'Rejected submissions must not enroll a device.',
        );
    }

    public function testReturnToSecurityWhenTheSetupTicketExpires(): void
    {
        $this->expectRoute(
            $this->dispatch('setup', ['operation' => 'begin', 'password' => self::PASSWORD]),
            'setup',
        );

        $this->clock->timestamp += AccountFactors::LIFETIME - 1;

        self::assertStringContainsString(
            'name="operation" value="verify"',
            $this->page('setup'),
            'The ticket must last until its final second.',
        );

        ++$this->clock->timestamp;

        $this->expectRoute(
            $this->dispatch('setup'),
            'security',
        );

        self::assertFalse(
            $this->app->getSession()->has(self::STATE),
            'An expired ticket must be forgotten.',
        );
    }

    public function testThrowForbiddenHttpExceptionWhenAnEnrolledOwnerOpensSetupWithoutRecovery(): void
    {
        $this->enroll();

        $this->expectException(ForbiddenHttpException::class);

        $this->dispatch('setup');
    }

    public function testThrowForbiddenHttpExceptionWhenTheSetupSessionIsSuperseded(): void
    {
        $this->supersedeSession();

        $this->expectException(ForbiddenHttpException::class);

        $this->dispatch('setup');
    }

    public function testThrowNotFoundHttpExceptionWhenSetupHasNoAuthenticator(): void
    {
        $this->module->authenticator = null;

        $this->expectException(NotFoundHttpException::class);

        $this->dispatch('setup');
    }
}
