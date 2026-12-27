# Configure accounts

[Install the schema](installation.md) and [mount the module](../README.md#usage) before enabling features. The examples
use `account` as the module ID. Replace it in routes and configured mail URLs if you choose another ID. Each endpoint is
an action of the module's `AccountController` and answers at `<module ID>/<action ID>`, for example `account/login`. The
controller applies Yii's standard CSRF validation and allows only `POST` for `logout`, only `GET` for `admin`,
`admin-roles`, `admin-view` and `security`, and `GET` or `POST` elsewhere.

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

A guest who opens a page of a signed-in account, including the staff pages, goes to the module's sign-in form and
returns to that page once every required proof has passed. The page is remembered in the session through Yii's
`User::setReturnUrl()`, so a page that the application protects with `AccessControl` is reached again in the same way.
Without a remembered page the visitor lands on `signedInRoute`, and a sign-in with a recovery code always lands on
`security` to replace the device. Only an address of the same host is followed. A submission, an AJAX request and a
client that does not accept HTML get 401 instead of a redirect, and a signed-in visitor without the required grant
gets 403.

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
[`account/create-admin-role`](installation.md#create-the-first-account) creates the seven permissions of this section
and a role that holds them; create them yourself for [your own role design](examples.md#grant-staff-permissions).

| Routes under `account/`                  | Grants and conditions                                                                   |
| ---------------------------------------- | --------------------------------------------------------------------------------------- |
| `admin`                                  | `accounts.view`                                                                         |
| `admin-view`                             | `accounts.view`, also for the operator's own account                                    |
| `admin-create`                           | `accounts.create`                                                                       |
| `admin-block`                            | `accounts.administrator` and `accounts.block` for an unblocked target                   |
| `admin-unblock`                          | `accounts.unblock` for a blocked target                                                 |
| `admin-reset`                            | `accounts.reset` and a configured reset sender for a confirmed, unblocked target        |
| `admin-roles`                            | `accounts.roles` and an `authManager` component, for an account other than the operator |
| `admin-role-assign`, `admin-role-revoke` | `accounts.roles`, plus `accounts.administrator` for a role with any staff permission    |

Every route also requires `accounts.view`. Each change requires the operator's current password, and every change to an
existing account requires a target other than the operator. The check of a target passes `['accountId' => (string) $id]`
to the rule of its permission, and a role change adds `'role' => $name`. `accounts.view` is checked without parameters
for the directory and once more with the target for `admin-view`.

### Directory

`admin` lists usernames, email addresses, states and dates: `accounts.view` includes the mailboxes. The query parameters
are the contract of the search form and of every replacement view:

| Parameter  | Value                                                                                                   |
| ---------- | ------------------------------------------------------------------------------------------------------- |
| `username` | Part of the username                                                                                    |
| `email`    | Part of the email address                                                                               |
| `status`   | `active`, `pending` or `blocked`                                                                        |
| `role`     | A role assigned directly to the account; needs an `authManager` component                               |
| `sort`     | `username` (default), `email`, `registered_at` or `last_login_at`, with a leading `-` for reverse order |
| `page`     | One-based page number                                                                                   |
| `per-page` | 1 to 100 accounts, 20 by default                                                                        |

A filter that cannot apply, such as an unknown role, reports its error and lists no account. Accounts without a date
come last in both directions.

`admin-view` shows the state, dates, two-step verification, profile, roles and audit history of one account. The dates
of registration and of the last completed sign-in exist from version 0.2.0 on: for earlier activity they stay unknown. A
sign-in counts once every required proof has passed.

### Create accounts

`admin-create` stores a confirmed account, as the `account/create` command does: the operator vouches for the mailbox
and chooses the first password, and no message is sent. Unlike the registration form, it reports a taken username or
email address, but only to an operator whose password was correct.

### Roles

`admin-roles` lists the roles of the application's `authManager`, not its loose permissions. Without that component the
role routes answer 403, and the pages show neither roles nor the role filter.

`accounts.roles` alone lets a delegate assign every role without staff permissions, whatever the application attaches to
it. Limit it with [a rule](examples.md#grant-staff-permissions) if some of those roles are sensitive. Revoking a role
that carries `accounts.administrator` fails when no other active account holds that permission through a role. Every
change is recorded with the name of the role.

`DbManager` on the application's `db` component commits the assignment and its audit entry together. `PhpManager` and
managers with another connection store the assignment separately, before the audit entry commits. `PhpManager` rewrites
its whole assignment file, so the role changes of this package take turns; code of your own that assigns roles through
`PhpManager` at the same time does not.

### Administrators

`accounts.administrator` is a permission that marks full administrators, not a role. Reserve it for active
administrators who can maintain access. A block requires another active administrator as its actor. The module locks the
pair in ID order and checks authorization again before committing. The host remains responsible for emergency access.
Blocking or unblocking rotates the session key. Staff can request a reset to the stored mailbox without seeing or
choosing the password of an existing account.

## Operations and presentation

- The login, registration, confirmation, resend, recovery, reset and email request actions cap POST attempts per route
  and client IP at 30 per minute. Configure trusted proxies in Yii. Reauthentication, setup proof and factor
  verification each have a shared per-account window of five attempts in five minutes.
- Each attempt removes expired counters in about one call in 100, set by `Attempt::$purgeOdds` (`0` disables it). Run
  `yii2\extensions\user\storage\Attempt::purge(Yii::$app->getDb())` during maintenance to clear the remaining ones.
  Define a retention policy for stale links, pending registrations and the event table. Restrict event access. Events
  record an operation, account, actor, time and, for a role change, the role.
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
- For template changes use `loginView`, `registrationView`, `confirmationView`, `resendView` and `viewLayout`. The other
  pages use `views`; [View variables](#view-variables) lists what each page receives. Configure
  `yii2\extensions\user\session\assets\AccountAsset` through `assetManager.bundles` to change the stylesheet. The views
  use Yii's `app` translation category. Retain CSRF fields, form labels and error focus in replacements.

## View variables

The variables of the pages are a stable contract: a minor version may add variables or array keys, and does not remove,
rename or retype them. Keep the submitted field names and the CSRF token in a replacement.

| Page                                          | Packaged template       | Module option      | Variables                                                                                                                                                                |
| --------------------------------------------- | ----------------------- | ------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `login`                                       | `login.php`             | `loginView`        | `$title`, `$actionUrl`, `$failure`, `$recoverUrl`, `$registrationUrl`                                                                                                    |
| `register`                                    | `register.php`          | `registrationView` | `$title`, `$actionUrl`, `$invalid`, `$loginUrl`, `$receipt`, `$resendUrl`                                                                                                |
| `confirm`                                     | `confirm.php`           | `confirmationView` | `$title`, `$actionUrl`, `$confirmed`, `$invalid`, `$loginUrl`, `$resendUrl`, `$token`                                                                                    |
| `resend`                                      | `resend.php`            | `resendView`       | `$title`, `$actionUrl`, `$loginUrl`, `$receipt`                                                                                                                          |
| `challenge`                                   | `challenge.php`         | `views`            | `$title`, `$actionUrl`, `$invalid`, `$loginUrl`, `$recovery`, `$recoveryUrl`                                                                                             |
| `recover`                                     | `recover.php`           | `views`            | `$title`, `$actionUrl`, `$loginUrl`, `$receipt`                                                                                                                          |
| `reset`                                       | `reset.php`             | `views`            | `$title`, `$actionUrl`, `$invalid`, `$loginUrl`, `$receipt`, `$recoverUrl`, `$token`                                                                                     |
| `security`                                    | `security.php`          | `views`            | `$title`, `$actionUrl`, `$adminUrl`, `$codesUrl`, `$disableUrl`, `$emailUrl`, `$enabled`, `$logoutUrl`, `$pending`, `$profileUrl`, `$remaining`, `$replace`, `$setupUrl` |
| `setup`                                       | `setup.php`             | `views`            | `$title`, `$actionUrl`, `$invalid`, `$provisioning`, `$securityUrl`                                                                                                      |
| `recovery-codes`                              | `recovery-codes.php`    | `views`            | `$title`, `$codes`, `$securityUrl`                                                                                                                                       |
| `codes`                                       | `codes.php`             | `views`            | `$title`, `$actionUrl`, `$invalid`, `$securityUrl`                                                                                                                       |
| `disable`                                     | `disable.php`           | `views`            | `$title`, `$actionUrl`, `$invalid`, `$securityUrl`                                                                                                                       |
| `email`                                       | `email.php`             | `views`            | `$title`, `$actionUrl`, `$invalid`, `$receipt`, `$securityUrl`                                                                                                           |
| `verify-email`                                | `verify-email.php`      | `views`            | `$title`, `$actionUrl`, `$emailUrl`, `$token`                                                                                                                            |
| `profile`                                     | `profile.php`           | `views`            | `$title`, `$actionUrl`, `$fields`, `$invalid`, `$receipt`, `$securityUrl`                                                                                                |
| `admin`                                       | `admin.php`             | `views`            | `$title`, `$actionUrl`, `$createUrl`, `$dataProvider`, `$entries`, `$filterModel`, `$nextUrl`, `$previousUrl`, `$receipt`, `$roles`, `$securityUrl`                      |
| `admin-view`                                  | `admin-view.php`        | `views`            | `$title`, `$actionUrl`, `$account`, `$actions`, `$adminUrl`, `$dataProvider`, `$events`, `$nextUrl`, `$previousUrl`, `$receipt`, `$rolesUrl`                             |
| `admin-create`                                | `admin-create.php`      | `views`            | `$title`, `$actionUrl`, `$adminUrl`, `$email`, `$failure`, `$username`                                                                                                   |
| `admin-roles`                                 | `admin-roles.php`       | `views`            | `$title`, `$actionUrl`, `$accountUrl`, `$adminUrl`, `$id`, `$receipt`, `$roles`, `$username`                                                                             |
| `admin-role-assign`, `admin-role-revoke`      | `admin-role-change.php` | `views`            | `$title`, `$actionUrl`, `$change`, `$id`, `$invalid`, `$role`, `$rolesUrl`, `$username`                                                                                  |
| `admin-block`, `admin-unblock`, `admin-reset` | `admin-change.php`      | `views`            | `$title`, `$actionUrl`, `$adminUrl`, `$id`, `$invalid`, `$operation`, `$username`                                                                                        |

`views` is keyed by the page. `recovery-codes` is not a route: `setup` and `codes` render that page once in answer to
the accepted form, because the codes are never shown again. Give it no form and no reload link. A layout in `viewLayout`
receives `$content`, `$title` and `$homeUrl`.

`$title` is the localized heading, and `$actionUrl` the URL of the page's own route without parameters. Times are Unix
times, and `null` means never or unknown. A URL is `null` when its feature is off or the visitor may not open it. A
rejected submission answers 422.

### Sign-in and registration

| Variable           | Type             | Pages                                                            | Content                                                              |
| ------------------ | ---------------- | ---------------------------------------------------------------- | -------------------------------------------------------------------- |
| `$failure`         | bool             | `login`                                                          | Whether the submission could not sign in; the reason stays hidden    |
| `$recoverUrl`      | string or `null` | `login`                                                          | Request for a reset link                                             |
| `$recoverUrl`      | string           | `reset`                                                          | Request for another reset link                                       |
| `$registrationUrl` | string or `null` | `login`                                                          | Registration form                                                    |
| `$loginUrl`        | string           | `register`, `confirm`, `resend`, `challenge`, `recover`, `reset` | Sign-in form                                                         |
| `$resendUrl`       | string or `null` | `register`                                                       | Request for another confirmation link                                |
| `$resendUrl`       | string           | `confirm`                                                        | Request for another confirmation link                                |
| `$confirmed`       | bool             | `confirm`                                                        | Whether the mailbox was just confirmed                               |
| `$token`           | string or `null` | `confirm`, `reset`                                               | Well-formed token of the link, submitted in the hidden field `token` |
| `$recovery`        | bool             | `challenge`                                                      | Whether the visitor enters a recovery code instead of a device code  |
| `$recoveryUrl`     | string           | `challenge`                                                      | The same page for a recovery code                                    |
| `$invalid`         | bool             | `register`, `confirm`, `challenge`, `reset`                      | Whether the link or the submission was rejected                      |
| `$receipt`         | bool             | `register`, `resend`, `recover`, `reset`                         | Whether the request was just accepted                                |

### Account of the visitor

| Variable                                | Type             | Pages                                                             | Content                                                                                    |
| --------------------------------------- | ---------------- | ----------------------------------------------------------------- | ------------------------------------------------------------------------------------------ |
| `$securityUrl`                          | string           | `setup`, `recovery-codes`, `codes`, `disable`, `email`, `profile` | Security overview                                                                          |
| `$invalid`                              | bool             | `setup`, `codes`, `disable`, `email`, `profile`                   | Whether the submission was rejected                                                        |
| `$receipt`                              | bool             | `email`, `profile`                                                | Whether the submission was just accepted                                                   |
| `$enabled`                              | bool             | `security`                                                        | Whether two-step verification is on                                                        |
| `$pending`                              | bool             | `security`                                                        | Whether a setup is waiting for its first code                                              |
| `$replace`                              | bool             | `security`                                                        | Whether a recovery sign-in allows a new device now                                         |
| `$remaining`                            | int              | `security`                                                        | Number of unused recovery codes                                                            |
| `$setupUrl`, `$codesUrl`, `$disableUrl` | string or `null` | `security`                                                        | Forms of two-step verification                                                             |
| `$emailUrl`, `$profileUrl`              | string or `null` | `security`                                                        | Address change and profile                                                                 |
| `$adminUrl`                             | string or `null` | `security`                                                        | Staff directory                                                                            |
| `$logoutUrl`                            | string           | `security`                                                        | Sign-out, which accepts only a POST with the CSRF token                                    |
| `$provisioning`                         | array or `null`  | `setup`                                                           | `secret`, the manual key, and `image`, a QR code as a data URI; `null` before the password |
| `$codes`                                | list of strings  | `recovery-codes`                                                  | New recovery codes                                                                         |
| `$token`                                | string or `null` | `verify-email`                                                    | Well-formed token of the link, submitted in the hidden field `token`                       |
| `$emailUrl`                             | string           | `verify-email`                                                    | Request for another link                                                                   |
| `$fields`                               | array            | `profile`                                                         | Text or `null` keyed by field name, with the values of a rejected submission               |

### Submitted fields

| Page                      | Fields                                                                                     |
| ------------------------- | ------------------------------------------------------------------------------------------ |
| `login`                   | `username`, `password`                                                                     |
| `register`                | `username`, `email`, `password`                                                            |
| `confirm`, `verify-email` | `token`                                                                                    |
| `resend`, `recover`       | `email`                                                                                    |
| `challenge`               | `mode` (`device` or `recovery`), `code`                                                    |
| `reset`                   | `token`, `password`                                                                        |
| `setup`                   | `operation` (`begin`, `verify` or `cancel`), with `password` to begin and `code` to verify |
| `codes`, `disable`        | `password`, `code`                                                                         |
| `email`                   | `email`, `password`                                                                        |
| `profile`                 | `profile[first_name]` and the other keys of `$fields`                                      |

### Administration

`$actionUrl` of `admin-roles` and `admin-view` needs their `id` parameter in addition.

The packaged pages render the providers with `GridView` and `LinkPager`, and the account with `DetailView`. Sorting and
paging are plain links and the search is a separate GET form, so they register no script and need no jQuery. A
replacement view can use `GridView` with its filter row and the client script of the application.

#### `admin`

| Variable                   | Type                 | Content                                                                                                                               |
| -------------------------- | -------------------- | ------------------------------------------------------------------------------------------------------------------------------------- |
| `$dataProvider`            | `ActiveDataProvider` | Filtered page with sorting and pagination, ready for `GridView`                                                                       |
| `$filterModel`             | `AccountSearch`      | Filters, their labels and errors; its form name is empty                                                                              |
| `$entries`                 | list of arrays       | The same page with normalized values and the permitted actions                                                                        |
| `$roles`                   | list of strings      | Roles to filter by, empty without an `authManager` component                                                                          |
| `$previousUrl`, `$nextUrl` | string or `null`     | Neighboring pages with the current filters and order                                                                                  |
| `$createUrl`               | string or `null`     | Creation form                                                                                                                         |
| `$securityUrl`             | string               | Security page of the operator                                                                                                         |
| `$receipt`                 | string or `null`     | `admin-block`, `admin-unblock` or `admin-reset` once after a change, or `admin-create` when the operator may not open the new account |

The rows of `$dataProvider` are arrays with `id`, `username`, `email`, `confirmed_at`, `blocked_at`, `registered_at`,
`last_login_at` and `factor_enabled_at`. Some drivers return their numbers as text; `Administration::summary($row)`
converts a row to the values below. Entry `$entries[$index]` describes row `$index`:

| Key                                                       | Type             | Content                                                            |
| --------------------------------------------------------- | ---------------- | ------------------------------------------------------------------ |
| `id`                                                      | int or string    | Account ID as the driver returns it                                |
| `username`, `email`                                       | string           | Identifiers, not encoded                                           |
| `status`                                                  | string           | `active`, `pending` or `blocked`                                   |
| `confirmedAt`, `blockedAt`, `registeredAt`, `lastLoginAt` | int or `null`    | Unix times                                                         |
| `twoFactor`, `blocked`, `pending`                         | bool             | Flags                                                              |
| `viewUrl`                                                 | string           | Details of the account                                             |
| `actions`                                                 | array of strings | Review URLs keyed by `admin-block`, `admin-unblock`, `admin-reset` |

#### `admin-view`

| Variable                   | Type                 | Content                                                                                             |
| -------------------------- | -------------------- | --------------------------------------------------------------------------------------------------- |
| `$account`                 | array                | The keys of an entry from `id` to `twoFactor`, plus `profile` and `roles`                           |
| `$actions`                 | array of strings     | Review URLs keyed as in `$entries`                                                                  |
| `$rolesUrl`                | string or `null`     | Roles of the account                                                                                |
| `$dataProvider`            | `ActiveDataProvider` | Audit events, newest first, 20 per page                                                             |
| `$events`                  | list of arrays       | `operation`, `subject` (role or `null`), `actor` (username or `null` when deleted) and `occurredAt` |
| `$previousUrl`, `$nextUrl` | string or `null`     | Newer and older events                                                                              |
| `$adminUrl`                | string               | Directory                                                                                           |
| `$receipt`                 | string or `null`     | `admin-create` once after the creation                                                              |

`$account['profile']` maps the profile fields to text or `null` and is empty without a profile. `$account['roles']` is a
list of names, or `null` without an `authManager` component.

#### Administration forms

| Page                                     | Variables besides `$title` and `$actionUrl`                                                                               | Submitted fields                                |
| ---------------------------------------- | ------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------- |
| `admin-block`, `-unblock`, `-reset`      | `$id`, `$username`, `$operation` (`Operation`), `$adminUrl`, `$invalid`                                                   | `id`, `password`                                |
| `admin-create`                           | `$username`, `$email`, `$failure` (`denied`, `invalid`, `taken` or `null`), `$adminUrl`                                   | `username`, `email`, `new_password`, `password` |
| `admin-roles`                            | `$id`, `$username`, `$roles`, `$accountUrl`, `$adminUrl`, `$receipt` (`admin-role-assign`, `admin-role-revoke` or `null`) | None                                            |
| `admin-role-assign`, `admin-role-revoke` | `$id`, `$username`, `$role`, `$change` (`RoleChange`), `$rolesUrl`, `$invalid`                                            | `id`, `role`, `password`                        |

`password` is always the current password of the operator. `$roles` on `admin-roles` is a list of arrays with `name`,
`description`, `assigned` and `changeUrl`, which is `null` when the operator may not change the role.

[Back to documentation](../README.md#documentation)
