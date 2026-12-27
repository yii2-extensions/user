<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\support;

use yii\rbac\CheckAccessInterface;

use function in_array;

/**
 * Supplies explicit, revocable Yii grants for one operator and the permitted target.
 */
final class StaffAccess implements CheckAccessInterface
{
    /**
     * Limits the simulated operator to the permissions and target chosen by the test.
     *
     * @param int|string $actor Assigned operator.
     * @param int|string $target Only account within the operator's scope.
     * @param list<string> $grants Explicit permissions granted to this operator.
     */
    public function __construct(
        private readonly int|string $actor,
        private readonly int|string $target,
        public array $grants = [],
    ) {}

    /**
     * Checks all subject-specific permissions against the supplied account ID.
     *
     * @param int|string $userId Current Yii user identifier.
     * @param string $permissionName Permission requested for the current operation.
     * @param array<mixed> $params Resource parameters from the account service.
     */
    public function checkAccess($userId, $permissionName, $params = []): bool
    {
        return (string) $userId === (string) $this->actor
            && in_array($permissionName, $this->grants, true)
            && (
                in_array($permissionName, ['accounts.view', 'accounts.administrator', 'accounts.create'], true)
                || ($params['accountId'] ?? null) === (string) $this->target
            );
    }
}
