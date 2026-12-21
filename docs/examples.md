# Usage examples

The examples mount the module as `account`, as the [README](../README.md#usage) does. Replace the ID in routes and mail
URLs if you choose another one.

## Choose who may sign in

The admission policy runs after the password matches and again when a second proof is submitted. It receives the account
identity and returns one of three decisions.

```php
namespace app\accounts;

use Yii;
use yii2\extensions\user\session\{AccountIdentity, LoginAdmission, LoginDecision};

final class TenantAdmission implements LoginAdmission
{
    public function decide(AccountIdentity $identity): LoginDecision
    {
        $auth = Yii::$app->getAuthManager();
        $id = $identity->getId();

        // The password was correct, but the application still refuses the session.
        if ($auth->checkAccess($id, 'tenant.suspended')) {
            return LoginDecision::DENY;
        }

        // Only an enrolled authenticator passes. An account without one cannot sign in.
        if ($auth->checkAccess($id, 'accounts.view')) {
            return LoginDecision::REQUIRES_SECOND_FACTOR;
        }

        // Signs in with the password alone, unless the owner enrolled an authenticator by choice.
        return LoginDecision::COMPLETE;
    }
}
```

Enroll a member of staff before granting the role that requires the second factor. While the policy returns
`REQUIRES_SECOND_FACTOR`, the owner cannot turn two-step verification off.

## Protect application routes

The module signs the identity in through Yii's `user` component, so the standard access filter applies. Send guests to
the mounted login form:

```php
return [
    'components' => [
        'user' => [
            'identityClass' => \yii2\extensions\user\session\AccountIdentity::class,
            'enableAutoLogin' => false,
            'loginUrl' => ['/account/login'],
        ],
    ],
];
```

```php
use yii\filters\AccessControl;
use yii\web\Controller;

final class InvoiceController extends Controller
{
    public function behaviors(): array
    {
        return [
            'access' => [
                'class' => AccessControl::class,
                // Guests are redirected to account/login; signed-in accounts reach every action.
                'rules' => [['allow' => true, 'roles' => ['@']]],
            ],
        ];
    }

    public function actionIndex(): string
    {
        // The account ID survives password resets and email changes, so it is safe as a foreign key.
        $accountId = \Yii::$app->getUser()->getId();

        return $this->render('index', ['accountId' => $accountId]);
    }
}
```

Sign out with a CSRF-protected POST to `account/logout`. A GET is rejected.

```php
use yii\helpers\Html;

echo Html::beginForm(['/account/logout'], 'post');
echo Html::submitButton('Sign out');
echo Html::endForm();
```

## Grant staff permissions

Set `enableAdministration` to `true` and create the permissions in the application's RBAC. This console action defines
two roles: support can look accounts up and send reset links, administrators can also block and unblock.

```php
use yii\console\Controller;
use yii\console\ExitCode;

final class AccountRolesController extends Controller
{
    public function actionInstall(): int
    {
        $auth = \Yii::$app->getAuthManager();
        $permissions = [];

        foreach (['view', 'reset', 'block', 'unblock', 'administrator'] as $name) {
            $permissions[$name] = $auth->createPermission("accounts.{$name}");
            $auth->add($permissions[$name]);
        }

        $support = $auth->createRole('support');
        $auth->add($support);
        // Opens account/admin. Without it every staff route answers 403.
        $auth->addChild($support, $permissions['view']);
        // Mails a reset link to the stored address. Staff never see or choose a password.
        $auth->addChild($support, $permissions['reset']);

        $administrator = $auth->createRole('administrator');
        $auth->add($administrator);
        $auth->addChild($administrator, $support);
        $auth->addChild($administrator, $permissions['unblock']);
        // Blocking needs both grants, and another active administrator as the actor.
        $auth->addChild($administrator, $permissions['block']);
        $auth->addChild($administrator, $permissions['administrator']);

        return ExitCode::OK;
    }
}
```

Each change also asks for the operator's current password and refuses the operator's own account. The target check
passes `['accountId' => '<id>']`, so a rule can exempt accounts:

```php
use yii\rbac\Rule;

final class NotServiceAccount extends Rule
{
    public $name = 'notServiceAccount';

    public function execute($user, $item, $params): bool
    {
        // IDs below 100 belong to integrations in this application; nobody blocks or resets them from the directory.
        return (int) ($params['accountId'] ?? 0) >= 100;
    }
}
```

Attach it to `accounts.block`, `accounts.unblock` and `accounts.reset` with `$permission->ruleName`.

## Provision and rotate the authenticator key

Generate one random 32-byte key per deployment and keep it in the secret store. The same key must reach every worker and
every restore.

```bash
php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'
```

To rotate, add the new key under a new ID and select it as active. Keep the previous key in the ring: each enrolled seed
is rewrapped with the active key the next time its owner proves a code.

```php
use yii2\extensions\user\factor\Authenticator;

$key = static fn(string $name): string => base64_decode((string) getenv($name), true);

return [
    'authenticator' => new Authenticator(
        'Example',
        // New seeds and rewrapped seeds use this key.
        '2027-01',
        [
            '2027-01' => $key('ACCOUNTS_TOTP_KEY_2027'),
            // Still needed to open the seeds that have not been rewrapped. Removing it locks those accounts out.
            'primary' => $key('ACCOUNTS_TOTP_KEY'),
        ],
    ),
];
```

A key ID uses 1 to 32 letters, digits, underscores or hyphens. The issuer appears in the authenticator application and
cannot contain a colon or a percent sign.

## Replace the packaged forms

Point a form at an application view. Each view receives `$title`, `$actionUrl` and the variables documented in the
packaged template of the same name under `src/session/views/`.

```php
return [
    'viewLayout' => '@app/views/account/layout.php',
    'loginView' => '@app/views/account/login.php',
    'registrationView' => '@app/views/account/register.php',
    // Every other form is keyed by its action ID. `recovery-codes` is the one-time list shown after setup.
    'views' => [
        'security' => '@app/views/account/security.php',
        'recovery-codes' => '@app/views/account/recovery-codes.php',
    ],
];
```

Keep the CSRF field, the form labels and the error focus in a replacement. To restyle the packaged forms instead,
override the stylesheet bundle:

```php
return [
    'components' => [
        'assetManager' => [
            'bundles' => [
                \yii2\extensions\user\session\assets\AccountAsset::class => [
                    'sourcePath' => '@app/assets/account',
                    'css' => ['account.css'],
                ],
            ],
        ],
    ],
];
```

## Query accounts from the application

The account tables are ActiveRecord classes. Read them in reports, data providers and relations; change them only
through the module's routes, which own the transaction and its checks.

```php
use yii\data\ActiveDataProvider;
use yii2\extensions\user\registration\AccountRecord;

// Confirmed accounts that are not blocked, newest first.
$active = new ActiveDataProvider([
    'query' => AccountRecord::find()
        ->select(['id', 'username', 'email', 'confirmed_at'])
        ->where(['blocked_at' => 0])
        ->andWhere(['>', 'confirmed_at', 0])
        ->orderBy(['id' => SORT_DESC]),
    'pagination' => ['pageSize' => 50],
]);

// Registrations that never confirmed their mailbox.
$pending = AccountRecord::find()->where(['confirmed_at' => 0])->count();
```

An application model can point at an account with an ordinary relation:

```php
use yii\db\ActiveQuery;
use yii\db\ActiveRecord;
use yii2\extensions\user\registration\AccountRecord;

final class Invoice extends ActiveRecord
{
    public function getAccount(): ActiveQuery
    {
        return $this->hasOne(AccountRecord::class, ['id' => 'account_id']);
    }
}
```

## Clear expired counters

Attempt limits are stored in the database. The module removes expired counters on about one attempt in a hundred; a
scheduled console action clears the rest.

```php
use yii\console\Controller;
use yii\console\ExitCode;
use yii2\extensions\user\storage\Attempt;

final class AccountMaintenanceController extends Controller
{
    public function actionPurge(): int
    {
        $removed = Attempt::purge(\Yii::$app->getDb());

        $this->stdout("Removed {$removed} expired attempt counters.\n");

        return ExitCode::OK;
    }
}
```

## Adopt existing accounts

Inspect a frozen snapshot first, then import it into a separate, empty schema. The count comes from the same preflight
that `import()` repeats, so a mismatch stops before any row is written.

```php
use yii2\extensions\user\adoption\AccountImporter;

$importer = new AccountImporter(\Yii::$app->get('accountSnapshot'), \Yii::$app->getDb());

// Throws RuntimeException on an unsupported hash, an orphaned row or two accounts with the same normalized name.
$eligible = $importer->inspect();

// One transaction. IDs, password hashes, status and profiles are preserved; every session key is new.
$imported = $importer->import();
```

The [Account Import Guide](account-import.md) lists the accepted source layout and the switch and restore procedures.

[Back to documentation](../README.md#documentation)
