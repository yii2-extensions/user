<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\functional;

use PHPUnit\Framework\Attributes\{DataProviderExternal, Group, PreserveGlobalState, RunTestsInSeparateProcesses};
use yii\web\{Response, UnauthorizedHttpException};
use yii2\extensions\user\session\action\AccountAction;
use yii2\extensions\user\tests\provider\ReturnUrlProvider;
use yii2\extensions\user\tests\support\FactorWebTestCase;

/**
 * Functional tests for the way of a guest through {@see AccountAction} to the sign-in form and back.
 *
 * {@see ReturnUrlProvider} for test case data providers.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ReturnUrlTest extends FactorWebTestCase
{
    private const string HOST = 'https://accounts.example.test';

    /**
     * @param string $stored Address that the application stored in the session.
     * @param string $expected Address after the sign-in.
     */
    #[DataProviderExternal(ReturnUrlProvider::class, 'addresses')]
    public function testFollowOnlyAddressesOfThisHost(string $stored, string $expected): void
    {
        $user = $this->app->getUser();

        $user->logout(false);
        $user->setReturnUrl($stored);

        self::assertSame(
            self::HOST . $expected,
            $this->location($this->dispatch('login', self::LOGIN)),
            'A sign-in must never leave the application.',
        );
    }

    /**
     * @param array<string, string> $headers Request headers.
     * @param array<string, string>|null $body Form fields, or `null` for GET.
     */
    #[DataProviderExternal(ReturnUrlProvider::class, 'requestsWithoutRedirect')]
    public function testKeepTheErrorForARequestThatCannotBeRedirected(array $headers, array|null $body): void
    {
        $user = $this->app->getUser();

        $user->logout(false);

        foreach ($headers as $name => $value) {
            $this
                ->app
                ->getRequest()
                ->getHeaders()
                ->set($name, $value);
        }

        try {
            $this->dispatch('profile', $body);

            self::fail(
                'The request must be refused.',
            );
        } catch (UnauthorizedHttpException $e) {
            self::assertSame(
                401,
                $e->statusCode,
                'The client must learn that it needs an account.',
            );
        }

        self::assertNull(
            $this->app->getSession()->get($user->returnUrlParam),
            'A refused request must not be remembered.',
        );
    }

    public function testRememberThePageOnlyOnce(): void
    {
        $user = $this->app->getUser();

        $user->logout(false);

        $this->dispatch('profile');
        $this->dispatch('login', self::LOGIN);

        $user->logout(false);

        self::assertSame(
            self::HOST . '/people/security',
            $this->location($this->dispatch('login', self::LOGIN)),
            'A later sign-in must open the configured route.',
        );
    }

    /**
     * @param array<string, string> $query Query parameters of the requested page.
     */
    #[DataProviderExternal(ReturnUrlProvider::class, 'pages')]
    public function testReturnToTheRequestedPageAfterSigningIn(string $route, array $query, string $expected): void
    {
        $this->module->enableAdministration = true;

        $this
            ->app
            ->getUser()
            ->logout(false);

        $this->expectRoute(
            $this->dispatch($route, query: $query),
            'login',
        );

        $this->page(
            'login',
            [
                ...self::LOGIN,
                'password' => 'incorrect',
            ],
        );

        self::assertSame(
            self::HOST . $expected,
            $this->location($this->dispatch('login', self::LOGIN)),
            'The visitor must return to the page and its parameters, also after a failed attempt.',
        );
    }

    public function testReturnToTheRequestedPageOnlyAfterTheSecondFactor(): void
    {
        ['seed' => $seed] = $this->enroll();

        $user = $this->app->getUser();

        $user->logout(false);

        $this->dispatch('profile');

        $this->expectRoute(
            $this->dispatch('login', self::LOGIN),
            'challenge',
        );

        self::assertTrue(
            $user->getIsGuest(),
            'The password alone must not open the page.',
        );

        $this->clock->timestamp += 30;

        self::assertSame(
            self::HOST . '/people/profile',
            $this->location($this->dispatch('challenge', ['code' => $this->clock->code($seed)])),
            'The second factor must lead to the requested page.',
        );
    }

    /**
     * Returns the target of a redirect.
     */
    private function location(Response|string $result): string
    {
        self::assertInstanceOf(
            Response::class,
            $result,
            'The visitor must be redirected.',
        );

        return (string) $result->getHeaders()->get('Location');
    }
}
