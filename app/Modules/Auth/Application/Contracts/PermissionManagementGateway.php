<?php

namespace App\Modules\Auth\Application\Contracts;

interface PermissionManagementGateway
{
    /** @return list<array<string, mixed>> */
    public function roles(): array;

    /** @return array<string, array<string, mixed>> */
    public function catalog(): array;

    /** @return array<string, list<string>> Editable keys and scopes for the current role editor. */
    public function roleSelectionScopes(?int $id, ?int $expectedVersion): array;

    /**
     * @param  array<string, list<string>>  $permissions
     * @return array{changes: list<array{key: string, before: list<string>, after: list<string>, risk: string}>, holder_count: int, affected_count: ?int, inactive_count: ?int, indirect_risk: ?bool, token: string}
     */
    public function previewRole(?int $id, array $permissions, int $actorId, ?int $expectedVersion): array;

    /**
     * @param  array<string, list<string>>  $permissions
     * @param  int|null  $expectedVersion  Version from roles(); null only for a new role.
     * @param  string|null  $expectedPreview  The interactive editor must supply the previewRole token.
     */
    public function saveRole(?int $id, string $key, string $name, string $description, array $permissions, string $reason, int $actorId, ?int $expectedVersion = null, ?string $expectedPreview = null): int;

    public function copyRole(int $id, string $key, string $name, string $reason, int $actorId): int;

    public function retireRole(int $id, bool $delete, string $reason, int $actorId, int $expectedVersion): void;

    /** @param list<int> $roleIds */
    public function assignRoles(int $userId, array $roleIds, string $reason, int $actorId, int $expectedVersion): void;

    /** @param list<string> $scopes */
    public function setOverride(int $userId, string $permission, string $effect, array $scopes, string $reason, int $actorId, int $expectedVersion): void;

    /** @param array<string, mixed> $boundary */
    public function setDelegation(int $userId, array $boundary, string $reason, int $actorId, int $expectedVersion): void;

    /**
     * Pass this employee's permission_version back to assignRoles, setOverride or setDelegation.
     *
     * @return array<string, mixed>
     */
    public function userAccess(int $userId): array;

    /** @return list<array<string, mixed>> */
    public function changes(int $page = 1): array;
}
