<?php

namespace App\Modules\Auth\Application\Services;

use App\Infrastructure\Time\BusinessClock;
use App\Models\User;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Contracts\BusinessGroupManagementGateway;
use App\Modules\Auth\Application\Contracts\PermissionChecker;
use App\Modules\Auth\Infrastructure\Models\BusinessGroup;
use App\Modules\Auth\Infrastructure\Models\BusinessGroupMembership;
use App\Modules\Auth\Infrastructure\Models\BusinessGroupMembershipRole;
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

    /** @return array<int, array<string, mixed>> */
    public function memberships(?string $onDate = null): array
    {
        $date = $this->parseDate($onDate ?? $this->clock->now()->toDateString());

        return BusinessGroupMembership::query()
            ->when($this->visibleGroupIds() !== null, fn ($q) => $q->whereIn('business_group_id', $this->visibleGroupIds()))
            ->with(['businessGroup', 'user', 'positions'])
            ->orderByDesc('effective_from')
            ->orderBy('id')
            ->get()
            ->map(function (BusinessGroupMembership $membership) use ($date): array {
                return [
                    'id' => (int) $membership->id,
                    'business_group_id' => (int) $membership->business_group_id,
                    'group_code' => (string) ($membership->businessGroup->code ?? ''),
                    'group_name' => (string) ($membership->businessGroup->name ?? ''),
                    'user_id' => (int) $membership->user_id,
                    'user_name' => (string) ($membership->user->name ?? ''),
                    'member_role' => $membership->positions->first()?->getAttribute('role_key') ?? '',
                    'roles' => $membership->positions->filter(fn ($p): bool => $this->covers($p->effective_from, $p->effective_until, $date))->pluck('role_key')->all(),
                    'effective_from' => $membership->effective_from->format('Y-m-d'),
                    'effective_until' => $membership->effective_until?->format('Y-m-d'),
                    'reason' => (string) $membership->reason,
                    'is_current' => $this->covers($membership->effective_from, $membership->effective_until, $date),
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
            ->whereNull('system_role')->whereExists(fn ($roles) => $roles->selectRaw('1')->from('user_business_roles')->whereColumn('user_id', 'users.id'))
            ->whereNotExists(function ($query) use ($date): void {
                $query->selectRaw('1')
                    ->from('business_group_memberships')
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
            ->whereNull('system_role')->whereExists(fn ($roles) => $roles->selectRaw('1')->from('user_business_roles')->whereColumn('user_id', 'users.id'))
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
        DB::transaction(function () use ($businessGroupId, $newBdUserId, $from, $reason, $actorId, $ipAddress): void {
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

    public function deactivate(int $businessGroupId, string $reason, int $actorId, ?string $ipAddress): void
    {
        $this->authorize($actorId, 'config.business_groups.deactivate', $businessGroupId);
        $reason = trim($reason);
        if ($reason === '') {
            throw new DomainException(__('auth.errors.business_group_reason_required'));
        }

        DB::transaction(function () use ($businessGroupId, $reason, $actorId, $ipAddress): void {
            $group = BusinessGroup::query()->lockForUpdate()->findOrFail($businessGroupId);
            if (! $group->is_active) {
                throw new DomainException(__('auth.errors.business_group_inactive'));
            }
            $effectiveUntil = $this->clock->now()->toDateString();
            $activeMemberships = BusinessGroupMembership::query()
                ->where('business_group_id', $group->id)
                ->whereDate('effective_from', '<=', $effectiveUntil)
                ->where(function ($query) use ($effectiveUntil): void {
                    $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', $effectiveUntil);
                })
                ->lockForUpdate()
                ->get();
            foreach ($activeMemberships as $membership) {
                $this->endPositions($membership, $effectiveUntil);
                $membership->update(['effective_until' => $effectiveUntil]);
            }
            $group->update(['is_active' => false]);
            app(AccessContextResolver::class)->recordScopeChange([$businessGroupId]);
            $this->audit->record(
                description: __('auth.audit.business_group_deactivated'),
                properties: [
                    'business_group_id' => $group->id,
                    'reason' => $reason,
                    'effective_until' => $effectiveUntil,
                    'ended_membership_count' => $activeMemberships->count(),
                ],
                causerId: $actorId,
                subject: $group,
                logName: 'auth-business-groups',
                event: 'deactivated',
                ipAddress: $ipAddress,
            );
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
                if (! $group->is_active || $user->system_role !== null || $user->businessRoleKeys() === []
                    || in_array('direct_customer_manager', $user->businessRoleKeys(), true)) {
                    throw new DomainException(__('auth.errors.business_group_member_role_invalid'));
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
        $until = $this->parseDate($effectiveUntil);
        $reason = trim($reason);
        if ($reason === '') {
            throw new DomainException(__('auth.errors.business_group_reason_required'));
        }

        DB::transaction(function () use ($membershipId, $until, $reason, $actorId, $ipAddress): void {
            $membership = BusinessGroupMembership::query()->lockForUpdate()->findOrFail($membershipId);
            $this->authorize($actorId, 'config.business_groups.members.end', (int) $membership->business_group_id, (int) $membership->user_id);
            if ($until->lt($membership->effective_from)) {
                throw new DomainException(__('auth.errors.business_group_date_order_invalid'));
            }
            $this->endPositions($membership, $until->toDateString());
            $membership->update(['effective_until' => $until->toDateString()]);
            app(AccessContextResolver::class)->recordScopeChange([(int) $membership->business_group_id]);
            $this->audit->record(
                description: __('auth.audit.business_group_member_ended'),
                properties: ['membership_id' => $membership->id, 'effective_until' => $until->toDateString(), 'reason' => $reason],
                causerId: $actorId,
                subject: $membership,
                logName: 'auth-business-groups',
                event: 'member_ended',
                ipAddress: $ipAddress,
            );
        });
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

    private function endPositions(BusinessGroupMembership $membership, string $until): void
    {
        if ($membership->positions()->whereDate('effective_from', '>', $until)->exists()) {
            throw new DomainException('End future positions before ending membership.');
        }
        $membership->positions()->where(fn ($q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>', $until))
            ->update(['effective_until' => $until]);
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
}
