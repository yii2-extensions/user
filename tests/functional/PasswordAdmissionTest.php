<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\functional;

use PHPUnit\Framework\Attributes\{DataProviderExternal, Group, PreserveGlobalState, RunTestsInSeparateProcesses};
use yii\web\Response;
use yii2\extensions\user\session\PasswordAdmission;
use yii2\extensions\user\tests\provider\PasswordAdmissionProvider;
use yii2\extensions\user\tests\support\FactorWebTestCase;

/**
 * Functional tests for {@see PasswordAdmission} as the only admission policy of the module.
 *
 * {@see PasswordAdmissionProvider} for test case data providers.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PasswordAdmissionTest extends FactorWebTestCase
{
    /**
     * @param string $suffix Text appended to the correct password.
     * @param string|null $route Module route after the submission, or `null` when the form is shown again.
     */
    #[DataProviderExternal(PasswordAdmissionProvider::class, 'submissions')]
    public function testAdmitAMatchingPasswordAndChallengeAnEnrolledAccount(
        bool $enrolled,
        string $suffix,
        string|null $route,
        bool $signedIn,
    ): void {
        $this->module->loginAdmission = new PasswordAdmission();

        if ($enrolled) {
            $this->enroll();
        }

        $user = $this->app->getUser();

        $user->logout(false);

        $result = $this->dispatch(
            'login',
            [
                'username' => 'member',
                'password' => self::PASSWORD . $suffix,
            ],
        );

        if ($route === null) {
            self::assertNotInstanceOf(
                Response::class,
                $result,
                'A wrong password must show the form again.',
            );
        } else {
            $this->expectRoute($result, $route);
        }

        self::assertSame(
            $signedIn,
            !$user->getIsGuest(),
            'Only an account without an authenticator may be signed in by its password.',
        );
    }
}
