<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\support;

use Closure;
use yii\rbac\CheckAccessInterface;

/**
 * Decides every permission from the parameters of the check, as a host rule could.
 */
final readonly class ViewAccess implements CheckAccessInterface
{
    /**
     * @param Closure(array<mixed>): bool $grants Decision for the parameters.
     */
    public function __construct(private Closure $grants) {}

    /**
     * @param int|string|null $userId Current Yii user identifier.
     * @param string $permissionName Requested permission.
     * @param array<mixed> $params Parameters from the account service.
     */
    public function checkAccess($userId, $permissionName, $params = []): bool
    {
        return ($this->grants)($params);
    }
}
