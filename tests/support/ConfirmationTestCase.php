<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\support;

use RuntimeException;
use SensitiveParameter;
use yii\db\Expression;
use yii2\extensions\user\confirmation\{Confirmation, ConfirmationDelivery};
use yii2\extensions\user\registration\Registration;

/**
 * Connects {@see Confirmation} to the migrated schema and records each delivery with its transaction state.
 */
abstract class ConfirmationTestCase extends DatabaseTestCase
{
    protected const string EMAIL = 'person@example.test';
    protected const string ENDPOINT = 'https://accounts.example.test/tenant/index.php?r=members%2Fconfirm';

    protected Confirmation $confirmation;

    /**
     * @var list<array{email: string, url: string, inTransaction: bool}>
     */
    protected array $deliveries = [];

    protected bool $rejectDelivery = false;

    /**
     * Moves the stored issue time beyond the resend cooldown without waiting in real time.
     *
     * @param int $seconds Number of seconds to subtract from the issue and expiry times.
     */
    final protected function ageIssue(int $seconds = 61): void
    {
        $this
            ->db
            ->createCommand()
            ->update(
                '{{%account_confirmation}}',
                [
                    'issued_at' => new Expression("[[issued_at]] - {$seconds}"),
                    'expires_at' => new Expression("[[expires_at]] - {$seconds}"),
                ],
            )->execute();
    }

    /**
     * Reads the confirmation timestamp of the only account in this scenario.
     */
    final protected function confirmedAt(): int
    {
        return (int) $this
            ->rows('account')
            ->select('confirmed_at')
            ->scalar($this->db);
    }

    /**
     * Submits a synthetic registration through the service under test.
     *
     * @param string $username Account name used to exercise uniqueness.
     * @param string $email Address to pass to the in-memory delivery adapter.
     *
     * @return bool Whether registration accepted the request, including an eligible duplicate.
     */
    final protected function register(string $username = 'test_person', string $email = self::EMAIL): bool
    {
        $registration = new Registration($this->db, $this->confirmation);

        return $registration->accept($username, $email, 'synthetic registration phrase');
    }

    /**
     * Requests another link through the service, which records each delivery on this test case.
     *
     * @param string $email Address submitted to the resend form.
     */
    final protected function resend(string $email): void
    {
        $this
            ->confirmation
            ->resend($email);
    }

    /**
     * Counts rows under the test prefix after the transaction has closed.
     *
     * @param string $table Logical table name without the prefix.
     */
    final protected function rowCount(string $table): int
    {
        return (int) $this->rows($table)->count('*', $this->db);
    }

    /**
     * Installs the schema and an in-memory delivery adapter that can simulate a transport failure.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $delivery = self::createStub(ConfirmationDelivery::class);

        $delivery
            ->method('send')
            ->willReturnCallback(
                function (
                    string $email,
                    #[SensitiveParameter]
                    string $url,
                ): void {
                    $this->deliveries[] = [
                        'email' => $email,
                        'url' => $url,
                        'inTransaction' => $this->db->getMasterPdo()->inTransaction(),
                    ];

                    if ($this->rejectDelivery) {
                        throw new RuntimeException('Synthetic delivery failure for ' . $url);
                    }
                }
            );

        $this->confirmation = new Confirmation($this->db, $delivery, self::ENDPOINT);
    }

    /**
     * Checks the token format before submitting the captured link.
     *
     * @param int $message Zero-based delivery index, including replacement links.
     */
    final protected function token(int $message = 0): string
    {
        $delivery = $this->deliveries[$message] ?? null;

        self::assertNotNull(
            $delivery,
            'The requested delivery must exist.',
        );

        parse_str((string) parse_url($delivery['url'], PHP_URL_QUERY), $query);

        $token = $query['token'] ?? null;

        self::assertIsString(
            $token,
            'The link must contain a confirmation token.',
        );
        self::assertTrue(
            preg_match('/\A[0-9a-f]{64}\z/', $token) === 1,
            'The token must contain 32 bytes in hex.',
        );

        return $token;
    }
}
