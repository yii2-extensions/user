<!-- markdownlint-disable MD041 -->

<p align="center">
    <a href="https://github.com/yii2-extensions/user" target="_blank">
        <img src="https://www.yiiframework.com/image/yii_logo_light.svg" height="100" alt="Yii logo">
    </a>
</p>
<h1 align="center">User</h1>
<p align="center"><strong>Account management for Yii 2.0 and Yii 22.0</strong><br>
ActiveRecord-based registration, sign-in, recovery and account security.</p>

<p align="center">
    <a href="https://github.com/yii2-extensions/user/actions/workflows/build.yml" target="_blank">
        <img src="https://img.shields.io/github/actions/workflow/status/yii2-extensions/user/build.yml?style=for-the-badge&label=PHPUnit&logo=github" alt="PHPUnit">
    </a>
    <a href="https://github.com/yii2-extensions/user/actions/workflows/static.yml" target="_blank">
        <img src="https://img.shields.io/github/actions/workflow/status/yii2-extensions/user/static.yml?style=for-the-badge&label=PHPStan&logo=github" alt="PHPStan">
    </a>
</p>

> **Development preview.** This checkout supports Yii 2.0.56 or a later 2.0 patch and the Yii 22.0 development branch.
> Use a new database prefix and test the account flows before switching an existing application.

## Getting started

Mount one Yii module to register accounts, verify email addresses, sign in and recover access. The host application
controls admission, mail delivery and staff permissions. The packaged forms work without JavaScript.

