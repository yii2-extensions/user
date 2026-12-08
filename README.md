<p align="center">
    <a href="https://github.com/yii2-extensions/user" target="_blank">
        <img src="https://www.yiiframework.com/image/yii_logo_light.svg" height="100" alt="Yii logo">
    </a>
</p>
<h1 align="center">User</h1>
<p align="center"><strong>Account sessions for Yii 22.0</strong><br>
Sign users in and out with standalone actions. No controller map required.</p>

<p align="center">
    <a href="https://github.com/yii2-extensions/user/actions/workflows/build.yml" target="_blank">
        <img src="https://img.shields.io/github/actions/workflow/status/yii2-extensions/user/build.yml?style=for-the-badge&label=Build&logo=github" alt="Build">
    </a>
    <a href="https://github.com/yii2-extensions/user/actions/workflows/static.yml" target="_blank">
        <img src="https://img.shields.io/github/actions/workflow/status/yii2-extensions/user/static.yml?style=for-the-badge&label=PHPStan&logo=github" alt="PHPStan">
    </a>
</p>

> **Development preview.** This checkout targets the Yii 22.0 development branch. It is not a stable release or a
> drop-in upgrade for the legacy package.

## What works now

- **Native Yii sessions.** A successful login rotates the session cookie. Logout requires a CSRF-validated POST.
- **An explicit login policy.** If the policy requires a second factor, password verification leaves the user a guest.
- **Pending registration.** A host can opt in to the guest-only registration preview on a new SQLite database.
- **Isolated sessions in a worker.** In a local RoadRunner test, A signed out while B stayed signed in on the same
  worker.

## Mount the module

Add this configuration to an existing Yii 22.0 development app with the preview source autoloaded. The app supplies a
database, standard Yii CSRF validation, and a policy implementing `LoginAdmission`.

```php
use app\security\AppLoginAdmission;
use yii2\extensions\user\AccountsModule;
use yii2\extensions\user\session\AccountIdentity;

return [
    'modules' => [
        'account' => [
            'class' => AccountsModule::class,
            'loginAdmission' => new AppLoginAdmission(),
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

The module ID gives you the routes `account/login` and `account/logout`. Set `signedInRoute` to a route in the host app.
The packaged forms use UI Awesome controls and the host's Yii asset manager. Its web-accessible assets directory must be
writable. The layout follows the system light or dark preference and works with JavaScript disabled.

Supply `loginView`, `registrationView` or `viewLayout` to replace a template. To customize the default layout's
stylesheet, configure `yii2\extensions\user\session\assets\AccountAsset` in `assetManager.bundles`. The packaged views
use the `app` message category for labels and feedback.

## Registration preview

Registration is off by default. Use `enableRegistration: true` in the module configuration only in a disposable
development environment, then visit `account/register`. The host must supply a prefixed or unprefixed SQLite `identity`
table with an auto-generated integer `id` and `auth_key`, and an `account` table with:

- An `id` primary key referencing `identity.id`, with foreign-key checks enabled on the connection.
- Individually unique `username` and `email` columns.
- A `password_hash` column that can store a full Argon2id digest, and integer `confirmed_at` and `blocked_at` columns.

SQLite must support multiple `ON CONFLICT` clauses. Registration uses Yii ActiveRecord to create the identity and
unconfirmed account in one transaction. Its SQL logs and profiles retain placeholders for bound values.
It does not send email or sign the visitor in. There is no production migration, confirmation flow, or attempt limiting
in this preview. Do not enable it on an existing or public app.

## Development status

Verified locally with Yii 22.0, PHP 8.5.11, SQLite, RoadRunner 3.3.2, and PSR Bridge 0.5.1. Email confirmation, password
recovery, the second-factor challenge, and an upgrade path for existing accounts are not ready.

## Documentation

- [Module configuration](#mount-the-module)
- [Registration preview](#registration-preview)
- [Development status](#development-status)

## Package information

The Composer package is [yii2-extensions/user](https://github.com/yii2-extensions/user/blob/main/composer.json).

## Project status

The build checks dependency installation, the standalone login form, and pending registration persistence.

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

The MIT License. Please see the [license](LICENSE) for more information.
