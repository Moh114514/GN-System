<?php

namespace App\Modules\Settlement\Application\Services;

use App\Modules\Auth\Application\Contracts\AccessContextResolver;

final readonly class SettlementPermissionAccess
{
    public function __construct(private AccessContextResolver $access) {}

    public function allows(string $permission): bool
    {
        return $this->access->current()->allows($permission);
    }

    /** @param list<string> $permissions */
    public function allowsAny(array $permissions): bool
    {
        return $this->access->current()->allowsAny($permissions);
    }

    public function authorize(string $permission): void
    {
        $this->access->current()->authorize($permission);
    }

    public function hasScope(string $permission, string $scope): bool
    {
        return $this->access->current()->hasScope($permission, $scope);
    }

    public function canAccess(string $permission, ?int $agentId = null): bool
    {
        return $this->access->current()->canAccess($permission, agentId: $agentId);
    }

    public function isSuperAdmin(): bool
    {
        return $this->access->current()->isSuperAdmin();
    }
}
