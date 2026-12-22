<!-- markdownlint-disable MD041 -->
<p align="center">
    <picture>
        <source media="(prefers-color-scheme: dark)" srcset="https://www.yiiframework.com/image/design/logo/yii3_full_for_dark.svg">
        <source media="(prefers-color-scheme: light)" srcset="https://www.yiiframework.com/image/design/logo/yii3_full_for_light.svg">
        <img src="https://www.yiiframework.com/image/design/logo/yii3_full_for_light.svg" alt="Yii Framework" width="80%">
    </picture>
    <h1 align="center">User</h1>
    <br>
</p>
<!-- markdownlint-enable MD041 -->

<p align="center">
    <a href="https://github.com/yii2-extensions/user/actions/workflows/build.yml" target="_blank">
        <img src="https://img.shields.io/github/actions/workflow/status/yii2-extensions/user/build.yml?style=for-the-badge&label=PHPUnit&logo=github" alt="PHPUnit">
    </a>
    <a href="https://codecov.io/github/yii2-extensions/user" target="_blank">
        <img src="https://img.shields.io/codecov/c/github/yii2-extensions/user.svg?style=for-the-badge&logo=codecov&logoColor=white&label=Coverage" alt="Coverage">
    </a>
    <a href="https://dashboard.stryker-mutator.io/reports/github.com/yii2-extensions/user/main" target="_blank">
        <img src="https://img.shields.io/endpoint?style=for-the-badge&url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fyii2-extensions%2Fuser%2Fmain" alt="Mutation Testing">
    </a>
    <a href="https://github.com/yii2-extensions/user/actions/workflows/static.yml" target="_blank">
        <img src="https://img.shields.io/github/actions/workflow/status/yii2-extensions/user/static.yml?style=for-the-badge&label=PHPStan&logo=github" alt="PHPStan">
    </a>
</p>

<p align="center">
    <strong>Account management for Yii2 applications</strong><br>
    <em>Registration, sign-in, recovery, two-step verification and staff controls on ActiveRecord</em>
</p>

## Features

<picture>
    <source media="(min-width: 768px)" srcset="https://raw.githubusercontent.com/yii2-extensions/user/main/docs/svgs/features.svg">
    <img src="https://raw.githubusercontent.com/yii2-extensions/user/main/docs/svgs/features-mobile.svg" alt="Feature Overview" style="width: 100%;">
</picture>

## Quick start

### Installation

Install the package with Composer:

```bash
composer require yii2-extensions/user:^0.1
```

