# Usage examples

The examples mount the module as `account`, as the [README](../README.md#usage) does. Replace the ID in routes and mail
URLs if you choose another one.

## Choose who may sign in

`PasswordAdmission` covers an application without a rule of its own. Write a policy when more than the password decides.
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
                // Guests are redirected to account/login and return here; signed-in accounts reach every action.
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

Set `enableAdministration` to `true` and create the permissions in the application's RBAC. One command creates them,
together with an `administrator` role that holds all of them:

```bash
php yii account/create-admin-role administrator
```

The [installation guide](installation.md#create-the-first-account) describes how it treats existing items. For your own
role design, create the items yourself instead. This console action defines two roles: support can look accounts up and
send reset links, administrators can also create accounts, change roles, block and unblock.

```php
use yii\console\Controller;
use yii\console\ExitCode;

final class AccountRolesController extends Controller
{
    public function actionInstall(): int
    {
        $auth = \Yii::$app->getAuthManager();
        $names = ['view', 'reset', 'create', 'roles', 'block', 'unblock', 'administrator'];
        $permissions = [];

        foreach ($names as $name) {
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
        // Confirmed accounts with a first password chosen by the operator.
        $auth->addChild($administrator, $permissions['create']);
        // A role with any staff permission also needs 'accounts.administrator'.
        $auth->addChild($administrator, $permissions['roles']);
        // Blocking needs both grants, and another active administrator as the actor.
        $auth->addChild($administrator, $permissions['block']);
        $auth->addChild($administrator, $permissions['administrator']);

        return ExitCode::OK;
    }
}
```

Each change also asks for the operator's current password and refuses the operator's own account. The target check
passes `['accountId' => '<id>']`, and `accounts.roles` also receives the `role`, so a rule can exempt accounts or roles:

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

Register the rule with the authorization manager, then store it on each permission. Setting `ruleName` on the object
alone changes nothing: the manager persists it only through `update()`.

```php
$auth = \Yii::$app->getAuthManager();
$rule = new NotServiceAccount();

$auth->add($rule);

foreach (['accounts.block', 'accounts.unblock', 'accounts.reset'] as $name) {
    $permission = $auth->getPermission($name);

    if ($permission === null) {
        throw new \RuntimeException("Install the '{$name}' permission before attaching its rule.");
    }

    $permission->ruleName = $rule->name;
    $auth->update($name, $permission);
}
```

## Provision and rotate the authenticator key

Generate one random 32-byte key per deployment and keep it in a file outside version control. The same file must reach
every worker and every restore. An existing key is never overwritten.

```bash
php yii account/key config/keys/totp-primary.key
```

Only the account that runs the command can enter the directory and read the key. Run it as the account that runs PHP, or
give that account both: reading the key also needs access to `config/keys/`. The
[configuration guide](configuration.md#authenticator-and-recovery) has an equivalent shell command.

Rotate in two deployments. First generate `config/keys/totp-2027-01.key` the same way, add it to the ring under a new ID
and keep `primary` as the active ID, until every worker and every restore has the file and the entry. Only then select
the new ID as active: each enrolled seed is rewrapped with the active key the next time its owner proves a device code,
and a worker that lacks that key rejects the valid codes of that account. A recovery-code sign-in does not rewrap the
seed, so an account that only uses recovery codes keeps needing the previous key. Keep the previous key in the ring,
also in the configuration a rollback would restore.

The configuration of the second deployment:

```php
use yii2\extensions\user\factor\Authenticator;

$key = static fn(string $id): string|false => file_get_contents(__DIR__ . "/keys/totp-{$id}.key");

return [
    'authenticator' => new Authenticator(
        'Example',
        // New seeds and rewrapped seeds use this key.
        '2027-01',
        [
            '2027-01' => $key('2027-01'),
            // Still needed to open the seeds that have not been rewrapped. Removing it locks those accounts out.
            'primary' => $key('primary'),
        ],
    ),
];
```

A key ID uses 1 to 32 letters, digits, underscores or hyphens. The issuer appears in the authenticator application and
cannot contain a colon or a percent sign.

## Replace the packaged forms

To add only a link back to the application, set the module's `enableHomeLink` to `true`; it needs no layout file.

Point a page at an application view. The variables differ per page and are a stable contract, listed in the
[configuration guide](configuration.md#view-variables).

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

// Confirmed accounts that are not blocked, latest confirmation first.
$active = new ActiveDataProvider([
    'query' => AccountRecord::find()
        ->select(['id', 'username', 'email', 'confirmed_at'])
        ->where(['blocked_at' => 0])
        ->andWhere(['>', 'confirmed_at', 0])
        ->orderBy(['confirmed_at' => SORT_DESC, 'username' => SORT_ASC]),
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

The module's own directory query is available as a data provider. It checks `accounts.view` for the signed-in operator,
applies the [filters and order](configuration.md#directory) of the request and never selects a credential:

```php
use yii2\extensions\user\admin\{AccountSearch, Administration};

$filter = new AccountSearch();
$filter->load(\Yii::$app->getRequest()->get());

$administration = new Administration(
    \Yii::$app->getDb(),
    \Yii::$app->getUser(),
    null,
    \Yii::$app->getAuthManager(),
);

echo \yii\grid\GridView::widget([
    'dataProvider' => $administration->search($filter),
    'filterModel' => $filter,
    'columns' => ['username', 'email:email', 'registered_at:datetime', 'last_login_at:datetime'],
]);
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

[Back to documentation](../README.md#documentation)
