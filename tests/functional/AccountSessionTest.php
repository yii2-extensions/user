<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\functional;

use PHPUnit\Framework\Attributes\{Group, PreserveGlobalState, RunTestsInSeparateProcesses, TestWith};
use Yii;
use yii\db\Connection;
use yii\web\{UnauthorizedHttpException, User};
use yii2\extensions\user\session\{AccountIdentity, PasswordAuthentication};
use yii2\extensions\user\tests\support\WebTestCase;

use function print_r;
use function str_repeat;
use function time;

/**
 * Functional tests for session revalidation in {@see AccountIdentity} and password checks in
 * {@see PasswordAuthentication}.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AccountSessionTest extends WebTestCase
{
    public function testEndASessionWhoseKeyWasRevokedWithoutLoggingTheKey(): void
    {
        $owner = $this->member();

        $this->expectRoute(
            $this->dispatch('login', ['username' => 'member', 'password' => self::PASSWORD]),
            'security',
        );

        $this
            ->db
            ->createCommand()
            ->update('{{%identity}}', ['auth_key' => str_repeat('r', 32)], ['id' => $owner->getId()])
            ->execute();

        $this->nextRequest();

        try {
            $this->dispatch('security');

            self::fail(
                'A revoked session must not reach an owner page.',
            );
        } catch (UnauthorizedHttpException $exception) {
            self::assertSame(
                401,
                $exception->statusCode,
                'A revoked session must be asked to sign in.',
            );
        }

        $user = $this
            ->app
            ->getUser();

        self::assertTrue(
            $user->getIsGuest(),
            'The revoked session must become a guest.',
        );
        self::assertNull(
            $this->app->getSession()->get($user->idParam),
            'The revoked session must drop the account ID.',
        );
        self::assertStringNotContainsString(
            $owner->getAuthKey(),
            print_r(Yii::getLogger()->messages, true),
            'The stale session key must not reach the application log.',
        );
    }

    public function testKeepACurrentHashUnchangedAfterVerification(): void
    {
        $owner = $this->member();
        $stored = $this->storedHash($owner);

        self::assertNotNull(
            (new PasswordAuthentication())->verify('member', self::PASSWORD),
            'The current password must verify the account.',
        );
        self::assertSame(
            $stored,
            $this->storedHash($owner),
            'A hash that needs no upgrade must not be replaced.',
        );
    }

    public function testKeepASessionAcrossRequestsWhileItsKeyIsCurrent(): void
    {
        $owner = $this->member();

        $this->expectRoute(
            $this->dispatch('login', ['username' => 'member', 'password' => self::PASSWORD]),
            'security',
        );

        $this->nextRequest();

        self::assertStringContainsString(
            '/people/logout',
            $this->page('security'),
            'The owner page must render for the stored session.',
        );

        $identity = $this
            ->app
            ->getUser()
            ->getIdentity();

        self::assertInstanceOf(
            AccountIdentity::class,
            $identity,
            'The session must resolve to the account identity.',
        );
        self::assertSame(
            (string) $owner->getId(),
            (string) $identity->getId(),
            'The session must resolve to the account that signed in.',
        );
    }

    public function testLeaveAClosedSessionClosedWhenResolvingAnIdentity(): void
    {
        $owner = $this->member();

        $session = $this
            ->app
            ->getSession();

        self::assertFalse(
            $session->getIsActive(),
            'The fixture session must start closed.',
        );
        self::assertNotNull(
            AccountIdentity::findIdentity($owner->getId()),
            'An active account must resolve without a session.',
        );
        self::assertFalse(
            $session->getIsActive(),
            'Resolving an identity must not open the session.',
        );
    }

    public function testReauthenticateOnlyWithTheCurrentPasswordAndSessionKey(): void
    {
        $owner = $this->member();
        $authentication = new PasswordAuthentication();

        self::assertTrue(
            $authentication->reauthenticate($this->db, $owner, self::PASSWORD),
            'The current password must confirm the owner.',
        );
        self::assertFalse(
            $authentication->reauthenticate($this->db, $owner, self::PASSWORD . 'x'),
            'Another password must not confirm the owner.',
        );

        foreach ([null, '', [self::PASSWORD], 12_345_678] as $submitted) {
            self::assertFalse(
                $authentication->reauthenticate($this->db, $owner, $submitted),
                'Only non-empty text may be checked as a password.',
            );
        }

        $longest = str_repeat('p', 1024);

        $this->storeHash($owner, password_hash($longest, PASSWORD_ARGON2ID));

        self::assertTrue(
            $authentication->reauthenticate($this->db, $owner, $longest),
            'A password of 1024 bytes must still be checked.',
        );

        $this->storeHash($owner, password_hash($longest . 'p', PASSWORD_ARGON2ID));

        self::assertFalse(
            $authentication->reauthenticate($this->db, $owner, $longest . 'p'),
            'A password of 1025 bytes must be refused before hashing.',
        );

        $this->storeHash($owner, password_hash(self::PASSWORD, PASSWORD_ARGON2ID));
        $this
            ->db
            ->createCommand()
            ->update('{{%identity}}', ['auth_key' => str_repeat('r', 32)], ['id' => $owner->getId()])
            ->execute();

        self::assertFalse(
            $authentication->reauthenticate($this->db, $owner, self::PASSWORD),
            'A revoked session key must fail even with the current password.',
        );
    }

    public function testRefuseALegacyHashWhenTheIdentityHasNoSessionKey(): void
    {
        if ($this->db->getDriverName() === 'oci') {
            self::markTestSkipped('Oracle stores an empty text as null, which the session key column rejects.');
        }

        $owner = $this->member();
        $legacy = password_hash(self::PASSWORD, PASSWORD_ARGON2I);

        $this->storeHash($owner, $legacy);
        $this
            ->db
            ->createCommand()
            ->update('{{%identity}}', ['auth_key' => ''], ['id' => $owner->getId()])
            ->execute();

        self::assertNull(
            (new PasswordAuthentication())->verify('member', self::PASSWORD),
            'An identity without a session key must not be verified.',
        );
        self::assertSame(
            $legacy,
            $this->storedHash($owner),
            'An unusable identity must not have its hash upgraded.',
        );
    }

    public function testRefuseAnAccountBlockedWhileItsHashIsBeingUpgraded(): void
    {
        $owner = $this->member();
        $legacy = password_hash(self::PASSWORD, PASSWORD_ARGON2I);

        $this->storeHash($owner, $legacy);

        $block = function () use ($owner): void {
            $this
                ->db
                ->createCommand()
                ->update('{{%account}}', ['blocked_at' => time()], ['id' => $owner->getId()])
                ->execute();
        };

        $this->db->on(Connection::EVENT_BEGIN_TRANSACTION, $block);

        try {
            $identity = (new PasswordAuthentication())->verify('member', self::PASSWORD);
        } finally {
            $this->db->off(Connection::EVENT_BEGIN_TRANSACTION, $block);
        }

        self::assertNull(
            $identity,
            'An account blocked during the upgrade must not be verified.',
        );
        self::assertSame(
            $legacy,
            $this->storedHash($owner),
            'The refused upgrade must leave the stored hash unchanged.',
        );
    }

    public function testRefuseAnAmbiguousUsername(): void
    {
        $owner = $this->member();

        $this
            ->db
            ->createCommand()
            ->dropIndex('{{%uq_account_name}}', '{{%account}}')
            ->execute();
        $this
            ->db
            ->createCommand()
            ->insert('{{%identity}}', ['id' => 987_654, 'auth_key' => str_repeat('k', 32)])
            ->execute();
        $this
            ->db
            ->createCommand()
            ->insert(
                '{{%account}}',
                [
                    'id' => 987_654,
                    'username' => 'member',
                    'email' => 'twin@example.test',
                    'password_hash' => $this->storedHash($owner),
                    'confirmed_at' => time(),
                ],
            )
            ->execute();

        self::assertNull(
            (new PasswordAuthentication())->verify('member', self::PASSWORD),
            'A username that matches two accounts must not authenticate either.',
        );
    }

    public function testRejectASessionThatHoldsTheAccountWithoutAKey(): void
    {
        $id = $this->member()->getId();

        $this->remember($id, null);

        self::assertNull(
            AccountIdentity::findIdentity($id),
            'A session without a key must not resolve its account.',
        );
    }

    /**
     * Checks that a stale key is refused whether the driver and the session agree on the ID type or not.
     *
     * @param bool $storedAsText Whether the session holds the account ID as text.
     * @param bool $requestedAsText Whether Yii passes the account ID as text.
     */
    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function testRejectAStaleSessionKeyForIntegerAndTextIds(bool $storedAsText, bool $requestedAsText): void
    {
        $id = (int) $this->member()->getId();

        $this->remember($storedAsText ? (string) $id : $id, str_repeat('s', 32));

        self::assertNull(
            AccountIdentity::findIdentity($requestedAsText ? (string) $id : $id),
            'A stale key must not resolve the session account.',
        );
    }

    /**
     * Checks that malformed credentials are refused before any lookup or hashing.
     *
     * @param mixed $username Submitted username.
     * @param mixed $password Submitted password.
     */
    #[TestWith([null, self::PASSWORD])]
    #[TestWith(['', self::PASSWORD])]
    #[TestWith([['member'], self::PASSWORD])]
    #[TestWith([7, self::PASSWORD])]
    #[TestWith(['member', null])]
    #[TestWith(['member', ''])]
    #[TestWith(['member', [self::PASSWORD]])]
    #[TestWith(['member', 7])]
    public function testRejectMalformedCredentials(mixed $username, mixed $password): void
    {
        $this->member();

        self::assertNull(
            (new PasswordAuthentication())->verify($username, $password),
            'Only non-empty text credentials may be verified.',
        );
    }

    public function testRenderTheFailedFormForArrayCredentials(): void
    {
        $this->member();

        $markup = $this->page('login', ['username' => ['member'], 'password' => [self::PASSWORD]]);

        self::assertStringContainsString(
            'Unable to sign in with those credentials.',
            $markup,
            'Array credentials must fail like any other mismatch.',
        );
        self::assertSame(
            422,
            $this->app->getResponse()->getStatusCode(),
            'Array credentials must report a validation failure.',
        );
        self::assertTrue(
            $this->app->getUser()->getIsGuest(),
            'Array credentials must leave the visitor signed out.',
        );
    }

    /**
     * Checks that an ID that is neither an integer nor text never reaches the database.
     *
     * @param mixed $id Value that Yii could read from a tampered session.
     */
    #[TestWith([null])]
    #[TestWith([1.0])]
    #[TestWith([true])]
    #[TestWith([['1']])]
    public function testResolveNoIdentityForAnIdThatIsNeitherIntegerNorText(mixed $id): void
    {
        $this->member();

        self::assertNull(
            AccountIdentity::findIdentity($id),
            'Only integer and text IDs may be looked up.',
        );
    }

    public function testResolveNoIdentityForAnUnknownAccountInAnOpenSession(): void
    {
        $this->member();
        $this->remember(987_654, str_repeat('s', 32));

        self::assertNull(
            AccountIdentity::findIdentity(987_654),
            'An unknown session account must resolve to nothing.',
        );
    }

    public function testResolveTheIdentityWhenTheSessionHoldsNoUsableAccountId(): void
    {
        $owner = $this->member();

        $this->remember(['unexpected'], str_repeat('s', 32));

        self::assertNotNull(
            AccountIdentity::findIdentity($owner->getId()),
            'A malformed session ID must not be compared with the account.',
        );

        $this->remember(987_654, str_repeat('s', 32));

        self::assertNotNull(
            AccountIdentity::findIdentity($owner->getId()),
            'The key of another session account must not be checked against this one.',
        );
    }

    public function testResolveTheIdentityWhileTheSessionKeyIsCurrent(): void
    {
        $owner = $this->member();

        $this->remember($owner->getId(), $owner->getAuthKey());

        $identity = AccountIdentity::findIdentity($owner->getId());

        self::assertNotNull(
            $identity,
            'The current key must resolve the session account.',
        );
        self::assertSame(
            $owner->getAuthKey(),
            $identity->getAuthKey(),
            'The resolved identity must carry the stored key.',
        );
    }

    public function testUpgradeOnlyTheVerifiedAccountWhenTwoAccountsShareALegacyHash(): void
    {
        $first = $this->member('first');
        $second = $this->member('second');
        $legacy = password_hash(self::PASSWORD, PASSWORD_ARGON2I);

        $this->storeHash($first, $legacy);
        $this->storeHash($second, $legacy);

        $identity = (new PasswordAuthentication())->verify('first', self::PASSWORD);

        self::assertNotNull(
            $identity,
            'A shared legacy hash must not prevent the upgrade.',
        );
        self::assertSame(
            (string) $first->getId(),
            (string) $identity->getId(),
            'The verified identity must be the requested account.',
        );
        self::assertSame(
            'argon2id',
            password_get_info($this->storedHash($first))['algoName'],
            'The verified account must receive an Argon2id hash.',
        );
        self::assertSame(
            $legacy,
            $this->storedHash($second),
            'The other account must keep its stored hash.',
        );
    }

    public function testVerifyCredentialsUpToTheAcceptedLengthsAndOnlyAgainstArgon2(): void
    {
        $owner = $this->member();
        $authentication = new PasswordAuthentication();

        self::assertNotNull(
            $authentication->verify('member' . str_repeat(' ', 249), self::PASSWORD),
            'A username of 255 bytes must still be looked up.',
        );
        self::assertNull(
            $authentication->verify('member' . str_repeat(' ', 250), self::PASSWORD),
            'A username of 256 bytes must be refused.',
        );

        $longest = str_repeat('p', 1024);

        $this->storeHash($owner, password_hash($longest, PASSWORD_ARGON2ID));

        self::assertNotNull(
            $authentication->verify('member', $longest),
            'A password of 1024 bytes must still be checked.',
        );

        $this->storeHash($owner, password_hash($longest . 'p', PASSWORD_ARGON2ID));

        self::assertNull(
            $authentication->verify('member', $longest . 'p'),
            'A password of 1025 bytes must be refused before hashing.',
        );

        $this->storeHash($owner, password_hash(self::PASSWORD, PASSWORD_BCRYPT));

        self::assertNull(
            $authentication->verify('member', self::PASSWORD),
            'A hash outside the Argon2 family must never authenticate.',
        );
    }

    /**
     * Replaces the user component so that the next dispatch restores the identity from the session, as a new request.
     */
    private function nextRequest(): void
    {
        $this
            ->app
            ->set(
                'user',
                ['class' => User::class, 'identityClass' => AccountIdentity::class, 'enableAutoLogin' => false],
            );
    }

    /**
     * Opens the session and stores the values Yii keeps for a signed-in account.
     *
     * @param mixed $id Account ID as the session holds it.
     * @param string|null $key Session authentication key, or `null` to omit it.
     */
    private function remember(mixed $id, string|null $key): void
    {
        $user = $this
            ->app
            ->getUser();
        $session = $this
            ->app
            ->getSession();

        $session->open();
        $session->set($user->idParam, $id);

        if ($key === null) {
            $session->remove($user->authKeyParam);
        } else {
            $session->set($user->authKeyParam, $key);
        }
    }

    /**
     * Reads the stored password hash of a fixture account.
     *
     * @param AccountIdentity $owner Fixture account.
     */
    private function storedHash(AccountIdentity $owner): string
    {
        $hash = $this
            ->rows('account')
            ->select('password_hash')
            ->where(['id' => $owner->getId()])
            ->scalar($this->db);

        self::assertIsString(
            $hash,
            'The account must keep a password hash.',
        );

        return $hash;
    }

    /**
     * Replaces the stored password hash of a fixture account.
     *
     * @param AccountIdentity $owner Fixture account.
     * @param string $hash Complete password hash to store.
     */
    private function storeHash(AccountIdentity $owner, string $hash): void
    {
        $this
            ->db
            ->createCommand()
            ->update('{{%account}}', ['password_hash' => $hash], ['id' => $owner->getId()])
            ->execute();
    }
}
