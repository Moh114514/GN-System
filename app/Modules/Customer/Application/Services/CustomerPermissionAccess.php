<?php

namespace App\Modules\Customer\Application\Services;

use App\Modules\Auth\Application\Contracts\AccessContextResolver;

final readonly class CustomerPermissionAccess
{
    public function __construct(private AccessContextResolver $access) {}

    /** @param list<string> $permissions */
    public function allowsAny(array $permissions): bool
    {
        return $this->access->current()->allowsAny($permissions);
    }

    public function allows(string $permission): bool
    {
        return $this->access->current()->allows($permission);
    }

    public function authorize(string $permission): void
    {
        $this->access->current()->authorize($permission);
    }

    public function hasScope(string $permission, string $scope): bool
    {
        return $this->access->current()->hasScope($permission, $scope);
    }

    public function canAccess(string $permission, ?int $ownerId = null, ?int $agentId = null): bool
    {
        return $this->access->current()->canAccess($permission, $ownerId, $agentId);
    }

    public function isSuperAdmin(): bool
    {
        return $this->access->current()->isSuperAdmin();
    }

    public function userId(): ?int
    {
        return $this->access->current()->userId;
    }
}
