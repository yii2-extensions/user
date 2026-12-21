# Installation guide

## Requirements

- 64-bit PHP 8.3 or later with Argon2id and the Filter, PDO, Sodium and XMLWriter extensions.
- The PDO driver of the account database: SQLite, MySQL, MariaDB, PostgreSQL, SQL Server or Oracle.
- Composer.
- Yii 2.0.56 or a later 2.0 patch, or Yii 22.0.

For an existing account schema, read the [Account Import Guide](account-import.md) first.

## Install from Composer

Yii 2.0 uses Bower asset packages, and Composer reads repositories only from the application's own `composer.json`. If
the application does not already configure a source for them, add Asset Packagist before installing:

```bash
composer config repositories.asset-packagist composer https://asset-packagist.org
```

Install the package from your application directory:

```bash
composer require yii2-extensions/user:^0.1
```

To use Yii 22 while it is a development branch, allow that version in the application root:

```bash
composer require yii2-extensions/user:^0.1 yiisoft/yii2:22.0.x-dev
```

The application must allow the `yiisoft/yii2-composer` plugin.

## Install from a local checkout

To try unreleased changes, register a local checkout as a Composer path repository:

```bash
composer config repositories.user path /path/to/user
composer require yii2-extensions/user:dev-main
```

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

[Mount the module](../README.md#usage) and [configure the enabled features](configuration.md). Leave the web asset
publication directory writable. Verify registration, confirmation and sign-in with a test mailbox before opening
enrollment. A fresh account cannot sign in without confirmation.

[Back to documentation](../README.md#documentation)
