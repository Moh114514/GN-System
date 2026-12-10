<?php

namespace App\Modules\Auth\Application\Services;

use App\Infrastructure\Time\BusinessClock;
use App\Models\User;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Contracts\PermissionChecker;
use Illuminate\Support\Facades\DB;

final readonly class DatabasePermissionChecker implements PermissionChecker
{
    public function __construct(private AccessContextResolver $access) {}

    public function allows(string $permission): bool
    {
        return $this->access->current()->allows($permission);
    }

    public function authorize(string $permission): void
    {
        $this->access->current()->authorize($permission);
    }

    public function authorizeManagement(string $permission, int $actorId, ?int $businessGroupId = null, ?int $targetUserId = null): void
    {
        $actor = $this->access->forUserId($actorId);
        $actor->authorize($permission);
        if ($actor->isSuperAdmin() || $actor->role === 'operations_director') {
            return;
        }
        $boundary = DB::table('permission_delegations')->where('user_id', $actorId)->first();
        abort_if($boundary === null, 403);
        $permissions = json_decode($boundary->permission_scopes, true, 512, JSON_THROW_ON_ERROR);
        abort_unless(in_array('none', $permissions[$permission] ?? [], true), 403);
        // Creating a new group has no existing object boundary and remains a fixed-identity operation.
        abort_if($permission === 'config.business_groups.create', 403);
        $groupIds = json_decode($boundary->business_group_ids, true, 512, JSON_THROW_ON_ERROR);
        $userIds = json_decode($boundary->user_ids, true, 512, JSON_THROW_ON_ERROR);
        if ($businessGroupId !== null) {
            abort_unless(in_array($businessGroupId, $groupIds, true), 403);
        }
        if ($targetUserId !== null) {
            abort_if($targetUserId === $actorId, 403);
            $user = User::query()->findOrFail($targetUserId);
            abort_if($user->system_role !== null, 403);
            $date = app(BusinessClock::class)->now()->toDateString();
            $groups = DB::table('business_group_memberships')->whereNull('cancelled_at')->where('user_id', $targetUserId)
                ->whereDate('effective_from', '<=', $date)->where(fn ($q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', $date))
                ->pluck('business_group_id')->map(fn ($id): int => (int) $id)->all();
            abort_unless(in_array($targetUserId, $userIds, true) || ($groups !== [] && array_diff($groups, $groupIds) === []), 403);
        }
    }

    public function managedGroupIds(): ?array
    {
        $actor = $this->access->current();
        if ($actor->isSuperAdmin() || $actor->role === 'operations_director') {
            return null;
        }
        $encoded = DB::table('permission_delegations')->where('user_id', $actor->userId)->value('business_group_ids');

        return $encoded === null ? [] : json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
    }

    public function managedUserIds(): ?array
    {
        $groups = $this->managedGroupIds();
        if ($groups === null) {
            return null;
        }
        $actor = $this->access->current();
        $encoded = DB::table('permission_delegations')->where('user_id', $actor->userId)->value('user_ids');
        $explicit = $encoded === null ? [] : json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
        $date = app(BusinessClock::class)->now()->toDateString();
        $members = DB::table('business_group_memberships')->whereNull('cancelled_at')->whereIn('business_group_id', $groups)
            ->whereDate('effective_from', '<=', $date)->where(fn ($q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', $date))
            ->pluck('user_id')->all();

        return User::query()->whereNull('system_role')->whereIn('id', [...$explicit, ...$members])->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }
}