Applications on Yii 2.0 need a Bower asset source such as Asset Packagist. The
[Installation Guide](https://github.com/yii2-extensions/user/blob/main/docs/installation.md) covers it, together with
Yii 22, the account migration and local checkouts.

### Usage

A back office where anyone can register, and staff must prove a second factor on every sign-in. The module owns the
forms, the tokens and the transactions; the application supplies the mail transport and the admission policy.

```php
namespace app\accounts;

use RuntimeException;
use SensitiveParameter;
use Yii;
use yii2\extensions\user\confirmation\ConfirmationDelivery;
use yii2\extensions\user\session\{AccountIdentity, LoginAdmission, LoginDecision};

// One transport per message. The module calls send() only after the database commits the token.
final readonly class AccountMail implements ConfirmationDelivery
{
    public function __construct(private string $subject) {}

    public function send(string $email, #[SensitiveParameter] string $url): void
    {
        $sent = Yii::$app->getMailer()->compose()
            ->setTo($email)
            ->setSubject($this->subject)
            ->setTextBody("Open this link to continue:\n\n{$url}")
            ->send();

        // A failed handoff leaves the account pending; the visitor still sees a neutral receipt.
        if (!$sent) {
            throw new RuntimeException(
                'Account mail delivery failed.',
            );
        }
    }
}

// Consulted after the password matches, and again when the second proof is submitted.
final class StaffNeedsSecondFactor implements LoginAdmission
{
    public function decide(AccountIdentity $identity): LoginDecision
    {
        // Needs the application's authManager component; it is configured below.
        $staff = Yii::$app
            ->getAuthManager()
            ->checkAccess($identity->getId(), 'accounts.view');

        // Staff without an enrolled authenticator cannot sign in at all, so enroll them before granting the role.
        return $staff ? LoginDecision::REQUIRES_SECOND_FACTOR : LoginDecision::COMPLETE;
    }
}
```

Mount the module and point Yii's `user` component at its identity:

```php
use app\accounts\{AccountMail, StaffNeedsSecondFactor};
use yii2\extensions\user\AccountsModule;
use yii2\extensions\user\factor\Authenticator;
use yii2\extensions\user\link\LinkSender;
use yii2\extensions\user\session\AccountIdentity;

// These paths assume pretty URLs, enabled below. Without them, point each link at the query route instead,
// for example 'https://accounts.example.com/index.php?r=account%2Fconfirm'.
// Links require HTTPS. Only 'localhost', '127.0.0.1' and '[::1]' also accept HTTP, for local development.
$site = 'https://accounts.example.com/account';

return [
    'modules' => [
        'account' => [
            'class' => AccountsModule::class,
            'loginAdmission' => new StaffNeedsSecondFactor(),
            'signedInRoute' => '/account/security',
            // Off by default. A new account cannot sign in until its mailbox is confirmed.
            'enableRegistration' => true,
            'confirmationDelivery' => new AccountMail('Confirm your email address'),
            'confirmationUrl' => "{$site}/confirm",
            // Each sender builds its link from this trusted URL, never from the request host.
            'passwordReset' => new LinkSender("{$site}/reset", new AccountMail('Reset your password')),
            'emailChange' => new LinkSender("{$site}/verify-email", new AccountMail('Verify your new email address')),
            // A 32-byte key file outside version control encrypts every authenticator seed.
            // Losing it locks enrolled accounts out.
            'authenticator' => new Authenticator(
                'Example',
                'primary',
                ['primary' => file_get_contents(__DIR__ . '/keys/totp-primary.key')],
            ),
            'enableProfile' => true,
            // The directory also needs the accounts.* permissions in the application's RBAC.
            'enableAdministration' => true,
        ],
    ],
    'components' => [
        // StaffNeedsSecondFactor and the staff directory read permissions from it on every sign-in.
        'authManager' => [
            'class' => \yii\rbac\DbManager::class,
        ],
        'urlManager' => [
            'enablePrettyUrl' => true,
            'showScriptName' => false,
        ],
        'user' => [
            'identityClass' => AccountIdentity::class,
            'enableAutoLogin' => false,
        ],
    ],
];
```

`DbManager` keeps roles and permissions in its own tables. Create them once, next to the account tables:

```bash
php yii migrate --migrationPath=@yii/rbac/migrations
```

Generate the authenticator key once, before the first request, and keep `config/keys/` out of version control:

```bash
mkdir -p -m 700 config/keys
php -r 'umask(0077); $k = "config/keys/totp-primary.key"; fwrite(fopen($k, "x"), random_bytes(32)) || unlink($k) && exit(1);'
```

Only the account that runs these commands can enter the directory and read the key. Run them as the account that runs
PHP, or give that account both: reading the key also needs access to `config/keys/`.

What that configuration does, route by route:

| Route              | What happens                                                                                                                                                     |
| ------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `account/register` | Creates a pending account. A taken username or email gets the same receipt as a new one, so the form never reveals who is registered.                            |
| `account/confirm`  | Proves the mailbox once, within an hour, and leaves the visitor signed out.                                                                                      |
| `account/login`    | Verifies the password, then asks `StaffNeedsSecondFactor`. An enrolled account stays a guest until `account/challenge` accepts a device code or a recovery code. |
| `account/recover`  | Mails a 30-minute reset link. Choosing the new password signs every session out and keeps the authenticator enrolled.                                            |
| `account/setup`    | Shows the QR code after the owner reenters the password, then prints eight recovery codes.                                                                       |
| `account/email`    | Changes the sign-in address only after the new mailbox proves the link.                                                                                          |
| `account/admin`    | Lists accounts for staff. Block, unblock and reset each need their own permission and the operator's current password.                                           |

Guards, `access` filters and `Yii::$app->user` keep working as in any Yii application: the module signs the identity in
and the rest of the application reads it.

```php
$user = Yii::$app->getUser();

if ($user->getIsGuest()) {
    return $this->redirect(['/account/login']);
}

// The numeric account ID, stable across password resets and usable as a foreign key or an RBAC user ID.
$accountId = $user->getId();
```

The [Usage Examples](https://github.com/yii2-extensions/user/blob/main/docs/examples.md) add the staff permissions, key
rotation, custom views and maintenance tasks. The
[Configuration Guide](https://github.com/yii2-extensions/user/blob/main/docs/configuration.md) details every route,
limit and link lifetime.

## Documentation

Practical guides for installing the schema, configuring the account flows and running the test suite.

- 📚 [Installation Guide](https://github.com/yii2-extensions/user/blob/main/docs/installation.md)
- ⚙️ [Configuration Guide](https://github.com/yii2-extensions/user/blob/main/docs/configuration.md)
- 💡 [Usage Examples](https://github.com/yii2-extensions/user/blob/main/docs/examples.md)
- 🧪 [Testing Guide](https://github.com/yii2-extensions/user/blob/main/docs/testing.md)

## Package information

[![PHP](https://img.shields.io/badge/%3E%3D8.3-777BB4.svg?style=for-the-badge&logo=php&logoColor=white)](https://www.php.net/releases/8.3/en.php)
[![Yii 2.0.56+](https://img.shields.io/badge/%3E%3D2.0.56-0073AA.svg?style=for-the-badge&logo=yii&logoColor=white)](https://github.com/yiisoft/yii2/releases/tag/2.0.56)
[![Yii 22.0.x](https://img.shields.io/badge/22.0.x-0073AA.svg?style=for-the-badge&logo=yii&logoColor=white)](https://github.com/yiisoft/yii2/tree/22.0)

## Project status

[![PHPStan Level Max](https://img.shields.io/badge/PHPStan-Level%20Max-4F5D95.svg?style=for-the-badge&logo=github&logoColor=white)](https://github.com/yii2-extensions/user/actions/workflows/static.yml)
[![Quality](https://img.shields.io/github/actions/workflow/status/yii2-extensions/user/quality.yml?style=for-the-badge&label=Quality&logo=github)](https://github.com/yii2-extensions/user/actions/workflows/quality.yml)
[![StyleCI](https://img.shields.io/badge/dynamic/xml?url=https%3A%2F%2Fgithub.styleci.io%2Frepos%2F704445204%2Fshield%3Fbranch%3Dmain&query=%2F%2F*%5Blocal-name%28%29%3D%27text%27%5D%5B2%5D&label=StyleCI&style=for-the-badge&logo=github&logoColor=white&color=4F5D95)](https://github.styleci.io/repos/704445204?branch=main)

## Security

[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/yii2-extensions/user/badge?style=for-the-badge)](https://scorecard.dev/viewer/?uri=github.com/yii2-extensions/user)
[![Zizmor](https://img.shields.io/github/actions/workflow/status/yii2-extensions/user/security.yml?style=for-the-badge&label=Zizmor&logo=github)](https://github.com/yii2-extensions/user/actions/workflows/security.yml)

## Built with AI

[![Built with Claude Code](https://img.shields.io/badge/Built%20with-Claude%20Code-D97757.svg?style=for-the-badge&logo=claude&logoColor=white)](https://claude.com/claude-code)
[![Built with Codex](https://img.shields.io/badge/Built%20with-Codex-10A37F.svg?style=for-the-badge&logo=openaigym&logoColor=white)](https://openai.com/codex)
[![Reviewed by CodeRabbit](https://img.shields.io/badge/Reviewed%20by-CodeRabbit-FF570A.svg?style=for-the-badge&logo=coderabbit&logoColor=white)](https://www.coderabbit.ai)

## Our social networks

[![Follow on X](https://img.shields.io/badge/-Follow%20on%20X-1DA1F2.svg?style=for-the-badge&logo=x&logoColor=white&labelColor=000000)](https://x.com/Terabytesoftw)
[![Follow on Facebook](https://img.shields.io/badge/-Follow%20on%20Facebook-1877F2.svg?style=for-the-badge&logo=facebook&logoColor=white&labelColor=000000)](https://www.facebook.com/wilmer.arambula.9)
[![Join our Subreddit](https://img.shields.io/badge/-Join%20our%20Subreddit-FF4500.svg?style=for-the-badge&logo=reddit&logoColor=white&labelColor=000000)](https://www.reddit.com/r/Yii2/)
[![Join on Telegram](https://img.shields.io/badge/-Join%20on%20Telegram-26A5E4.svg?style=for-the-badge&logo=telegram&logoColor=white&labelColor=000000)](https://t.me/yii_framework_in_english)

## License

[![License](https://img.shields.io/badge/License-BSD--3--Clause-brightgreen.svg?style=for-the-badge&logo=opensourceinitiative&logoColor=white&labelColor=555555)](LICENSE)
