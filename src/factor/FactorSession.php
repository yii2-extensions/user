<?php

declare(strict_types=1);

namespace yii2\extensions\user\factor;

use SensitiveParameter;
use yii\web\Application;
use yii2\extensions\user\session\AccountIdentity;

use function hash;
use function hash_equals;
use function is_array;
use function is_int;
use function is_string;

/**
 * Separates guest password challenges, signed-in provisioning and recovery authorization per module mount.
 */
final readonly class FactorSession
{
    private string $name;

    /**
     * Scopes temporary sign-in and enrollment state to one module mount.
     *
     * @param Application $app Current web request and its server-side session.
     * @param string $mount Unique module ID, including any parent modules.
     */
    public function __construct(private Application $app, string $mount)
    {
        $this->name = "yii2-user.factor:{$mount}";
    }

    /**
     * Rotates the guest session after a verified password. No identity or secret is stored in the challenge.
     *
     * @param AccountIdentity $identity Password-verified account awaiting a second proof.
     * @param Authenticator $device Configured authenticator supplying the verification clock.
     */
    public function challenge(AccountIdentity $identity, Authenticator $device): void
    {
        $session = $this->app->getSession();

        $session->open();
        $session->regenerateID(true);

        $this->app->getRequest()->getCsrfToken(true);

        $session->set(
            $this->name,
            [
                'id' => $identity->getId(),
                'binding' => $this->binding($identity),
                'expires' => $device->now() + AccountFactors::LIFETIME,
                'remaining' => 5,
            ],
        );
    }

    /**
     * Ends any previous login, setup or recovery flow on this mount.
     */
    public function clear(): void
    {
        $this->app->getSession()->remove($this->name);
    }

    /**
     * Resolves a live challenge and charges a submission before it can verify any credential.
     *
     * @param Authenticator $device Host key ring and verification clock.
     * @param bool $submit Whether this request attempts a factor proof.
     *
     * @return AccountIdentity|null Password-verified guest identity, never assigned to Yii's user component here.
     */
    public function pending(Authenticator $device, bool $submit): AccountIdentity|null
    {
        $session = $this->app->getSession();

        $state = $session->get($this->name);

        $state = is_array($state) ? $state : [];

        $id = $state['id'] ?? null;
        $binding = $state['binding'] ?? null;
        $expires = $state['expires'] ?? null;
        $remaining = $state['remaining'] ?? null;

        if (
            (!is_int($id) && !is_string($id)) || !is_string($binding) || !is_int($expires) || !is_int($remaining)
            || $expires <= $device->now() || $remaining < 1
        ) {
            $this->clear();

            return null;
        }

        $identity = AccountIdentity::load($this->app->getDb(), $id);

        if ($identity === null || !hash_equals($binding, $this->binding($identity))) {
            $this->clear();

            return null;
        }

        if ($submit) {
            $session->set(
                $this->name,
                [
                    ...$state,
                    'remaining' => $remaining - 1,
                ],
            );
        }

        return $identity;
    }

    /**
     * Stores only the sealed replacement ticket following a successful recovery login.
     *
     * @param string $ticket Sealed, time-limited permission to replace a lost device.
     */
    public function recovered(#[SensitiveParameter] string $ticket): void
    {
        $this->app->getSession()->set(
            $this->name,
            ['recovery' => $ticket],
        );
    }

    /**
     * Reads a sealed replacement ticket. The account service checks its owner, binding and expiry.
     */
    public function recovery(): string|null
    {
        return $this->ticket('recovery');
    }

    /**
     * Reads the pending enrollment ciphertext, if any.
     */
    public function setup(): string|null
    {
        return $this->ticket('setup');
    }

    /**
     * Replaces the session's previous ticket with the freshly authorized pending enrollment.
     *
     * @param string $ticket Sealed enrollment state for the current owner.
     */
    public function startSetup(#[SensitiveParameter] string $ticket): void
    {
        $this->app->getSession()->set(
            $this->name,
            ['setup' => $ticket],
        );
    }

    /**
     * Binds the password proof to this mount, session, account and authentication key generation.
     *
     * @param AccountIdentity $identity Account that passed password verification.
     */
    private function binding(AccountIdentity $identity): string
    {
        return hash(
            'sha256',
            "{$this->name}\0" . $this->app->getSession()->getId() . "\0"
            . $identity->getId() . "\0" . $identity->getAuthKey(),
        );
    }

    /**
     * Reads a ticket without confusing guest and authenticated session states.
     *
     * @param string $key Mount-specific session key for setup or recovery.
     */
    private function ticket(string $key): string|null
    {
        $state = $this->app->getSession()->get($this->name);

        return is_array($state) && is_string($state[$key] ?? null) ? $state[$key] : null;
    }
}
