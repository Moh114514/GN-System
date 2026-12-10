<?php

namespace App\Modules\Auth\Application\Services;

use App\Infrastructure\Time\BusinessClock;
use App\Models\User;
use App\Modules\Agent\Application\Contracts\AgentAccessScopeReader;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Data\AccessContext;
use App\Modules\Auth\Application\Data\SystemOperation;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class DatabaseAccessContextResolver implements AccessContextResolver
{
    private ?AccessContext $override = null;

    public function __construct(private readonly AgentAccessScopeReader $agents, private readonly BusinessClock $clock) {}

    public function current(): AccessContext
    {
        if ($this->override !== null) {
            return $this->override;
        }
        $user = Auth::user();

        return $user instanceof User ? $this->forUser($user) : $this->denied();
    }

    public function forUserId(int $userId): AccessContext
    {
        $user = User::query()->find($userId);

        return $user === null ? $this->denied() : $this->forUser($user);
    }

    public function recordScopeChange(array $businessGroupIds, array $userIds = []): void
    {
        $members = DB::table('business_group_memberships')->whereNull('cancelled_at')->whereIn('business_group_id', $businessGroupIds)->pluck('user_id')->map(fn ($id): int => (int) $id)->all();
        DB::table('users')->whereIn('id', array_values(array_unique([...$userIds, ...$members])))->increment('permission_version');
    }

    public function forUser(User $user): AccessContext
    {
        // Never reuse an Eloquent instance's stale identity after a grant change.
        $user = User::query()->findOrFail($user->id);
        if (! $user->is_active || $user->invitation_status !== 'accepted') {
            return $this->denied((int) $user->id);
        }
        $roles = DB::table('user_business_roles as ur')->join('business_roles as r', 'r.id', '=', 'ur.role_id')
            ->where('ur.user_id', $user->id)->where('r.is_active', true)->whereNull('r.deleted_at')->orderBy('r.id')->get(['r.id', 'r.key', 'r.version']);
        $roleKeys = $roles->pluck('key')->all();
        $date = $this->clock->now()->toDateString();
        $groupIds = DB::table('business_group_memberships as m')->join('business_groups as g', 'g.id', '=', 'm.business_group_id')
            ->whereNull('m.cancelled_at')->where('m.user_id', $user->id)->where('g.is_active', true)->whereDate('m.effective_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('m.effective_until')->orWhereDate('m.effective_until', '>=', $date))
            ->orderBy('g.id')->pluck('g.id')->map(fn ($id): int => (int) $id)->unique()->values()->all();
        $groupUserIds = $groupIds === [] ? [] : DB::table('business_group_memberships')->whereNull('cancelled_at')->whereIn('business_group_id', $groupIds)
            ->whereDate('effective_from', '<=', $date)->where(fn ($q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', $date))
            ->orderBy('user_id')->pluck('user_id')->map(fn ($id): int => (int) $id)->unique()->values()->all();
        $agentIds = $this->agents->agentIdsForBusinessGroups($groupIds, $date);
        sort($agentIds);
        $permissions = [];
        if ($user->isOperationsDirector()) {
            foreach (LegacyPermissionTemplates::forRole('operations_director') as $key => $scopes) {
                $permissions[$key][] = ['scopes' => $scopes, 'source' => 'system:operations_director'];
            }
        }
        foreach (DB::table('role_permissions')->whereIn('role_id', $roles->pluck('id'))->orderBy('role_id')->orderBy('permission_key')->get() as $grant) {
            $permissions[$grant->permission_key][] = ['scopes' => json_decode($grant->scope_keys, true, 512, JSON_THROW_ON_ERROR), 'source' => 'role:'.$grant->role_id];
        }
        foreach (DB::table('user_permission_overrides')->where('user_id', $user->id)->orderBy('permission_key')->get() as $override) {
            if ($override->effect === 'deny') {
                if (! $user->isOperationsDirector()) {
                    unset($permissions[$override->permission_key]);
                }
            } else {
                $permissions[$override->permission_key][] = ['scopes' => json_decode($override->scope_keys, true, 512, JSON_THROW_ON_ERROR), 'source' => 'personal:'.$override->id];
            }
        }
        ksort($permissions);
        $role = $user->system_role ?? 'employee';
        $fingerprint = hash('sha256', json_encode([
            'version' => 2, 'permission_version' => (int) $user->permission_version, 'catalog' => PermissionCatalog::all(), 'user_id' => (int) $user->id, 'system_role' => $user->system_role,
            'roles' => $roles->all(), 'permissions' => $permissions, 'groups' => $groupIds,
            'agents' => $agentIds, 'members' => $groupUserIds,
        ], JSON_THROW_ON_ERROR));

        return new AccessContext((int) $user->id, $role, $groupIds, $agentIds, $groupUserIds, $user->isSuperAdmin(), $fingerprint, $permissions, $roleKeys);
    }

    public function fromSnapshot(array $snapshot): AccessContext
    {
        $saved = AccessContext::fromSnapshot($snapshot);
        $current = $this->forUserId((int) $saved->userId);
        if (! $current->authenticated || ! hash_equals($current->fingerprint, $saved->fingerprint)) {
            throw new AuthorizationException('Authorization changed. Regenerate the task.');
        }

        return $current;
    }

    public function using(AccessContext $context, Closure $callback): mixed
    {
        $previous = $this->override;
        $this->override = $context;
        try {
            return $callback();
        } finally {
            $this->override = $previous;
        }
    }

    public function asSystem(SystemOperation $operation, Closure $callback): mixed
    {
        if (! app()->runningInConsole() || Auth::check()) {
            throw new AuthorizationException('System execution is restricted to unattended console tasks.');
        }

        $permissions = [];
        foreach (PermissionCatalog::all() as $key => $definition) {
            if (str_ends_with($key, '.view') && $definition['risk'] === 'normal') {
                $permissions[$key] = [['scopes' => ['organization_read'], 'source' => $operation->value]];
            }
        }
        $specific = match ($operation) {
            SystemOperation::SettlementGeneration => ['settlements.generate'],
            SystemOperation::SettlementReconciliation => ['settlements.runs.retry', 'settlements.runs.redispatch'],
            SystemOperation::ReminderMaterialization,
            SystemOperation::NotificationDispatch => [],
        };
        foreach ($specific as $key) {
            $permissions[$key] = [['scopes' => ['none'], 'source' => $operation->value]];
        }

        return $this->using(new AccessContext(null, 'system', [], [], [], false, 'system:v2:'.$operation->value,
            $permissions, systemExecution: true), $callback);
    }

    private function denied(?int $userId = null): AccessContext
    {
        return new AccessContext($userId, 'unauthorized', [], [], [], false, '', authenticated: false);
    }
}
