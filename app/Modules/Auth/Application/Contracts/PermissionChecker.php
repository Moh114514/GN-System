<?php

namespace App\Modules\Auth\Application\Contracts;

interface PermissionChecker
{
    public function allows(string $permission): bool;

    public function authorize(string $permission): void;

    public function authorizeManagement(string $permission, int $actorId, ?int $businessGroupId = null, ?int $targetUserId = null): void;

    /** @return list<int>|null Null denotes the fixed system identities' existing company-wide management access. */
    public function managedGroupIds(): ?array;

    /** @return list<int>|null */
    public function managedUserIds(): ?array;
}
