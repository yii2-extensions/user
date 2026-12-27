# Installation guide

## Requirements

- 64-bit PHP 8.3 or later with Argon2id and the Filter, PDO, Sodium and XMLWriter extensions.
- The PDO driver of the account database: SQLite, MySQL, MariaDB, PostgreSQL, SQL Server or Oracle.
- Composer.
- Yii 2.0.56 or a later 2.0 patch, or Yii 22.0.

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

Merge those entries with the host configuration, then run `php yii migrate-accounts/up`. The first migration checks that
all eight table names are available before creating any of them. The second one adds the account dates and the subject
of an audit event.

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
restore the empty destination before retrying. Use `php yii migrate-accounts/down` only on an expendable schema.
Reversing the second migration drops its columns, and reversing the first one **drops all eight tables and their data**.
On a deployed system, restore a backup instead of reversing a migration.

## Upgrade from version 0.1

1. Update the package and run `php yii migrate-accounts/up` in the same deployment. Until the new migration runs, every
   account operation, including sign-in, stops with `Run the pending account migrations.`. Existing accounts keep an
   unknown registration date and last sign-in: no value is invented for them.
2. Run `php yii account/create-admin-role <role>` again. It adds `accounts.create` and `accounts.roles` to the role and
   changes nothing else. Without it, the directory works and the new pages answer 403.
3. Review who holds `accounts.view`: the directory now shows email addresses.
4. A guest who opens a protected account page is now redirected to the sign-in form instead of receiving 401, and every
   sign-in returns to the page that Yii's `user` component remembered before it falls back to `signedInRoute`.
5. An application that matches every case of `StaffPermission` must handle `CREATE` and `ROLES`.

A replaced `admin` view keeps working: the page still receives `$entries`, `$previousUrl` and `$nextUrl`, now ordered by
username.

## Create the first account

An account created from the console is already confirmed, so it needs neither the web flow nor a mailbox. Register the
package controller in the console configuration, next to the migration controller:

```php
use yii2\extensions\user\console\AccountController;

return [
    'controllerMap' => [
        'account' => AccountController::class,
    ],
];
```

Run the commands after the migration. They use the `db` component, and `authManager` for roles. The console application
has its own configuration: give it the same `authManager` as the web application (class, connection and tables, or
files). Without one, `account/create-admin-role` exits 78 and creates nothing; with one that stores its data elsewhere,
the command succeeds there and the web application still denies staff access. `account/create-admin-role` creates the
permissions of the [staff directory](configuration.md#staff-access) and a role that holds them. `account/create-admin`
creates the first administrator with a random password and prints it once; it is stored nowhere else:

```bash
php yii account/create-admin-role administrator
php yii account/create-admin admin admin@example.com administrator
```

The argument of `account/create-admin-role` is the role name, `administrator` by default. The command works with
`PhpManager` and `DbManager`; create the directory of the `PhpManager` files or the tables of `DbManager` first. It only
adds what is missing, so a deployment script can repeat it: existing permissions keep their descriptions and rules, an
existing role gains only the staff permissions it does not hold, directly or through another role, and assignments never
change. When a role with that name already exists, every account that holds it gains staff access. Choose another name
if that is not intended.

Yii 2.0 cannot store an RBAC item without `data` on SQL Server. The command stores an empty text there; set
`$item->data = ''` on the roles and permissions that you create yourself with that combination. Yii 22 needs neither.

The third argument of `account/create-admin` is optional: an existing role of the application's `authManager`, created
by `account/create-admin-role` or by [your own role design](examples.md#grant-staff-permissions). The command checks the
role before it creates the account, so a missing role or `authManager` stores nothing. When the username or email is
taken it changes nothing, assigns no role and exits with code 0, so a deployment script can repeat it. If storing the
assignment itself fails, the account and its printed password remain: assign the role yourself, because a repeated run
changes nothing.

`account/create` creates an account with a password of your choice and prompts for it twice:

```bash
php yii account/create admin admin@example.com
```

When standard input is not a terminal, or with `--interactive=0`, the command reads the password from the first line of
standard input:

```bash
php yii account/create admin admin@example.com < /path/to/password-file
```

The [username, email and password rules](configuration.md#register-and-send-links) of the registration form apply. On
success `account/create` prints one line with the account ID, such as `Created account 1.`. Failures go to standard
error. The exit codes apply to both account commands, except that `account/create-admin` reads no password and reports a
taken identifier with code 0.

| Exit code | Meaning                                                                                         |
| --------- | ----------------------------------------------------------------------------------------------- |
| 0         | The account was created.                                                                        |
| 1         | An argument is missing or the database failed.                                                  |
| 65        | The username, email or password is invalid, or the repeated password differs.                   |
| 66        | No password was provided.                                                                       |
| 73        | The username or email is already taken.                                                         |
| 78        | The account tables or the role do not exist, or the connection or PHP lacks a required feature. |

`account/create-admin-role` exits with code 0 when the role holds every staff permission, 1 when the authorization
manager cannot read or store its items, 65 when the role name is empty and 78 when there is no `authManager` or a name
already belongs to the other kind of item: a permission where the role is needed, or a role where a permission is
needed. With codes 65 and 78 nothing changes.

`account/create` assigns no roles. Sign-in still requires the module's
[admission policy](configuration.md#admission-and-sessions).

## Start the web application

[Mount the module](../README.md#usage) and [configure the enabled features](configuration.md). Leave the web asset
publication directory writable. Verify registration, confirmation and sign-in with a test mailbox before opening
enrollment. An account registered on the web cannot sign in without confirmation.

[Back to documentation](../README.md#documentation)
