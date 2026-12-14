<?php

namespace App\Modules\Auth\Application\Services;

use App\Models\User;
use App\Modules\Auth\Application\Data\AccessContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Configured grants, not an authorization decision or a login check. */
final class UserPermissionGrants
{
    public static function activeRoles(int $userId): Builder
    {
        return DB::table('user_business_roles as ur')->join('business_roles as r', 'r.id', '=', 'ur.role_id')
            ->where('ur.user_id', $userId)->where('r.is_active', true)->whereNull('r.deleted_at')
            ->orderBy('r.id')->select(['r.id', 'r.key', 'r.version']);
    }

    /**
     * @param  list<int>  $roleIds
     * @param  string|null  $withoutOverride  Omit the old value only when evaluating a proposed replacement.
     * @return array<string, list<array{scopes: list<string>, source: string}>>
     */
    public static function resolve(User $user, array $roleIds, ?string $withoutOverride = null): array
    {
        $roles = DB::table('role_permissions')->whereIn('role_id', $roleIds)->orderBy('role_id')->orderBy('permission_key')->get();
        $overrides = DB::table('user_permission_overrides')->where('user_id', $user->id)->orderBy('permission_key')->get();

        return self::merge($user, $roles, $overrides, [], $withoutOverride);
    }

    /**
     * Load each batch once so both sides of a template edit use the same other
     * roles and personal overrides. Neither side evaluates today's login status.
     *
     * @param  list<User>  $holders
     * @param  array<string, list<string>>  $before
     * @param  array<string, list<string>>  $after
     * @return \Generator<int, array{User, AccessContext, AccessContext}>
     */
    public static function templateContexts(int $id, array $holders, array $before, array $after): \Generator
    {
        foreach (array_chunk($holders, 200) as $batch) {
            $ids = array_column($batch, 'id');
            $roles = DB::table('user_business_roles as ur')->join('business_roles as r', 'r.id', '=', 'ur.role_id')
                ->join('role_permissions as p', 'p.role_id', '=', 'r.id')
                ->whereIn('ur.user_id', $ids)->where('r.id', '<>', $id)->where('r.is_active', true)->whereNull('r.deleted_at')
                ->orderBy('r.id')->orderBy('p.permission_key')
                ->get(['ur.user_id', 'p.role_id', 'p.permission_key', 'p.scope_keys'])->groupBy('user_id');
            $overrides = DB::table('user_permission_overrides')->whereIn('user_id', $ids)->orderBy('permission_key')
                ->get(['user_id', 'id', 'permission_key', 'effect', 'scope_keys'])->groupBy('user_id');
            foreach ($batch as $user) {
                $other = $roles->get($user->id) ?? [];
                $personal = $overrides->get($user->id) ?? [];
                yield [$user, self::configured($user, self::merge($user, $other, $personal, $before)),
                    self::configured($user, self::merge($user, $other, $personal, $after))];
            }
        }
    }

    /**
     * @param  iterable<object>  $roles
     * @param  iterable<object>  $overrides
     * @param  array<string, list<string>>  $proposedRole
     * @return array<string, list<array{scopes: list<string>, source: string}>>
     */
    private static function merge(User $user, iterable $roles, iterable $overrides, array $proposedRole, ?string $withoutOverride = null): array
    {
        $permissions = [];
        if ($user->isOperationsDirector()) {
            foreach (LegacyPermissionTemplates::forRole('operations_director') as $key => $scopes) {
                $permissions[$key][] = ['scopes' => $scopes, 'source' => 'system:operations_director'];
            }
        }
        foreach ($roles as $grant) {
            $permissions[$grant->permission_key][] = ['scopes' => json_decode($grant->scope_keys, true, 512, JSON_THROW_ON_ERROR), 'source' => 'role:'.$grant->role_id];
        }
        foreach ($proposedRole as $key => $scopes) {
            $permissions[$key][] = ['scopes' => $scopes, 'source' => 'role:proposed'];
        }
        foreach ($overrides as $override) {
            if ($override->permission_key === $withoutOverride) {
                continue;
            }
            if ($override->effect === 'deny') {
                if (! $user->isOperationsDirector()) {
                    unset($permissions[$override->permission_key]);
                }
            } else {
                $permissions[$override->permission_key][] = ['scopes' => json_decode($override->scope_keys, true, 512, JSON_THROW_ON_ERROR), 'source' => 'personal:'.$override->id];
            }
        }
        ksort($permissions);

        return $permissions;
    }

    /**
     * The caller holds the employee lock. Test the resulting grants even for a pending
     * invitation or disabled account: reactivation must not reveal an unchecked grant.
     *
     * @param  list<string>  $personalScopes
     * @return array<string, list<string>>
     */
    public static function restoredByOverride(User $target, string $permission, bool $wasDenied, array $personalScopes): array
    {
        $roleIds = self::activeRoles($target->id)->sharedLock()->pluck('r.id')->all();
        $before = self::resolve($target, $roleIds);
        $grants = self::resolve($target, $roleIds, $permission);
        if ($personalScopes !== []) {
            $grants[$permission][] = ['scopes' => $personalScopes, 'source' => 'personal:proposed'];
        }
        $restored = self::reactivated(self::configured($target, $before), self::configured($target, $grants));
        if ($wasDenied && isset($grants[$permission])) {
            // Even dormant role grants become configured again when a deny is removed.
            $scopes = array_merge(...array_column($grants[$permission], 'scopes'));
            $restored[$permission] = array_values(array_unique($scopes));
        }

        return $restored;
    }

    /**
     * Direct changes on the role are checked separately. Look for dormant grants
     * from any source that the new role combination would make usable again.
     *
     * @param  list<int>  $beforeIds
     * @param  list<int>  $afterIds
     * @return array<string, list<string>>
     */
    public static function restoredByRoles(User $target, array $beforeIds, array $afterIds): array
    {
        return self::reactivated(
            self::configured($target, self::resolve($target, $beforeIds)),
            self::configured($target, self::resolve($target, $afterIds)),
        );
    }

    /** @param array<string, list<array{scopes: list<string>, source: string}>> $permissions */
    private static function configured(User $target, array $permissions): AccessContext
    {
        // Use a representative group, not today's memberships, so a future join is safe too.
        return new AccessContext($target->id, 'employee', [1], [], permissions: $permissions);
    }

    /** @return array<string, list<string>> */
    public static function reactivated(AccessContext $before, AccessContext $after): array
    {
        $group = $before->businessGroupIds[0];
        $restored = [];
        foreach ($before->permissions as $key => $_) {
            if (! $after->allows($key) || PermissionCatalog::definition($key)['requires'] === []) {
                continue;
            }
            if (! $before->allows($key)) {
                $restored[$key] = $after->scopesFor($key);

                continue;
            }
            // An existing dependent permission can reach new rows even when allows()
            // stays true. Directly added scopes are checked separately by the gateway.
            $retained = array_intersect($before->scopesFor($key), $after->scopesFor($key));
            foreach ([[null, null], [$before->userId, null], [null, $group], [$before->userId, $group]] as [$ownerId, $groupId]) {
                if ($before->canAccess($key, $ownerId, businessGroupId: $groupId) || ! $after->canAccess($key, $ownerId, businessGroupId: $groupId)) {
                    continue;
                }
                foreach ($retained as $scope) {
                    if (($scope !== 'own' || $ownerId !== null) && ($scope !== 'group' || $groupId !== null)) {
                        $restored[$key][$scope] = $scope;
                    }
                }
            }
            if (isset($restored[$key])) {
                $restored[$key] = array_values($restored[$key]);
            }
        }

        return $restored;
    }
}
