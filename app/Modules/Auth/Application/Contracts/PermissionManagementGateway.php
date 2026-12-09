<?php

namespace App\Modules\Auth\Application\Contracts;

interface PermissionManagementGateway
{
    /** @return list<array<string, mixed>> */
    public function roles(): array;

    /** @return array<string, array<string, mixed>> */
    public function catalog(): array;

    /** @param array<string, list<string>> $permissions */
    public function saveRole(?int $id, string $key, string $name, string $description, array $permissions, string $reason, int $actorId): int;

    public function copyRole(int $id, string $key, string $name, string $reason, int $actorId): int;

    public function retireRole(int $id, bool $delete, string $reason, int $actorId): void;

    /** @param list<int> $roleIds */
    public function assignRoles(int $userId, array $roleIds, string $reason, int $actorId): void;

    /** @param list<string> $scopes */
    public function setOverride(int $userId, string $permission, string $effect, array $scopes, string $reason, int $actorId): void;

    /** @param array<string, mixed> $boundary */
    public function setDelegation(int $userId, array $boundary, string $reason, int $actorId): void;

    /** @return array<string, mixed> */
    public function userAccess(int $userId): array;

    /** @return list<array<string, mixed>> */
    public function changes(int $page = 1): array;
}
