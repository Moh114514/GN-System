<?php

namespace App\Modules\Auth\Application\Services;

use App\Infrastructure\Time\BusinessClock;
use App\Models\User;
use App\Modules\Audit\Application\Contracts\AuditLogReader;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use App\Modules\Auth\Application\Data\AccessContext;
use App\Modules\Auth\Infrastructure\Models\BusinessRole;
use App\Modules\Customer\Application\Contracts\DirectCustomerOwnershipReader;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final readonly class DatabasePermissionManagementGateway implements PermissionManagementGateway
{
    public function __construct(private AccessContextResolver $access, private AuditRecorder $audit, private BusinessClock $clock, private DirectCustomerOwnershipReader $directCustomers) {}

    public function roles(): array
    {
        $this->access->current()->authorize('auth.roles.view');

        return BusinessRole::query()->orderByDesc('is_builtin')->orderBy('id')->get()->map(function (BusinessRole $role): array {
            return [...$role->toArray(), 'users_count' => DB::table('user_business_roles')->where('role_id', $role->id)->count(), 'permissions' => $this->rolePermissions((int) $role->id)];
        })->all();
    }

    public function catalog(): array
    {
        $context = $this->access->current();
        abort_unless($context->allowsAny([
            'auth.roles.view',
            'auth.roles.manage',
            'auth.roles.assign',
            'auth.permissions.assign',
            'auth.scopes.assign',
        ]), 403);

        return PermissionCatalog::localized();
    }

    public function roleSelectionScopes(?int $id, ?int $expectedVersion): array
    {
        $viewer = $this->access->current();
        $viewer->authorize('auth.roles.view');
        $viewer->authorize('auth.roles.manage');
        abort_if($viewer->userId === null, 403);
        [$actor, , , $boundary] = $this->roleForEdit($viewer->userId, $id, $expectedVersion, lock: false);
        $before = $this->editablePermissions($id);
        $delegated = $boundary['permission_scopes'] ?? [];
        $options = [];
        foreach (PermissionCatalog::all() as $key => $definition) {
            if ($definition['system_only']) {
                continue;
            }
            $scopes = $definition['scopes'];
            if (! $actor->isSuperAdmin()) {
                if ($definition['risk'] !== 'normal') {
                    continue;
                }
                $scopes = array_intersect($scopes, $delegated[$key] ?? []);
                if (! $actor->allows('auth.scopes.assign')) {
                    $scopes = array_intersect($scopes, [...($before[$key] ?? []), 'none']);
                }
            }
            if ($scopes !== [] && array_diff($before[$key] ?? [], $scopes) === []) {
                $options[$key] = array_values($scopes);
            }
        }

        return $options;
    }

    public function previewRole(?int $id, array $permissions, int $actorId, ?int $expectedVersion): array
    {
        return DB::transaction(function () use ($id, $permissions, $actorId, $expectedVersion): array {
            // A standalone preview must not block other editors. A caller already
            // in a write transaction cannot change isolation; retain the edit locks there.
            if (DB::transactionLevel() === 1) {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
                [$actor, $role, $holders] = $this->roleForEdit($actorId, $id, $expectedVersion, lock: false);
            } else {
                [$actor, $role, $holders] = $this->roleForEdit($actorId, $id, $expectedVersion);
            }
            $before = $this->editablePermissions($id);
            $after = $this->previewGrants($permissions);

            return $this->roleImpact($actor, $role, $holders, $before, $after);
        });
    }

    public function saveRole(?int $id, string $key, string $name, string $description, array $permissions, string $reason, int $actorId, ?int $expectedVersion = null, ?string $expectedPreview = null): int
    {
        abort_if(app(UserImpersonationService::class)->isActive(), 403);
        if (in_array($key, ['super_admin', 'operations_director', 'employee', 'system', 'unauthorized'], true)) {
            throw new DomainException('System identity keys cannot be used for business roles.');
        }
        Validator::make(compact('key', 'name', 'description', 'reason'), [
            'key' => ['required', 'regex:/^[a-z][a-z0-9_]{1,63}$/'], 'name' => ['required', 'string', 'max:120'],
            'description' => ['string', 'max:2000'], 'reason' => ['required', 'string', 'max:2000'],
        ])->validate();

        return DB::transaction(function () use ($id, $key, $name, $description, $permissions, $reason, $actorId, $expectedVersion, $expectedPreview): int {
            [$actor, $role, $holders] = $this->roleForEdit($actorId, $id, $expectedVersion);
            $before = $this->editablePermissions($id);
            if ($id !== null) {
                if ($key !== $role->getAttribute('key') || ($role->getAttribute('is_builtin') && $name !== $role->getAttribute('name'))) {
                    throw new DomainException(__('permissions.errors.builtin_immutable'));
                }
            }
            $permissions = $expectedPreview === null ? $this->validateGrants($permissions) : $this->previewGrants($permissions);
            $impact = $this->roleImpact($actor, $role, $holders, $before, $permissions);
            if ($expectedPreview !== null && ! hash_equals($impact['token'], $expectedPreview)) {
                throw ValidationException::withMessages(['preview' => __('permissions.preview_stale')]);
            }
            $role->fill(['key' => $key, 'name' => $name, 'description' => $description]);
            if ($id === null) {
                $role->fill(['created_by' => $actorId, 'is_active' => true]);
            }
            $role->setAttribute('version', (int) ($role->getAttribute('version') ?? 0) + 1);
            $role->save();
            DB::table('role_permissions')->where('role_id', $role->id)->delete();
            foreach ($permissions as $permission => $scopes) {
                DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission_key' => $permission,
                    'scope_keys' => json_encode($scopes, JSON_THROW_ON_ERROR), 'granted_by' => $actorId, 'created_at' => now(), 'updated_at' => now()]);
            }
            $this->record('role_saved', $actorId, ['role_id' => $role->id, 'key' => $key, 'before' => $before, 'after' => $permissions, 'reason' => $reason]);

            return (int) $role->id;
        });
    }

    public function copyRole(int $id, string $key, string $name, string $reason, int $actorId): int
    {
        abort_if(app(UserImpersonationService::class)->isActive(), 403);
        $actor = $this->actor($actorId, 'auth.roles.manage');
        $this->assertRoleBoundary($actor, $id);

        return $this->saveRole(null, $key, $name, '', $this->rolePermissions($id), $reason, $actorId);
    }

    public function retireRole(int $id, bool $delete, string $reason, int $actorId, int $expectedVersion): void
    {
        abort_if(app(UserImpersonationService::class)->isActive(), 403);
        $this->reason($reason);
        DB::transaction(function () use ($id, $delete, $reason, $actorId, $expectedVersion): void {
            [$actor, $role] = $this->roleForEdit($actorId, $id, $expectedVersion);
            if ($role->getAttribute('is_builtin') || DB::table('user_business_roles')->where('role_id', $id)->exists()) {
                throw new DomainException(__('permissions.errors.role_in_use_or_builtin'));
            }
            $this->assertGrantChanges($actor, $this->rolePermissions($id), []);
            $role->update(['is_active' => false, 'version' => (int) $role->getAttribute('version') + 1]);
            if ($delete) {
                $role->delete();
            }
            $this->record($delete ? 'role_deleted' : 'role_disabled', $actorId, ['role_id' => $id, 'reason' => $reason]);
        });
    }

    public function assignRoles(int $userId, array $roleIds, string $reason, int $actorId, int $expectedVersion): void
    {
        abort_if(app(UserImpersonationService::class)->isActive(), 403);
        $this->reason($reason);
        DB::transaction(function () use ($userId, $roleIds, $reason, $actorId, $expectedVersion): void {
            $target = $this->lockEmployeeForEdit($actorId, $userId);
            $actor = $this->actor($actorId, 'auth.roles.assign');
            $this->assertTargets($actor, [$target]);
            $this->assertVersion((int) $target->permission_version, $expectedVersion);
            if ($target->system_role !== null) {
                throw new DomainException(__('permissions.errors.system_identity_no_business_roles'));
            }
            $roleIds = array_values(array_unique(array_map('intval', $roleIds)));
            $roles = BusinessRole::query()->whereIn('id', $roleIds)->where('is_active', true)->orderBy('id')->lockForUpdate()->get();
            if ($roles->count() !== count($roleIds)) {
                throw new DomainException(__('permissions.errors.role_not_found_or_disabled'));
            }
            $before = DB::table('user_business_roles')->where('user_id', $userId)->pluck('role_id')->map(fn ($id): int => (int) $id)->all();
            foreach (array_unique([...$before, ...$roleIds]) as $id) {
                if (in_array($id, $before, true) === in_array($id, $roleIds, true)) {
                    continue;
                }
                if (! $actor->isSuperAdmin()) {
                    $this->assertDelegatedRole($actor, $id);
                    foreach ($this->rolePermissions($id) as $permission => $scopes) {
                        $this->assertDelegatedGrant($actor, $permission, $scopes);
                    }
                }
            }
            if (! $actor->isSuperAdmin() && array_diff($roleIds, $before) !== []) {
                $current = UserPermissionGrants::activeRoles($userId)->pluck('r.id')->all();
                $this->assertGrantChanges($actor, [], UserPermissionGrants::restoredByRoles($target, $current, $roleIds));
            }
            $newKeys = $roles->pluck('key')->all();
            $removed = array_diff($target->businessRoleKeys(), $newKeys);
            if (in_array('direct_customer_manager', $removed, true) && $this->directCustomers->countOwnedByUser($userId) > 0) {
                throw new DomainException(__('auth.errors.user_role_has_direct_customers', ['count' => $this->directCustomers->countOwnedByUser($userId)]));
            }
            if (DB::table('business_group_membership_roles as p')->join('business_group_memberships as m', 'm.id', '=', 'p.membership_id')
                ->where('m.user_id', $userId)->whereIn('p.role_key', $removed)
                ->whereNull('m.cancelled_at')->whereNull('p.cancelled_at')
                ->where(fn ($q) => $q->whereNull('p.effective_until')->orWhereDate('p.effective_until', '>=', $this->clock->now()->toDateString()))->exists()) {
                throw new DomainException(__('auth.errors.user_role_has_active_membership'));
            }
            DB::table('user_business_roles')->where('user_id', $userId)->delete();
            foreach ($roleIds as $id) {
                DB::table('user_business_roles')->insert(['user_id' => $userId, 'role_id' => $id, 'assigned_by' => $actorId]);
            }
            $target->increment('permission_version');
            $target->save();
            $this->record('roles_assigned', $actorId, ['user_id' => $userId, 'before' => $before, 'after' => $roleIds, 'reason' => $reason]);
        });
    }

    public function setOverride(int $userId, string $permission, string $effect, array $scopes, string $reason, int $actorId, int $expectedVersion): void
    {
        abort_if(app(UserImpersonationService::class)->isActive(), 403);
        $this->reason($reason);
        if (! in_array($effect, ['grant', 'deny', 'inherit'], true)) {
            throw new DomainException('Invalid permission effect.');
        }
        PermissionCatalog::definition($permission);
        DB::transaction(function () use ($userId, $permission, $effect, $scopes, $reason, $actorId, $expectedVersion): void {
            $target = $this->lockEmployeeForEdit($actorId, $userId);
            $actor = $this->actor($actorId, 'auth.permissions.assign');
            $this->assertTargets($actor, [$target]);
            $this->assertVersion((int) $target->permission_version, $expectedVersion);
            if ($target->isSuperAdmin() || ($target->isOperationsDirector() && (! $actor->isSuperAdmin() || $effect === 'deny'))) {
                throw new DomainException(__('permissions.errors.system_identity_cannot_deny'));
            }
            $before = DB::table('user_permission_overrides')->where('user_id', $userId)->where('permission_key', $permission)->first();
            $scopes = $effect === 'grant' ? $this->validateGrants([$permission => $scopes])[$permission] : [];
            if (! $actor->isSuperAdmin()) {
                $this->assertDelegatedGrant($actor, $permission, $scopes);
                $wasDenied = $before?->effect === 'deny';
                if ($effect === 'grant' || ($wasDenied && $effect === 'inherit')) {
                    $restored = UserPermissionGrants::restoredByOverride($target, $permission, $wasDenied, $scopes);
                    $this->assertGrantChanges($actor, [], $restored);
                }
                if ($effect === 'grant' && ($before === null || json_decode($before->scope_keys, true, 512, JSON_THROW_ON_ERROR) !== $scopes)) {
                    $actor->authorize('auth.scopes.assign');
                }
            }
            if ($effect === 'inherit' && $before === null) {
                return;
            }
            DB::table('user_permission_overrides')->where('user_id', $userId)->where('permission_key', $permission)->delete();
            if ($effect !== 'inherit') {
                DB::table('user_permission_overrides')->insert(['user_id' => $userId, 'permission_key' => $permission, 'effect' => $effect,
                    'scope_keys' => json_encode($scopes, JSON_THROW_ON_ERROR), 'reason' => $reason,
                    'granted_by' => $actorId, 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('users')->where('id', $userId)->increment('permission_version');
            $this->record('permission_override', $actorId, ['user_id' => $userId, 'permission' => $permission, 'before' => $before, 'effect' => $effect, 'scopes' => $scopes, 'reason' => $reason]);
        });
    }

    public function setDelegation(int $userId, array $boundary, string $reason, int $actorId, int $expectedVersion): void
    {
        abort_if(app(UserImpersonationService::class)->isActive(), 403);
        $this->reason($reason);
        $actor = $this->access->forUserId($actorId);
        abort_unless($actor->isSuperAdmin(), 403);
        foreach (['permission_scopes', 'business_group_ids', 'user_ids', 'role_ids'] as $field) {
            if (! isset($boundary[$field]) || ! is_array($boundary[$field])) {
                throw new DomainException('Incomplete delegation boundary.');
            }
        }
        foreach ($boundary['permission_scopes'] as $key => $scopes) {
            if (! is_string($key) || PermissionCatalog::definition($key)['risk'] !== 'normal') {
                throw new DomainException('High risk permissions cannot be redelegated.');
            }
            $this->validateGrants([$key => $scopes]);
        }
        foreach (['business_group_ids' => 'business_groups', 'user_ids' => 'users', 'role_ids' => 'business_roles'] as $field => $table) {
            $ids = array_values(array_unique(array_map('intval', $boundary[$field])));
            if (DB::table($table)->whereIn('id', $ids)->count() !== count($ids)) {
                throw new DomainException('Invalid delegation targets.');
            }
            $boundary[$field] = $ids;
        }
        DB::transaction(function () use ($userId, $boundary, $reason, $actorId, $expectedVersion): void {
            $target = $this->lockEmployeeForEdit($actorId, $userId);
            abort_unless($this->access->forUserId($actorId)->isSuperAdmin(), 403);
            abort_if($target->isSuperAdmin(), 422);
            $this->assertVersion((int) $target->permission_version, $expectedVersion);
            $before = DB::table('permission_delegations')->where('user_id', $userId)->first();
            $values = [];
            foreach ($boundary as $field => $value) {
                if (in_array($field, ['permission_scopes', 'business_group_ids', 'user_ids', 'role_ids'], true)) {
                    $values[$field] = json_encode($value, JSON_THROW_ON_ERROR);
                }
            }
            DB::table('permission_delegations')->updateOrInsert(['user_id' => $userId], [...$values, 'reason' => $reason, 'granted_by' => $actorId, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('users')->where('id', $userId)->increment('permission_version');
            $this->record('delegation_changed', $actorId, ['user_id' => $userId, 'before' => $before, 'after' => $boundary, 'reason' => $reason]);
        });
    }

    public function userAccess(int $userId): array
    {
        $this->access->current()->authorize('config.users.view');
        $target = User::query()->findOrFail($userId);
        $this->assertTargets($this->access->current(), [$target], false);
        $context = $this->access->forUser($target);
        $date = $this->clock->now()->toDateString();

        $membershipRows = DB::table('business_group_memberships as m')
            ->join('business_groups as g', 'g.id', '=', 'm.business_group_id')
            ->where('m.user_id', $userId)
            ->whereNull('m.cancelled_at')
            ->where('g.is_active', true)
            ->whereDate('m.effective_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('m.effective_until')->orWhereDate('m.effective_until', '>=', $date))
            ->orderBy('g.id')
            ->get(['m.id', 'm.business_group_id', 'g.code as group_code', 'g.name as group_name', 'm.member_role']);

        $membershipIds = $membershipRows->pluck('id')->all();
        $positionRoles = $membershipIds === []
            ? collect()
            : DB::table('business_group_membership_roles')
                ->whereIn('membership_id', $membershipIds)
                ->whereNull('cancelled_at')
                ->whereDate('effective_from', '<=', $date)
                ->where(fn ($q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', $date))
                ->orderBy('id')
                ->get(['membership_id', 'role_key'])
                ->groupBy('membership_id');

        $currentMemberships = $membershipRows->map(function ($row) use ($positionRoles): array {
            $positions = ($positionRoles->get($row->id) ?? collect())
                ->pluck('role_key')
                ->filter(fn ($key): bool => is_string($key) && $key !== '')
                ->values()
                ->all();
            if ($positions === [] && is_string($row->member_role) && $row->member_role !== '') {
                $positions = [$row->member_role];
            }

            return [
                'business_group_id' => (int) $row->business_group_id,
                'group_code' => (string) $row->group_code,
                'group_name' => (string) $row->group_name,
                'positions' => array_values(array_unique($positions)),
            ];
        })->all();

        $roleNames = BusinessRole::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'key', 'name', 'is_builtin'])
            ->mapWithKeys(fn (BusinessRole $role): array => [
                (int) $role->id => ($role->is_builtin && Lang::has('config.user_management.roles.'.$role->key))
                    ? __('config.user_management.roles.'.$role->key)
                    : (string) $role->name,
            ])
            ->all();

        $overrides = DB::table('user_permission_overrides')
            ->where('user_id', $userId)
            ->get()
            ->map(fn ($row): array => (array) $row)
            ->all();

        $actorIds = array_values(array_unique(array_filter(array_map(
            fn (array $override): ?int => isset($override['granted_by']) ? (int) $override['granted_by'] : null,
            $overrides,
        ))));
        $actorNames = $actorIds === []
            ? []
            : User::query()->whereIn('id', $actorIds)->pluck('name', 'id')->map(fn ($name): string => (string) $name)->all();

        return [
            'user' => [
                'id' => $target->id,
                'name' => $target->name,
                'email' => $target->email,
                'system_role' => $target->system_role,
                'is_active' => (bool) $target->is_active,
                'invitation_status' => $target->invitation_status,
            ],
            'permission_version' => (int) $target->permission_version,
            'role_ids' => DB::table('user_business_roles')->where('user_id', $userId)->pluck('role_id')->all(),
            'effective' => $context->permissions,
            'overrides' => $overrides,
            'delegation' => $this->access->current()->isSuperAdmin() ? DB::table('permission_delegations')->where('user_id', $userId)->first() : null,
            'current_memberships' => $currentMemberships,
            'role_names' => $roleNames,
            'actor_names' => $actorNames,
        ];
    }

    public function changes(int $page = 1): array
    {
        $this->access->current()->authorize('auth.changes.view');

        return app(AuditLogReader::class)->permissionChanges($page);
    }

    /**
     * Compare a consistent preview snapshot or the locked state at commit. Only
     * aggregate counts leave the transaction; even equal-size holder swaps matter.
     *
     * @param  list<User>  $holders
     * @param  array<string, list<string>>  $before
     * @param  array<string, list<string>>  $after
     * @return array{changes: list<array{key: string, before: list<string>, after: list<string>, risk: string}>, holder_count: int, affected_count: ?int, inactive_count: ?int, indirect_risk: ?bool, token: string}
     */
    private function roleImpact(AccessContext $actor, BusinessRole $role, array $holders, array $before, array $after): array
    {
        // A partial delegation must not allow replacing or dropping a broader stored grant.
        $this->assertGrantChanges($actor, $before, $after, protectExisting: true);
        $changes = [];
        foreach (array_keys($before + $after) as $key) {
            if (($before[$key] ?? []) !== ($after[$key] ?? [])) {
                $changes[] = ['key' => $key, 'before' => $before[$key] ?? [], 'after' => $after[$key] ?? [], 'risk' => PermissionCatalog::definition($key)['risk']];
            }
        }
        $changedKeys = array_column($changes, 'key');
        $affected = $inactive = 0;
        $indirectRisk = false;
        $digest = hash_init('sha256', HASH_HMAC, app('encrypter')->getKey());
        hash_update($digest, json_encode([$actor->fingerprint, $role->getKey(), $role->getAttribute('version'), $before, $after, array_column($holders, 'id')], JSON_THROW_ON_ERROR));
        if ($changes !== [] && $role->getAttribute('is_active')) {
            foreach (UserPermissionGrants::templateContexts($role->id, $holders, $before, $after) as [$user, $old, $new]) {
                hash_update($digest, json_encode([$user->id, $user->permission_version, $old->permissions], JSON_THROW_ON_ERROR));
                $restored = UserPermissionGrants::reactivated($old, $new);
                $this->assertGrantChanges($actor, [], $restored);
                // A dependency can also stop working or shrink when read scope is removed.
                $lost = UserPermissionGrants::reactivated($new, $old);
                foreach (array_diff(array_keys($restored + $lost), $changedKeys) as $dependent) {
                    if (PermissionCatalog::definition($dependent)['risk'] !== 'normal') {
                        $indirectRisk = true;
                    }
                }
                foreach ($changedKeys as $key) {
                    $previous = $old->scopesFor($key);
                    $next = $new->scopesFor($key);
                    if (array_diff($previous, $next) !== [] || array_diff($next, $previous) !== []) {
                        $affected++;
                        if (! $user->is_active || $user->invitation_status !== 'accepted') {
                            $inactive++;
                        }
                        break;
                    }
                }
            }
        }
        $details = $actor->allows('config.users.view');
        $summary = ['changes' => $changes, 'holder_count' => count($holders), 'affected_count' => $details ? $affected : null,
            'inactive_count' => $details ? $inactive : null, 'indirect_risk' => $details ? $indirectRisk : null];
        hash_update($digest, json_encode($summary, JSON_THROW_ON_ERROR));

        return [...$summary, 'token' => hash_final($digest)];
    }

    /** @return array{AccessContext, BusinessRole, list<User>, array<string, array<mixed>>} */
    private function roleForEdit(int $actorId, ?int $id, ?int $expectedVersion, bool $lock = true): array
    {
        $lockedIds = null;
        $roles = BusinessRole::query();
        if ($lock) {
            // Serialize templates affecting the same employee. Lock users in ID
            // order before roles; ordinary foreign key reads may proceed.
            $users = DB::table('users')->where('id', $actorId);
            if ($id !== null) {
                $this->actor($actorId, 'auth.roles.manage');
                $users->orWhereIn('id', DB::table('user_business_roles')->select('user_id')->where('role_id', $id));
            }
            $lockedIds = $users->orderBy('id')->lock('for no key update')->pluck('id')->all();
            $roles->lockForUpdate();
        }
        $role = $id === null ? new BusinessRole : $roles->find($id);
        $actor = $this->actor($actorId, 'auth.roles.manage');
        if ($role === null || ($id === null && $expectedVersion !== null)) {
            throw ValidationException::withMessages(['version' => __('permissions.version_conflict')]);
        }
        // Even an empty new template requires an explicit delegation record.
        $boundary = $actor->isSuperAdmin() ? [] : $this->boundary($actor);
        $holders = [];
        if ($id !== null) {
            $holders = $this->assertRoleBoundary($actor, $id, $boundary);
            // A new holder may have joined before the template lock. Reload rather
            // than evaluating their grants unlocked or taking locks out of order.
            if ($lockedIds !== null && array_diff(array_column($holders, 'id'), $lockedIds) !== []) {
                throw ValidationException::withMessages(['version' => __('permissions.version_conflict')]);
            }
            $this->assertVersion((int) $role->getAttribute('version'), $expectedVersion);
        }

        return [$actor, $role, $holders, $boundary];
    }

    private function lockEmployeeForEdit(int $actorId, int $userId): User
    {
        // The actor's delegation also changes under a user lock. Always take both in ID order.
        return User::query()->whereKey([$actorId, $userId])->orderBy('id')->lockForUpdate()->get()->findOrFail($userId);
    }

    private function assertVersion(int $current, ?int $expected): void
    {
        if ($current !== $expected) {
            throw ValidationException::withMessages(['version' => __('permissions.version_conflict')]);
        }
    }

    /** @return array<string, list<string>> */
    private function editablePermissions(?int $id): array
    {
        $before = $id === null ? [] : $this->rolePermissions($id);
        $unknown = array_key_first(array_diff_key($before, PermissionCatalog::all()));
        if ($unknown !== null) {
            throw ValidationException::withMessages(['preview' => __('permissions.unknown_grant', ['key' => $unknown])]);
        }

        return $before;
    }

    /** @return array<string, list<string>> */
    private function rolePermissions(int $id): array
    {
        return DB::table('role_permissions')->where('role_id', $id)->orderBy('permission_key')->get()
            ->mapWithKeys(static function ($row): array {
                $scopes = json_decode($row->scope_keys, true, 512, JSON_THROW_ON_ERROR);
                sort($scopes);

                return [$row->permission_key => $scopes];
            })->all();
    }

    private function actor(int $id, string $permission): AccessContext
    {
        $actor = $this->access->forUserId($id);
        $actor->authorize($permission);
        if ($permission === 'auth.roles.manage') {
            $actor->authorize('auth.roles.view');
        }
        if ($permission === 'auth.roles.assign') {
            $actor->authorize('auth.roles.view');
            $actor->authorize('config.users.view');
        } elseif ($permission === 'auth.permissions.assign') {
            $actor->authorize('config.users.view');
        }

        return $actor;
    }

    /**
     * @param  array<string, mixed>  $grants
     * @return array<string, list<string>>
     */
    private function previewGrants(array $grants): array
    {
        try {
            return $this->validateGrants($grants);
        } catch (DomainException|\InvalidArgumentException) {
            throw ValidationException::withMessages(['preview' => __('permissions.invalid_grants')]);
        }
    }

    /**
     * @param  array<string, mixed>  $grants
     * @return array<string, list<string>>
     */
    private function validateGrants(array $grants): array
    {
        foreach ($grants as $key => &$scopes) {
            $definition = PermissionCatalog::definition($key);
            if (! is_array($scopes) || $scopes === []) {
                throw new DomainException('A nonempty scope list is required.');
            }
            $scopes = array_map(static function (mixed $scope): string {
                if (! is_string($scope)) {
                    throw new DomainException('Invalid scope value.');
                }

                return $scope;
            }, array_values($scopes));
            if (array_diff($scopes, $definition['scopes']) !== [] || $definition['system_only']) {
                throw new DomainException('Invalid or system-exclusive permission scope: '.$key);
            }
            $scopes = array_values(array_unique($scopes));
            sort($scopes);
        }
        unset($scopes);
        ksort($grants);

        return $grants;
    }

    /**
     * @param  array<string, list<string>>  $before
     * @param  array<string, list<string>>  $after
     */
    private function assertGrantChanges(AccessContext $actor, array $before, array $after, bool $protectExisting = false): void
    {
        if ($actor->isSuperAdmin()) {
            return;
        }
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $key) {
            if (($before[$key] ?? []) === ($after[$key] ?? [])) {
                continue;
            }
            $required = $after[$key] ?? [];
            if ($protectExisting) {
                $required = [...$required, ...($before[$key] ?? [])];
            }
            $this->assertDelegatedGrant($actor, $key, $required);
            if (isset($after[$key]) && array_diff($after[$key], $before[$key] ?? [], ['none']) !== []) {
                $actor->authorize('auth.scopes.assign');
            }
        }
    }

    /**
     * @param  array<string, array<mixed>>|null  $boundary
     * @return list<User>
     */
    private function assertRoleBoundary(AccessContext $actor, int $id, ?array $boundary = null): array
    {
        if (! $actor->isSuperAdmin()) {
            $boundary ??= $this->boundary($actor);
            $this->assertDelegatedRole($actor, $id, $boundary);
        }
        $ids = DB::table('user_business_roles')->select('user_id')->where('role_id', $id);
        $holders = User::query()->whereIn('id', $ids)->orderBy('id')
            ->get(['id', 'system_role', 'permission_version', 'is_active', 'invitation_status'])->all();
        $this->assertTargets($actor, $holders, boundary: $boundary);

        return $holders;
    }

    /** @param array<string, array<mixed>>|null $boundary */
    private function assertDelegatedRole(AccessContext $actor, int $id, ?array $boundary = null): void
    {
        $boundary ??= $this->boundary($actor);
        abort_unless(in_array($id, $boundary['role_ids'], true) || BusinessRole::query()->whereKey($id)->where('created_by', $actor->userId)->exists(), 403);
        abort_if(DB::table('user_business_roles')->where('user_id', $actor->userId)->where('role_id', $id)->exists(), 403);
    }

    /** @param list<string> $scopes */
    private function assertDelegatedGrant(AccessContext $actor, string $permission, array $scopes): void
    {
        $definition = PermissionCatalog::definition($permission);
        $boundary = $this->boundary($actor);
        abort_unless($definition['risk'] === 'normal' && ! $definition['system_only']
            && isset($boundary['permission_scopes'][$permission]) && array_diff($scopes, $boundary['permission_scopes'][$permission]) === [], 403);
    }

    /**
     * @param  list<User>  $targets
     * @param  array<string, array<mixed>>|null  $boundary
     */
    private function assertTargets(AccessContext $actor, array $targets, bool $writing = true, ?array $boundary = null): void
    {
        if ($actor->isSuperAdmin()) {
            return;
        }
        $boundary ??= $this->boundary($actor);
        $checkGroups = [];
        foreach ($targets as $target) {
            abort_if($writing && (int) $target->id === $actor->userId, 403);
            abort_if($target->system_role !== null, 403);
            if (! in_array((int) $target->id, $boundary['user_ids'], true)) {
                $checkGroups[] = (int) $target->id;
            }
        }
        if ($checkGroups === []) {
            return;
        }
        $today = $this->clock->now()->toDateString();
        $memberships = DB::table('business_group_memberships')->whereNull('cancelled_at')->whereIntegerInRaw('user_id', $checkGroups)
            ->whereDate('effective_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', $today))
            ->get(['user_id', 'business_group_id']);
        $covered = [];
        foreach ($memberships as $membership) {
            abort_unless(in_array((int) $membership->business_group_id, $boundary['business_group_ids'], true), 403);
            $covered[(int) $membership->user_id] = true;
        }
        abort_unless(count($covered) === count($checkGroups), 403);
    }

    /** @return array<string, array<mixed>> */
    private function boundary(AccessContext $actor): array
    {
        $row = DB::table('permission_delegations')->where('user_id', $actor->userId)->first();
        abort_if($row === null, 403);
        $result = [];
        foreach (['permission_scopes', 'business_group_ids', 'user_ids', 'role_ids'] as $field) {
            $result[$field] = json_decode($row->{$field}, true, 512, JSON_THROW_ON_ERROR);
        }

        return $result;
    }

    private function reason(string $reason): void
    {
        Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'max:2000']])->validate();
    }

    /** @param array<string, mixed> $properties */
    private function record(string $event, int $actorId, array $properties): void
    {
        $this->audit->record(__('permissions.audit.changed'), $properties, $actorId, logName: 'permissions', event: $event, ipAddress: request()->ip(), messageKey: 'permissions.audit.changed');
    }
}
