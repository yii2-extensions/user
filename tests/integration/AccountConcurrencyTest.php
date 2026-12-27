<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\integration;

use PHPUnit\Framework\Attributes\Group;
use Yii;
use yii\console\Application;
use yii\helpers\FileHelper;
use yii\rbac\DbManager;
use yii2\extensions\user\confirmation\Confirmation;
use yii2\extensions\user\factor\{AccountFactors, Authenticator};
use yii2\extensions\user\link\AccountLinks;
use yii2\extensions\user\registration\Registration;
use yii2\extensions\user\session\AccountIdentity;
use yii2\extensions\user\tests\support\{ConcurrentProof, DatabaseTestCase, FactorClock, Mailbox, RbacTables, StaffRoles};

/**
 * Concurrency tests for single-use account proofs across two real connections with {@see ConcurrentProof}.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
final class AccountConcurrencyTest extends DatabaseTestCase
{
    private string|null $file = null;

    public function testConsumeEachProofInOnlyOneRequest(): void
    {
        $mail = new Mailbox();
        $confirmation = new Confirmation($this->db, $mail, 'https://accounts.example.test/people/confirm');
        $email = 'member@example.test';
        $accepted = (new Registration($this->db, $confirmation))->accept('member', $email, self::PASSWORD);
        self::assertTrue($accepted, 'The concurrent test requires a pending registration.');
        self::assertSame(
            ['accepted', 'spent'],
            ConcurrentProof::race($this->db, ['operation' => 'confirmation', 'code' => $mail->message(0)['token']]),
            'Confirmation must change account status exactly once.',
        );

        $id = $this->rows('account')->select('id')->scalar($this->db);

        if (!is_int($id) && !is_string($id)) {
            self::fail('The confirmed account must have an ID.');
        }

        $owner = AccountIdentity::load($this->db, $id);
        self::assertNotNull($owner, 'The winner must leave one active owner.');
        $clock = new FactorClock();
        $key = random_bytes(32);
        $service = new AccountFactors($this->db, new Authenticator('Example', 'key', ['key' => $key], $clock));
        $pending = $service->begin($owner, self::PASSWORD);
        $provisioning = $service->provisioning($owner, $pending);
        self::assertNotNull($provisioning, 'The pending setup must expose its manual key.');
        $seed = $provisioning['secret'];
        $result = $service->activate($owner, $pending, $clock->code($seed));
        self::assertIsArray($result, 'The authenticator must start with an accepted setup code.');
        self::assertArrayHasKey(0, $result['codes'], 'The setup must print at least one recovery code.');
        $proof = ['id' => $owner->getId(), 'key' => bin2hex($key)];

        self::assertSame(
            ['accepted', 'spent'],
            ConcurrentProof::race($this->db, $proof + ['operation' => 'device', 'code' => $clock->code($seed, 30)]),
            'Only one request may advance the same time step.',
        );
        self::assertSame(
            ['accepted', 'spent'],
            ConcurrentProof::race($this->db, $proof + ['operation' => 'recovery', 'code' => $result['codes'][0]]),
            'Only one recovery request may consume the printed code.',
        );
        self::assertSame(7, (int) $this->rows('account_code')->count('*', $this->db), 'One code must be spent.');
        (new AccountLinks($this->db))->requestReset($email, $mail->sender('reset'));
        self::assertSame(
            ['accepted', 'spent'],
            ConcurrentProof::race($this->db, ['operation' => 'password', 'code' => $mail->message(1)['token']]),
            'Only one request may consume the password link.',
        );
        self::assertSame(
            3,
            (int) $this->rows('account_event')->count('*', $this->db),
            'Only enrollment, successful recovery and a single reset must be recorded.',
        );
    }

    public function testIssueOneLinkForConcurrentRegistrationsAndEligibleResends(): void
    {
        self::assertSame(
            ['accepted', 'spent'],
            ConcurrentProof::race($this->db, ['operation' => 'register']),
            'Both registrations must receive a receipt but only one may deliver an initial link.',
        );
        self::assertSame(1, (int) $this->rows('identity')->count('*', $this->db), 'The duplicate must release its ID.');
        self::assertSame(1, (int) $this->rows('account')->count('*', $this->db), 'The username may be registered once.');
        $initial = $this->rows('account_confirmation')->select('digest')->scalar($this->db);
        $this->db->createCommand()->update('{{%account_confirmation}}', ['issued_at' => time() - 61])->execute();

        self::assertSame(
            ['accepted', 'spent'],
            ConcurrentProof::race($this->db, ['operation' => 'resend']),
            'Only one concurrent resend may issue a replacement for the same account.',
        );
        self::assertSame(
            1,
            (int) $this->rows('account_confirmation')->count('*', $this->db),
            'A pair of concurrent resends must preserve a single live link.',
        );
        self::assertFalse(
            $this->rows('account_confirmation')->where(['digest' => $initial])->exists($this->db),
            'The concurrent resend must replace the initial digest.',
        );
    }

    public function testKeepAnActiveAdministratorAfterSimultaneousSuspensionRequests(): void
    {
        $one = $this->member('first');
        $two = $this->member('second');
        $outcomes = ConcurrentProof::race(
            $this->db,
            [
                'operation' => 'block',
                'id' => $one->getId(),
                'other' => $two->getId(),
                'password' => self::PASSWORD,
            ],
        );

        self::assertSame(['accepted', 'spent'], $outcomes, 'Only one of the two staff changes may commit.');
        self::assertSame(
            1,
            (int) $this->rows('account')->where(['blocked_at' => 0])->count('*', $this->db),
            'One active administrator must remain.',
        );
        self::assertSame(
            1,
            (int) $this->rows('account_event')->where(['operation' => 'admin-block'])->count('*', $this->db),
            'Only the committed change may appear in the audit trail.',
        );
    }

    public function testKeepAnAdministratorAfterSimultaneousRoleRevocations(): void
    {
        $one = $this->member('first');
        $two = $this->member('second');

        $auth = new DbManager(['db' => $this->db]);

        new Application(
            [
                'id' => 'race',
                'basePath' => __DIR__,
                'components' => ['authManager' => $auth, 'db' => $this->db],
            ],
        );

        RbacTables::install($this->db);

        try {
            StaffRoles::install($auth);

            $administrator = $auth->getRole('administrator');

            self::assertNotNull(
                $administrator,
                'The fixture role must exist.',
            );

            $auth->assign($administrator, $one->getId());
            $auth->assign($administrator, $two->getId());

            self::assertSame(
                ['accepted', 'spent'],
                ConcurrentProof::race(
                    $this->db,
                    [
                        'operation' => 'demote',
                        'id' => $one->getId(),
                        'other' => $two->getId(),
                        'password' => self::PASSWORD,
                    ],
                ),
                'Only one of the two revocations may commit.',
            );
            self::assertCount(
                1,
                $auth->getUserIdsByRole('administrator'),
                'One administrator must remain.',
            );
            self::assertSame(
                1,
                (int) $this->rows('account_event')->where(['operation' => 'admin-role-revoke'])->count('*', $this->db),
                'Only the committed change may appear in the audit trail.',
            );
        } finally {
            RbacTables::remove($this->db);

            Yii::$app = null;
        }
    }

    public function testKeepBothRevocationsInTheAuthorizationFiles(): void
    {
        $directory = sys_get_temp_dir() . '/user-race-' . bin2hex(random_bytes(12));

        FileHelper::createDirectory($directory, 0o700);

        $operators = [$this->member('first'), $this->member('second')];
        $targets = [$this->member('third'), $this->member('fourth')];

        try {
            $auth = StaffRoles::files($directory);

            StaffRoles::install($auth);

            $administrator = $auth->getRole('administrator');
            $support = $auth->getRole('support');

            self::assertNotNull(
                $administrator,
                'The fixture role must exist.',
            );
            self::assertNotNull(
                $support,
                'The fixture role must exist.',
            );

            foreach ($operators as $operator) {
                $auth->assign($administrator, $operator->getId());
            }

            foreach ($targets as $target) {
                $auth->assign($support, $target->getId());
            }

            // Neither request touches an account of the other one.
            $outcomes = ConcurrentProof::race(
                $this->db,
                [
                    'operation' => 'file-role',
                    'id' => $operators[0]->getId(),
                    'other' => $targets[0]->getId(),
                    'id2' => $operators[1]->getId(),
                    'other2' => $targets[1]->getId(),
                    'password' => self::PASSWORD,
                    'directory' => $directory,
                ],
            );

            self::assertSame(
                [
                    'accepted',
                    'accepted',
                ],
                $outcomes,
                'Both revocations are permitted.',
            );
            self::assertSame(
                [],
                StaffRoles::files($directory)->getUserIdsByRole('support'),
                'Neither request may write back an assignment that the other one revoked.',
            );
        } finally {
            FileHelper::removeDirectory($directory);
        }
    }

    /**
     * Gives independent SQLite processes access to the same disposable schema.
     */
    protected function sqliteDsn(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'yii-account-race-');

        self::assertNotFalse($file, 'The shared database needs a temporary file.');

        $this->file = $file;

        return 'sqlite:' . $file;
    }

    /**
     * Removes the local database only after closing both workers and rolling back the schema.
     */
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            if ($this->file !== null && is_file($this->file)) {
                unlink($this->file);
            }
        }
    }
}
