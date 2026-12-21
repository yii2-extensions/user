# Install the account module

Use a Yii 2.0.56 (or a later 2.0 patch) or Yii 22.0 web and console app with 64-bit PHP 8.3 or later, Argon2id, Filter,
PDO, Sodium, XMLWriter and a PDO driver for the chosen database. See [tested versions](testing.md#local-verification)
for the development builds and the [PHP 8.6 setup](testing.md#php-86) before resolving dependencies. For an existing
schema, read [Importing existing accounts](account-import.md) first.

## Load the local checkout

For development, merge these entries into the host's `composer.json`. Adjust the path to the local checkout or a
directory containing its extracted source archive. Composer copies this version into `vendor` on install.

```json
{
    "repositories": [
        {
            "type": "composer",
            "url": "https://asset-packagist.org"
        },
        {
            "type": "path",
            "url": "../user",
            "options": {
                "symlink": false,
                "versions": {
                    "yii2-extensions/user": "dev-local"
                }
            }
        }
    ],
    "require": {
        "yii2-extensions/user": "dev-local",
        "yiisoft/yii2": "~2.0.56"
    },
    "config": {
        "allow-plugins": {
            "yiisoft/yii2-composer": true
        }
    }
}
```

Yii 2.0 uses Bower asset packages, and Composer reads repositories only from the application's own `composer.json`. Keep
the Asset Packagist entry unless the application already configures another Bower source. To use the Yii 22.0
development branch instead, require `"yiisoft/yii2": "^22.0@dev"`.

Run `composer update yii2-extensions/user yiisoft/yii2 --with-all-dependencies` in an existing application. For an empty
test project without a lock file, run `composer install`. In an isolated PHP 8.6 trial, append
`--ignore-platform-req=php+` to the installation command to skip PHP upper bounds. Pin the resulting versions in the
host application.

## Create the schema

Choose an unused table prefix. The web application and migration controller must use the same `db` connection settings.
Use a transactional writer in exception mode. MySQL and MariaDB need InnoDB. For SQLite, use version 3.35 or later and
enable foreign keys on every connection, including console connections. Add this listener to the SQLite component.

```php
'on afterOpen' => static function ($event): void {
    $event->sender->createCommand()->checkIntegrity(true)->execute();
},
```

Register a dedicated Yii migration controller in the console configuration. The alias points to the installed source
directory even when the application uses a custom Composer vendor directory.

```php
use yii\console\controllers\MigrateController;
use yii2\extensions\user\AccountsModule;

$accountsRoot = dirname((new ReflectionClass(AccountsModule::class))->getFileName());

return [
    'aliases' => ['@yii2/extensions/user' => $accountsRoot],
    'controllerMap' => [
        'migrate-accounts' => [
            'class' => MigrateController::class,
            'migrationPath' => null,
            'migrationNamespaces' => ['yii2\extensions\user\migration'],
            'migrationTable' => '{{%account_migration}}',
        ],
    ],
];
```

Merge those entries with the host configuration, then run `php yii migrate-accounts/up`. The migration checks that all
eight table names are available before creating any of them.

| Table                  | Purpose                                                |
| ---------------------- | ------------------------------------------------------ |
| `identity`             | Session key and account ID                             |
| `account`              | Unique credentials, status and encrypted authenticator |
| `account_confirmation` | Pending registration proof                             |
| `account_link`         | Password reset and mailbox change proofs               |
| `profile`              | Owner-editable contact and profile fields              |
| `account_code`         | Single-use recovery digests                            |
| `account_attempt`      | Shared request and proof limits                        |
| `account_event`        | Security and staff actions                             |

The controller also creates its own migration history. Rerunning `up` is safe once that history records the migration. A
failed DDL statement on engines that auto-commit schema changes can leave a partial installation. Inspect the prefix and
restore the empty destination before retrying. Use `php yii migrate-accounts/down 1` only on an expendable schema. It
**drops all eight tables and their data**. For a deployed system, follow the
[restore procedure](account-import.md#restore).

## Start the web application

[Mount the module](../README.md#mount-the-module) and [configure the enabled features](configuration.md). Leave the web
asset publication directory writable. Verify registration, confirmation and sign-in with a test mailbox before opening
enrollment. A fresh account cannot sign in without confirmation.

[Back to documentation](../README.md#documentation)
