<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\integration;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use yii2\extensions\user\admin\{AccountStatus, Operation};

/**
 * Unit tests for {@see Operation} deciding which staff changes apply to an account status.
 */
#[Group(YII_USER_TEST_DRIVER)]
final class OperationTest extends TestCase
{
    public function testAgreeWithTheAccountStatus(): void
    {
        $rows = [
            'active' => [
                'confirmed_at' => 1,
                'blocked_at' => 0,
            ],
            'blocked' => [
                'confirmed_at' => 1,
                'blocked_at' => 1,
            ],
            'pending' => [
                'confirmed_at' => 0,
                'blocked_at' => 0,
            ],
        ];

        foreach ($rows as $status => $row) {
            foreach (Operation::cases() as $operation) {
                self::assertSame(
                    $operation->applies($row),
                    $operation->fits(AccountStatus::from($status)),
                    "'{$operation->value}' must treat a status like its timestamps.",
                );
            }
        }
    }

    public function testAllowBlockOnlyForAccountsThatAreNotBlocked(): void
    {
        self::assertTrue(
            Operation::BLOCK->applies(['confirmed_at' => 0, 'blocked_at' => 0]),
            'A pending account can be blocked.',
        );
        self::assertTrue(
            Operation::BLOCK->applies(['confirmed_at' => '1700000000', 'blocked_at' => '0']),
            'A textual zero must count as not blocked.',
        );
        self::assertFalse(
            Operation::BLOCK->applies(['confirmed_at' => 1700000000, 'blocked_at' => 1700000001]),
            'A blocked account cannot be blocked again.',
        );
        self::assertFalse(
            Operation::BLOCK->applies(['confirmed_at' => '1700000000', 'blocked_at' => '1700000001']),
            'A textual timestamp must count as blocked.',
        );
    }

    public function testAllowResetOnlyForConfirmedAccountsThatAreNotBlocked(): void
    {
        self::assertTrue(
            Operation::RESET->applies(['confirmed_at' => 1700000000, 'blocked_at' => 0]),
            'An active account can receive a reset link.',
        );
        self::assertTrue(
            Operation::RESET->applies(['confirmed_at' => '1700000000', 'blocked_at' => '0']),
            'Textual status values must be read as numbers.',
        );
        self::assertFalse(
            Operation::RESET->applies(['confirmed_at' => 0, 'blocked_at' => 0]),
            'A pending account cannot receive a reset link.',
        );
        self::assertFalse(
            Operation::RESET->applies(['confirmed_at' => '0', 'blocked_at' => '0']),
            'A textual zero must count as pending.',
        );
        self::assertFalse(
            Operation::RESET->applies(['confirmed_at' => 1700000000, 'blocked_at' => 1700000001]),
            'A blocked account cannot receive a reset link.',
        );
        self::assertFalse(
            Operation::RESET->applies(['confirmed_at' => 0, 'blocked_at' => 1700000001]),
            'A blocked pending account cannot receive a reset link.',
        );
    }

    public function testAllowUnblockOnlyForBlockedAccounts(): void
    {
        self::assertTrue(
            Operation::UNBLOCK->applies(['confirmed_at' => 0, 'blocked_at' => 1700000001]),
            'A blocked account can be restored.',
        );
        self::assertTrue(
            Operation::UNBLOCK->applies(['confirmed_at' => '0', 'blocked_at' => '1700000001']),
            'A textual timestamp must count as blocked.',
        );
        self::assertFalse(
            Operation::UNBLOCK->applies(['confirmed_at' => 1700000000, 'blocked_at' => 0]),
            'An active account cannot be unblocked.',
        );
        self::assertFalse(
            Operation::UNBLOCK->applies(['confirmed_at' => '1700000000', 'blocked_at' => '0']),
            'A textual zero must count as not blocked.',
        );
    }

    public function testMapEachOperationToItsPermissionAndAction(): void
    {
        self::assertSame(
            [
                'accounts.block' => 'admin-block',
                'accounts.reset' => 'admin-reset',
                'accounts.unblock' => 'admin-unblock',
            ],
            array_column(
                array_map(
                    static fn(Operation $operation): array => [$operation->value, $operation->route()],
                    Operation::cases(),
                ),
                1,
                0,
            ),
            'Each permission must map to its own action ID.',
        );
    }
}
