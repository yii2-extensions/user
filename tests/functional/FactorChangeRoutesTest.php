<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\functional;

use PHPUnit\Framework\Attributes\{Group, PreserveGlobalState, RunTestsInSeparateProcesses};
use yii\web\{ForbiddenHttpException, NotFoundHttpException};
use yii2\extensions\user\factor\AccountFactors;
use yii2\extensions\user\session\action\FactorAction;
use yii2\extensions\user\session\LoginDecision;
use yii2\extensions\user\tests\support\FactorWebTestCase;

/**
 * Functional tests for {@see FactorAction} through the recovery code and factor removal forms.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FactorChangeRoutesTest extends FactorWebTestCase
{
    public function testKeepTheFactorWhenRemovalCredentialsAreRejected(): void
    {
        ['seed' => $seed] = $this->enroll();

        self::assertStringContainsString(
            '<h1>Turn off two-step verification</h1>',
            $this->page('disable'),
            'The removal form must carry its own heading.',
        );

        $this->clock->timestamp += 30;

        $refused = $this->page('disable', ['password' => 'incorrect', 'code' => $this->clock->code($seed)]);

        self::assertSame(
            422,
            $this->app->getResponse()->getStatusCode(),
            'A wrong password must be reported as unprocessable.',
        );
        self::assertStringContainsString(
            'Check your password and enter a fresh code.',
            $refused,
            'Rejected credentials must be explained.',
        );
        self::assertTrue(
            AccountFactors::enrolled($this->db, $this->owner()),
            'Rejected credentials must keep the factor.',
        );
    }

    public function testRenderTheHostViewForNewRecoveryCodes(): void
    {
        ['seed' => $seed] = $this->enroll();

        $this->module->views = ['recovery-codes' => dirname(__DIR__) . '/support/views/receipt.php'];
        $this->clock->timestamp += 30;

        $receipt = $this->page('codes', ['password' => self::PASSWORD, 'code' => $this->clock->code($seed)]);

        self::assertStringContainsString(
            '<p id="host-receipt" data-codes="8" data-title="Save your recovery codes">',
            $receipt,
            'A host view must replace the packaged receipt and receive the codes and title.',
        );
        self::assertStringContainsString(
            '<a href="/people/security">',
            $receipt,
            'A host view must receive the security route.',
        );
    }

    public function testReplaceCodesWhileTheHostRequiresTheFactor(): void
    {
        ['seed' => $seed, 'codes' => $old] = $this->enroll();

        $request = $this->app->getRequest();
        $session = $this->app->getSession();

        $this->decision = LoginDecision::REQUIRES_SECOND_FACTOR;

        $form = $this->page('codes');

        self::assertStringContainsString(
            '<h1>Replace recovery codes</h1>',
            $form,
            'The replacement form must carry its own heading.',
        );
        self::assertStringNotContainsString(
            'role="alert"',
            $form,
            'An unsubmitted form must not report a failure.',
        );
        self::assertSame(
            200,
            $this->app->getResponse()->getStatusCode(),
            'An unsubmitted form must render normally.',
        );

        $this->clock->timestamp += 30;

        $refused = $this->page('codes', ['password' => 'incorrect', 'code' => $this->clock->code($seed)]);

        self::assertSame(
            422,
            $this->app->getResponse()->getStatusCode(),
            'A wrong password must be reported as unprocessable.',
        );
        self::assertStringContainsString(
            'Check your password and enter a fresh code.',
            $refused,
            'Rejected credentials must be explained.',
        );
        self::assertStringContainsString(
            'href="/people/security"',
            $refused,
            'The owner must be able to leave the form.',
        );
        self::assertSame(
            0,
            substr_count($refused, '<li><code>'),
            'Rejected credentials must not print codes.',
        );

        $session->set(self::STATE, ['recovery' => 'stale ticket']);
        $request->getCsrfToken();

        $token = $session->get($request->csrfParam);
        $before = $this->owner();

        self::assertIsString(
            $token,
            'The fixture needs a token from before the change.',
        );

        $receipt = $this->page('codes', ['password' => self::PASSWORD, 'code' => $this->clock->code($seed)]);

        self::assertStringContainsString(
            '<h1>Save your recovery codes</h1>',
            $receipt,
            'The receipt must carry its own heading.',
        );
        self::assertSame(
            8,
            preg_match_all('/<li><code>([0-9A-F]{8}(?:-[0-9A-F]{8}){3})<\/code><\/li>/', $receipt, $printed),
            'The receipt must print eight codes in their grouped format.',
        );
        self::assertCount(
            8,
            array_unique($printed[1]),
            'The printed codes must be distinct.',
        );
        self::assertSame(
            [],
            array_intersect($printed[1], $old),
            'The receipt must print only new codes.',
        );
        self::assertStringContainsString(
            'href="/people/security"',
            $receipt,
            'The receipt must lead back to the security overview.',
        );
        self::assertFalse(
            $session->has(self::STATE),
            'A factor change must end any earlier recovery or setup flow.',
        );

        $after = $session->get($request->csrfParam);

        self::assertIsString(
            $after,
            'The session must hold a token after the change.',
        );
        self::assertFalse(
            hash_equals($token, $after),
            'A factor change must replace the request token.',
        );
        self::assertFalse(
            $before->validateAuthKey($this->owner()->getAuthKey()),
            'The current session must adopt the rotated key.',
        );
        self::assertStringContainsString(
            'Unused recovery codes: 8',
            $this->page('security'),
            'The current session must stay signed in after the change.',
        );
    }

    public function testThrowForbiddenHttpExceptionWhenAnOwnerWithoutADeviceReplacesCodes(): void
    {
        $this->expectException(ForbiddenHttpException::class);

        $this->dispatch('codes');
    }

    public function testThrowForbiddenHttpExceptionWhenRemovalHasNoAdmissionPolicy(): void
    {
        $this->enroll();

        $this->module->loginAdmission = null;

        $this->expectException(ForbiddenHttpException::class);

        $this->dispatch('disable');
    }

    public function testThrowNotFoundHttpExceptionWhenCodeReplacementHasNoAuthenticator(): void
    {
        $this->enroll();

        $this->module->authenticator = null;

        $this->expectException(NotFoundHttpException::class);

        $this->dispatch('codes');
    }
}
