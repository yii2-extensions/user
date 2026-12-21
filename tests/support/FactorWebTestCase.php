<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\support;

use yii2\extensions\user\factor\AccountFactors;
use yii2\extensions\user\session\AccountIdentity;

/**
 * Starts authenticator route tests with a signed-in owner, a private key ring and a controlled clock.
 */
abstract class FactorWebTestCase extends WebTestCase
{
    protected const array LOGIN = ['username' => 'member', 'password' => self::PASSWORD];

    protected const string STATE = 'yii2-user.factor:people';

    protected FactorClock $clock;

    /**
     * Completes setup for the signed-in owner, or for another account without touching the session.
     *
     * @param AccountIdentity|null $account Account to enroll instead of the signed-in owner.
     *
     * @return array{seed: string, codes: list<string>, identity: AccountIdentity} Device seed, printed codes and
     * the identity that enrollment rotated.
     */
    final protected function enroll(AccountIdentity|null $account = null): array
    {
        $owner = $account ?? $this->owner();
        $device = $this->module->authenticator;

        self::assertNotNull(
            $device,
            'The module must have an authenticator.',
        );

        $service = new AccountFactors($this->db, $device);
        $ticket = $service->begin($owner, self::PASSWORD);

        self::assertNotNull(
            $ticket,
            'The setup ticket must be issued.',
        );

        $setup = $service->provisioning($owner, $ticket);

        self::assertNotNull(
            $setup,
            'The setup key must be available.',
        );

        $result = $service->activate($owner, $ticket, $this->clock->code($setup['secret']));

        self::assertIsArray(
            $result,
            'The test authenticator must be active.',
        );

        if ($account === null) {
            $this
                ->app
                ->getUser()
                ->switchIdentity($result['identity']);
        }

        return ['seed' => $setup['secret'], 'codes' => $result['codes'], 'identity' => $result['identity']];
    }

    /**
     * Returns the account that the session currently holds.
     */
    final protected function owner(): AccountIdentity
    {
        $owner = $this->app->getUser()->getIdentity();

        self::assertInstanceOf(
            AccountIdentity::class,
            $owner,
            'The session must hold a signed-in owner.',
        );

        return $owner;
    }

    /**
     * Signs the owner out and passes the password step, leaving a guest with a pending challenge.
     */
    final protected function passwordStep(): void
    {
        $this
            ->app
            ->getUser()
            ->logout(false);

        $this->expectRoute(
            $this->dispatch('login', self::LOGIN),
            'challenge',
        );
    }

    /**
     * Starts each flow with a confirmed signed-in owner and a private key ring.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->clock = new FactorClock();

        $this->module->authenticator = $this->clock->device();

        $this
            ->app
            ->getUser()
            ->switchIdentity(StaffAccounts::enroll($this->db, 'member', self::PASSWORD));
    }

    /**
     * Replaces the stored session key, as any password or factor change on another device does.
     */
    final protected function supersedeSession(): void
    {
        $this
            ->db
            ->createCommand()
            ->update('{{%identity}}', ['auth_key' => bin2hex(random_bytes(16))], ['id' => $this->owner()->getId()])
            ->execute();
    }
}
