<?php

declare(strict_types=1);

namespace yii2\extensions\user\session;

use SensitiveParameter;
use Yii;
use yii\base\InvalidConfigException;
use yii\db\{Connection, Query};
use yii\web\{Application, IdentityInterface};
use yii2\extensions\user\registration\RegistrationCommand;

use function is_array;
use function is_int;
use function is_string;

/**
 * Represents an account identity using its persisted ID and session authentication key.
 */
final readonly class AccountIdentity implements IdentityInterface
{
    /**
     * Creates an identity from a persisted ID and authentication key.
     *
     * @param int|string $id Primary key shared by the account and identity records.
     * @param string $authKey Key Yii uses to validate this identity's session.
     */
    private function __construct(
        private int|string $id,
        #[SensitiveParameter]
        private string $authKey,
    ) {}

    /**
     * Builds the common identity query for confirmed, unblocked accounts.
     *
     * @return Query Query selecting the identity ID and key without executing SQL.
     */
    public static function activeRecords(): Query
    {
        return (new Query())
            ->select(['i.id', 'i.auth_key'])
            ->from(['a' => '{{%account}}'])
            ->innerJoin(
                ['i' => '{{%identity}}'],
                <<<SQL
                [[i.id]] = [[a.id]]
                SQL,
            )
            ->andWhere(['>', 'a.confirmed_at', 0])
            ->andWhere(['a.blocked_at' => 0]);
    }

    /**
     * Resolves the database connection from the current Yii application, not a previous request.
     *
     * @throws InvalidConfigException if the host cannot resolve its `db` component.
     *
     * @return Connection The connection configured as the host application's `db` component.
     */
    public static function db(): Connection
    {
        return Yii::$app->getDb();
    }

    /**
     * Reloads only an active account for a previously established session.
     *
     * @param mixed $id Identity ID stored in the session.
     *
     * @return self|null The active identity, or `null` if no valid active identity can be loaded.
     */
    public static function findIdentity($id): self|null
    {
        if (!is_int($id) && !is_string($id)) {
            return null;
        }

        $identity = self::load(self::db(), $id);
        $app = Yii::$app;

        if ($identity !== null && $app instanceof Application && $app->getSession()->getIsActive()) {
            $user = $app->getUser();
            $session = $app->getSession();
            $stored = $session->get($user->idParam);

            // Reject revoked sessions here, before Yii can interpolate a stale auth key into its warning.
            if (
                (is_int($stored) || is_string($stored)) && (string) $stored === (string) $id
                && !$identity->validateAuthKey($session->get($user->authKeyParam))
            ) {
                return null;
            }
        }

        return $identity;
    }

    /**
     * Declines access-token authentication for this session-only identity.
     *
     * @param mixed $token Access token. This implementation does not inspect it.
     * @param mixed $type Token type. This implementation does not use it.
     */
    public static function findIdentityByAccessToken(#[SensitiveParameter] $token, $type = null): null
    {
        return null;
    }

    /**
     * Constructs an identity from a database row.
     *
     * @param array<array-key, mixed> $row A database row with `id` and `auth_key`.
     *
     * @return self|null The identity, or `null` if the ID or authentication key is invalid.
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

    /**
     * @return string The key Yii uses to bind this identity to its session.
     */
    public function getAuthKey(): string
    {
        return $this->authKey;
    }

    /**
     * @return int|string The persisted identity primary key.
     */
    public function getId(): int|string
    {
        return $this->id;
    }

    /**
     * Resolves an active identity from the writer for a fresh admission or a pending challenge.
     *
     * @param Connection $db Account database connection for the current application.
     * @param int|string $id Session or challenge account ID.
     *
     * @return self|null Active identity, or `null` for an unavailable or malformed account.
     */
    public static function load(Connection $db, int|string $id): self|null
    {
        $row = self::activeRecords()->andWhere(['i.id' => $id])->one(RegistrationCommand::connectionFor($db));

        return is_array($row) ? self::fromRow($row) : null;
    }

    /**
     * Checks the key supplied by Yii against the persisted key.
     *
     * @param mixed $authKey Key stored in the current session.
     *
     * @return bool Whether the supplied key is a `string` and matches.
     */
    public function validateAuthKey(#[SensitiveParameter] $authKey): bool
    {
        return is_string($authKey) && hash_equals($this->authKey, $authKey);
    }
}
