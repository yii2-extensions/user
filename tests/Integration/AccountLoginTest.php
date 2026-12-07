<?php

declare(strict_types=1);

namespace Yii\User\Tests\Integration;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use yii\web\Application;
use Yii\User\AccountsModule;
use Yii\User\Session\AccountIdentity;
use Yii\User\Session\Action\LoginAction;
use Yii\User\Session\LoginAdmission;
use Yii\User\Session\LoginDecision;

/**
 * Integration tests for {@see LoginAction} through the Yii application router.
 */
final class AccountLoginTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testRenderStandaloneLoginForm(): void
    {
        define('YII_ENABLE_ERROR_HANDLER', false);

        $_SERVER['REQUEST_METHOD'] = 'GET';

        $app = new Application(
            [
                'id' => 'account-login-test',
                'basePath' => dirname(__DIR__),
                'vendorPath' => dirname(__DIR__, 2) . '/vendor',
                'modules' => [
                    'account' => [
                        'class' => AccountsModule::class,
                        'loginAdmission' => new class () implements LoginAdmission {
                            public function decide(AccountIdentity $identity): LoginDecision
                            {
                                return LoginDecision::Deny;
                            }
                        },
                    ],
                ],
                'components' => [
                    'request' => [
                        'cookieValidationKey' => bin2hex(random_bytes(32)),
                        'scriptFile' => __FILE__,
                        'scriptUrl' => '/index.php',
                    ],
                    'urlManager' => [
                        'enablePrettyUrl' => true,
                        'showScriptName' => false,
                        'scriptUrl' => '/index.php',
                        'baseUrl' => '',
                    ],
                    'user' => ['identityClass' => AccountIdentity::class, 'enableAutoLogin' => false],
                ],
            ],
        );

        $markup = $app->runAction('account/login');

        self::assertInstanceOf(
            LoginAction::class,
            $app->requestedAction,
            'The route must resolve to the package action.',
        );
        self::assertIsString(
            $markup,
            'The response body must be HTML.',
        );

        $markers = [
            'action="/account/login"' => 'The form must submit to the mounted module.',
            'method="post"' => "The form must submit with 'POST'.",
            'name="_csrf"' => 'The form must include the CSRF field.',
            'name="username"' => 'The username field must have a name.',
            'name="password"' => 'The password field must have a name.',
            'type="password"' => 'The password field must mask typed input.',
            'type="submit"' => 'The button must submit the form.',
        ];

        foreach ($markers as $marker => $message) {
            self::assertStringContainsString(
                $marker,
                $markup,
                $message,
            );
        }
    }
}
