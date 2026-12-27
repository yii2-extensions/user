<?php

declare(strict_types=1);

namespace yii2\extensions\user\registration;

use RuntimeException;
use Yii;
use yii\db\Expression;
use yii2\extensions\user\session\AccountIdentity;

/**
 * Account linked to its session identity by a shared primary key.
 */
final class AccountRecord extends RegistrationRecord
{
    /**
     * Returns the labels of the columns that the staff directory shows.
     *
     * @return array<string, string> Localized labels keyed by column name.
     */
    public function attributeLabels(): array
    {
        return [
            'email' => Yii::t('app', 'Email address'),
            'last_login_at' => Yii::t('app', 'Last sign-in'),
            'registered_at' => Yii::t('app', 'Registered'),
            'username' => Yii::t('app', 'Username'),
        ];
    }

    /**
     * An event veto is a storage failure. Only a database conflict can produce a duplicate receipt.
     *
     * @param bool $insert Whether this write creates a new row.
     *
     * @throws RuntimeException if an event handler vetoes the account write.
     */
    public function beforeSave($insert): bool
    {
        if (!parent::beforeSave($insert)) {
            throw new RuntimeException(
                'The pending account insert was cancelled.',
            );
        }

        return true;
    }

    /**
     * Serializes changes to an active account. Its revision is advanced only on commit.
     *
     * @param int|string $id Account to lock in the current transaction.
     * @param AccountIdentity|null $owner Current identity for an owner-only request.
     *
     * @return bool Whether the writer locked a matching account that is still eligible.
     */
    public static function lockActive(int|string $id, AccountIdentity|null $owner = null): bool
    {
        $condition = ['and', ['id' => $id, 'blocked_at' => 0], ['>', 'confirmed_at', 0]];

        if (self::updateAll(['revision' => new Expression('[[revision]] + 1')], $condition) !== 1) {
            return false;
        }

        // Read the identity after waiting on the account row, so a concurrent revocation takes effect.
        return $owner === null || (
            (string) $id === (string) $owner->getId()
            && $owner->validateAuthKey(IdentityRecord::find()->select('auth_key')->where(['id' => $id])->scalar())
        );
    }

    /**
     * Returns the prefixed account table.
     */
    public static function tableName(): string
    {
        return '{{%account}}';
    }
}
