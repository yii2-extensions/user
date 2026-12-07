<?php

declare(strict_types=1);

namespace Yii\User\Session;

use SensitiveParameter;
use yii\base\InvalidConfigException;

/**
 * Verifies a password without touching the web identity or session.
 */
final class PasswordAuthentication
{
    /**
     * Fixed Argon2id digest for timing work when no usable account hash exists. It never authenticates anyone.
     */
    private const string DUMMY_HASH =
        '$argon2id$v=19$m=65536,t=4,p=1$9S9Dhvl7jho5p6UmbjvhLg$cEoxj74W66Tg4Tf7KNuU+EMPJBHxeWhUotN1LN/MEEA';

    /**
     * @param mixed $username Username submitted by the browser, never a route parameter.
     * @param mixed $password Password submitted by the browser.
     *
     * @return AccountIdentity|null The verified first factor, not a logged-in user.
     */
    public function verify(mixed $username, #[SensitiveParameter] mixed $password): AccountIdentity|null
    {
        if (!in_array('argon2id', password_algos(), true)) {
            throw new InvalidConfigException('Account passwords require Argon2 support in PHP.');
        }

        if (
            !is_string($username) || $username === '' || strlen($username) > 255
            || !is_string($password) || $password === '' || strlen($password) > 1024
        ) {
            return null;
        }

        $rows = AccountIdentity::activeRecords()
            ->addSelect(['a.password_hash'])
            ->andWhere(['a.username' => $username])
            ->limit(2)
            ->all(AccountIdentity::db());
        $row = count($rows) === 1 ? $rows[0] : [];
        $hash = $row['password_hash'] ?? null;
        $supported = is_string($hash)
            && in_array(password_get_info($hash)['algoName'], ['argon2i', 'argon2id'], true);

        $verified = password_verify($password, $supported ? $hash : self::DUMMY_HASH);

        return $supported && $verified ? AccountIdentity::fromRow($row) : null;
    }
}
