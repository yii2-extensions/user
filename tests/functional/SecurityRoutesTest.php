<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\functional;

use PHPUnit\Framework\Attributes\{Group, PreserveGlobalState, RunTestsInSeparateProcesses};
use yii\web\UnauthorizedHttpException;
use yii2\extensions\user\session\action\SecurityAction;
use yii2\extensions\user\session\LoginDecision;
use yii2\extensions\user\tests\support\{FactorWebTestCase, StaffAccess, StaffAccounts};

/**
 * Functional tests for {@see SecurityAction} listing only the operations available to the owner.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SecurityRoutesTest extends FactorWebTestCase
{
    private const string CODES = 'href="/people/codes"';

    private const string DISABLE = 'href="/people/disable"';

    private const string SETUP = 'href="/people/setup"';

    public function testCountOnlyTheUnusedRecoveryCodesOfTheOwner(): void
    {
        $this->enroll(StaffAccounts::enroll($this->db, 'other', self::PASSWORD));

        self::assertStringNotContainsString(
            'Unused recovery codes',
            $this->page('security'),
            'An owner without a device must not see a code count.',
        );

        ['codes' => $codes] = $this->enroll();

        self::assertArrayHasKey(
            0,
            $codes,
            'A first recovery code must be printed.',
        );
        self::assertStringContainsString(
            'Unused recovery codes: 8',
            $this->page('security'),
            'The count must exclude the codes of other accounts.',
        );

        $this->passwordStep();

        $this->expectRoute(
            $this->dispatch('challenge', ['code' => $codes[0], 'mode' => 'recovery']),
            'security',
        );

        self::assertStringContainsString(
            'Unused recovery codes: 7',
            $this->page('security'),
            'A consumed code must leave the count.',
        );
    }

    public function testLinkAccountDetailsOnlyWhenTheHostEnablesThem(): void
    {
        $overview = $this->page('security');

        self::assertStringContainsString(
            'href="/people/profile"',
            $overview,
            'An enabled profile must be linked.',
        );
        self::assertStringContainsString(
            'href="/people/email"',
            $overview,
            'A configured address change must be linked.',
        );
        self::assertStringContainsString(
            'action="/people/logout"',
            $overview,
            'The owner must be able to sign out.',
        );

        $this->module->enableProfile = false;
        $this->module->emailChange = null;

        $overview = $this->page('security');

        self::assertStringNotContainsString(
            'href="/people/profile"',
            $overview,
            'A disabled profile must not be linked.',
        );
        self::assertStringNotContainsString(
            'href="/people/email"',
            $overview,
            'An unavailable address change must not be linked.',
        );
    }

    public function testLinkTheDirectoryOnlyForAuthorizedStaffWhenEnabled(): void
    {
        $id = $this->owner()->getId();
        $user = $this->app->getUser();

        $user->accessChecker = new StaffAccess($id, $id, ['accounts.view']);

        self::assertStringNotContainsString(
            'href="/people/admin"',
            $this->page('security'),
            'A disabled directory must not be linked, even for staff.',
        );

        $this->module->enableAdministration = true;

        self::assertStringContainsString(
            'href="/people/admin"',
            $this->page('security'),
            'An enabled directory must be linked for staff.',
        );

        $user->accessChecker = new StaffAccess($id, $id);

        self::assertStringNotContainsString(
            'href="/people/admin"',
            $this->page('security'),
            'An enabled directory must not be linked without the grant.',
        );
    }

    public function testOfferOnlyTheFactorOperationsAvailableToTheOwner(): void
    {
        $device = $this->module->authenticator;

        $overview = $this->page('security');

        self::assertStringContainsString(
            'Off. Your password is the only sign-in step.',
            $overview,
            'An owner without a device must see the password-only status.',
        );
        self::assertStringContainsString(
            self::SETUP,
            $overview,
            'An owner without a device must be offered setup.',
        );
        self::assertStringContainsString(
            'Set up an authenticator',
            $overview,
            'A first setup must be labelled as such.',
        );
        self::assertStringNotContainsString(
            self::CODES,
            $overview,
            'Codes cannot be replaced without a device.',
        );
        self::assertStringNotContainsString(
            self::DISABLE,
            $overview,
            'A factor cannot be removed without a device.',
        );

        $this->module->authenticator = null;

        self::assertStringNotContainsString(
            self::SETUP,
            $this->page('security'),
            'Setup must not be offered without a key ring.',
        );

        $this->module->authenticator = $device;

        $this->enroll();

        $overview = $this->page('security');

        self::assertStringContainsString(
            'On. Use your password and an authenticator code to sign in.',
            $overview,
            'An enrolled owner must see the two-step status.',
        );
        self::assertStringNotContainsString(
            self::SETUP,
            $overview,
            'An enrolled owner must not be offered setup outside recovery.',
        );
        self::assertStringNotContainsString(
            'Start replacing your authenticator within five minutes',
            $overview,
            'The replacement notice belongs to recovery logins only.',
        );
        self::assertStringContainsString(
            self::CODES,
            $overview,
            'An enrolled owner must be able to replace codes.',
        );
        self::assertStringContainsString(
            self::DISABLE,
            $overview,
            'Removal must be offered while the host allows password-only access.',
        );

        $this->decision = LoginDecision::REQUIRES_SECOND_FACTOR;

        $overview = $this->page('security');

        self::assertStringContainsString(
            self::CODES,
            $overview,
            'A required factor must still allow replacing codes.',
        );
        self::assertStringNotContainsString(
            self::DISABLE,
            $overview,
            'Removal must not be offered while the host requires the factor.',
        );

        $this->decision = LoginDecision::COMPLETE;
        $this->module->loginAdmission = null;

        self::assertStringNotContainsString(
            self::DISABLE,
            $this->page('security'),
            'Removal must not be offered without an admission policy.',
        );

        $this->module->loginAdmission = $this;
        $this->module->authenticator = null;

        $overview = $this->page('security');

        self::assertStringContainsString(
            'On. Use your password and an authenticator code to sign in.',
            $overview,
            'A missing key ring must not hide the enrollment.',
        );

        foreach ([self::SETUP, self::CODES, self::DISABLE] as $link) {
            self::assertStringNotContainsString(
                $link,
                $overview,
                'No factor operation may be offered without a key ring.',
            );
        }
    }

    public function testThrowUnauthorizedHttpExceptionWhenTheSessionIsSuperseded(): void
    {
        $this->supersedeSession();

        $this->expectException(UnauthorizedHttpException::class);

        $this->dispatch('security');
    }
}
