---
name: yii2-user
description: Use when reviewing Yii User registration, login services and host configuration in this legacy package.
license: MIT
---

# Integrate the User package carefully

This checkout is `yii2-extensions/user`, namespace `Yii\User`, PHP >=8.1 and Yii `^2.2`. Do not substitute Yii 22 or
another user module API. Resolve installed paths, reference and actual dependencies separately from the lockfile before
proposing integration.

## Inspect configuration before wiring

Read `UserModule.php`, `config/web/`, ActiveRecord classes and the Login/Register use cases. Despite its name, this
revision's `UserModule` is a final configuration class that does not extend `yii\base\Module`. The bundled module
configuration names it as a module; flag that mismatch rather than claiming the configuration runs successfully.

The class has readonly constructor settings for registration, confirmation, login, IP ranges and token lifetimes. A
declared flag or token constant does not prove a complete recovery or two-factor flow exists. Trace callers and routes
before advertising those capabilities. The mailer definition enables file transport: a successful local capture does not
prove email delivery.

## Login and registration semantics

`LoginService::run()` checks the account identity, calls the web User login method and updates `last_login_at` through
the repository's spelled `updateAtttributes()` method. A false result can follow a successful login if persistence
fails; do not assume failure implies the session remained anonymous. Inspect the controller and form validation path
too.

`checkAllowedIp()` scans configured ranges and returns false for an empty list. Do not infer an allow-all policy from
the empty default without examining its caller.

`RegisterService::run()` rejects an existing identity, generates its auth key, saves it, links the account and hashes
the password with Argon2i before saving the account. It then links profile/social records. It does not wrap the whole
sequence in a transaction; repository transactions per save do not guarantee atomic registration. Test partial failure
explicitly. Never log generated passwords, auth keys or tokens.

## Verify safely

Use disposable database, session and mail capture. Verify invalid/valid credentials, missing identity, allowed/denied IP
ranges, successful login followed by persistence failure, duplicate registration and partial save failure. Trace
activation and token expiry only where implemented; preserve CSRF, access checks and password hashing. Do not weaken
production security or send real mail during evaluation.

Report missing vendor/configuration and exact runtime versions. Static review is not an authentication security
certification, model execution or native skill activation.
