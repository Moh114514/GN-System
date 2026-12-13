<?php

namespace App\Modules\Auth\Application\Services;

use App\Infrastructure\Time\BusinessClock;
use App\Models\User;
use App\Modules\Agent\Application\Contracts\AgentBusinessGroupAssignmentGateway;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Contracts\BusinessGroupManagementGateway;
use App\Modules\Auth\Application\Contracts\PermissionChecker;
use App\Modules\Auth\Infrastructure\Models\BusinessGroup;
use App\Modules\Auth\Infrastructure\Models\BusinessGroupMembership;
use App\Modules\Auth\Infrastructure\Models\BusinessGroupMembershipRole;
use App\Modules\Order\Application\Contracts\BusinessGroupOrderHistoryReader;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final readonly class DatabaseBusinessGroupManagementGateway implements BusinessGroupManagementGateway
{
    public function __construct(
        private AuditRecorder $audit,
        private BusinessClock $clock,
    ) {}

    /** @return array<int, array{id: int, code: string, name: string, is_active: bool}> */
    public function businessGroups(): array
    {
        return BusinessGroup::query()
            ->when($this->visibleGroupIds() !== null, fn ($q) => $q->whereIn('id', $this->visibleGroupIds()))
            ->orderByDesc('is_active')
            ->orderBy('code')
            ->get()
            ->map(fn (BusinessGroup $group): array => [
                'id' => (int) $group->id,
                'code' => (string) $group->code,
                'name' => (string) $group->name,
                'is_active' => (bool) $group->is_active,
            ])
            ->all();
    }

    public function exists(int $businessGroupId, bool $activeOnly = true): bool
    {
        return BusinessGroup::query()
            ->whereKey($businessGroupId)
            ->when($activeOnly, fn ($query) => $query->where('is_active', true))
            ->exists();
    }

    public function lockActiveForAssignment(int $businessGroupId): bool
    {
        return BusinessGroup::query()->whereKey($businessGroupId)->lockForUpdate()->first()?->is_active === true;
    }

    /** @return array<int, array<string, mixed>> */
    public function memberships(?string $onDate = null): array
    {
        $date = $this->parseDate($onDate ?? $this->clock->now()->toDateString());
        $visible = $this->visibleGroupIds();

        return BusinessGroupMembership::query()
            ->when($visible !== null, fn ($q) => $q->whereIn('business_group_id', $visible))
            ->withoutGlobalScope('not_cancelled')
            ->with(['businessGroup', 'user', 'positions' => fn ($q) => $q->withoutGlobalScope('not_cancelled')])
            ->orderByDesc('effective_from')
            ->orderBy('id')
            ->get()
            ->map(function (BusinessGroupMembership $membership) use ($date): array {
                $cancelled = $membership->getAttribute('cancelled_at') !== null;
                // A cancelled parent keeps its historical positions for display; live rows only count live positions.
                $positions = $membership->positions->filter(
                    static fn (BusinessGroupMembershipRole $position): bool => $cancelled || $position->getAttribute('cancelled_at') === null,
                );
                $positionRoles = $positions->pluck('role_key')->unique()->values()->all();

                return [
                    'id' => (int) $membership->id,
                    'business_group_id' => (int) $membership->business_group_id,
                    'group_code' => (string) ($membership->businessGroup->code ?? ''),
                    'group_name' => (string) ($membership->businessGroup->name ?? ''),
                    'user_id' => (int) $membership->user_id,
                    'user_name' => (string) ($membership->user->name ?? ''),
                    'member_role' => $positionRoles[0] ?? '',
                    'position_roles' => $positionRoles,
                    'cancelled_at' => $membership->getAttribute('cancelled_at'),
                    'cancellation_reason' => $membership->getAttribute('cancellation_reason'),
                    'is_future' => ! $cancelled && $membership->effective_from->gt($date),
                    'roles' => $membership->positions->filter(fn (BusinessGroupMembershipRole $p): bool => $p->getAttribute('cancelled_at') === null && $this->covers($p->effective_from, $p->effective_until, $date))->pluck('role_key')->all(),
                    'effective_from' => $membership->effective_from->format('Y-m-d'),
                    'effective_until' => $membership->effective_until?->format('Y-m-d'),
                    'reason' => (string) $membership->reason,
                    'is_current' => ! $cancelled && $this->covers($membership->effective_from, $membership->effective_until, $date),
                ];
            })
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    public function unassignedUsers(?string $onDate = null): array
    {
        $date = $this->parseDate($onDate ?? $this->clock->now()->toDateString())->toDateString();

        return User::query()
            ->when(app(PermissionChecker::class)->managedUserIds() !== null, fn ($q) => $q->whereIn('id', app(PermissionChecker::class)->managedUserIds()))
            ->where('is_active', true)
            ->where('is_super_admin', false)
            ->whereNull('system_role')
            ->whereExists(fn ($roles) => $roles->selectRaw('1')
                ->from('user_business_roles')
                ->whereColumn('user_id', 'users.id'))
            ->whereNotExists(fn ($roles) => $roles->selectRaw('1')
                ->from('user_business_roles as ubr')
                ->join('business_roles as br', 'br.id', '=', 'ubr.role_id')
                ->whereColumn('ubr.user_id', 'users.id')
                ->where('br.key', 'direct_customer_manager'))
            ->whereNotExists(function ($query) use ($date): void {
                $query->selectRaw('1')
                    ->from('business_group_memberships')
                    ->whereNull('business_group_memberships.cancelled_at')
                    ->whereColumn('business_group_memberships.user_id', 'users.id')
                    ->whereDate('effective_from', '<=', $date)
                    ->where(function ($range) use ($date): void {
                        $range->whereNull('effective_until')->orWhereDate('effective_until', '>=', $date);
                    });
            })
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'role'])
            ->map(fn (User $user): array => [
                'id' => (int) $user->id,
                'name' => (string) $user->name,
                'email' => (string) $user->email,
                'role' => $user->roleValue()->value,
            ])
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    public function memberCandidates(?string $onDate = null): array
    {
        $date = $this->parseDate($onDate ?? $this->clock->now()->toDateString())->toDateString();
        $currentMemberships = BusinessGroupMembership::query()
            ->with('businessGroup')
            ->whereDate('effective_from', '<=', $date)
            ->where(function ($query) use ($date): void {
                $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', $date);
            })
            ->get()
            ->keyBy('user_id');

        return User::query()
            ->when(app(PermissionChecker::class)->managedUserIds() !== null, fn ($q) => $q->whereIn('id', app(PermissionChecker::class)->managedUserIds()))
            ->where('is_active', true)
            ->where('is_super_admin', false)
            ->whereNull('system_role')
            ->whereExists(fn ($roles) => $roles->selectRaw('1')
                ->from('user_business_roles')
                ->whereColumn('user_id', 'users.id'))
            ->whereNotExists(fn ($roles) => $roles->selectRaw('1')
                ->from('user_business_roles as ubr')
                ->join('business_roles as br', 'br.id', '=', 'ubr.role_id')
                ->whereColumn('ubr.user_id', 'users.id')
                ->where('br.key', 'direct_customer_manager'))
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'role'])
            ->map(function (User $user) use ($currentMemberships): array {
                /** @var BusinessGroupMembership|null $membership */
                $membership = $currentMemberships->get($user->id);

                return [
                    'id' => (int) $user->id,
                    'name' => (string) $user->name,
                    'email' => (string) $user->email,
                    'role' => $user->roleValue()->value,
                    'current_group_code' => $membership?->businessGroup?->code,
                    'current_group_name' => $membership?->businessGroup?->name,
                ];
            })
            ->all();
    }

    /** @return array{id: int, code: string, name: string, is_active: bool} */
    public function create(string $code, string $name, int $actorId, ?string $ipAddress): array
    {
        $this->authorize($actorId, 'config.business_groups.create');
        $code = strtoupper(trim($code));
        $name = trim($name);
        if (preg_match('/^[A-Z0-9][A-Z0-9_-]{1,31}$/D', $code) !== 1) {
            throw new DomainException(__('auth.errors.business_group_code_invalid'));
        }
        if ($name === '') {
            throw new DomainException(__('auth.errors.business_group_name_required'));
        }
        if (BusinessGroup::query()->where('code', $code)->exists()) {
            throw new DomainException(__('auth.errors.business_group_code_duplicate'));
        }

        $group = BusinessGroup::query()->create([
            'code' => $code,
            'name' => $name,
            'is_active' => true,
            'created_by' => $actorId,
        ]);
        $this->audit->record(
            description: __('auth.audit.business_group_created'),
            properties: ['code' => $group->code, 'name' => $group->name],
            causerId: $actorId,
            subject: $group,
            logName: 'auth-business-groups',
            event: 'created',
            ipAddress: $ipAddress,
        );

        return [
            'id' => (int) $group->id,
            'code' => (string) $group->code,
            'name' => (string) $group->name,
            'is_active' => (bool) $group->is_active,
        ];
    }

    /** @return array{id: int, code: string, name: string, is_active: bool} */
    public function updateName(int $businessGroupId, string $name, int $actorId, ?string $ipAddress): array
    {
        $this->authorize($actorId, 'config.business_groups.update', $businessGroupId);
        $name = trim($name);
        if ($name === '') {
            throw new DomainException(__('auth.errors.business_group_name_required'));
        }
        if (mb_strlen($name) > 255) {
            throw new DomainException(__('auth.errors.business_group_name_too_long'));
        }

        return DB::transaction(function () use ($businessGroupId, $name, $actorId, $ipAddress): array {
            $group = BusinessGroup::query()->lockForUpdate()->findOrFail($businessGroupId);
            $before = ['name' => $group->name];
            $group->update(['name' => $name]);
            $this->audit->record(
                description: __('auth.audit.business_group_updated'),
                properties: ['before' => $before, 'after' => ['name' => $name]],
                causerId: $actorId,
                subject: $group,
                logName: 'auth-business-groups',
                event: 'updated',
                ipAddress: $ipAddress,
            );

            return [
                'id' => (int) $group->id,
                'code' => (string) $group->code,
                'name' => (string) $group->name,
                'is_active' => (bool) $group->is_active,
            ];
        });
    }

    public function replaceBd(int $businessGroupId, int $newBdUserId, string $effectiveFrom, string $reason, int $actorId, ?string $ipAddress): void
    {
        $this->authorize($actorId, 'config.business_groups.bd.replace', $businessGroupId, $newBdUserId);
        $from = $this->parseDate($effectiveFrom);
        if (trim($reason) === '') {
            throw new DomainException(__('auth.errors.business_group_reason_required'));
        }
        $this->membershipTransaction(function () use ($businessGroupId, $newBdUserId, $from, $reason, $actorId, $ipAddress): void {
            $group = BusinessGroup::query()->lockForUpdate()->findOrFail($businessGroupId);
            $newBd = User::query()->lockForUpdate()->findOrFail($newBdUserId);
            if (! $group->is_active || ! $newBd->is_active || ! $newBd->isBdManager()) {
                throw new DomainException(__('auth.errors.business_group_bd_required'));
            }
            $oldPosition = BusinessGroupMembershipRole::query()->where('business_group_id', $businessGroupId)->where('role_key', 'bd_manager')
                ->whereDate('effective_from', '<=', $from->toDateString())
                ->where(fn ($q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', $from->toDateString()))->lockForUpdate()->first();
            $oldMembership = $oldPosition === null ? null : BusinessGroupMembership::query()->findOrFail($oldPosition->getAttribute('membership_id'));
            if ($oldMembership !== null && (int) $oldMembership->user_id === $newBdUserId) {
                throw new DomainException(__('auth.errors.business_group_bd_same'));
            }
            if ($oldPosition !== null && $oldPosition->getAttribute('effective_from')->gte($from)) {
                throw new DomainException(__('auth.errors.business_group_bd_change_date_invalid'));
            }
            if ($oldPosition !== null) {
                $oldPosition->update(['effective_until' => $from->subDay()->toDateString()]);
                if (! $oldMembership->positions()->where('role_key', '!=', 'bd_manager')->where(fn ($q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', $from->toDateString()))->exists()) {
                    $oldMembership->update(['effective_until' => $from->subDay()->toDateString()]);
                }
            }
            $membership = BusinessGroupMembership::query()->where('user_id', $newBdUserId)
                ->whereDate('effective_from', '<=', $from->toDateString())
                ->where(fn ($q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', $from->toDateString()))->lockForUpdate()->first();
            if ($membership !== null && (int) $membership->business_group_id !== $businessGroupId) {
                throw new DomainException(__('auth.errors.business_group_user_overlap'));
            }
            $membership ??= BusinessGroupMembership::query()->create(['business_group_id' => $businessGroupId, 'user_id' => $newBdUserId,
                'member_role' => null, 'effective_from' => $from->toDateString(), 'effective_until' => null, 'assigned_by' => $actorId, 'reason' => $reason]);
            $membership->positions()->create(['business_group_id' => $businessGroupId, 'role_key' => 'bd_manager',
                'effective_from' => $from->toDateString(), 'effective_until' => $membership->effective_until, 'assigned_by' => $actorId, 'reason' => $reason]);
            app(AccessContextResolver::class)->recordScopeChange([$businessGroupId]);
            $this->audit->record(__('auth.audit.business_group_bd_replaced'), ['previous_user_id' => $oldMembership?->user_id,
                'new_user_id' => $newBdUserId, 'effective_from' => $from->toDateString(), 'reason' => $reason], $actorId,
                $membership, 'auth-business-groups', 'bd_replaced', $ipAddress);
        });
    }

    public function deactivationPreview(int $businessGroupId, int $actorId): array
    {
        $this->authorize($actorId, 'config.business_groups.deactivate', $businessGroupId);
        BusinessGroup::query()->findOrFail($businessGroupId);
        $today = $this->clock->now()->toDateString();
        $members = collect($this->memberships($today))->where('business_group_id', $businessGroupId);
        $current = $members->where('is_current', true);
        $agents = collect(app(AgentBusinessGroupAssignmentGateway::class)->assignmentsEndingOnOrAfter($businessGroupId, $today));

        return [
            'bd_count' => $current->filter(fn (array $row): bool => in_array('bd_manager', $row['roles'], true))->count(),
            'service_count' => $current->filter(fn (array $row): bool => in_array('customer_service', $row['roles'], true))->count(),
            'agent_count' => $agents->where('effective_from', '<=', $today)->count(),
            'future_memberships' => $members->where('is_future', true)->values()->all(),
            'future_assignments' => $agents->where('effective_from', '>', $today)->values()->all(),
            'blockers' => $agents->isEmpty() ? [] : [[
                'code' => 'agent_assignments',
                'message' => __('auth.errors.business_group_agents_must_be_reassigned'),
                'assignments' => $agents->values()->all(),
            ]],
        ];
    }

    public function deactivate(int $businessGroupId, string $reason, int $actorId, ?string $ipAddress, bool $confirmCancelFutureMemberships = false): void
    {
        $this->authorize($actorId, 'config.business_groups.deactivate', $businessGroupId);
        $reason = $this->requireReason($reason);

        DB::transaction(function () use ($businessGroupId, $reason, $actorId, $ipAddress, $confirmCancelFutureMemberships): void {
            $group = BusinessGroup::query()->lockForUpdate()->findOrFail($businessGroupId);
            if (! $group->is_active) {
                throw new DomainException(__('auth.errors.business_group_inactive'));
            }
            $today = $this->clock->now()->startOfDay();
            if (app(AgentBusinessGroupAssignmentGateway::class)->assignmentsEndingOnOrAfter($businessGroupId, $today->toDateString()) !== []) {
                throw new DomainException(__('auth.errors.business_group_agents_must_be_reassigned'));
            }
            $memberships = BusinessGroupMembership::query()->where('business_group_id', $group->id)
                ->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>=', $today->toDateString()))
                ->orderBy('id')->lockForUpdate()->get();
            if (! $confirmCancelFutureMemberships && $memberships->contains(fn (BusinessGroupMembership $m): bool => $m->effective_from->gt($today))) {
                throw new DomainException(__('auth.errors.business_group_confirm_future'));
            }
            foreach ($memberships as $membership) {
                if ($membership->effective_from->gte($today)) {
                    $this->cancelRecord($membership, $reason, $actorId, $ipAddress);
                } else {
                    $this->truncateMembership($membership, $today, $reason, $actorId);
                }
            }
            $group->update(['is_active' => false]);
            app(AccessContextResolver::class)->recordScopeChange([$businessGroupId], $memberships->pluck('user_id')->all());
            $this->audit->record(__('auth.audit.business_group_deactivated'), [
                'business_group_id' => $group->id,
                'reason' => $reason,
                'effective_until' => $today->subDay()->toDateString(),
                'membership_ids' => $memberships->modelKeys(),
            ], $actorId, $group, 'auth-business-groups', 'deactivated', $ipAddress);
        });
    }

    public function assignMember(int $businessGroupId, int $userId, string $effectiveFrom, ?string $effectiveUntil, string $reason, int $actorId, ?string $ipAddress): void
    {
        $this->authorize($actorId, 'config.business_groups.members.assign', $businessGroupId, $userId);
        $from = $this->parseDate($effectiveFrom);
        $until = $effectiveUntil === null || trim($effectiveUntil) === '' ? null : $this->parseDate($effectiveUntil);
        if (($until !== null && $until->lt($from)) || trim($reason) === '') {
            throw new DomainException(__('auth.errors.business_group_date_order_invalid'));
        }
        try {
            DB::transaction(function () use ($businessGroupId, $userId, $from, $until, $reason, $actorId, $ipAddress): void {
                $group = BusinessGroup::query()->lockForUpdate()->findOrFail($businessGroupId);
                $user = User::query()->lockForUpdate()->findOrFail($userId);
                if (! $user->is_active) {
                    throw new DomainException(__('auth.errors.business_group_user_inactive'));
                }
                if (in_array('direct_customer_manager', $user->businessRoleKeys(), true)) {
                    throw new DomainException(__('auth.errors.business_group_member_direct_manager_excluded'));
                }
                if (! $group->is_active || $user->system_role !== null || $user->businessRoleKeys() === []) {
                    throw new DomainException(__('auth.errors.business_group_member_role_invalid'));
                }
                $this->assertUserPeriodAvailable($userId, $from->toDateString(), $until?->toDateString());
                if ($user->isBdManager()) {
                    $this->assertBdPeriodAvailable($businessGroupId, $from->toDateString(), $until?->toDateString());
                }
                $membership = BusinessGroupMembership::query()->create(['business_group_id' => $businessGroupId, 'user_id' => $userId,
                    'member_role' => null, 'effective_from' => $from->toDateString(), 'effective_until' => $until?->toDateString(), 'assigned_by' => $actorId, 'reason' => $reason]);
                foreach (array_intersect($user->businessRoleKeys(), ['bd_manager', 'customer_service']) as $key) {
                    $membership->positions()->create(['business_group_id' => $businessGroupId, 'role_key' => $key,
                        'effective_from' => $from->toDateString(), 'effective_until' => $until?->toDateString(), 'assigned_by' => $actorId, 'reason' => $reason]);
                }
                app(AccessContextResolver::class)->recordScopeChange([$businessGroupId]);
                $this->audit->record(__('auth.audit.business_group_member_assigned'), ['user_id' => $userId, 'roles' => $user->businessRoleKeys(),
                    'effective_from' => $from->toDateString(), 'effective_until' => $until?->toDateString(), 'reason' => $reason], $actorId,
                    $membership, 'auth-business-groups', 'member_assigned', $ipAddress);
            });
        } catch (QueryException $exception) {
            if ($exception->getCode() === '23P01') {
                throw new DomainException(str_contains($exception->getMessage(), 'membership_roles_bd_exclude')
                    ? __('auth.errors.business_group_bd_overlap') : __('auth.errors.business_group_user_overlap'), previous: $exception);
            }
            throw $exception;
        }
    }

    public function endMembership(int $membershipId, string $effectiveUntil, string $reason, int $actorId, ?string $ipAddress): void
    {
        $this->authorize($actorId, 'config.business_groups.members.end');
        DB::transaction(function () use ($membershipId, $effectiveUntil, $reason, $actorId, $ipAddress): void {
            $membership = BusinessGroupMembership::query()->lockForUpdate()->findOrFail($membershipId);
            $this->updateMembershipPeriod($membershipId, $membership->effective_from->toDateString(), $effectiveUntil, $reason, $actorId, $ipAddress);
        });
    }

    public function updateMembershipPeriod(int $membershipId, string $effectiveFrom, ?string $effectiveUntil, string $reason, int $actorId, ?string $ipAddress): void
    {
        $this->authorize($actorId, 'config.business_groups.members.end');
        $from = $this->parseDate($effectiveFrom);
        $until = $effectiveUntil === null || trim($effectiveUntil) === '' ? null : $this->parseDate($effectiveUntil);
        $reason = $this->requireReason($reason);
        if ($until !== null && $until->lt($from)) {
            throw new DomainException(__('auth.errors.business_group_date_order_invalid'));
        }

        $this->membershipTransaction(function () use ($membershipId, $from, $until, $reason, $actorId, $ipAddress): void {
            $membership = BusinessGroupMembership::query()->lockForUpdate()->findOrFail($membershipId);
            $groupId = $membership->business_group_id;
            $userId = $membership->user_id;
            $this->authorize($actorId, 'config.business_groups.members.end', $groupId, $userId);
            $oldFrom = $membership->effective_from->toDateString();
            $oldUntil = $membership->effective_until?->toDateString();
            $newFrom = $from->toDateString();
            $newUntil = $until?->toDateString();
            $today = $this->clock->now()->toDateString();
            $yesterday = $this->shiftDay($today, -1);
            if ($oldFrom === $newFrom && $oldUntil === $newUntil) {
                return;
            }
            if ($this->requiresHistoryAuthority($oldFrom, $oldUntil, $newFrom, $newUntil, $today, $yesterday)
                && ! app(AccessContextResolver::class)->forUserId($actorId)->isSuperAdmin()) {
                throw new DomainException(__('auth.errors.business_group_history_requires_super_admin'));
            }
            foreach ($this->changedHistoricalIntervals($oldFrom, $oldUntil, $newFrom, $newUntil, $today) as [$changedFrom, $changedUntil]) {
                if (app(BusinessGroupOrderHistoryReader::class)->hasAttributedOrders($groupId, $changedFrom, $changedUntil)) {
                    throw new DomainException(__('auth.errors.business_group_history_locked'));
                }
            }
            if (($oldFrom <= $today && ($oldUntil === null || $oldUntil >= $today) && $newFrom !== $oldFrom)
                || ($oldFrom > $today && $newFrom < $today)) {
                throw new DomainException(__('auth.errors.business_group_start_locked'));
            }
            $this->assertUserPeriodAvailable($userId, $newFrom, $newUntil, $membershipId);
            foreach ($membership->positions()->lockForUpdate()->get() as $position) {
                $positionFrom = $position->effective_from->toDateString();
                $positionUntil = $position->effective_until?->toDateString();
                $positionFrom = $positionFrom === $oldFrom ? $newFrom : max($positionFrom, $newFrom);
                if ($positionUntil === $oldUntil) {
                    $positionUntil = $newUntil;
                } elseif ($newUntil !== null) {
                    $positionUntil = min($positionUntil ?? $newUntil, $newUntil);
                }
                if ($positionUntil !== null && $positionUntil < $positionFrom) {
                    throw new DomainException(__('auth.errors.business_group_position_period'));
                }
                if ($position->getAttribute('role_key') === 'bd_manager') {
                    $this->assertBdPeriodAvailable($groupId, $positionFrom, $positionUntil, $membershipId);
                }
                $position->update(['effective_from' => $positionFrom, 'effective_until' => $positionUntil]);
            }
            $membership->update(['effective_from' => $newFrom, 'effective_until' => $newUntil]);
            app(AccessContextResolver::class)->recordScopeChange([$groupId], [$userId]);
            $this->audit->record(__('auth.audit.business_group_member_period_changed'), [
                'before' => ['effective_from' => $oldFrom, 'effective_until' => $oldUntil],
                'after' => ['effective_from' => $newFrom, 'effective_until' => $newUntil],
                'reason' => $reason,
            ], $actorId, $membership, 'auth-business-groups', 'member_period_changed', $ipAddress);
        });
    }

    public function cancelMembership(int $membershipId, string $reason, int $actorId, ?string $ipAddress): void
    {
        $this->authorize($actorId, 'config.business_groups.members.end');
        $reason = $this->requireReason($reason);
        DB::transaction(function () use ($membershipId, $reason, $actorId, $ipAddress): void {
            $membership = BusinessGroupMembership::query()->lockForUpdate()->findOrFail($membershipId);
            $this->authorize($actorId, 'config.business_groups.members.end', $membership->business_group_id, $membership->user_id);
            if ($membership->effective_from->toDateString() < $this->clock->now()->toDateString()) {
                throw new DomainException(__('auth.errors.business_group_cancel_only_future'));
            }
            $this->cancelRecord($membership, $reason, $actorId, $ipAddress);
            app(AccessContextResolver::class)->recordScopeChange([$membership->business_group_id], [$membership->user_id]);
        });
    }

    public function transferMember(int $membershipId, int $targetGroupId, string $effectiveFrom, string $reason, int $actorId, ?string $ipAddress): void
    {
        $this->authorize($actorId, 'config.business_groups.members.end');
        $from = $this->parseDate($effectiveFrom);
        $reason = $this->requireReason($reason);
        $this->membershipTransaction(function () use ($membershipId, $targetGroupId, $from, $reason, $actorId, $ipAddress): void {
            $sourceGroup = BusinessGroupMembership::query()->findOrFail($membershipId)->business_group_id;
            $groups = BusinessGroup::query()->whereKey([$sourceGroup, $targetGroupId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $membership = BusinessGroupMembership::query()->lockForUpdate()->findOrFail($membershipId);
            $this->authorize($actorId, 'config.business_groups.members.end', $sourceGroup, $membership->user_id);
            $this->authorize($actorId, 'config.business_groups.members.assign', $targetGroupId, $membership->user_id);
            $today = $this->clock->now()->startOfDay();
            if ($targetGroupId === $sourceGroup || ! ($groups->get($targetGroupId)->is_active ?? false)
                || ! $this->covers($membership->effective_from, $membership->effective_until, $today)
                || ! $this->covers($membership->effective_from, $membership->effective_until, $from) || $from->lt($today)) {
                throw new DomainException(__('auth.errors.business_group_transfer_invalid'));
            }
            $until = $membership->effective_until?->toDateString();
            $this->assertUserPeriodAvailable($membership->user_id, $from->toDateString(), $until, $membershipId);
            $positions = $membership->positions()->where(fn ($q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', $from->toDateString()))->lockForUpdate()->get();
            foreach ($positions as $position) {
                if ($position->getAttribute('role_key') === 'bd_manager') {
                    $this->assertBdPeriodAvailable($targetGroupId, max($from->toDateString(), $position->effective_from->toDateString()), $position->effective_until?->toDateString());
                }
            }
            if ($membership->effective_from->isSameDay($from)) {
                $this->cancelRecord($membership, $reason, $actorId, $ipAddress);
            } else {
                $this->truncateMembership($membership, $from, $reason, $actorId);
            }
            $target = BusinessGroupMembership::query()->create([
                'business_group_id' => $targetGroupId, 'user_id' => $membership->user_id, 'effective_from' => $from->toDateString(),
                'effective_until' => $until, 'assigned_by' => $actorId, 'reason' => $reason,
            ]);
            foreach ($positions as $position) {
                $target->positions()->create([
                    'business_group_id' => $targetGroupId, 'role_key' => $position->getAttribute('role_key'),
                    'effective_from' => max($from->toDateString(), $position->effective_from->toDateString()),
                    'effective_until' => $position->effective_until, 'assigned_by' => $actorId, 'reason' => $reason,
                ]);
            }
            app(AccessContextResolver::class)->recordScopeChange([$sourceGroup, $targetGroupId], [$membership->user_id]);
            $this->audit->record(__('auth.audit.business_group_member_transferred'), [
                'source_membership_id' => $membershipId, 'source_group_id' => $sourceGroup, 'target_group_id' => $targetGroupId,
                'effective_from' => $from->toDateString(), 'reason' => $reason,
            ], $actorId, $target, 'auth-business-groups', 'member_transferred', $ipAddress);
        });
    }

    private function requireReason(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new DomainException(__('auth.errors.business_group_reason_required'));
        }

        return $reason;
    }

    /** @return array{cancelled_at: CarbonImmutable, cancelled_by: int, cancellation_reason: string} */
    private function cancellation(string $reason, int $actorId): array
    {
        return ['cancelled_at' => $this->clock->realNow(), 'cancelled_by' => $actorId, 'cancellation_reason' => $reason];
    }

    private function cancelRecord(BusinessGroupMembership $membership, string $reason, int $actorId, ?string $ipAddress): void
    {
        $changes = $this->cancellation($reason, $actorId);
        $membership->positions()->update($changes);
        $membership->update($changes);
        $this->audit->record(__('auth.audit.business_group_member_cancelled'), ['reason' => $reason], $actorId,
            $membership, 'auth-business-groups', 'member_cancelled', $ipAddress);
    }

    private function truncateMembership(BusinessGroupMembership $membership, CarbonImmutable $firstExcludedDay, string $reason, int $actorId): void
    {
        $day = $firstExcludedDay->toDateString();
        $until = $firstExcludedDay->subDay()->toDateString();
        $membership->positions()->whereDate('effective_from', '>=', $day)->update($this->cancellation($reason, $actorId));
        $membership->positions()->where(fn ($q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', $day))
            ->update(['effective_until' => $until]);
        $membership->update(['effective_until' => $until]);
    }

    /** @param callable(): void $callback */
    private function membershipTransaction(callable $callback): void
    {
        try {
            DB::transaction(static function () use ($callback): void {
                $callback();
            }, 3);
        } catch (QueryException $exception) {
            if ($exception->getCode() === '23P01') {
                throw new DomainException(str_contains($exception->getMessage(), 'membership_roles_bd_exclude')
                    ? __('auth.errors.business_group_bd_overlap') : __('auth.errors.business_group_user_overlap'), previous: $exception);
            }
            throw $exception;
        }
    }

    private function assertUserPeriodAvailable(int $userId, string $from, ?string $until, ?int $except = null): void
    {
        $record = BusinessGroupMembership::query()->where('user_id', $userId)
            ->when($except !== null, fn ($q) => $q->whereKeyNot($except))
            ->when($until !== null, fn ($q) => $q->whereDate('effective_from', '<=', $until))
            ->where(fn ($q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', $from))
            ->with(['user', 'businessGroup', 'positions'])->orderBy('effective_from')->first();
        if ($record !== null) {
            throw new DomainException(trim(__('auth.errors.business_group_user_overlap').' '.$this->conflictDetails($record, $record->effective_from, $record->effective_until, $record->positions->pluck('role_key')->all())));
        }
    }

    private function assertBdPeriodAvailable(int $groupId, string $from, ?string $until, ?int $except = null): void
    {
        $position = BusinessGroupMembershipRole::query()->where('business_group_id', $groupId)->where('role_key', 'bd_manager')
            ->when($except !== null, fn ($q) => $q->where('membership_id', '<>', $except))
            ->when($until !== null, fn ($q) => $q->whereDate('effective_from', '<=', $until))
            ->where(fn ($q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', $from))->orderBy('effective_from')->first();
        if ($position !== null) {
            $membership = BusinessGroupMembership::query()->with(['user', 'businessGroup'])->findOrFail($position->getAttribute('membership_id'));
            throw new DomainException(__('auth.errors.business_group_bd_overlap').' '.$this->conflictDetails($membership, $position->effective_from, $position->effective_until, ['bd_manager']));
        }
    }

    /** @param list<string> $roles */
    private function conflictDetails(BusinessGroupMembership $record, CarbonInterface $from, ?CarbonInterface $until, array $roles): string
    {
        $visible = $this->visibleGroupIds();
        if ($visible !== null && ! in_array($record->business_group_id, $visible, true)) {
            return '';
        }

        return __('auth.errors.business_group_conflict_detail', [
            'user' => $record->user?->name, 'group' => $record->businessGroup?->name,
            'roles' => implode(' / ', array_map(fn (string $key): string => __('config.user_management.roles.'.$key), $roles)),
            'from' => $from->toDateString(), 'until' => $until?->toDateString() ?? '—',
            'next' => $until?->copy()->addDay()->toDateString() ?? '—',
        ]);
    }

    /** @return list<int>|null */
    private function visibleGroupIds(): ?array
    {
        $context = app(AccessContextResolver::class)->current();
        if ($context->isSuperAdmin() || $context->role === 'operations_director') {
            return null;
        }
        if ($context->allows('config.business_groups.view')) {
            return app(PermissionChecker::class)->managedGroupIds();
        }
        if ($context->allows('offline.team.view')) {
            return $context->hasScope('offline.team.view', 'organization_read') ? null : $context->businessGroupIds;
        }

        return [];
    }

    private function authorize(int $actorId, string $permission, ?int $businessGroupId = null, ?int $targetUserId = null): void
    {
        app(PermissionChecker::class)->authorizeManagement($permission, $actorId, $businessGroupId, $targetUserId);
    }

    private function parseDate(string $value): CarbonImmutable
    {
        $value = trim($value);
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value);
        } catch (\Throwable) {
            $date = false;
        }
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new DomainException(__('auth.errors.business_group_date_invalid'));
        }

        return $date;
    }

    private function covers(CarbonInterface $from, ?CarbonInterface $until, CarbonInterface $date): bool
    {
        return $from->lte($date) && ($until === null || $until->gte($date));
    }

    private function shiftDay(string $date, int $days): string
    {
        return $this->parseDate($date)->addDays($days)->toDateString();
    }

    /**
     * Historical correction touches dates that already belong to the past: an ended record,
     * a backdated start, or an end date earlier than yesterday. Truncating a still-active
     * membership to yesterday stays a routine operation for authorised administrators.
     */
    private function requiresHistoryAuthority(
        string $oldFrom,
        ?string $oldUntil,
        string $newFrom,
        ?string $newUntil,
        string $today,
        string $yesterday,
    ): bool {
        $routineTruncation = ($oldUntil === null || $oldUntil >= $today)
            && $newFrom === $oldFrom
            && $newUntil === $yesterday;
        if ($routineTruncation) {
            return false;
        }

        return ($oldUntil !== null && $oldUntil < $today)
            || ($newFrom < $oldFrom && $oldFrom <= $today)
            || ($newUntil !== null && $newUntil < $yesterday);
    }

    /**
     * Dates whose attribution actually changes between the old and the new period, clipped to
     * dates that are already history (today or earlier). Only these sub-intervals may block an
     * edit; an order that falls outside the changed dates never locks the change.
     *
     * @return list<array{string, string}>
     */
    private function changedHistoricalIntervals(
        string $oldFrom,
        ?string $oldUntil,
        string $newFrom,
        ?string $newUntil,
        string $today,
    ): array {
        $ranges = [];
        if ($oldFrom !== $newFrom) {
            $ranges[] = $oldFrom < $newFrom
                ? [$oldFrom, $this->shiftDay($newFrom, -1)]
                : [$newFrom, $this->shiftDay($oldFrom, -1)];
        }
        if ($newUntil !== $oldUntil) {
            if ($newUntil !== null && ($oldUntil === null || $oldUntil > $newUntil)) {
                $ranges[] = [$this->shiftDay($newUntil, 1), $oldUntil];
            } elseif ($oldUntil !== null) {
                $ranges[] = [$this->shiftDay($oldUntil, 1), $newUntil];
            }
        }

        $clipped = [];
        foreach ($ranges as [$from, $until]) {
            if ($from > $today) {
                continue;
            }
            $end = $until === null || $until > $today ? $today : $until;
            if ($end >= $from) {
                $clipped[] = [$from, $end];
            }
        }

        return $clipped;
    }
}
