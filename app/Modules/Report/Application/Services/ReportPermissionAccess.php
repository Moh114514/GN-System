<?php

namespace App\Modules\Report\Application\Services;

use App\Modules\Auth\Application\Contracts\AccessContextResolver;

final readonly class ReportPermissionAccess
{
    public function __construct(private AccessContextResolver $access) {}

    public function allows(string $permission): bool
    {
        return $this->access->current()->allows($permission);
    }

    public function canAccess(string $permission, ?int $ownerId = null, ?int $agentId = null): bool
    {
        return $this->access->current()->canAccess($permission, $ownerId, $agentId);
    }
}
