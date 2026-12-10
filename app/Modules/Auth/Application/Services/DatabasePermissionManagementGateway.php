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
use Illuminate\Support\Facades\Validator;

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

        return PermissionCatalog::all();
    }

    public function saveRole(?int $id, string $key, string $name, string $description, array $permissions, string $reason, int $actorId): int
    {
        if (in_array($key, ['super_admin', 'operations_director', 'employee', 'system', 'unauthorized'], true)) {
            throw new DomainException('System identity keys cannot be used for business roles.');
        }
        Validator::make(compact('key', 'name', 'description', 'reason'), [
            'key' => ['required', 'regex:/^[a-z][a-z0-9_]{1,63}$/'], 'name' => ['required', 'string', 'max:120'],
            'description' => ['string', 'max:2000'], 'reason' => ['required', 'string', 'max:2000'],
        ])->validate();

        return DB::transaction(function () use ($id, $key, $name, $description, $permissions, $reason, $actorId): int {
            $actor = $this->actor($actorId, 'auth.roles.manage');
            $role = $id === null ? new BusinessRole : BusinessRole::query()->lockForUpdate()->findOrFail($id);
            $before = $id === null ? [] : $this->rolePermissions($id);
            if ($id !== null) {
                $this->assertRoleBoundary($actor, $id);
                if ($key !== $role->getAttribute('key') || ($role->getAttribute('is_builtin') && $name !== $role->getAttribute('name'))) {
                    throw new DomainException('预置名称和角色标识不可修改 / 기본 역할 이름과 키는 변경할 수 없습니다.');
                }
            }
            $permissions = $this->validateGrants($permissions);
            $this->assertGrantChanges($actor, $before, $permissions);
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
        $actor = $this->actor($actorId, 'auth.roles.manage');
        $this->assertRoleBoundary($actor, $id);

        return $this->saveRole(null, $key, $name, '', $this->rolePermissions($id), $reason, $actorId);
    }

    public function retireRole(int $id, bool $delete, string $reason, int $actorId): void
    {
        $this->reason($reason);
        DB::transaction(function () use ($id, $delete, $reason, $actorId): void {
            $actor = $this->actor($actorId, 'auth.roles.manage');
            $role = BusinessRole::query()->lockForUpdate()->findOrFail($id);
            $this->assertRoleBoundary($actor, $id);
            if ($role->getAttribute('is_builtin') || DB::table('user_business_roles')->where('role_id', $id)->exists()) {
                throw new DomainException('预置角色或使用中的角色不能停用或删除 / 기본 역할 또는 사용 중인 역할은 삭제할 수 없습니다.');
            }
            $this->assertGrantChanges($actor, $this->rolePermissions($id), []);
            $role->update(['is_active' => false, 'version' => (int) $role->getAttribute('version') + 1]);
            if ($delete) {
                $role->delete();
            }
            $this->record($delete ? 'role_deleted' : 'role_disabled', $actorId, ['role_id' => $id, 'reason' => $reason]);
        });
    }

    public function assignRoles(int $userId, array $roleIds, string $reason, int $actorId): void
    {
        $this->reason($reason);
        DB::transaction(function () use ($userId, $roleIds, $reason, $actorId): void {
            $actor = $this->actor($actorId, 'auth.roles.assign');
            $target = User::query()->lockForUpdate()->findOrFail($userId);
            $this->assertTarget($actor, $target);
            if ($target->system_role !== null) {
                throw new DomainException('系统身份不能组合业务角色 / 시스템 역할은 업무 역할과 결합할 수 없습니다.');
            }
            $roleIds = array_values(array_unique(array_map('intval', $roleIds)));
            $roles = BusinessRole::query()->whereIn('id', $roleIds)->where('is_active', true)->lockForUpdate()->get();
            if ($roles->count() !== count($roleIds)) {
                throw new DomainException('角色不存在或已停用 / 역할이 없거나 비활성 상태입니다.');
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

    public function setOverride(int $userId, string $permission, string $effect, array $scopes, string $reason, int $actorId): void
    {
        $this->reason($reason);
        if (! in_array($effect, ['grant', 'deny', 'inherit'], true)) {
            throw new DomainException('Invalid permission effect.');
        }
        PermissionCatalog::definition($permission);
        DB::transaction(function () use ($userId, $permission, $effect, $scopes, $reason, $actorId): void {
            $actor = $this->actor($actorId, 'auth.permissions.assign');
            $target = User::query()->lockForUpdate()->findOrFail($userId);
            $this->assertTarget($actor, $target);
            if ($target->isSuperAdmin() || ($target->isOperationsDirector() && (! $actor->isSuperAdmin() || $effect === 'deny'))) {
                throw new DomainException('固定系统身份不能被个人撤销 / 고정 시스템 권한은 거부할 수 없습니다.');
            }
            $before = DB::table('user_permission_overrides')->where('user_id', $userId)->where('permission_key', $permission)->first();
            if ($effect === 'grant') {
                $scopes = $this->validateGrants([$permission => $scopes])[$permission];
            }
            if (! $actor->isSuperAdmin()) {
                $this->assertDelegatedGrant($actor, $permission, $effect === 'grant' ? $scopes : []);
                if ($effect === 'grant' && ($before === null || json_decode($before->scope_keys, true, 512, JSON_THROW_ON_ERROR) !== $scopes)) {
                    $actor->authorize('auth.scopes.assign');
                }
            }
            DB::table('user_permission_overrides')->where('user_id', $userId)->where('permission_key', $permission)->delete();
            if ($effect !== 'inherit') {
                DB::table('user_permission_overrides')->insert(['user_id' => $userId, 'permission_key' => $permission, 'effect' => $effect,
                    'scope_keys' => json_encode($effect === 'grant' ? $scopes : [], JSON_THROW_ON_ERROR), 'reason' => $reason,
                    'granted_by' => $actorId, 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('users')->where('id', $userId)->increment('permission_version');
            $this->record('permission_override', $actorId, ['user_id' => $userId, 'permission' => $permission, 'before' => $before, 'effect' => $effect, 'scopes' => $scopes, 'reason' => $reason]);
        });
    }

    public function setDelegation(int $userId, array $boundary, string $reason, int $actorId): void
    {
        $this->reason($reason);
        $actor = $this->access->forUserId($actorId);
        abort_unless($actor->isSuperAdmin(), 403);
        $target = User::query()->findOrFail($userId);
        abort_if($target->isSuperAdmin(), 422);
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
        DB::transaction(function () use ($userId, $boundary, $reason, $actorId): void {
            User::query()->lockForUpdate()->findOrFail($userId);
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
        $this->assertTarget($this->access->current(), $target, false);
        $context = $this->access->forUser($target);

        return ['user' => ['id' => $target->id, 'name' => $target->name, 'system_role' => $target->system_role],
            'role_ids' => DB::table('user_business_roles')->where('user_id', $userId)->pluck('role_id')->all(),
            'effective' => $context->permissions,
            'overrides' => DB::table('user_permission_overrides')->where('user_id', $userId)->get()->map(fn ($row): array => (array) $row)->all(),
            'delegation' => $this->access->current()->isSuperAdmin() ? DB::table('permission_delegations')->where('user_id', $userId)->first() : null];
    }

    public function changes(int $page = 1): array
    {
        $this->access->current()->authorize('auth.changes.view');

        return app(AuditLogReader::class)->permissionChanges($page);
    }

    /** @return array<string, list<string>> */
    private function rolePermissions(int $id): array
    {
        return DB::table('role_permissions')->where('role_id', $id)->orderBy('permission_key')->get()
            ->mapWithKeys(fn ($row): array => [$row->permission_key => json_decode($row->scope_keys, true, 512, JSON_THROW_ON_ERROR)])->all();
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
    private function assertGrantChanges(AccessContext $actor, array $before, array $after): void
    {
        if ($actor->isSuperAdmin()) {
            return;
        }
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $key) {
            if (($before[$key] ?? []) === ($after[$key] ?? [])) {
                continue;
            }
            $this->assertDelegatedGrant($actor, $key, $after[$key] ?? []);
            if (isset($after[$key]) && array_diff($after[$key], $before[$key] ?? [], ['none']) !== []) {
                $actor->authorize('auth.scopes.assign');
            }
        }
    }

    private function assertRoleBoundary(AccessContext $actor, int $id): void
    {
        if ($actor->isSuperAdmin()) {
            return;
        }
        $this->assertDelegatedRole($actor, $id);
        foreach (DB::table('user_business_roles')->where('role_id', $id)->pluck('user_id') as $userId) {
            $this->assertTarget($actor, User::query()->findOrFail($userId));
        }
    }

    private function assertDelegatedRole(AccessContext $actor, int $id): void
    {
        $boundary = $this->boundary($actor);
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

    private function assertTarget(AccessContext $actor, User $target, bool $writing = true): void
    {
        if ($actor->isSuperAdmin()) {
            return;
        }
        abort_if($writing && (int) $target->id === $actor->userId, 403);
        abort_if($target->system_role !== null, 403);
        $boundary = $this->boundary($actor);
        $groups = DB::table('business_group_memberships')->whereNull('cancelled_at')->where('user_id', $target->id)
            ->whereDate('effective_from', '<=', $this->clock->now()->toDateString())
            ->where(fn ($q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', $this->clock->now()->toDateString()))->pluck('business_group_id')->map(fn ($id): int => (int) $id)->all();
        abort_unless(in_array((int) $target->id, $boundary['user_ids'], true)
            || ($groups !== [] && array_diff($groups, $boundary['business_group_ids']) === []), 403);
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
        $this->audit->record('权限变更 / 권한 변경', $properties, $actorId, logName: 'permissions', event: $event, ipAddress: request()->ip());
    }
}
