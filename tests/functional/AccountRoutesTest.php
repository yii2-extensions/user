<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\functional;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\{Group, PreserveGlobalState, RunTestsInSeparateProcesses};
use Yii;
use yii\helpers\FileHelper;
use yii\web\{
    BadRequestHttpException,
    ForbiddenHttpException,
    NotFoundHttpException,
    TooManyRequestsHttpException,
    UnauthorizedHttpException,
    User,
    UserEvent,
};
use yii2\extensions\user\AccountsModule;
use yii2\extensions\user\tests\support\WebTestCase;

/**
 * Functional tests for the sign-in, recovery, email and profile routes of {@see AccountsModule}.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AccountRoutesTest extends WebTestCase
{
    public function testEncodeHostileProfileValuesAndApplicationName(): void
    {
        $hostile = '<script>alert("x")</script>\' onmouseover="alert(1)"';

        $this
            ->app
            ->name = $hostile;

        $this
            ->app
            ->getUser()
            ->switchIdentity($this->member());

        $fields = [
            'first_name' => $hostile,
            'location' => '"><img src=x onerror=alert(1)>',
            'bio' => "</textarea>{$hostile}",
        ];

        $this->expectRoute(
            $this->dispatch('profile', ['profile' => $fields]),
            'profile',
        );

        $markup = $this->page('profile');

        self::assertStringNotContainsString(
            '<script>',
            $markup,
            'Stored markup must not reach the page unencoded.',
        );
        self::assertStringNotContainsString(
            '<img src=x',
            $markup,
            'An attribute breakout must stay encoded.',
        );
        self::assertStringNotContainsString(
            '</textarea><script',
            $markup,
            'The textarea content must stay encoded.',
        );

        $page = self::document($markup);

        self::assertSame(
            $hostile,
            $page->evaluate('string(//*[@class="ua-owner"])'),
            'The application name must be text.',
        );
        self::assertSame(
            $hostile,
            $page->evaluate('string(//input[@name="profile[first_name]"]/@value)'),
            'The first name must round-trip as an attribute value.',
        );
        self::assertSame(
            $fields['location'],
            $page->evaluate('string(//input[@name="profile[location]"]/@value)'),
            'The location must round-trip as an attribute value.',
        );
        self::assertSame(
            $fields['bio'],
            $page->evaluate('string(//textarea[@name="profile[bio]"])'),
            'The biography must round-trip as textarea text.',
        );
        self::assertSame(
            0.0,
            $page->evaluate('count(//script | //img)'),
            'No element may come from stored values.',
        );
    }

    public function testEndTheSessionAndRedirectToLoginAfterLogout(): void
    {
        $this->member();

        $this->expectRoute(
            $this->dispatch('login', ['username' => 'member', 'password' => self::PASSWORD]),
            'security',
        );

        $user = $this
            ->app
            ->getUser();

        self::assertFalse(
            $user->getIsGuest(),
            'The fixture must start signed in.',
        );

        $this->expectRoute(
            $this->dispatch('logout', []),
            'login',
        );

        self::assertTrue(
            $user->getIsGuest(),
            'The account must be signed out.',
        );
        self::assertNull(
            $this->app->getSession()->get($user->idParam),
            'The session must no longer hold the identity.',
        );

        $this->expectException(UnauthorizedHttpException::class);
        $this->dispatch('security');
    }

    public function testKeepSubmittedProfileFieldsAfterARejectedUpdate(): void
    {
        $this
            ->app
            ->getUser()
            ->switchIdentity($this->member());

        $this->expectRoute(
            $this->dispatch('profile', ['profile' => ['first_name' => 'Sam', 'location' => 'Madrid']]),
            'profile',
        );

        $markup = $this->dispatch(
            'profile',
            ['profile' => ['bio' => 'Draft biography', 'timezone' => 'Nowhere/Invalid', 'id' => '9', 'location' => ['x']]],
        );

        self::assertIsString(
            $markup,
            'A rejected update must render the form again.',
        );
        self::assertSame(
            422,
            $this->app->getResponse()->getStatusCode(),
            'A rejected update must report a validation failure.',
        );

        $page = self::document($markup);

        self::assertSame(
            'Draft biography',
            $page->evaluate('string(//textarea[@name="profile[bio]"])'),
            'The unsaved biography must stay in the form.',
        );
        self::assertSame(
            'Nowhere/Invalid',
            $page->evaluate('string(//input[@name="profile[timezone]"]/@value)'),
            'The rejected time zone must stay available for correction.',
        );
        self::assertSame(
            'Sam',
            $page->evaluate('string(//input[@name="profile[first_name]"]/@value)'),
            'An omitted field must show its saved value.',
        );
        self::assertSame(
            'Madrid',
            $page->evaluate('string(//input[@name="profile[location]"]/@value)'),
            'A non-text submission must fall back to the saved value.',
        );
        self::assertSame(
            0.0,
            $page->evaluate('count(//*[@name="profile[id]"])'),
            'A field outside the allowlist must not be rendered.',
        );
        self::assertNull(
            $this->rows('profile')->select('bio')->scalar($this->db),
            'A rejected update must not be saved.',
        );
    }

    public function testOfferOnlyAllowlistedTextToAHostProfileViewAfterARejectedUpdate(): void
    {
        $directory = sys_get_temp_dir() . '/user-host-profile-' . bin2hex(random_bytes(12));

        FileHelper::createDirectory($directory, 0o700);

        $this
            ->app
            ->getUser()
            ->switchIdentity($this->member());

        try {
            file_put_contents(
                $directory . '/profile.php',
                '<p id="host-fields"><?= yii\helpers\Html::encode(implode(",", array_keys($fields))) ?></p>',
            );

            Yii::setAlias('@hostProfile', $directory);

            $this->module->views = ['profile' => '@hostProfile/profile.php'];

            $markup = $this->page(
                'profile',
                ['profile' => ['bio' => 'Draft', 'timezone' => 'Nowhere/Invalid', 'id' => '9', 'location' => ['x']]],
            );
        } finally {
            FileHelper::removeDirectory($directory);
        }

        self::assertSame(
            'bio,timezone',
            self::document($markup)->evaluate('string(//p[@id="host-fields"])'),
            'A host view must receive only allowlisted text fields.',
        );
    }

    public function testRenderHostViewAndLayoutOverrides(): void
    {
        $directory = sys_get_temp_dir() . '/user-host-views-' . bin2hex(random_bytes(12));

        FileHelper::createDirectory($directory, 0o700);

        try {
            file_put_contents(
                $directory . '/recover.php',
                '<p id="host-view"><?= yii\helpers\Html::encode($title) ?></p>',
            );
            file_put_contents(
                $directory . '/layout.php',
                '<main id="host-layout" data-title="<?= yii\helpers\Html::encode($title) ?>"><?= $content ?></main>',
            );

            Yii::setAlias('@hostViews', $directory);

            $this->module->views = ['recover' => '@hostViews/recover.php'];
            $this->module->viewLayout = '@hostViews/layout.php';

            $markup = $this->page('recover');
        } finally {
            FileHelper::removeDirectory($directory);
        }

        $page = self::document($markup);

        self::assertSame(
            'Forgot your password?',
            $page->evaluate('string(//main[@id="host-layout"]/p[@id="host-view"])'),
            'The host view must render inside the host layout.',
        );
        self::assertSame(
            'Forgot your password?',
            $page->evaluate('string(//main/@data-title)'),
            'The host layout must receive the page title.',
        );
        self::assertSame(
            0.0,
            $page->evaluate('count(//form | //*[@class="ua-folio"])'),
            'Packaged markup must not render.',
        );
    }

    public function testRequireCsrfBeforeEveryLifecycleMutation(): void
    {
        $routes = [
            'login',
            'logout',
            'register',
            'confirm',
            'resend',
            'recover',
            'reset',
            'profile',
            'email',
            'verify-email',
            'challenge',
            'setup',
            'codes',
            'disable',
            'admin-block',
            'admin-reset',
            'admin-unblock',
        ];

        foreach ($routes as $route) {
            try {
                $this->dispatch($route, [], csrf: false);

                self::fail(
                    "The '$route' route must reject a missing token.",
                );
            } catch (BadRequestHttpException $exception) {
                self::assertSame(
                    400,
                    $exception->statusCode,
                    "The '$route' route must fail before dispatch.",
                );
                self::assertSame(
                    'no-store',
                    $this->app->getResponse()->getHeaders()->get('Cache-Control'),
                    "The '$route' rejection must not be cached.",
                );
            }
        }

        self::assertSame(
            [],
            $this->mail->messages,
            'No mail may leave the application before CSRF validation.',
        );
        self::assertFalse(
            $this->rows('identity')->exists($this->db),
            'A missing token must prevent registration.',
        );
    }

    public function testResetDoesNotSignInTheAccount(): void
    {
        $this->member();

        self::assertStringContainsString(
            '/people/recover',
            $this->page('login'),
            'Sign-in must offer recovery.',
        );
        self::assertStringContainsString(
            'name="email"',
            $this->page('recover'),
            'The request form needs an address.',
        );

        $this->expectRoute(
            $this->dispatch('recover', ['email' => 'member@example.test']),
            'recover',
        );

        self::assertCount(
            1,
            $this->mail->messages,
            'A confirmed member must receive a reset link.',
        );

        $link = ['token' => $this->mail->messages[0]['token']];

        $markup = $this->page('reset', query: $link);

        self::assertStringContainsString(
            'new-password',
            $markup,
            'The reset form must accept a new password.',
        );
        self::assertTrue(
            $this->rows('account_link')->exists($this->db),
            'GET must preserve the outstanding link.',
        );
        $this->expectRoute(
            $this->dispatch('reset', $link + ['password' => 'new synthetic password']),
            'reset'
        );
        self::assertTrue(
            $this->app->getUser()->getIsGuest(),
            'The account must sign in again after a reset.',
        );
        self::assertStringContainsString(
            'Password updated',
            $this->page('reset'),
            'The clean URL must show a receipt.',
        );
        self::assertFalse(
            $this->rows('account_link')->exists($this->db),
            'The link must expire on the first reset.',
        );
    }

    public function testShowTheProfileReceiptOnlyOnTheFirstPageAfterASave(): void
    {
        $this
            ->app
            ->getUser()
            ->switchIdentity($this->member());

        self::assertStringNotContainsString(
            'Profile saved.',
            $this->page('profile'),
            'A profile that was not saved must not show a receipt.',
        );

        $this->expectRoute(
            $this->dispatch('profile', ['profile' => ['first_name' => 'Sam']]),
            'profile',
        );

        self::assertStringContainsString(
            'Profile saved.',
            $this->page('profile'),
            'The page after a save must show the receipt.',
        );
        self::assertStringNotContainsString(
            'Profile saved.',
            $this->page('profile'),
            'The receipt must be shown only once.',
        );
    }

    public function testSignInWithANonCanonicalSpellingOfTheUsername(): void
    {
        $this->member();

        $this->expectRoute(
            $this->dispatch('login', ['username' => ' Member ', 'password' => self::PASSWORD]),
            'security',
        );

        self::assertFalse(
            $this->app->getUser()->getIsGuest(),
            'The canonical account must be signed in.',
        );
    }

    public function testThrowForbiddenHttpExceptionWhenASignedInVisitorOpensAGuestLink(): void
    {
        $this
            ->app
            ->getUser()
            ->switchIdentity($this->member());

        $this->expectException(ForbiddenHttpException::class);
        $this->expectExceptionMessage('Sign out before using this account link.');

        $this->dispatch('recover');
    }

    public function testThrowForbiddenHttpExceptionWhenASignedInVisitorRequestsConfirmation(): void
    {
        $this
            ->app
            ->getUser()
            ->switchIdentity($this->member());

        $this->expectException(ForbiddenHttpException::class);
        $this->expectExceptionMessage('Email confirmation is only available to guests.');

        $this->dispatch('confirm');
    }

    public function testThrowForbiddenHttpExceptionWhenTheHostVetoesLogout(): void
    {
        $user = $this
            ->app
            ->getUser();

        $user->switchIdentity($this->member());
        $user->on(
            User::EVENT_BEFORE_LOGOUT,
            static function (UserEvent $event): void {
                $event->isValid = false;
            },
        );

        try {
            $this->dispatch('logout', []);

            self::fail(
                'A vetoed logout must not redirect as if it succeeded.',
            );
        } catch (ForbiddenHttpException $exception) {
            self::assertSame(
                'Unable to sign out.',
                $exception->getMessage(),
                'The failure must report the refused logout.',
            );
            self::assertFalse(
                $user->getIsGuest(),
                'A vetoed logout must keep the session.',
            );
        }
    }

    public function testThrowNotFoundHttpExceptionWhenProfileEditingIsDisabled(): void
    {
        $this
            ->app
            ->getUser()
            ->switchIdentity($this->member());

        $this->module->enableProfile = false;

        $this->expectException(NotFoundHttpException::class);

        $this->dispatch('profile');
    }

    public function testThrowTooManyRequestsHttpExceptionWhenTheRouteLimitIsExhausted(): void
    {
        $request = ['email' => 'unknown@example.test'];

        for ($attempt = 1; $attempt <= 30; ++$attempt) {
            $this->expectRoute($this->dispatch('recover', $request), 'recover');
        }

        $this->switchClient('127.0.0.2');
        $this->expectRoute($this->dispatch('recover', $request), 'recover');
        $this->switchClient('127.0.0.1');
        $this->dispatch('login', ['username' => 'unknown', 'password' => self::PASSWORD]);

        self::assertSame(
            422,
            $this->app->getResponse()->getStatusCode(),
            'Another route must keep its own window.',
        );

        $this->expectException(TooManyRequestsHttpException::class);

        $this->dispatch('recover', $request);
    }

    public function testThrowUnauthorizedHttpExceptionForGuestAdministration(): void
    {
        $this->module->enableAdministration = true;

        $this->expectException(UnauthorizedHttpException::class);
        $this->expectExceptionMessage('Sign in first.');

        $this->dispatch('admin');
    }

    public function testThrowUnauthorizedHttpExceptionForGuestLogout(): void
    {
        $this->expectException(UnauthorizedHttpException::class);
        $this->expectExceptionMessage('Sign in first.');

        $this->dispatch('logout', []);
    }

    public function testThrowUnauthorizedHttpExceptionForGuestProfile(): void
    {
        $this->expectException(UnauthorizedHttpException::class);

        $this->dispatch('profile');
    }

    public function testUpgradeAnArgon2iHashThenChangeProfileAndVerifyEmail(): void
    {
        $id = $this
            ->member()
            ->getId();

        $this
            ->db
            ->createCommand()
            ->update('{{%account}}', ['password_hash' => password_hash(self::PASSWORD, 'argon2i')], ['id' => $id])
            ->execute();
        $this
            ->db
            ->createCommand()
            ->insert('{{%profile}}', ['id' => $id, 'first_name' => 'Sam'])
            ->execute();

        $this->expectRoute(
            $this->dispatch('login', ['username' => 'member', 'password' => self::PASSWORD]),
            'security',
        );

        $hash = $this
            ->rows('account')
            ->select('password_hash')
            ->where(['id' => $id])
            ->scalar($this->db);

        self::assertIsString(
            $hash,
            'The account must keep a password hash.',
        );
        self::assertSame(
            'argon2id',
            password_get_info($hash)['algoName'],
            'Login must upgrade the old Argon2i hash.',
        );
        self::assertStringContainsString(
            'Sam',
            $this->page('profile'),
            'The profile must include the stored name.',
        );

        $this->expectRoute(
            $this->dispatch('profile', ['profile' => ['first_name' => 'River']]),
            'profile',
        );

        self::assertStringContainsString(
            'River',
            $this->page('profile'),
            'The new name must be visible after save.',
        );
        self::assertStringContainsString(
            'current-password',
            $this->page('email'),
            'Changing email needs a password.',
        );

        $this->expectRoute(
            $this->dispatch('email', ['email' => 'new@example.test', 'password' => self::PASSWORD]),
            'email',
        );

        self::assertCount(
            1,
            $this->mail->messages,
            'Only the proposed address must receive a link.',
        );

        $link = ['token' => $this->mail->messages[0]['token']];

        $markup = $this->page('verify-email', query: $link);

        self::assertStringContainsString(
            '/people/verify-email',
            $markup,
            'The verification form must use its local route.',
        );
        self::assertFalse(
            $this->app->getUser()->getIsGuest(),
            'Opening the link must preserve the session.',
        );

        $this->expectRoute(
            $this->dispatch('verify-email', $link),
            'login',
        );

        self::assertTrue(
            $this->app->getUser()->getIsGuest(),
            'The changed address must end the previous session.',
        );
    }

    /**
     * Parses a rendered page for assertions on decoded text and attribute values.
     *
     * @param string $markup HTML returned by the action.
     */
    private static function document(string $markup): DOMXPath
    {
        $document = new DOMDocument();

        self::assertNotSame(
            '',
            $markup,
            'The rendered account page must not be empty.',
        );
        self::assertTrue(
            $document->loadHTML($markup, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING),
            'The rendered account page must be parseable as HTML.',
        );

        return new DOMXPath($document);
    }
}
