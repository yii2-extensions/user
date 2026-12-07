<?php

declare(strict_types=1);

namespace Yii\User\Session;

use SensitiveParameter;
use Yii;
use yii\db\Connection;
use yii\db\Query;
use yii\web\IdentityInterface;

/**
 * Uses an active account's stable identity ID and persisted session auth key.
 */
final readonly class AccountIdentity implements IdentityInterface
{
    private function __construct(
        private int|string $id,
        #[SensitiveParameter] private string $authKey,
    ) {}

    /**
     * Reloads only an active account for a previously established session.
     *
     * @param mixed $id The session identity ID.
     */
    public static function findIdentity($id): self|null
    {
        if (!is_int($id) && !is_string($id)) {
            return null;
        }

        $row = self::activeRecords()->andWhere(['i.id' => $id])->one(self::db());

        return $row === false ? null : self::fromRow($row);
    }

    /**
     * The account package does not authenticate access tokens.
     *
     * @param mixed $token Unused token.
     * @param mixed $type Unused token type.
     */
    public static function findIdentityByAccessToken(#[SensitiveParameter] $token, $type = null): null
    {
        return null;
    }

    /** @return int|string The persisted identity primary key. */
    public function getId(): int|string
    {
        return $this->id;
    }

    /** @return string The key Yii uses to bind this identity to its session. */
    public function getAuthKey(): string
    {
        return $this->authKey;
    }

    /**
     * @param mixed $authKey The key stored in the current session.
     */
    public function validateAuthKey(#[SensitiveParameter] $authKey): bool
    {
        return is_string($authKey) && hash_equals($this->authKey, $authKey);
    }

    /** @internal Used by the password authentication slice. */
    public static function activeRecords(): Query
    {
        return (new Query())
            ->select(['i.id', 'i.auth_key'])
            ->from(['a' => '{{%account}}'])
            ->innerJoin(['i' => '{{%identity}}'], '[[i.id]] = [[a.id]]')
            ->andWhere(['>', 'a.confirmed_at', 0])
            ->andWhere(['a.blocked_at' => 0]);
    }

    /** @internal Resolve the application's current DB, not a cached object from a previous request. */
    public static function db(): Connection
    {
        /** @var Connection $db */
        $db = Yii::$app->get('db');

        return $db;
    }

    /**
     * @internal Constructs an identity from a database row.
     *
     * @param array<string, mixed> $row The selected identity fields.
     */
    public static function fromRow(#[SensitiveParameter] array $row): self|null
    {
        $id = $row['id'] ?? null;
        $key = $row['auth_key'] ?? null;

        if ((!is_int($id) && !is_string($id)) || !is_string($key) || $key === '') {
            return null;
        }

        return new self($id, $key);
    }
}
