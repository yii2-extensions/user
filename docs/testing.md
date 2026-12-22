# Testing

This package provides [Composer](https://getcomposer.org/) scripts for local validation.

Tool references:

- [actionlint](https://github.com/rhysd/actionlint) validates GitHub Actions workflows.
- [codespell](https://github.com/codespell-project/codespell) checks spelling.
- [Composer Require Checker](https://github.com/maglnet/ComposerRequireChecker) checks declared dependencies.
- [Easy Coding Standard (ECS)](https://github.com/easy-coding-standard/easy-coding-standard) checks coding style.
- [EditorConfig Checker](https://github.com/editorconfig-checker/editorconfig-checker) checks file formatting.
- [Gitleaks](https://github.com/gitleaks/gitleaks) checks for exposed secrets.
- [Infection](https://infection.github.io/) runs mutation testing.
- [markdownlint-cli2](https://github.com/DavidAnson/markdownlint-cli2) checks Markdown structure.
- [PHPStan](https://phpstan.org/) checks types and control flow.
- [PHPUnit](https://phpunit.de/) runs the test suite.
- [Prettier](https://prettier.io/) checks Markdown and YAML formatting.
- [Rector](https://github.com/rectorphp/rector) previews automated refactoring.
- [ShellCheck](https://www.shellcheck.net/) checks embedded shell commands through actionlint.
- [yamllint](https://github.com/adrienverge/yamllint) validates YAML.
- [Zizmor](https://github.com/zizmorcore/zizmor) audits GitHub Actions workflows.

## Automated refactoring (Rector)

Run `composer rector-check` for a dry run. Use `composer rector` to apply the proposed changes.

## Coding standards (ECS)

Run `composer ecs-check` to check the shared PHP Forge coding standard. Use `composer ecs` to apply fixes.

## Database testing

Start an empty, disposable database. Use a dedicated test account with schema privileges on that database only. Set
`YII_USER_TEST_DSN`, `YII_USER_TEST_USERNAME` and `YII_USER_TEST_PASSWORD` in the test environment. Explicitly set
`YII_USER_TEST_ISOLATED=1` after checking the target. Run `composer tests -- --group database` once per service. The
tests create and drop tables under random prefixes. Never point them at an application database. Remove the environment
variables and dispose of each service after the run.

Each CLI subprocess must load the driver's PHP extension. Configure this in the test environment's PHP ini. MySQL and
MariaDB share a PDO driver and require separate runs.

Test classes declare their groups with `#[Group(...)]` attributes. Each portable class carries `database` and the driver
group named by the `YII_USER_TEST_DRIVER` constant, which `tests/bootstrap.php` derives from `YII_USER_TEST_DSN`
(`sqlite` when the DSN is unset). Use the driver column below as the group, for example
`composer tests -- --group pgsql`. A server driver group that does not match the DSN selects no case, so the run fails
with an empty suite. `RegistrationSqliteTest` and `ConfirmationSqliteTest` simulate storage failures with SQLite
triggers and deferred constraints. They carry only the `sqlite` group and always use a private in-memory SQLite
database. With a server DSN, `--group sqlite` therefore still runs these two classes and passes without confirming that
the group matches the DSN. Leave the DSN unset and run `composer tests` to run every case on SQLite.

The main build targets SQLite on PHP 8.3, 8.4, 8.5 and 8.6. The MySQL, MariaDB, PostgreSQL, SQL Server and Oracle
workflows each call the shared Yii database workflow on PHP 8.3, 8.5 and 8.6. Each job provisions a disposable service
and selects its driver group. Every build, PHPStan, ECS and dependency-check job runs once with `yiisoft/yii2` 2.0.56
and once with 22.0.x-dev, selected with `composer require yiisoft/yii2:<version>` or `composer update --with`. Locally,
`composer update --with yiisoft/yii2:2.0.56` selects Yii 2.0, which installs its Bower assets from the Asset Packagist
repository declared in `composer.json`.

| Engine                        | Yii driver | Example test DSN                                                      |
| ----------------------------- | ---------- | --------------------------------------------------------------------- |
| SQLite 3.55.0                 | `sqlite`   | Leave the DSN unset for the default run                               |
| MySQL 8.4.13                  | `mysql`    | `mysql:host=127.0.0.1;port=3306;dbname=accounts_test;charset=utf8mb4` |
| MariaDB 11.4.14               | `mysql`    | `mysql:host=127.0.0.1;port=3307;dbname=accounts_test;charset=utf8mb4` |
| PostgreSQL 17.12              | `pgsql`    | `pgsql:host=127.0.0.1;port=5432;dbname=accounts_test`                 |
| SQL Server 2022 (16.0.4335.5) | `sqlsrv`   | `sqlsrv:Server=127.0.0.1,1433;Database=accounts_test`                 |
| Oracle 26ai Free 23.26.4.0.0  | `oci`      | `oci:dbname=//127.0.0.1:1521/FREEPDB1;charset=AL32UTF8`               |

## Dependency definition check

Run `composer check-dependencies` to check the symbols used by the extension against its declared dependencies. Use
`composer validate --strict` to check the manifest.

The repository does not commit `composer.lock`. CI resolves dependencies on each run with `composer update` or
`composer require`, so a local resolution can select newer versions than an earlier run. The build jobs select the
Composer 2.11.4 executable. Separately, `require-dev` sets a floor of 2.11.4 for the `composer/composer` library used by
Foxy. After a local resolution, use `composer why composer/composer` and `composer audit` to inspect the development
dependencies.

## Mutation testing (Infection)

Run mutation testing.

```bash
composer mutation
```

Run mutation testing with PHPStan static analysis enabled.

```bash
composer mutation-static
```

Infection runs the `sqlite` group, so it needs no database service. CI enforces the thresholds in `infection.json5`:
every mutant in code that SQLite executes must be detected, and the overall score has a floor of 98% because the
branches for the other engines run only in the database workflows.

PHP must not serve cached bytecode to the mutant processes. Infection starts each mutant in a new PHP process, so an
option passed with `-d` to the parent does not reach them. If the CLI enables OPcache with a file cache, disable it
through an INI file that every PHP process loads. Keep the file in a private directory, and append that directory to the
current scan path: an empty first entry stands for the default directories.

```bash
(
    ini_dir="$(mktemp -d)" || exit 1
    trap 'rm -r "$ini_dir"' EXIT
    echo 'opcache.enable_cli=0' > "$ini_dir/opcache.ini"
    PHP_INI_SCAN_DIR="${PHP_INI_SCAN_DIR:-}:$ini_dir" composer mutation
)
```

The subshell returns the exit status of the mutation run, and its trap removes the directory whether the run passes or
fails.

## Repository quality checks

CI runs actionlint, codespell, EditorConfig Checker, markdownlint-cli2, Prettier and yamllint through the shared
[yii2-framework/actions](https://github.com/yii2-framework/actions) quality workflow, at the version pinned in
`.github/workflows/quality.yml`. Each tool uses the default configuration stored beside its action in that repository.

`.editorconfig` covers charset, line endings, indentation and trailing whitespace only. Prettier takes the remaining
rules from the shared
[`actions/prettier/quality.json`](https://github.com/yii2-framework/actions/blob/main/actions/prettier/quality.json):
Markdown wraps prose at 120 columns (`proseWrap: always`), and `CHANGELOG.md` keeps its line breaks. To check formatting
before pushing, pass a copy of that file to Prettier.

```bash
prettier --check --config /path/to/quality.json '**/*.md' '**/*.{yml,yaml}'
```

Make actionlint and ShellCheck available on `PATH` to lint workflows locally.

```bash
composer actionlint
```

## Static analysis (PHPStan)

Run `composer static` to analyze `src/` and `tests/` at the maximum level with strict rules, using the Yii extension and
the test application configuration.

## Unit tests (PHPUnit)

Use a clean checkout with the [runtime requirements](installation.md#requirements), PDO SQLite, a writable temporary
directory and PHP CLI subprocesses enabled. The default suite creates disposable in-memory databases. Concurrent tests
use a private SQLite file shared by two processes. Mail goes to a synthetic mailbox.

```shell
composer install
composer tests
```

The build workflow collects line coverage of `src/` with PCOV and uploads it to Codecov. To see the same figures
locally, enable PCOV and ask PHPUnit for a text report.

```shell
php -d pcov.enabled=1 vendor/bin/phpunit --coverage-text --only-summary-for-coverage-text
```

The `database` group installs the migration, reverses it and reinstalls it with the same prefix. Separate tests check
transaction rollback on failed writes, foreign keys and normalized uniqueness. On SQLite and Oracle the suite checks
that ActiveRecord omits the identity ID, receives a generated key and uses it for the related account.

The group also covers credential redaction, registration, confirmation, reset, mailbox changes, profile editing,
authenticator and recovery, staff permissions and concurrent requests. The functional tests dispatch the module routes
through a Yii web application.

## Web application checks

For a web smoke test, mount the module with a synthetic transport. Register and confirm a new account, sign in, enroll a
test device, sign out and check that a password alone leaves the visitor at the challenge. Verify a fresh code, a
one-use recovery code and device replacement. Exercise a separate account in another cookie jar while the first is
challenged. Check keyboard navigation, error focus, paste, mobile layouts, dark mode and both URL formats with
JavaScript disabled. Review staff visibility and use a disposable target to check block, unblock and reset delivery.

## Workflow security checks

CI runs zizmor and Gitleaks through the shared security workflow. Gitleaks uses its default rules. The Gitleaks scan
requires `GITLEAKS_LICENSE` in the workflow.

Make zizmor available on `PATH` to audit the workflows locally with the same pedantic persona.

```bash
composer zizmor
```

Zizmor needs GitHub API access for its online audits. Use the offline flag to run without API access.

```bash
composer zizmor -- --offline
```

## Passing extra arguments

Pass arguments after `--` to select the database group or a single test class.

```shell
composer tests -- --group database
composer tests -- --filter AccountConcurrencyTest
```

[Back to documentation](../README.md#documentation)