Use 64-bit PHP 8.3 or later with Argon2id, Filter, PDO, Sodium, XMLWriter and the PDO driver for your database. PHP 8.6
is experimental while HTML Purifier declares support only through PHP 8.5. For an existing account database, start with
[Importing existing accounts](#importing-existing-accounts).

### Install the development checkout

Place this checkout at `../user` relative to your Yii 2.0.56+ or Yii 22.0 application. Allow the `yiisoft/yii2-composer`
plugin in the host and run these commands from the application directory.

```shell
composer config repositories.accounts '{"type":"path","url":"../user","options":{"symlink":false,"versions":{"yii2-extensions/user":"dev-local"}}}'
composer require 'yii2-extensions/user:dev-local' --with-all-dependencies
```

Yii 2.0 uses Bower asset packages, and Composer reads repositories only from the application's own `composer.json`. If
the application does not already configure a source for them, run
`composer config repositories.asset-packagist composer https://asset-packagist.org` first. To use the Yii 22.0
development branch, add `'yiisoft/yii2:^22.0@dev'` to the `composer require` command.

For an isolated PHP 8.6 trial, append `--ignore-platform-req=php+` to `composer require`. This skips the upper PHP
bounds of all dependencies for that command. Keep the normal platform checks for PHP 8.3–8.5.

Choose a new database prefix. On SQLite, enable foreign keys on every connection. Configure `migrate-accounts` as a
dedicated Yii `MigrateController` using the namespace and alias in `docs/installation.md`. Run
`php yii migrate-accounts/up` in the host application. The migration creates eight account tables.

[Mount the module](#mount-the-module), then [configure registration and delivery](#registration-and-email-confirmation)
if you want to accept new accounts.

## Mount the module

Merge these entries into your web configuration. The app supplies the database and standard Yii CSRF validation. This
example admits active accounts after password verification. An enrolled authenticator still requires a second proof.
Replace the example policy with your host access rules.

```php
use yii2\extensions\user\AccountsModule;
use yii2\extensions\user\session\{AccountIdentity, LoginAdmission, LoginDecision};

return [
    'modules' => [
        'account' => [
            'class' => AccountsModule::class,
            'loginAdmission' => new class implements LoginAdmission {
                public function decide(AccountIdentity $identity): LoginDecision
                {
                    return LoginDecision::COMPLETE;
                }
            },
            'signedInRoute' => '/site/index',
        ],
    ],
    'components' => [
        'user' => [
            'identityClass' => AccountIdentity::class,
            'enableSession' => true,
            'enableAutoLogin' => false,
        ],
    ],
];
```

Open `account/login` to sign in. Submit a CSRF-protected POST to `account/logout` to end the session. Set
`signedInRoute` to a local route in the host app. The packaged forms use UI Awesome controls and the host's Yii asset
manager. Its web-accessible assets directory must be writable. The layout follows the system light or dark preference
and works with JavaScript disabled.

## Registration and email confirmation

Registration is off by default. To enable `account/register` and email confirmation, merge the following options into
the `account` module. Supply `$confirmationMail` as a host implementation of
`yii2\extensions\user\confirmation\ConfirmationDelivery` and use the absolute HTTPS URL for your confirm action.

```php
return [
    'enableRegistration' => true,
    'confirmationDelivery' => $confirmationMail,
    'confirmationUrl' => 'https://accounts.example.test/account/confirm',
];
```

Registration creates the identity, account and optional confirmation digest in one transaction. A duplicate username or
email gets the same receipt. The host sends the email after commit. Opening the link shows a form. A CSRF-validated POST
confirms the original mailbox once and leaves the visitor signed out. Links expire after one hour.

Guests can use `account/resend` even when registration is closed. After 60 seconds an eligible resend replaces the
previous link. Failed delivery leaves the account pending. The host must redact URLs, tokens and form data in its logs.
The source guide `docs/configuration.md` includes a Yii mailer example and deployment checklist.

## Account security

Set `signedInRoute` to `/account/security` to show the security screen after login. With an authenticator configured,
the owner can confirm a device code and save eight single-use recovery codes. An enrolled account remains a guest until
it passes the challenge. A password reset leaves the authenticator in place.

Email changes require the current password and proof from the new mailbox. Profile editing is opt-in. The staff
directory is disabled by default and requires separate host permissions to block, unblock or send a password reset.

## Importing existing accounts

Use `yii2\extensions\user\adoption\AccountImporter` with a read-only snapshot and a separate, empty destination. The
tested source is a prefixed SQLite snapshot with `identity`, `account`, `profile`, `token` and an empty `social_account`
table. Run `inspect()` and reconcile the count. Resolve unsupported credentials, external identities, factor state and
duplicate normalized identifiers before calling `import()`.

The importer preserves eligible account IDs, password hashes, status and profile fields. It generates new session keys
and discards old proofs. Before switching traffic, open `docs/account-import.md` in the source checkout to review the
table layout, Oracle sequence handling and restore procedure.

## Testing

In the extension checkout, run `composer install` and `composer test` for the SQLite suite. For PHP 8.6, see the PHP 8.6
installation instructions in `docs/testing.md`. To run `composer test -- --group database` against another engine,
configure an isolated test database as described in that guide. The tests create and drop tables. Never point them at an
application database.

## Documentation

The links below open sections of this README. The guide paths refer to the source checkout. Distribution archives omit
the `docs/` directory.

- [Installation and migration](#install-the-development-checkout) in `docs/installation.md`
- [Configuration and routes](#mount-the-module) and [account security](#account-security) in `docs/configuration.md`
- [Importing existing accounts](#importing-existing-accounts) in `docs/account-import.md`
- [Testing and database matrix](#testing) in `docs/testing.md`

## Package information

The Composer package is `yii2-extensions/user`. See the [changelog](CHANGELOG.md) for changes under development.

[![PHP](https://img.shields.io/badge/%3E%3D8.3-777BB4.svg?style=for-the-badge&logo=php&logoColor=white)](https://www.php.net/releases/8.3/en.php)
[![Yii 2.0.56+](https://img.shields.io/badge/%3E%3D2.0.56-0073AA.svg?style=for-the-badge&logo=yii&logoColor=white)](https://github.com/yiisoft/yii2/releases/tag/2.0.56)
[![Yii 22.0.x-dev](https://img.shields.io/badge/22.0.x--dev-0073AA.svg?style=for-the-badge&logo=yii&logoColor=white)](https://github.com/yiisoft/yii2/tree/22.0)

## Project status

The PHPUnit suite covers the module routes, migrations, concurrent requests, recovery and staff permissions. Every test
class runs in the database groups on SQLite, MySQL, MariaDB, PostgreSQL, SQL Server and Oracle, except two SQLite-only
classes that simulate storage failures with triggers.

[![PHPStan level](https://img.shields.io/badge/PHPStan%20level-5-blue)](https://github.com/yii2-extensions/user/actions/workflows/static.yml)
[![StyleCI](https://img.shields.io/badge/dynamic/xml?url=https%3A%2F%2Fgithub.styleci.io%2Frepos%2F704445204%2Fshield%3Fbranch%3Dmain&query=%2F%2F*%5Blocal-name%28%29%3D%27text%27%5D%5B2%5D&label=StyleCI&style=for-the-badge&logo=github&logoColor=white&color=4F5D95)](https://github.styleci.io/repos/704445204?branch=main)

## Security

[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/yii2-extensions/user/badge?style=for-the-badge)](https://scorecard.dev/viewer/?uri=github.com/yii2-extensions/user)
[![Zizmor](https://img.shields.io/github/actions/workflow/status/yii2-extensions/user/security.yml?style=for-the-badge&label=Zizmor&logo=github)](https://github.com/yii2-extensions/user/actions/workflows/security.yml)

## Built with AI

[![Built with Claude Code](https://img.shields.io/badge/Built%20with-Claude%20Code-D97757.svg?style=for-the-badge&logo=claude&logoColor=white)](https://claude.com/claude-code)
[![Built with Codex](https://img.shields.io/badge/Built%20with-Codex-10A37F.svg?style=for-the-badge&logo=openaigym&logoColor=white)](https://openai.com/codex)
[![Reviewed by CodeRabbit](https://img.shields.io/badge/Reviewed%20by-CodeRabbit-FF570A.svg?style=for-the-badge&logo=coderabbit&logoColor=white)](https://www.coderabbit.ai)

## Our social networks

[![Follow on X](https://img.shields.io/badge/-Follow%20on%20X-000000.svg?style=for-the-badge&logo=x&logoColor=white&labelColor=000000)](https://x.com/Terabytesoftw)
[![Follow on Facebook](https://img.shields.io/badge/-Follow%20on%20Facebook-1877F2.svg?style=for-the-badge&logo=facebook&logoColor=white&labelColor=000000)](https://www.facebook.com/wilmer.arambula.9)

## License

[![License](https://img.shields.io/badge/License-BSD--3--Clause-brightgreen.svg?style=for-the-badge&logo=opensourceinitiative&logoColor=white&labelColor=555555)](LICENSE)

See the [BSD 3-Clause License](LICENSE) and the [notice for earlier MIT-licensed material](NOTICE).
