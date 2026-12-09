<?php

namespace App\Modules\Auth\Application\Data;

use App\Modules\Auth\Application\Services\PermissionCatalog;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;

final readonly class AccessContext
{
    /**
     * @param  list<int>  $businessGroupIds
     * @param  list<int>  $agentIds
     * @param  list<int>  $groupUserIds
     * @param  array<string, list<array{scopes: list<string>, source: string}>>  $permissions
     * @param  list<string>  $businessRoles
     */
    public function __construct(
        public ?int $userId,
        public string $role,
        public array $businessGroupIds,
        public array $agentIds,
        public array $groupUserIds = [],
        public bool $unrestricted = false,
        public string $fingerprint = '',
        public array $permissions = [],
        public array $businessRoles = [],
        public bool $authenticated = true,
        public bool $systemExecution = false,
    ) {}

    public function isSuperAdmin(): bool
    {
        return $this->authenticated && $this->role === 'super_admin';
    }

    public function hasOrganizationWideReadAccess(): bool
    {
        return $this->isSuperAdmin() || ($this->authenticated && $this->role === 'operations_director');
    }

    public function isBdManager(): bool
    {
        return $this->authenticated && in_array('bd_manager', $this->businessRoles, true);
    }

    public function isCustomerService(): bool
    {
        return $this->authenticated && in_array('customer_service', $this->businessRoles, true);
    }

    public function isDirectCustomerManager(): bool
    {
        return $this->authenticated && in_array('direct_customer_manager', $this->businessRoles, true);
    }

    public function allows(string $permission): bool
    {
        if (! $this->authenticated || ! PermissionCatalog::has($permission)) {
            return false;
        }
        if ($this->isSuperAdmin()) {
            return true;
        }
        $definition = PermissionCatalog::definition($permission);
        if (($definition['system_only'] && ! $this->systemExecution) || empty($this->permissions[$permission])) {
            return false;
        }
        foreach ($definition['requires'] as $required) {
            if (! $this->allows($required)) {
                return false;
            }
        }

        return true;
    }

    public function authorize(string $permission): void
    {
        if (! $this->allows($permission)) {
            throw new AuthorizationException('Missing permission: '.$permission);
        }
    }

    /** @param list<string> $permissions */
    public function allowsAny(array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if ($this->allows($permission)) {
                return true;
            }
        }

        return false;
    }

    public function authorizeResource(string $permission, ?int $ownerId = null, ?int $agentId = null, ?int $businessGroupId = null): void
    {
        if (! $this->canAccess($permission, $ownerId, $agentId, $businessGroupId)) {
            throw new AuthorizationException('Resource is outside permission scope: '.$permission);
        }
    }

    /** @return list<string> */
    public function scopesFor(string $permission): array
    {
        if (! $this->allows($permission)) {
            return [];
        }
        if ($this->isSuperAdmin()) {
            return ['own', 'group', 'organization_read', 'none'];
        }
        $scopes = [];
        foreach ($this->permissions[$permission] as $grant) {
            $scopes = [...$scopes, ...$grant['scopes']];
        }

        return array_values(array_unique($scopes));
    }

    public function hasScope(string $permission, string $scope): bool
    {
        return in_array($scope, $this->scopesFor($permission), true);
    }

    public function canAccess(string $permission, ?int $ownerId = null, ?int $agentId = null, ?int $businessGroupId = null): bool
    {
        if (! $this->allows($permission)) {
            return false;
        }
        foreach (PermissionCatalog::definition($permission)['requires'] as $required) {
            if (! $this->canAccess($required, $ownerId, $agentId, $businessGroupId)) {
                return false;
            }
        }
        if ($this->isSuperAdmin() || $this->hasScope($permission, 'organization_read') || $this->hasScope($permission, 'none')) {
            return true;
        }

        return ($this->hasScope($permission, 'own') && $ownerId !== null && $this->userId === $ownerId)
            || ($this->hasScope($permission, 'group') && (($agentId !== null && in_array($agentId, $this->agentIds, true))
                || ($businessGroupId !== null && in_array($businessGroupId, $this->businessGroupIds, true))));
    }

    public function hasEffectiveBusinessScope(): bool
    {
        return $this->hasOrganizationWideReadAccess() || ($this->businessGroupIds !== [] && $this->agentIds !== []);
    }

    public function canUseAgent(int $agentId): bool
    {
        return $this->isSuperAdmin() || in_array($agentId, $this->agentIds, true);
    }

    public function canViewAgent(int $agentId): bool
    {
        return $this->canAccess('offline.agents.view', agentId: $agentId);
    }

    public function canViewCustomer(string $sourceType, ?int $sourceAgentId, ?int $ownerId): bool
    {
        return $this->canAccess(self::businessPrefix($sourceType).'.customers.view', $ownerId, $sourceAgentId);
    }

    public function canViewOrder(string $sourceType, ?int $agentId, ?int $customerOwnerId = null, ?int $customerSourceAgentId = null): bool
    {
        return $this->canAccess(self::businessPrefix($sourceType).'.orders.view', $customerOwnerId, $agentId)
            || ($customerSourceAgentId !== null && $this->canAccess(self::businessPrefix($sourceType).'.orders.view', $customerOwnerId, $customerSourceAgentId));
    }

    public function canDownloadSensitiveCustomerData(?int $ownerId, string $sourceType = 'agent', ?int $agentId = null): bool
    {
        return $this->canAccess(self::businessPrefix($sourceType).'.customers.sensitive.download', $ownerId, $agentId);
    }

    public static function businessPrefix(string $sourceType): string
    {
        if (! in_array($sourceType, ['agent', 'direct'], true)) {
            throw new InvalidArgumentException('Unknown business source type.');
        }

        return $sourceType === 'direct' ? 'direct' : 'offline';
    }

    /** @return array<string, mixed> */
    public function toSnapshot(): array
    {
        return ['version' => 2, 'user_id' => $this->userId, 'role' => $this->role,
            'business_roles' => $this->businessRoles, 'business_group_ids' => $this->businessGroupIds,
            'agent_ids' => $this->agentIds, 'group_user_ids' => $this->groupUserIds,
            'unrestricted' => $this->unrestricted, 'permissions' => $this->permissions,
            'authenticated' => $this->authenticated, 'fingerprint' => $this->fingerprint];
    }

    /**
     * JSONB reorders object keys; compare canonical JSON while preserving scalar types and list order.
     *
     * @param  array<string, mixed>  $first
     * @param  array<string, mixed>  $second
     */
    public static function snapshotsMatch(array $first, array $second): bool
    {
        return json_encode(self::canonicalSnapshot($first), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)
            === json_encode(self::canonicalSnapshot($second), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    private static function canonicalSnapshot(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as &$item) {
            $item = self::canonicalSnapshot($item);
        }
        unset($item);

        return $value;
    }

    /** @param array<string, mixed> $snapshot */
    public static function fromSnapshot(array $snapshot): self
    {
        if (($snapshot['version'] ?? null) !== 2 || ! is_int($snapshot['user_id'] ?? null)
            || ! is_string($snapshot['fingerprint'] ?? null) || $snapshot['fingerprint'] === '') {
            throw new AuthorizationException('Legacy or invalid authorization snapshot. Regenerate the task.');
        }

        return new self($snapshot['user_id'], (string) $snapshot['role'], self::ids($snapshot['business_group_ids'] ?? []),
            self::ids($snapshot['agent_ids'] ?? []), self::ids($snapshot['group_user_ids'] ?? []),
            false, $snapshot['fingerprint']);
    }

    /** @return list<int> */
    private static function ids(mixed $ids): array
    {
        return is_array($ids) ? array_values(array_filter($ids, static fn ($id): bool => is_int($id) && $id > 0)) : [];
    }
}
