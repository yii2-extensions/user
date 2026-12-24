# Configure accounts

[Install the schema](installation.md) and [mount the module](../README.md#usage) before enabling features. The examples
use `account` as the module ID. Replace it in routes and configured mail URLs if you choose another ID. Each endpoint is
an action of the module's `AccountController` and answers at `<module ID>/<action ID>`, for example `account/login`. The
controller applies Yii's standard CSRF validation and allows only `POST` for `logout`, only `GET` for `admin` and
`security`, and `GET` or `POST` elsewhere.

## Admission and sessions

`AccountsModule::$loginAdmission` holds the policy that decides who may sign in. It is required: without one, the
sign-in page fails with a configuration error. `PasswordAdmission` accepts an active account with a verified password
and lets the module enforce any already enrolled authenticator.

```php
use yii2\extensions\user\session\PasswordAdmission;

return [
    'loginAdmission' => new PasswordAdmission(),
];
```

An application may still write its own policy: implement `yii2\extensions\user\session\LoginAdmission`, as in
[this example](examples.md#choose-who-may-sign-in).

Return `LoginDecision::DENY` to refuse access. Use `LoginDecision::REQUIRES_SECOND_FACTOR` for users who must already be
enrolled. Establish enrollment before enforcing that policy. A user without an enrolled device cannot pass this
decision. The policy is checked again on challenge submission. Set `signedInRoute` to a trusted absolute Yii route such
as `/account/security`.

Use the standard Yii `user` component with `AccountIdentity::class`, sessions enabled and `enableAutoLogin` disabled.
Keep standard CSRF tokens enabled on `request`. Use HTTPS, a private cookie validation key and secure, HTTP-only session
cookies. Long-running workers need fresh request, response, session and user state per dispatch.

## Register and send links

New usernames contain 3–32 lowercase ASCII letters, digits or underscores. Email addresses use lowercase ASCII and must
fit 254 bytes. Passwords are preserved as submitted, must contain 15–1,024 bytes and cannot include a NUL byte. The
module hashes new passwords with Argon2id. Sign-in trims the submitted username and lowercases its ASCII letters before
the lookup, so `Member` signs in to `member`.

Configure one delivery per message type. `MailDelivery` sends a plain text message through the application's `mailer`
component. Its first argument is the subject, which also opens the text. The optional second argument is the sender, an
address or an `[address => name]` map; without it, the message keeps the sender configured on the mailer
(`messageConfig`).

An application may still write its own transport: implement `yii2\extensions\user\link\LinkDelivery` for the reset and
change links, or `yii2\extensions\user\confirmation\ConfirmationDelivery`, which extends it, for the confirmation. Throw
an exception from `send()` when the message is not accepted.

Use trusted, absolute HTTPS URLs. A Yii query route such as
`https://accounts.example.test/index.php?r=account%2Fconfirm` also works. For local development only, the hosts
`localhost`, `127.0.0.1` and `[::1]` accept `http`, with any port; anything reachable from another machine needs HTTPS.
Omit credentials, fragments and the token. Merge these settings into the module definition.

```php
use yii2\extensions\user\link\{LinkSender, MailDelivery};

$from = ['noreply@example.test' => 'Example'];

return [
    'enableRegistration' => true,
    'confirmationDelivery' => new MailDelivery('Confirm your email address', $from),
    'confirmationUrl' => 'https://accounts.example.test/account/confirm',
    'passwordReset' => new LinkSender(
        'https://accounts.example.test/account/reset',
        new MailDelivery('Reset your password', $from),
    ),
    'emailChange' => new LinkSender(
        'https://accounts.example.test/account/verify-email',
        new MailDelivery('Verify your new email address', $from),
    ),
    'enableProfile' => true,
];
```

| Routes under `account/`         | Who can use them | Effect                                                                       |
| ------------------------------- | ---------------- | ---------------------------------------------------------------------------- |
| `register`, `confirm`, `resend` | Guest            | Create a pending account, verify the original email or request another link. |
| `login`, `challenge`            | Guest            | Verify a password and, when enrolled, an authenticator or recovery code.     |
| `recover`, `reset`              | Guest            | Send a reset link and choose a new password.                                 |
| `email`, `verify-email`         | Owner            | Recheck the password and verify the new mailbox in the owner's session.      |
| `profile`                       | Owner            | Edit first and last names, public email, location, time zone and bio.        |
| `security`                      | Owner            | Review protection and available actions.                                     |
| `setup`, `codes`, `disable`     | Owner            | Enroll or replace a device, regenerate codes or remove protection.           |
| `logout`                        | Signed-in user   | End the session with a POST.                                                 |

GET displays the form. A CSRF-protected POST applies a change. The security overview is GET-only. Confirmation links
last an hour. Reset and address-change links last 30 minutes. Resending to the same eligible address after 60 seconds
replaces the previous link. Use `resend` for pending accounts even when registration is closed. A reset request and an
address change have separate cooldowns per account. Requests for registration duplicates, resend and password recovery
use neutral receipts. A failed handoff logs a generic warning. Delivery occurs only after the database commits.

Changing the verified address or resetting a password rotates the session key and invalidates outstanding account links.
Resetting a password retains the enrolled authenticator. The profile's public email has no role in login or recovery.

## Authenticator and recovery

Provision an independent random 32-byte encryption key in a file that only the application can read. Exclude the
directory from version control and never place it under the web root. With the
[console controller](installation.md#create-the-first-account) registered, run:

```bash
php yii account/key config/keys/totp-primary.key
```

The argument is a path or a Yii alias. The command never overwrites a file: when the key exists, it says so and exits
with code 0. It exits with code 73 when it cannot create the file and 74 when it cannot write the whole key. This shell
command produces the same directory and file without the console controller, and fails when the key exists:

```bash
mkdir -p -m 700 config/keys
php -r 'umask(0077); $k = "config/keys/totp-primary.key"; fwrite(fopen($k, "x"), random_bytes(32)) || unlink($k) && exit(1);'
```

Only the account that runs the command can enter the directory and read the key. Run it as the account that runs PHP, or
give that account both: reading the key also needs access to `config/keys/`.

Keep the same keys across workers, deployments and restores. Never generate a fresh deployment key during request
handling. This example reads the raw bytes from a configuration file in `config/`.

```php
use yii2\extensions\user\factor\Authenticator;

$key = file_get_contents(__DIR__ . '/keys/totp-primary.key');

return [
    'authenticator' => new Authenticator('Example', 'primary', ['primary' => $key]),
    'signedInRoute' => '/account/security',
];
```

1. The owner reenters the password at `setup`, scans a locally rendered QR code or enters the manual key, then submits a
   six-digit code. A pending setup expires in five minutes. The QR image uses a data URI. Allow `data:` for images on
   this page if using Content Security Policy.
2. Save the eight single-use recovery codes offline when shown. Only their digests are stored. Regenerating them
   invalidates the previous set. Regeneration and disabling require the current password and a fresh device code. A
   required-factor policy prevents disabling.
3. On later logins the password starts a five-minute guest challenge. The module accepts a code from the current
   30-second step or either adjacent step and records the newest accepted step. A spent step is refused.
4. If the device is lost, select a recovery code during the challenge. A successful recovery revokes other sessions.
   Within five minutes, reenter the password and prove a new device to replace the old one. Save the new code set. If no
   proof remains, follow the host's verified recovery process.

The key ring authenticates the owner and purpose of encrypted values. To rotate, add a new key ID to the ring of every
worker first, select it as active in a later deployment, and keep previous keys available until enrolled seeds have been
rewrapped by device verification. Keep protected backups. Loss of a required key blocks login, including recovery-code
login, for affected accounts.

## Staff access

Set `enableAdministration` to `true` only after configuring Yii authorization.
[`account/create-admin-role`](installation.md#create-the-first-account) creates the five permissions of this section and
a role that holds them; create them yourself for [your own role design](examples.md#grant-staff-permissions). The host
grants `accounts.view` for the read-only `admin` directory, which displays up to 20 usernames and states per page. Each
change also requires the operator's current password, a different target and the corresponding permission. The target
grant receives `['accountId' => (string) $id]`.

| Action          | Additional grants and conditions                                                 |
| --------------- | -------------------------------------------------------------------------------- |
| `admin-block`   | `accounts.administrator` and `accounts.block` for an unblocked target            |
| `admin-unblock` | `accounts.unblock` for a blocked target                                          |
| `admin-reset`   | `accounts.reset` and a configured reset sender for a confirmed, unblocked target |

`accounts.administrator` is a permission that marks full administrators, not a role. Reserve it for active
administrators who can maintain access. A block requires another active administrator as its actor. The module locks the
pair in ID order and checks authorization again before committing. The host remains responsible for role assignment,
removal and emergency access. Blocking or unblocking rotates the session key. Staff can request a reset to the stored
mailbox without seeing or choosing a password.

## Operations and presentation

- The login, registration, confirmation, resend, recovery, reset and email request actions cap POST attempts per route
  and client IP at 30 per minute. Configure trusted proxies in Yii. Reauthentication, setup proof and factor
  verification each have a shared per-account window of five attempts in five minutes.
- Each attempt removes expired counters in about one call in 100, set by `Attempt::$purgeOdds` (`0` disables it). Run
  `yii2\extensions\user\storage\Attempt::purge(Yii::$app->getDb())` during maintenance to clear the remaining ones.
  Define a retention policy for stale links, pending registrations and the event table. Restrict event access. Events
  record an operation, account, actor and time.
- The account tables map to ActiveRecord classes such as `yii2\extensions\user\registration\AccountRecord`. Outside an
  account operation they query through a connection that shares the PDO of the application's `db` component, so queries,
  relations and data providers work. Change accounts through the package services, which own the transaction and its
  checks. Failed link and confirmation requests log a generic warning with only the exception class; an incompatible
  storage setup, such as a caller-owned transaction, throws `InvalidConfigException`.
- After running its own DDL on the account tables in a long-lived process, a host must call
  `yii2\extensions\user\registration\RegistrationCommand::connectionFor($db)->getSchema()->refresh()`, because the
  account connection keeps table metadata while the host connection stays open.
- Account commands keep SQL placeholders in Yii logs, profiling and SQL error diagnostics. Redact request URIs, form
  data, session contents, keys, QR data and mail bodies in proxies, tracing and error reporting. Review Yii log targets'
  `logVars` and `maskVars`. Keep debug tooling disabled for real credentials.
- Set `enableHomeLink` to `true` to show a link to the application's home page, labeled with the application name, above
  every form of the packaged layout. A layout configured in `viewLayout` receives the URL in `$homeUrl`, which is `null`
  while the option is off.
- For template changes use `loginView`, `registrationView`, `confirmationView`, `resendView` and `viewLayout`.
  Additional forms use `views` keyed by action ID, with `recovery-codes` for the one-time list. Configure
  `yii2\extensions\user\session\assets\AccountAsset` through `assetManager.bundles` to change the stylesheet. The views
  use Yii's `app` translation category. Retain CSRF fields, form labels and error focus in replacements.

[Back to documentation](../README.md#documentation)
