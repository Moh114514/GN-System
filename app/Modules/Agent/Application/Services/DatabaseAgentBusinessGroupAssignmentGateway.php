<?php

namespace App\Modules\Agent\Application\Services;

use App\Infrastructure\Time\BusinessClock;
use App\Modules\Agent\Application\Contracts\AgentBusinessGroupAssignmentGateway;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentBusinessGroupAssignment;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Contracts\BusinessGroupReferenceReader;
use App\Modules\Auth\Application\Contracts\PermissionChecker;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final readonly class DatabaseAgentBusinessGroupAssignmentGateway implements AgentBusinessGroupAssignmentGateway
{
    public function __construct(
        private BusinessGroupReferenceReader $groups,
        private AuditRecorder $audit,
        private BusinessClock $clock,
    ) {}

    /** @return array<int, array{id: int, code: string, name: string, status: string}> */
    public function agents(): array
    {
        $groupIds = app(PermissionChecker::class)->managedGroupIds();

        return Agent::query()
            ->when($groupIds !== null, fn ($q) => $q->whereIn('id', AgentBusinessGroupAssignment::query()->whereIn('business_group_id', $groupIds)->select('agent_id')))
            ->orderByDesc('cooperation_status')
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'cooperation_status'])
            ->map(fn (Agent $agent): array => [
                'id' => (int) $agent->id,
                'code' => (string) $agent->code,
                'name' => (string) $agent->name,
                'status' => (string) $agent->cooperation_status,
            ])
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    public function assignments(): array
    {
        $groups = collect($this->groups->businessGroups())->keyBy('id');
        $date = $this->clock->now()->startOfDay();

        return AgentBusinessGroupAssignment::query()
            ->withoutGlobalScope('not_cancelled')
            ->whereIn('business_group_id', array_keys($groups->all()))
            ->with('agent')
            ->orderByDesc('effective_from')
            ->orderBy('id')
            ->get()
            ->map(fn (AgentBusinessGroupAssignment $assignment): array => [
                'id' => (int) $assignment->id,
                'agent_id' => (int) $assignment->agent_id,
                'agent_code' => (string) ($assignment->agent->code ?? ''),
                'agent_name' => (string) ($assignment->agent->name ?? ''),
                'business_group_id' => (int) $assignment->business_group_id,
                'group_code' => (string) ($groups[(int) $assignment->business_group_id]['code'] ?? ''),
                'group_name' => (string) ($groups[(int) $assignment->business_group_id]['name'] ?? ''),
                'effective_from' => $assignment->effective_from->format('Y-m-d'),
                'effective_until' => $assignment->effective_until?->format('Y-m-d'),
                'reason' => (string) $assignment->reason,
                'cancelled_at' => $assignment->getAttribute('cancelled_at'),
                'cancellation_reason' => $assignment->getAttribute('cancellation_reason'),
                'is_future' => $assignment->getAttribute('cancelled_at') === null && $assignment->effective_from->gt($date),
                'is_current' => $assignment->getAttribute('cancelled_at') === null && $assignment->effective_from->lte($date)
                    && ($assignment->effective_until === null || $assignment->effective_until->gte($date)),
            ])
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    public function unassignedAgents(?string $onDate = null): array
    {
        $date = $this->parseDate($onDate ?? $this->clock->now()->toDateString())->toDateString();

        $groupIds = app(PermissionChecker::class)->managedGroupIds();

        return Agent::query()
            ->when($groupIds !== null, fn ($q) => $q->whereIn('id', AgentBusinessGroupAssignment::query()->whereIn('business_group_id', $groupIds)->select('agent_id')))
            ->where('cooperation_status', 'active')
            ->whereNotExists(function ($query) use ($date): void {
                $query->selectRaw('1')
                    ->from('agent_business_group_assignments')
                    ->whereNull('agent_business_group_assignments.cancelled_at')
                    ->whereColumn('agent_business_group_assignments.agent_id', 'agents.id')
                    ->whereDate('effective_from', '<=', $date)
                    ->where(function ($range) use ($date): void {
                        $range->whereNull('effective_until')->orWhereDate('effective_until', '>=', $date);
                    });
            })
            ->orderBy('name')
            ->get(['id', 'code', 'name'])
            ->map(fn (Agent $agent): array => [
                'id' => (int) $agent->id,
                'code' => (string) $agent->code,
                'name' => (string) $agent->name,
            ])
            ->all();
    }

    public function assignmentDiagnostics(string $date, array $inactiveGroupIds): array
    {
        if (! app()->runningInConsole() || Auth::check()) {
            throw new AuthorizationException('Assignment diagnostics require an unattended console.');
        }

        $counts = DB::selectOne(<<<'SQL'
            SELECT count(*) FILTER (WHERE effective_from > ?) AS future,
                   count(*) FILTER (WHERE ends_on < effective_from) AS invalid,
                   count(*) FILTER (WHERE ends_on >= effective_from AND effective_from <= previous_end) AS overlapping,
                   count(*) FILTER (WHERE ends_on >= ? AND business_group_id IN (SELECT unnest(?::bigint[]))) AS inactive_group
            FROM (
                SELECT business_group_id, effective_from, coalesce(effective_until, 'infinity'::date) AS ends_on,
                       max(coalesce(effective_until, 'infinity'::date)) OVER (
                           PARTITION BY agent_id ORDER BY effective_from, id
                           ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING
                       ) AS previous_end
                FROM agent_business_group_assignments
                WHERE cancelled_at IS NULL
            ) AS assignments
            SQL, [$date, $date, '{'.implode(',', $inactiveGroupIds).'}']);

        return [
            'future' => (int) $counts->future,
            'invalid' => (int) $counts->invalid,
            'overlapping' => (int) $counts->overlapping,
            'inactive_group' => (int) $counts->inactive_group,
        ];
    }

    public function assign(
        int $agentId,
        int $businessGroupId,
        string $effectiveFrom,
        ?string $effectiveUntil,
        string $reason,
        int $actorId,
        ?string $ipAddress,
    ): void {
        app(PermissionChecker::class)->authorizeManagement('config.business_groups.agents.assign', $actorId, $businessGroupId);
        $from = $this->parseDate($effectiveFrom);
        $until = $effectiveUntil === null || trim($effectiveUntil) === '' ? null : $this->parseDate($effectiveUntil);
        $reason = trim($reason);
        if ($until !== null && $until->lt($from)) {
            throw new DomainException(__('agents.validation.business_group_date_order_invalid'));
        }
        if ($reason === '') {
            throw new DomainException(__('agents.validation.business_group_reason_required'));
        }

        try {
            DB::transaction(function () use ($agentId, $businessGroupId, $from, $until, $reason, $actorId, $ipAddress): void {
                if (! $this->groups->lockActiveForAssignment($businessGroupId)) {
                    throw new DomainException(__('agents.validation.business_group_inactive'));
                }
                $agent = Agent::query()->lockForUpdate()->findOrFail($agentId);
                $overlap = AgentBusinessGroupAssignment::query()
                    ->where('agent_id', $agent->id)
                    ->whereDate('effective_from', '<=', $until?->toDateString() ?? '9999-12-31')
                    ->where(function ($query) use ($from): void {
                        $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', $from->toDateString());
                    })
                    ->lockForUpdate()
                    ->exists();
                if ($overlap) {
                    throw new DomainException(__('agents.validation.business_group_assignment_overlap'));
                }

                $assignment = AgentBusinessGroupAssignment::query()->create([
                    'agent_id' => $agent->id,
                    'business_group_id' => $businessGroupId,
                    'effective_from' => $from->toDateString(),
                    'effective_until' => $until?->toDateString(),
                    'assigned_by' => $actorId,
                    'reason' => $reason,
                ]);
                app(AccessContextResolver::class)->recordScopeChange([$businessGroupId]);
                $this->audit->record(
                    description: __('agents.audit.business_group_assignment_created'),
                    properties: [
                        'agent_id' => $agent->id,
                        'business_group_id' => $businessGroupId,
                        'effective_from' => $from->toDateString(),
                        'effective_until' => $until?->toDateString(),
                        'reason' => $reason,
                    ],
                    causerId: $actorId,
                    subject: $assignment,
                    logName: 'agent-business-groups',
                    event: 'assigned',
                    ipAddress: $ipAddress,
                );
            });
        } catch (QueryException $exception) {
            if ($exception->getCode() === '23P01'
                && str_contains($exception->getMessage(), 'agent_business_group_assignments_overlap_exclude')) {
                throw new DomainException(__('agents.validation.business_group_assignment_overlap'), previous: $exception);
            }

            throw $exception;
        }
    }

    public function assignmentsEndingOnOrAfter(int $businessGroupId, string $date): array
    {
        return AgentBusinessGroupAssignment::query()->where('business_group_id', $businessGroupId)
            ->where(fn ($q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', $date))
            ->with('agent')->orderBy('effective_from')->orderBy('id')->get()
            ->map(fn (AgentBusinessGroupAssignment $assignment): array => [
                'id' => $assignment->id,
                'agent_name' => (string) $assignment->agent?->name,
                'effective_from' => $assignment->effective_from->toDateString(),
                'effective_until' => $assignment->effective_until?->toDateString(),
            ])->all();
    }

    public function cancelAssignment(int $assignmentId, string $reason, int $actorId, ?string $ipAddress): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new DomainException(__('agents.validation.business_group_reason_required'));
        }
        DB::transaction(function () use ($assignmentId, $reason, $actorId, $ipAddress): void {
            $assignment = AgentBusinessGroupAssignment::query()->lockForUpdate()->findOrFail($assignmentId);
            app(PermissionChecker::class)->authorizeManagement('config.business_groups.agents.end', $actorId, $assignment->business_group_id);
            if ($assignment->effective_from->toDateString() < $this->clock->now()->toDateString()) {
                throw new DomainException(__('auth.errors.business_group_cancel_only_future'));
            }
            $assignment->update(['cancelled_at' => $this->clock->realNow(), 'cancelled_by' => $actorId, 'cancellation_reason' => $reason]);
            app(AccessContextResolver::class)->recordScopeChange([$assignment->business_group_id]);
            $this->audit->record(__('auth.audit.business_group_agent_cancelled'), ['reason' => $reason], $actorId,
                $assignment, 'agent-business-groups', 'cancelled', $ipAddress);
        });
    }

    public function endAssignment(int $assignmentId, string $effectiveUntil, string $reason, int $actorId, ?string $ipAddress): void
    {
        $until = $this->parseDate($effectiveUntil);
        $reason = trim($reason);
        if ($reason === '') {
            throw new DomainException(__('agents.validation.business_group_reason_required'));
        }

        try {
            DB::transaction(function () use ($assignmentId, $until, $reason, $actorId, $ipAddress): void {
                $assignment = AgentBusinessGroupAssignment::query()->lockForUpdate()->findOrFail($assignmentId);
                app(PermissionChecker::class)->authorizeManagement('config.business_groups.agents.end', $actorId, (int) $assignment->business_group_id);
                if ($until->lt($assignment->effective_from)) {
                    throw new DomainException(__('agents.validation.business_group_date_order_invalid'));
                }
                $today = $this->clock->now()->toDateString();
                $yesterday = $this->clock->now()->subDay()->toDateString();
                $oldUntil = $assignment->effective_until?->toDateString();
                $newUntil = $until->toDateString();
                $routineTruncation = ($oldUntil === null || $oldUntil >= $today) && $newUntil === $yesterday;
                $historical = ($oldUntil !== null && $oldUntil < $today) || $newUntil < $yesterday;
                if (! $routineTruncation && $historical
                    && ! app(AccessContextResolver::class)->forUserId($actorId)->isSuperAdmin()) {
                    throw new DomainException(__('auth.errors.business_group_history_requires_super_admin'));
                }
                $assignment->update(['effective_until' => $newUntil]);
                app(AccessContextResolver::class)->recordScopeChange([(int) $assignment->business_group_id]);
                $this->audit->record(
                    description: __('agents.audit.business_group_assignment_ended'),
                    properties: ['assignment_id' => $assignment->id, 'effective_until' => $newUntil, 'reason' => $reason],
                    causerId: $actorId,
                    subject: $assignment,
                    logName: 'agent-business-groups',
                    event: 'ended',
                    ipAddress: $ipAddress,
                );
            });
        } catch (QueryException $exception) {
            if ($exception->getCode() === '23P01'
                && str_contains($exception->getMessage(), 'agent_business_group_assignments_overlap_exclude')) {
                throw new DomainException(__('agents.validation.business_group_assignment_overlap'), previous: $exception);
            }

            throw $exception;
        }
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
            throw new DomainException(__('agents.validation.business_group_date_invalid'));
        }

        return $date;
    }
}
