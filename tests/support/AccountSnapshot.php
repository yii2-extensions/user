<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\support;

use yii\db\Connection;

/**
 * Builds a small prefixed copy of the previous Yii2 account schema using synthetic data.
 */
final class AccountSnapshot
{
    /**
     * Creates two confirmed accounts, one blocked, and a third still awaiting confirmation.
     */
    public static function create(): Connection
    {
        $db = new Connection(['dsn' => 'sqlite::memory:', 'tablePrefix' => 'old_', 'schemaCache' => false]);

        foreach ([
            <<<SQL
            CREATE TABLE old_identity (id INTEGER PRIMARY KEY, auth_key VARCHAR(32))
            SQL,
            <<<SQL
            CREATE TABLE old_account (
                id INTEGER PRIMARY KEY REFERENCES old_identity(id) ON DELETE CASCADE,
                username VARCHAR(255) NOT NULL, email VARCHAR(255) NOT NULL, password_hash VARCHAR(100) NOT NULL,
                confirmed_at INTEGER DEFAULT 0, blocked_at INTEGER DEFAULT 0, flags INTEGER DEFAULT 0,
                unconfirmed_email VARCHAR(255) DEFAULT '', accept_terms INTEGER DEFAULT 0,
                created_at INTEGER DEFAULT 0, updated_at INTEGER DEFAULT 0,
                registration_ip VARCHAR(45), ip_last_login VARCHAR(45),
                last_login_at INTEGER DEFAULT 0, last_logout_at INTEGER DEFAULT 0
            )
            SQL,
            <<<SQL
            CREATE TABLE old_profile (
                id INTEGER PRIMARY KEY REFERENCES old_identity(id) ON DELETE CASCADE,
                first_name TEXT, last_name TEXT, public_email TEXT, location TEXT, bio TEXT, timezone TEXT
            )
            SQL,
            <<<SQL
            CREATE TABLE old_token (id INTEGER PRIMARY KEY, code TEXT)
            SQL,
            <<<SQL
            CREATE TABLE old_social_account (id INTEGER PRIMARY KEY)
            SQL,
        ] as $sql) {
            $db->createCommand($sql)->execute();
        }

        $hash = password_hash('synthetic fixture password', 'argon2i');

        foreach ([47 => 'Member', 58 => 'Blocked', 62 => 'Pending'] as $id => $name) {
            $db->createCommand()->insert('{{%identity}}', ['id' => $id, 'auth_key' => 'old-session'])->execute();
            $db->createCommand()->insert(
                '{{%account}}',
                [
                    'id' => $id,
                    'username' => $name,
                    'email' => $name . '@Example.test',
                    'password_hash' => $hash,
                    'confirmed_at' => $id === 62 ? 0 : 100,
                    'blocked_at' => $id === 58 ? 200 : 0,
                ],
            )->execute();
        }

        $db->createCommand()->insert('{{%profile}}', ['id' => 47, 'first_name' => 'Sam'])->execute();
        $db->createCommand()->insert('{{%token}}', ['id' => 47, 'code' => 'old-link'])->execute();

        return $db;
    }
}
