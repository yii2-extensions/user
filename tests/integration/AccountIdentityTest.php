<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\integration;

use PHPUnit\Framework\Attributes\{Group, TestWith};
use Yii;
use yii\console\Application;
use yii2\extensions\user\session\AccountIdentity;
use yii2\extensions\user\tests\support\DatabaseTestCase;

use function time;

/**
 * Integration tests for {@see AccountIdentity} outside a web request.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
final class AccountIdentityTest extends DatabaseTestCase
{
    public function testBuildAnIdentityFromAnIntegerOrTextKey(): void
    {
        $integer = AccountIdentity::fromRow(['id' => 7, 'auth_key' => 'integer-key']);
        $text = AccountIdentity::fromRow(['id' => '7', 'auth_key' => 'text-key']);

        self::assertNotNull(
            $integer,
            'An integer key with a session key must build an identity.',
        );
        self::assertSame(
            7,
            $integer->getId(),
            'An integer key must keep its type.',
        );
        self::assertSame(
            'integer-key',
            $integer->getAuthKey(),
            'The identity must carry the row session key.',
        );
        self::assertNotNull(
            $text,
            'A text key with a session key must build an identity.',
        );
        self::assertSame(
            '7',
            $text->getId(),
            'A text key must keep its type.',
        );
        self::assertTrue(
            $text->validateAuthKey('text-key'),
            'The identity must accept its own session key.',
        );
        self::assertFalse(
            $text->validateAuthKey('text-kez'),
            'The identity must refuse another session key.',
        );
        self::assertFalse(
            $text->validateAuthKey(null),
            'The identity must refuse a missing session key.',
        );
    }

    /**
     * Checks that a row without a usable key or session key builds no identity.
     *
     * @param array<array-key, mixed> $row Row that the identity table cannot produce.
     */
    #[TestWith([[]])]
    #[TestWith([['id' => 7]])]
    #[TestWith([['auth_key' => 'key']])]
    #[TestWith([['id' => 7, 'auth_key' => '']])]
    #[TestWith([['id' => 7, 'auth_key' => 12_345]])]
    #[TestWith([['id' => 7.0, 'auth_key' => 'key']])]
    #[TestWith([['id' => null, 'auth_key' => 'key']])]
    public function testBuildNoIdentityFromAMalformedRow(array $row): void
    {
        self::assertNull(
            AccountIdentity::fromRow($row),
            'A malformed row must not become an identity.',
        );
    }

    public function testLoadOnlyConfirmedAndUnblockedAccounts(): void
    {
        $owner = $this->member();
        $id = $owner->getId();

        $this
            ->db
            ->createCommand()
            ->update('{{%account}}', ['confirmed_at' => 1], ['id' => $id])
            ->execute();

        self::assertNotNull(
            AccountIdentity::load($this->db, $id),
            'Any positive confirmation time must mark the account as confirmed.',
        );

        $this
            ->db
            ->createCommand()
            ->update('{{%account}}', ['blocked_at' => time()], ['id' => $id])
            ->execute();

        self::assertNull(
            AccountIdentity::load($this->db, $id),
            'A blocked account must not resolve to an identity.',
        );

        $this
            ->db
            ->createCommand()
            ->update('{{%account}}', ['blocked_at' => 0, 'confirmed_at' => 0], ['id' => $id])
            ->execute();

        self::assertNull(
            AccountIdentity::load($this->db, $id),
            'An unconfirmed account must not resolve to an identity.',
        );
    }

    public function testResolveAnIdentityWithoutASessionOutsideAWebApplication(): void
    {
        $owner = $this->member();

        new Application(['id' => 'identity', 'basePath' => dirname(__DIR__), 'components' => ['db' => $this->db]]);

        try {
            $identity = AccountIdentity::findIdentity($owner->getId());

            self::assertNotNull(
                $identity,
                'An active account must resolve without a session component.',
            );
            self::assertSame(
                $owner->getAuthKey(),
                $identity->getAuthKey(),
                'The resolved identity must carry the stored key.',
            );
            self::assertNull(
                AccountIdentity::findIdentity(987_654),
                'An unknown account must resolve to nothing.',
            );
        } finally {
            Yii::$app = null;
        }
    }
}
