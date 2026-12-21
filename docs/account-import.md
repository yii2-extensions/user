# Importing existing accounts

Use `AccountImporter` to copy eligible accounts into a new Yii 2.0.56+ or Yii 22.0 installation. It reads a snapshot and
leaves the original schema untouched. Keep a restorable backup and rehearse the switch offline. Configure the new
routes, session identity and database connection in the host application before switching traffic.

## Choose a path

| Starting point                                    | Action                                                                                  |
| ------------------------------------------------- | --------------------------------------------------------------------------------------- |
| New installation                                  | [Migrate an unused prefix](installation.md) and enable account features.                |
| Matching SQLite snapshot                          | Inspect a frozen copy and import into a separate, empty destination as described below. |
| Customized schema, external identities or factors | Inventory credentials and plan verified conversion or re-enrollment before switching.   |

The migration refuses a prefix containing account tables. It does not patch existing tables in place.

## Check compatibility

This guide covers the SQLite snapshot built by `tests/support/AccountSnapshot.php` in the source checkout. The
[database matrix](testing.md#database-testing) covers destination engines only. Other source schemas and drivers need
separate verification.

The fixture uses the prefix `old_` and an `id` primary key on each table. Compare these tables and columns with your
snapshot before running `inspect()`.

- `identity` contains `id` and `auth_key`. Each account shares its identity's ID.
- `account` supplies `id`, `username`, `email`, `password_hash`, `confirmed_at`, `blocked_at`, `flags` and
  `unconfirmed_email`. The importer ignores `accept_terms`, `created_at`, `updated_at`, `registration_ip`,
  `ip_last_login`, `last_login_at` and `last_logout_at`.
- `profile` has `id`, `first_name`, `last_name`, `public_email`, `location`, `bio` and `timezone`. An account can have
  one profile or none.
- `token` has `id` and `code`. The importer checks that the table exists and skips its contents.
- `social_account` has only `id` and must be empty. The importer rejects a source with a `totp` or `account_factor`
  table.

Use a read-only source connection and set each connection's `tablePrefix` independently. Rehearse with a copy of your
own schema and data before scheduling a switch.

- Positive account IDs of up to 18 digits must have matching identity rows. Resolve orphaned profiles or identities
  before adoption. The importer preserves the ID, confirmation and blocking timestamps and an eligible profile.
- Trim and lowercase usernames and email addresses before checking for collisions. Resolve conflicts by verifying
  ownership. The importer rejects duplicate normalized values and never merges accounts.
- Only complete PHP Argon2i and Argon2id hashes are accepted. On successful password verification the module can upgrade
  older hashes to Argon2id. Plan a verified password reset separately for incompatible credentials.
- Resolve unknown columns, pending address changes, nonzero flags, invalid status values, external identities, existing
  factor records and unsupported profile data before cutover. Do not discard a protection requirement to make an import
  pass. Arrange controlled re-enrollment first.
- Each adopted account receives a new session key. Old browser sessions, tokens, IP and activity history, acceptance
  metadata and provider state do not transfer. Retain any required consent and audit history separately. Review the
  host's RBAC assignments against preserved IDs.

## Rehearse and switch

1. Freeze writes, take a verified backup and create a read-only copy. Install the new schema on a different, empty
   prefix. Keep the destination offline throughout import.
2. Inspect from a host console command. Review the count against the source before calling `import()`. The example uses
   two Yii `Connection` components named `accountSnapshot` and `db`.

   ```php
   use yii2\extensions\user\adoption\AccountImporter;

   $importer = new AccountImporter(Yii::$app->get('accountSnapshot'), Yii::$app->getDb());
   $count = $importer->inspect();
   ```

3. After reviewing the inspection, run `$imported = $importer->import();` with the same frozen input. The importer
   repeats preflight, requires an empty destination and writes all adopted accounts in one transaction. Oracle needs
   permission to alter the destination identity table. Before opening the data transaction the importer advances the
   Oracle identity generator past the highest imported ID. This DDL commits independently. A failed import rolls back
   the rows and can leave that generator advanced. Inspect the destination before retrying. Avoid logging account rows
   or hashes.
4. Reconcile IDs, normalized identifiers, status counts, profiles and host roles. Confirm that active users can sign in,
   blocked accounts stay blocked and pending users can request fresh confirmation. Verify application URLs, mail
   handoff, authenticator enrollment and recovery with synthetic accounts.
5. Switch the host's application and console configuration together, expire old sessions and restart long-running
   workers. Open access only after the checks pass. Keep the original database protected and read-only.

## Restore

Before accepting new writes, rollback means restoring the previous deployment, its connection settings and its protected
snapshot. Invalidate browser sessions and issue fresh proofs as needed. After the new system has accepted writes, stop
traffic and reconcile changes, including password resets, email changes, blocks and factor enrollment, before switching
back. Restoring a stale backup can undo revocations. Keep application keys with the corresponding backup. A migration
`down` drops the new tables and cannot undo an import or recover post-cutover changes.

[Back to documentation](../README.md#documentation)
