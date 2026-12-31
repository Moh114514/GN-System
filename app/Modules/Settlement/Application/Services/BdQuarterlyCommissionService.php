<?php

namespace App\Modules\Settlement\Application\Services;

use App\Modules\Agent\Application\Contracts\AgentReferenceReader;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Contracts\InternalUserReferenceReader;
use App\Modules\Order\Application\Contracts\BdCommissionOrderReader;
use App\Modules\Settlement\Application\Contracts\BdCommissionCorrectionGateway;
use App\Modules\Settlement\Application\Data\BdCommissionOrderData;
use App\Modules\Settlement\Infrastructure\Models\BdCommissionAdjustment;
use App\Modules\Settlement\Infrastructure\Models\BdCommissionRule;
use App\Modules\Settlement\Infrastructure\Models\BdQuarterlyCommission;
use App\Modules\Settlement\Infrastructure\Models\BdQuarterlyCommissionItem;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final readonly class BdQuarterlyCommissionService implements BdCommissionCorrectionGateway
{
    public function __construct(
        private BdCommissionOrderReader $orders,
        private AccessContextResolver $access,
        private InternalUserReferenceReader $users,
        private AuditRecorder $audit,
        private AgentReferenceReader $agents,
    ) {}

    /** @return array{start: CarbonImmutable, end: CarbonImmutable} */
    public function quarter(CarbonImmutable $date): array
    {
        $start = $date->startOfQuarter()->startOfDay();

        return ['start' => $start, 'end' => $start->addMonths(3)->subDay()->startOfDay()];
    }

    /** @return array<string, mixed> */
    public function preview(CarbonImmutable $quarterStart): array
    {
        $this->access->current()->authorize('bd_commissions.preview');
        $period = $this->period($quarterStart);
        $groupIds = $this->viewerGroupScope();

        if ($period?->status === 'confirmed') {
            $stored = $this->storedCalculation($period, $groupIds);
            $carried = $this->carriedAdjustmentsForPeriod($period, $groupIds);

            return [
                ...$stored,
                'period_id' => (int) $period->id,
                'period_status' => 'confirmed',
                'stored_item_count' => $stored['item_count'],
                'stored_basis_krw' => $stored['basis_krw'],
                'stored_commission_krw' => $stored['total_commission_krw'],
                'has_drift' => false,
                'commission_delta_krw' => 0,
                'added_order_ids' => [],
                'removed_order_ids' => [],
                'changed_order_ids' => [],
                'unresolved_deltas' => [],
                'carried_commission_krw' => $carried['total_krw'],
                'carried_adjustments' => $carried['rows'],
            ];
        }

        $live = $this->calculate($quarterStart, $period);
        if ($period === null) {
            return [
                ...$live,
                'period_id' => null,
                'period_status' => null,
                'stored_item_count' => null,
                'stored_basis_krw' => null,
                'stored_commission_krw' => null,
                'has_drift' => false,
                'commission_delta_krw' => 0,
                'added_order_ids' => [],
                'removed_order_ids' => [],
                'changed_order_ids' => [],
                'unresolved_deltas' => [],
                'carried_commission_krw' => 0,
                'carried_adjustments' => [],
            ];
        }

        $drift = $this->driftSummary($period, $live, $groupIds);

        return [
            ...$live,
            'period_id' => (int) $period->id,
            'period_status' => (string) $period->status,
            'stored_item_count' => $drift['stored_item_count'],
            'stored_basis_krw' => $drift['stored_basis_krw'],
            'stored_commission_krw' => $drift['stored_commission_krw'],
            'has_drift' => $drift['has_drift'],
            'commission_delta_krw' => $drift['commission_delta_krw'],
            'added_order_ids' => $drift['added_order_ids'],
            'removed_order_ids' => $drift['removed_order_ids'],
            'changed_order_ids' => $drift['changed_order_ids'],
            'unresolved_deltas' => $drift['unresolved_deltas'],
            'carried_commission_krw' => $drift['carried_commission_krw'],
            'carried_adjustments' => $drift['carried_adjustments'],
        ];
    }

    /**
     * @return array{
     *   has_drift: bool,
     *   stored_item_count: int,
     *   live_item_count: int,
     *   stored_basis_krw: int,
     *   live_basis_krw: int,
     *   stored_commission_krw: int,
     *   live_commission_krw: int,
     *   commission_delta_krw: int,
     *   added_order_ids: list<int>,
     *   removed_order_ids: list<int>,
     *   changed_order_ids: list<int>,
     *   unresolved_deltas: list<array{order_id: int, bd_user_id: int|null, business_group_id: int|null, amount_krw: int}>,
     *   carried_commission_krw: int,
     *   carried_adjustments: list<array{id: int, source_order_id: int|null, bd_user_id: int|null, business_group_id: int|null, bd_name: string, amount_krw: int, target_period_id: int, target_quarter_start: string, target_quarter_end: string, reason: string, created_at: string}>
     * }
     */
    public function driftForPeriod(BdQuarterlyCommission $period): array
    {
        $freshPeriod = BdQuarterlyCommission::query()->findOrFail($period->id);
        $groupIds = $this->viewerGroupScope();

        if ($freshPeriod->status === 'confirmed') {
            $stored = $this->storedCalculation($freshPeriod, $groupIds);
            $carried = $this->carriedAdjustmentsForPeriod($freshPeriod, $groupIds);

            return [
                'has_drift' => false,
                'stored_item_count' => $stored['item_count'],
                'live_item_count' => $stored['item_count'],
                'stored_basis_krw' => $stored['basis_krw'],
                'live_basis_krw' => $stored['basis_krw'],
                'stored_commission_krw' => $stored['total_commission_krw'],
                'live_commission_krw' => $stored['total_commission_krw'],
                'commission_delta_krw' => 0,
                'added_order_ids' => [],
                'removed_order_ids' => [],
                'changed_order_ids' => [],
                'unresolved_deltas' => [],
                'carried_commission_krw' => $carried['total_krw'],
                'carried_adjustments' => $carried['rows'],
            ];
        }

        $live = $this->calculate(CarbonImmutable::parse($freshPeriod->quarter_start), $freshPeriod);

        return $this->driftSummary($freshPeriod, $live, $groupIds);
    }

    /** @return array{target_period_id: int, created_count: int, total_delta_krw: int} */
    public function carryReviewedDriftToNextQuarter(
        int $periodId,
        string $reason,
        int $actorId,
        ?string $ipAddress,
    ): array {
        abort_unless($this->access->current()->isSuperAdmin(), 403);
        $this->access->current()->authorize('bd_commissions.adjust');
        $reason = trim($reason);
        if ($reason === '') {
            throw new DomainException(__('settlements.bd_commission.errors.adjustment_reason_required'));
        }

        return DB::transaction(function () use ($periodId, $reason, $actorId, $ipAddress): array {
            $period = BdQuarterlyCommission::query()->lockForUpdate()->findOrFail($periodId);
            if ($period->status !== 'reviewed') {
                throw new DomainException(__('settlements.bd_commission.errors.carry_drift_status_invalid'));
            }

            $drift = $this->driftForPeriod($period);
            $deltas = $drift['unresolved_deltas'];
            if ($deltas === []) {
                if ($drift['carried_adjustments'] !== []) {
                    return [
                        'target_period_id' => $drift['carried_adjustments'][0]['target_period_id'],
                        'created_count' => 0,
                        'total_delta_krw' => 0,
                    ];
                }

                throw new DomainException(__('settlements.bd_commission.errors.no_drift_to_carry'));
            }

            $targetStart = CarbonImmutable::parse($period->quarter_start)->addMonths(3)->startOfQuarter();
            $target = $this->draftPeriod($targetStart);
            foreach ($deltas as $entry) {
                $target->adjustments()->create([
                    'bd_user_id' => $entry['bd_user_id'],
                    'business_group_id' => $entry['business_group_id'],
                    'amount_krw' => $entry['amount_krw'],
                    'currency' => 'KRW',
                    'source' => 'reviewed_drift_carry',
                    'source_order_id' => $entry['order_id'],
                    'source_quarterly_commission_id' => $period->id,
                    'reason' => $reason,
                    'created_by' => $actorId,
                ]);
            }
            $this->refreshTotals($target);

            $totalDelta = array_sum(array_column($deltas, 'amount_krw'));
            $this->audit->record(
                description: __('settlements.bd_commission.audit.reviewed_drift_carried'),
                properties: [
                    'source_period_id' => (int) $period->id,
                    'target_period_id' => (int) $target->id,
                    'reason' => $reason,
                    'created_count' => count($deltas),
                    'total_delta_krw' => $totalDelta,
                    'deltas' => $deltas,
                ],
                causerId: $actorId,
                subject: $target,
                logName: 'bd-commission',
                event: 'reviewed_drift_carried',
                ipAddress: $ipAddress,
            );

            return [
                'target_period_id' => (int) $target->id,
                'created_count' => count($deltas),
                'total_delta_krw' => $totalDelta,
            ];
        });
    }

    public function saveRule(
        string $baseType,
        string $currency,
        int $rateBps,
        CarbonImmutable $effectiveFrom,
        string $reason,
        int $actorId,
        ?string $ipAddress,
    ): BdCommissionRule {
        $this->access->current()->authorize('config.bd_commission_rules.manage');
        if ($baseType !== 'order_amount_krw' || strtoupper($currency) !== 'KRW') {
            throw new DomainException(__('settlements.bd_commission.errors.rule_basis_unsupported'));
        }
        if ($rateBps < 0 || $rateBps > 10000) {
            throw new DomainException(__('settlements.errors.rate_out_of_range'));
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw new DomainException(__('settlements.bd_commission.errors.rule_reason_required'));
        }
        if (BdCommissionRule::query()->whereDate('effective_from', $effectiveFrom->toDateString())->exists()) {
            throw new DomainException(__('settlements.bd_commission.errors.rule_version_exists'));
        }

        $rule = BdCommissionRule::query()->create([
            'base_type' => $baseType,
            'currency' => 'KRW',
            'rate_bps' => $rateBps,
            'effective_from' => $effectiveFrom->toDateString(),
            'created_by' => $actorId,
            'reason' => $reason,
            'metadata' => ['formula' => 'order_amount_krw * rate_bps / 10000, half_up'],
        ]);
        $this->audit->record(
            description: __('settlements.bd_commission.audit.rule_created'),
            properties: $rule->only(['base_type', 'currency', 'rate_bps', 'effective_from', 'reason']),
            causerId: $actorId,
            subject: $rule,
            logName: 'bd-commission',
            event: 'rule_created',
            ipAddress: $ipAddress,
        );

        return $rule;
    }

    /** @return Collection<int, BdCommissionRule> */
    public function rules(): Collection
    {
        $this->access->current()->authorize('config.bd_commission_rules.manage');

        return BdCommissionRule::query()->orderByDesc('effective_from')->orderByDesc('id')->get();
    }

    /** @return list<array{id: int, name: string}> */
    public function eligibleBdUsers(): array
    {
        $this->access->current()->authorize('config.bd_commission_rules.manage');

        return $this->users->eligibleUsers();
    }

    public function generate(CarbonImmutable $quarterStart, int $actorId, ?string $ipAddress): BdQuarterlyCommission
    {
        abort_unless($this->access->current()->isSuperAdmin(), 403);
        $this->access->current()->authorize('bd_commissions.generate');

        return DB::transaction(function () use ($quarterStart, $actorId, $ipAddress): BdQuarterlyCommission {
            $period = $this->period($quarterStart, true);
            if ($period !== null && in_array($period->status, ['reviewed', 'confirmed'], true)) {
                throw new DomainException(__('settlements.bd_commission.errors.period_locked'));
            }
            $calculation = $this->calculate($quarterStart, $period);
            $bounds = $this->quarter($quarterStart);
            $period ??= BdQuarterlyCommission::query()->create([
                'quarter_start' => $bounds['start']->toDateString(),
                'quarter_end' => $bounds['end']->toDateString(),
                'status' => 'draft',
                'currency' => 'KRW',
            ]);
            $period->items()->delete();
            foreach ($calculation['items'] as $item) {
                BdQuarterlyCommissionItem::query()->create([
                    'quarterly_commission_id' => $period->id,
                    ...$item,
                ]);
            }
            $period->forceFill([
                'status' => 'generated',
                'currency' => 'KRW',
                'total_basis_krw' => $calculation['basis_krw'],
                'total_adjustment_krw' => $calculation['adjustment_krw'],
                'total_commission_krw' => $calculation['total_commission_krw'],
                'rule_snapshot' => $calculation['rule_snapshots'],
                'generated_by' => $actorId,
                'generated_at' => now(),
            ])->save();
            $this->audit->record(
                description: __('settlements.bd_commission.audit.generated'),
                properties: [
                    'quarter_start' => $period->quarter_start->format('Y-m-d'),
                    'quarter_end' => $period->quarter_end->format('Y-m-d'),
                    'item_count' => count($calculation['items']),
                    'total_commission_krw' => $calculation['total_commission_krw'],
                ],
                causerId: $actorId,
                subject: $period,
                logName: 'bd-commission',
                event: 'generated',
                ipAddress: $ipAddress,
            );

            return $period->fresh();
        });
    }

    public function review(int $periodId, int $actorId, ?string $ipAddress): void
    {
        abort_unless($this->access->current()->isSuperAdmin(), 403);
        $this->access->current()->authorize('bd_commissions.approve');
        DB::transaction(function () use ($periodId, $actorId, $ipAddress): void {
            $period = BdQuarterlyCommission::query()->lockForUpdate()->findOrFail($periodId);
            if ($period->status !== 'generated') {
                throw new DomainException(__('settlements.bd_commission.errors.review_status_invalid'));
            }
            $drift = $this->driftForPeriod($period);
            if ($drift['has_drift']) {
                throw new DomainException(__('settlements.bd_commission.errors.stale_snapshot_regenerate_required', [
                    'stored' => number_format($drift['stored_commission_krw']),
                    'current' => number_format($drift['live_commission_krw']),
                ]));
            }
            $period->update(['status' => 'reviewed', 'reviewed_by' => $actorId, 'reviewed_at' => now()]);
            $this->recordLifecycleAudit($period, 'reviewed', $actorId, $ipAddress, __('settlements.bd_commission.audit.reviewed'));
        });
    }

    public function confirm(int $periodId, int $actorId, ?string $ipAddress): void
    {
        abort_unless($this->access->current()->isSuperAdmin(), 403);
        $this->access->current()->authorize('bd_commissions.confirm');
        DB::transaction(function () use ($periodId, $actorId, $ipAddress): void {
            $period = BdQuarterlyCommission::query()->lockForUpdate()->findOrFail($periodId);
            if ($period->status !== 'reviewed') {
                throw new DomainException(__('settlements.bd_commission.errors.confirm_status_invalid'));
            }
            $drift = $this->driftForPeriod($period);
            if ($drift['has_drift']) {
                throw new DomainException(__('settlements.bd_commission.errors.stale_snapshot_confirm_blocked', [
                    'stored' => number_format($drift['stored_commission_krw']),
                    'current' => number_format($drift['live_commission_krw']),
                ]));
            }
            $period->update(['status' => 'confirmed', 'confirmed_by' => $actorId, 'confirmed_at' => now()]);
            $this->recordLifecycleAudit($period, 'confirmed', $actorId, $ipAddress, __('settlements.bd_commission.audit.confirmed'));
        });
    }

    public function addAdjustment(
        int $periodId,
        ?int $bdUserId,
        int $amountKrw,
        string $reason,
        int $actorId,
        ?string $ipAddress,
    ): BdCommissionAdjustment {
        abort_unless($this->access->current()->isSuperAdmin(), 403);
        $this->access->current()->authorize('bd_commissions.adjust');
        $reason = trim($reason);
        if ($amountKrw === 0) {
            throw new DomainException(__('settlements.bd_commission.errors.adjustment_nonzero'));
        }
        if ($reason === '') {
            throw new DomainException(__('settlements.bd_commission.errors.adjustment_reason_required'));
        }
        $period = BdQuarterlyCommission::query()->lockForUpdate()->findOrFail($periodId);
        if (in_array((string) $period->status, ['reviewed', 'confirmed'], true)) {
            throw new DomainException(__('settlements.bd_commission.errors.period_locked'));
        }
        if ($bdUserId !== null && ! $this->users->isEligible($bdUserId)) {
            throw new DomainException(__('settlements.bd_commission.errors.bd_invalid'));
        }
        $adjustment = $period->adjustments()->create([
            'bd_user_id' => $bdUserId,
            'amount_krw' => $amountKrw,
            'currency' => 'KRW',
            'source' => 'manual',
            'reason' => $reason,
            'created_by' => $actorId,
        ]);
        $this->refreshTotals($period);
        $this->audit->record(
            description: __('settlements.bd_commission.audit.adjusted'),
            properties: ['amount_krw' => $amountKrw, 'bd_user_id' => $bdUserId, 'reason' => $reason],
            causerId: $actorId,
            subject: $adjustment,
            logName: 'bd-commission',
            event: 'adjusted',
            ipAddress: $ipAddress,
        );

        return $adjustment;
    }

    /** @return Collection<int, BdQuarterlyCommission> */
    public function visiblePeriods(): Collection
    {
        $this->assertReadAccess();
        $context = $this->access->current();
        $organizationRead = $context->isSuperAdmin() || $context->hasScope('bd_commissions.view', 'organization_read');
        $groupIds = $context->hasScope('bd_commissions.view', 'group') ? $context->businessGroupIds : [];

        $periods = BdQuarterlyCommission::query()
            ->when(! $organizationRead, function ($query) use ($groupIds): void {
                $query->where(function ($periodScope) use ($groupIds): void {
                    if ($groupIds === []) {
                        $periodScope->whereRaw('1 = 0');

                        return;
                    }
                    $periodScope->whereHas('items', function ($items) use ($groupIds): void {
                        $items->where(function ($scope) use ($groupIds): void {
                            foreach ($groupIds as $groupId) {
                                $scope->orWhereJsonContains('attribution_snapshot->business_group->business_group_id', $groupId);
                            }
                        });
                    })->orWhereHas('adjustments', function ($adjustments) use ($groupIds): void {
                        $this->applyGroupAdjustmentScope($adjustments, $groupIds);
                    });
                });
            })
            ->withCount(['items', 'adjustments'])
            ->orderByDesc('quarter_start')
            ->get();

        if (! $organizationRead) {
            $periods->each(function (BdQuarterlyCommission $period) use ($groupIds): void {
                $this->scopePeriodGroupTotals($period, $groupIds);
            });
        }

        return $periods;
    }

    /**
     * @return array{
     *     period: BdQuarterlyCommission,
     *     items: list<array{order_id: int, bd_user_id: int|null, bd_name: string, occurred_on: string, business_group_id: int|null, business_group_name: string, agent_name: string, basis_krw: int, rate_bps: int, commission_krw: int}>,
     *     adjustments: list<array{bd_user_id: int|null, business_group_id: int|null, bd_name: string, amount_krw: int, source: string, reason: string}>
     * }
     */
    public function visibleDetail(int $periodId, ?int $bdUserId = null): array
    {
        $this->assertReadAccess();
        $period = BdQuarterlyCommission::query()->with(['items', 'adjustments'])->findOrFail($periodId);
        $context = $this->access->current();
        $organizationRead = $context->isSuperAdmin() || $context->hasScope('bd_commissions.view', 'organization_read');
        $groupIds = $context->hasScope('bd_commissions.view', 'group') ? $context->businessGroupIds : [];
        $targetBdUserId = $bdUserId;
        if (! $organizationRead) {
            abort_unless($groupIds !== [], 403);
            $items = $period->items->filter(fn (BdQuarterlyCommissionItem $item): bool => in_array(
                (int) data_get($item->attribution_snapshot, 'business_group.business_group_id', 0),
                $groupIds,
                true,
            ))->values();
            if ($targetBdUserId !== null) {
                $items = $items->where('bd_user_id', $targetBdUserId)->values();
            }
            $adjustments = $period->adjustments->filter(fn (BdCommissionAdjustment $adjustment): bool => $adjustment->business_group_id !== null
                && in_array((int) $adjustment->business_group_id, $groupIds, true))
                ->when($targetBdUserId !== null, fn (Collection $rows): Collection => $rows->where('bd_user_id', $targetBdUserId))
                ->values();
            $period->setRelation('items', $items);
            $period->setRelation('adjustments', $adjustments);
            abort_if($items->isEmpty() && $adjustments->isEmpty(), 403);
            if ($targetBdUserId === null) {
                $this->scopePeriodGroupTotals($period, $groupIds);
            }
        }
        if ($targetBdUserId !== null) {
            $period->setRelation('items', $period->items->where('bd_user_id', $targetBdUserId)->values());
            $period->setRelation('adjustments', $period->adjustments->where('bd_user_id', $targetBdUserId)->values());
            abort_if($period->items->isEmpty() && $period->adjustments->isEmpty(), 403);
            if ($organizationRead) {
                $this->scopePeriodTotals($period, $targetBdUserId);
            } else {
                $this->scopeLoadedPeriodTotals($period);
            }
        }
        $names = collect($this->users->eligibleUsers())->keyBy('id');
        $agentIds = $period->items
            ->map(fn (BdQuarterlyCommissionItem $item): mixed => data_get($item->attribution_snapshot, 'business_group.agent_id'))
            ->filter(fn (mixed $id): bool => is_numeric($id) && (int) $id > 0)
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
        $agentReferences = $agentIds === [] ? [] : $this->agents->agentsByIds($agentIds);

        return [
            'period' => $period,
            'items' => $period->items->map(fn (BdQuarterlyCommissionItem $item): array => [
                'order_id' => (int) $item->order_id,
                'bd_user_id' => $item->bd_user_id === null ? null : (int) $item->bd_user_id,
                'bd_name' => $names->get((int) $item->bd_user_id)['name']
                    ?? data_get($item->attribution_snapshot, 'business_group.bd_manager.user_name', __('settlements.bd_commission.unknown_bd')),
                'occurred_on' => $item->occurred_on->format('Y-m-d'),
                'business_group_id' => $groupId = data_get($item->attribution_snapshot, 'business_group.business_group_id'),
                'business_group_name' => (string) (data_get($item->attribution_snapshot, 'business_group.business_group_name')
                    ?: ($groupId === null ? __('settlements.bd_commission.unknown_group') : __('settlements.bd_commission.business_group_id', ['id' => $groupId]))),
                'agent_name' => (string) (data_get($item->attribution_snapshot, 'agent.name')
                    ?: ($agentReferences[(int) data_get($item->attribution_snapshot, 'business_group.agent_id')]['name']
                        ?? (data_get($item->attribution_snapshot, 'business_group.agent_id') !== null
                            ? __('settlements.bd_commission.agent_id', ['id' => data_get($item->attribution_snapshot, 'business_group.agent_id')])
                            : __('settlements.bd_commission.unknown_agent')))),
                'basis_krw' => (int) $item->basis_krw,
                'rate_bps' => (int) $item->rate_bps,
                'commission_krw' => (int) $item->commission_krw,
            ])->all(),
            'adjustments' => $period->adjustments->map(fn (BdCommissionAdjustment $adjustment): array => [
                'bd_user_id' => $adjustment->bd_user_id === null ? null : (int) $adjustment->bd_user_id,
                'business_group_id' => $adjustment->business_group_id === null ? null : (int) $adjustment->business_group_id,
                'bd_name' => $names->get((int) $adjustment->bd_user_id)['name'] ?? __('settlements.bd_commission.unknown_bd'),
                'amount_krw' => (int) $adjustment->amount_krw,
                'source' => (string) $adjustment->source,
                'reason' => (string) $adjustment->reason,
            ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function exportDetail(int $periodId, int $bdUserId): array
    {
        $this->access->current()->authorize('bd_commissions.export');

        return $this->visibleDetail($periodId, $bdUserId);
    }

    public function onOrderCorrected(
        BdCommissionOrderData $before,
        ?BdCommissionOrderData $after,
        int $actorId,
        ?string $ipAddress,
    ): void {
        DB::transaction(function () use ($before, $after, $actorId, $ipAddress): void {
            // Fail closed whenever this order already has any BD adjustment. A
            // second automatic reversal would reverse the original confirmed
            // item twice; manual follow-up is required instead.
            $this->assertNoOrderAdjustment($before->orderId);

            $initialItems = BdQuarterlyCommissionItem::query()
                ->where('order_id', $before->orderId)
                ->orderBy('id')
                ->get();
            if ($initialItems->isEmpty()) {
                return;
            }

            // Lock every quarter that currently holds this order's items in a
            // deterministic order, then re-read items and period statuses under
            // the locks. This serializes concurrent corrections for the same
            // order and prevents acting on a stale reviewed/confirmed snapshot.
            $periodIds = $initialItems
                ->pluck('quarterly_commission_id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->unique()
                ->sort()
                ->values()
                ->all();
            $lockedPeriods = BdQuarterlyCommission::query()
                ->whereIn('id', $periodIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy(static fn (BdQuarterlyCommission $period): int => (int) $period->id);

            $items = BdQuarterlyCommissionItem::query()
                ->where('order_id', $before->orderId)
                ->orderBy('id')
                ->get()
                ->filter(static fn (BdQuarterlyCommissionItem $item): bool => $lockedPeriods->has((int) $item->quarterly_commission_id))
                ->values();
            $confirmedItems = $items
                ->filter(static fn (BdQuarterlyCommissionItem $item): bool => $lockedPeriods->get((int) $item->quarterly_commission_id)?->status === 'confirmed')
                ->values();
            if ($confirmedItems->isEmpty()) {
                // Draft/generated sources are recalculated on generation; a
                // reviewed-only source must not be written by an order correction.
                return;
            }
            $hasReviewedSource = $items->contains(
                static fn (BdQuarterlyCommissionItem $item): bool => $lockedPeriods->get((int) $item->quarterly_commission_id)?->status === 'reviewed',
            );
            if ($confirmedItems->count() > 1 || $hasReviewedSource) {
                throw new DomainException(__('settlements.bd_commission.errors.correction_source_ambiguous'));
            }

            /** @var BdQuarterlyCommissionItem $item */
            $item = $confirmedItems->first();
            /** @var BdQuarterlyCommission $sourcePeriod */
            $sourcePeriod = $lockedPeriods->get((int) $item->quarterly_commission_id);
            if ($sourcePeriod->status !== 'confirmed') {
                return;
            }

            // Re-check after locking the source quarter so a concurrent first
            // correction that committed while we waited is observed.
            $this->assertNoOrderAdjustment($before->orderId);

            $sourceStart = CarbonImmutable::parse($sourcePeriod->quarter_start);
            $targetStart = $sourceStart->addMonths(3)->startOfQuarter();
            $target = $this->draftPeriod($targetStart);

            // A second barrier after the target lock: only one automatic
            // correction may ever be attached to an order.
            $this->assertNoOrderAdjustment($before->orderId);

            $new = $after === null ? null : $this->contribution($after);
            $sameQuarter = $after !== null
                && $after->occurredOn->startOfQuarter()->isSameDay($sourceStart->startOfQuarter());

            $originalGroupId = $item->business_group_id !== null
                ? (int) $item->business_group_id
                : $this->attribution($item->attribution_snapshot)['business_group_id'];
            $this->createCorrectionAdjustment(
                target: $target,
                bdUserId: $this->snapshotBdId($item->attribution_snapshot),
                businessGroupId: $originalGroupId,
                amountKrw: -((int) $item->commission_krw),
                sourcePeriod: $sourcePeriod,
                orderId: (int) $item->order_id,
                reason: __('settlements.bd_commission.correction_reason'),
                actorId: $actorId,
            );
            if ($sameQuarter && $new !== null) {
                $this->createCorrectionAdjustment(
                    target: $target,
                    bdUserId: $new['bd_user_id'],
                    businessGroupId: $new['business_group_id'],
                    amountKrw: $new['commission_krw'],
                    sourcePeriod: $sourcePeriod,
                    orderId: (int) $item->order_id,
                    reason: __('settlements.bd_commission.correction_reason'),
                    actorId: $actorId,
                );
            }
            $this->refreshTotals($target);
            $this->audit->record(
                description: __('settlements.bd_commission.audit.corrected'),
                properties: [
                    'source_period_id' => $sourcePeriod->id,
                    'target_period_id' => $target->id,
                    'order_id' => $item->order_id,
                    'new_commission_krw' => $new['commission_krw'] ?? null,
                ],
                causerId: $actorId,
                subject: $target,
                logName: 'bd-commission',
                event: 'order_correction',
                ipAddress: $ipAddress,
            );
        });
    }

    /** @return array<string, mixed> */
    private function calculate(CarbonImmutable $quarterStart, ?BdQuarterlyCommission $period): array
    {
        $bounds = $this->quarter($quarterStart);
        $items = [];
        $seen = [];
        $basis = 0;
        $commission = 0;
        $ruleSnapshots = [];
        foreach ($this->orders->completedBetween($bounds['start'], $bounds['end']) as $order) {
            if (isset($seen[$order->orderId])) {
                continue;
            }
            $seen[$order->orderId] = true;
            $attribution = $this->attribution($order->attributionSnapshot);
            if ($attribution['bd_user_id'] === null) {
                throw new DomainException(__('settlements.bd_commission.errors.attribution_missing', ['order_id' => $order->orderId]));
            }
            $rule = $this->ruleFor($order->occurredOn);
            if ($rule === null) {
                throw new DomainException(__('settlements.bd_commission.errors.rule_missing', ['date' => $order->occurredOn->toDateString()]));
            }
            $amount = $this->calculateAmount($order->amountKrw, (int) $rule->rate_bps);
            $ruleSnapshot = [
                'id' => (int) $rule->id,
                'base_type' => (string) $rule->base_type,
                'currency' => 'KRW',
                'rate_bps' => (int) $rule->rate_bps,
                'effective_from' => $rule->effective_from->format('Y-m-d'),
                'formula' => 'order_amount_krw * rate_bps / 10000, half_up',
            ];
            $ruleSnapshots[(int) $rule->id] = $ruleSnapshot;
            $items[] = [
                'order_id' => $order->orderId,
                'bd_user_id' => $attribution['bd_user_id'],
                'business_group_id' => $attribution['business_group_id'],
                'occurred_on' => $order->occurredOn->toDateString(),
                'basis_krw' => $order->amountKrw,
                'rate_bps' => (int) $rule->rate_bps,
                'commission_krw' => $amount,
                'currency' => 'KRW',
                'attribution_snapshot' => $order->attributionSnapshot ?? [],
                'rule_snapshot' => $ruleSnapshot,
            ];
            $basis += $order->amountKrw;
            $commission += $amount;
        }
        $adjustment = $this->adjustmentTotal($period);

        return [
            'period_start' => $bounds['start']->toDateString(),
            'period_end' => $bounds['end']->toDateString(),
            'basis_krw' => $basis,
            'commission_krw' => $commission,
            'adjustment_krw' => $adjustment,
            'total_commission_krw' => $commission + $adjustment,
            'item_count' => count($items),
            'items' => $items,
            'rule_snapshots' => array_values($ruleSnapshots),
        ];
    }

    /**
     * @param  array<string, mixed>  $live
     * @param  list<int>|null  $groupIds
     * @return array{
     *   has_drift: bool,
     *   stored_item_count: int,
     *   live_item_count: int,
     *   stored_basis_krw: int,
     *   live_basis_krw: int,
     *   stored_commission_krw: int,
     *   live_commission_krw: int,
     *   commission_delta_krw: int,
     *   added_order_ids: list<int>,
     *   removed_order_ids: list<int>,
     *   changed_order_ids: list<int>,
     *   unresolved_deltas: list<array{order_id: int, bd_user_id: int|null, business_group_id: int|null, amount_krw: int}>,
     *   carried_commission_krw: int,
     *   carried_adjustments: list<array{id: int, source_order_id: int|null, bd_user_id: int|null, business_group_id: int|null, bd_name: string, amount_krw: int, target_period_id: int, target_quarter_start: string, target_quarter_end: string, reason: string, created_at: string}>
     * }
     */
    private function driftSummary(BdQuarterlyCommission $period, array $live, ?array $groupIds = null): array
    {
        $scopedItems = $this->scopedStoredItems($period, $groupIds);
        $scopedAdjustments = $this->scopedStoredAdjustments($period, $groupIds);

        $storedByOrder = [];
        foreach ($scopedItems->sortBy('order_id') as $item) {
            $storedByOrder[(int) $item->order_id] = [
                'bd_user_id' => $item->bd_user_id === null ? null : (int) $item->bd_user_id,
                'business_group_id' => $item->business_group_id === null ? null : (int) $item->business_group_id,
                'occurred_on' => $item->occurred_on->format('Y-m-d'),
                'basis_krw' => (int) $item->basis_krw,
                'rate_bps' => (int) $item->rate_bps,
                'commission_krw' => (int) $item->commission_krw,
            ];
        }

        $liveByOrder = [];
        foreach ($live['items'] as $item) {
            $liveByOrder[(int) $item['order_id']] = [
                'bd_user_id' => $item['bd_user_id'] === null ? null : (int) $item['bd_user_id'],
                'business_group_id' => $item['business_group_id'] === null ? null : (int) $item['business_group_id'],
                'occurred_on' => (string) $item['occurred_on'],
                'basis_krw' => (int) $item['basis_krw'],
                'rate_bps' => (int) $item['rate_bps'],
                'commission_krw' => (int) $item['commission_krw'],
            ];
        }

        $addedOrderIds = array_values(array_diff(array_keys($liveByOrder), array_keys($storedByOrder)));
        $removedOrderIds = array_values(array_diff(array_keys($storedByOrder), array_keys($liveByOrder)));
        $changedOrderIds = [];
        foreach (array_intersect(array_keys($storedByOrder), array_keys($liveByOrder)) as $orderId) {
            if ($storedByOrder[$orderId] !== $liveByOrder[$orderId]) {
                $changedOrderIds[] = (int) $orderId;
            }
        }
        sort($addedOrderIds);
        sort($removedOrderIds);
        sort($changedOrderIds);

        $carried = $this->carriedAdjustmentsForPeriod($period, $groupIds);
        $carriedByOrderAndTuple = [];
        $tupleMetaByOrder = [];
        $carriedOrderIds = [];
        foreach ($carried['rows'] as $row) {
            if ($row['source_order_id'] === null) {
                continue;
            }
            $orderId = (int) $row['source_order_id'];
            $bdId = $row['bd_user_id'];
            $groupId = $row['business_group_id'];
            $tupleKey = ($bdId === null ? 'none' : (string) $bdId).'|'.($groupId === null ? 'none' : (string) $groupId);
            $carriedOrderIds[] = $orderId;
            $carriedByOrderAndTuple[$orderId][$tupleKey] = ($carriedByOrderAndTuple[$orderId][$tupleKey] ?? 0) + (int) $row['amount_krw'];
            $tupleMetaByOrder[$orderId][$tupleKey] = ['bd_user_id' => $bdId, 'business_group_id' => $groupId];
        }

        $allOrderIds = array_values(array_unique([
            ...array_map('intval', array_keys($storedByOrder)),
            ...array_map('intval', array_keys($liveByOrder)),
            ...$carriedOrderIds,
        ]));
        sort($allOrderIds);

        $unresolvedDeltas = [];
        foreach ($allOrderIds as $orderId) {
            $storedMap = [];
            if (isset($storedByOrder[$orderId])) {
                $bdId = $storedByOrder[$orderId]['bd_user_id'];
                $groupId = $storedByOrder[$orderId]['business_group_id'];
                $tupleKey = ($bdId === null ? 'none' : (string) $bdId).'|'.($groupId === null ? 'none' : (string) $groupId);
                $storedMap[$tupleKey] = $storedByOrder[$orderId]['commission_krw'];
                $tupleMetaByOrder[$orderId][$tupleKey] = ['bd_user_id' => $bdId, 'business_group_id' => $groupId];
            }
            $liveMap = [];
            if (isset($liveByOrder[$orderId])) {
                $bdId = $liveByOrder[$orderId]['bd_user_id'];
                $groupId = $liveByOrder[$orderId]['business_group_id'];
                $tupleKey = ($bdId === null ? 'none' : (string) $bdId).'|'.($groupId === null ? 'none' : (string) $groupId);
                $liveMap[$tupleKey] = $liveByOrder[$orderId]['commission_krw'];
                $tupleMetaByOrder[$orderId][$tupleKey] = ['bd_user_id' => $bdId, 'business_group_id' => $groupId];
            }
            $carriedMap = $carriedByOrderAndTuple[$orderId] ?? [];

            $tupleKeys = array_values(array_unique([...array_keys($storedMap), ...array_keys($liveMap), ...array_keys($carriedMap)]));
            sort($tupleKeys);
            foreach ($tupleKeys as $tupleKey) {
                $delta = ($liveMap[$tupleKey] ?? 0) - (($storedMap[$tupleKey] ?? 0) + ($carriedMap[$tupleKey] ?? 0));
                if ($delta !== 0) {
                    $meta = $tupleMetaByOrder[$orderId][$tupleKey];
                    $unresolvedDeltas[] = [
                        'order_id' => $orderId,
                        'bd_user_id' => $meta['bd_user_id'],
                        'business_group_id' => $meta['business_group_id'],
                        'amount_krw' => $delta,
                    ];
                }
            }
        }

        $storedBasis = (int) $scopedItems->sum('basis_krw');
        $liveBasis = (int) $live['basis_krw'];
        $storedCommission = (int) $scopedItems->sum('commission_krw') + (int) $scopedAdjustments->sum('amount_krw');
        $liveCommission = (int) $live['total_commission_krw'];
        if ((string) $period->status === 'reviewed') {
            $hasDrift = $unresolvedDeltas !== [];
            $commissionDelta = array_sum(array_column($unresolvedDeltas, 'amount_krw'));
        } else {
            $hasDrift = $addedOrderIds !== []
                || $removedOrderIds !== []
                || $changedOrderIds !== []
                || $storedBasis !== $liveBasis
                || $storedCommission !== $liveCommission;
            $commissionDelta = $liveCommission - $storedCommission;
        }

        return [
            'has_drift' => $hasDrift,
            'stored_item_count' => count($storedByOrder),
            'live_item_count' => count($liveByOrder),
            'stored_basis_krw' => $storedBasis,
            'live_basis_krw' => $liveBasis,
            'stored_commission_krw' => $storedCommission,
            'live_commission_krw' => $liveCommission,
            'commission_delta_krw' => $commissionDelta,
            'added_order_ids' => array_map('intval', $addedOrderIds),
            'removed_order_ids' => array_map('intval', $removedOrderIds),
            'changed_order_ids' => $changedOrderIds,
            'unresolved_deltas' => $unresolvedDeltas,
            'carried_commission_krw' => $carried['total_krw'],
            'carried_adjustments' => $carried['rows'],
        ];
    }

    /**
     * @param  list<int>|null  $groupIds
     * @return array<string, mixed>
     */
    private function storedCalculation(BdQuarterlyCommission $period, ?array $groupIds): array
    {
        $scopedItems = $this->scopedStoredItems($period, $groupIds);
        $scopedAdjustments = $this->scopedStoredAdjustments($period, $groupIds);
        $basis = (int) $scopedItems->sum('basis_krw');
        $commission = (int) $scopedItems->sum('commission_krw');
        $adjustment = (int) $scopedAdjustments->sum('amount_krw');

        return [
            'period_start' => $period->quarter_start->format('Y-m-d'),
            'period_end' => $period->quarter_end->format('Y-m-d'),
            'basis_krw' => $basis,
            'commission_krw' => $commission,
            'adjustment_krw' => $adjustment,
            'total_commission_krw' => $commission + $adjustment,
            'item_count' => $scopedItems->count(),
            'items' => $scopedItems->map(fn (BdQuarterlyCommissionItem $item): array => [
                'order_id' => (int) $item->order_id,
                'bd_user_id' => $item->bd_user_id === null ? null : (int) $item->bd_user_id,
                'occurred_on' => $item->occurred_on->format('Y-m-d'),
                'business_group_id' => $item->business_group_id === null ? null : (int) $item->business_group_id,
                'basis_krw' => (int) $item->basis_krw,
                'rate_bps' => (int) $item->rate_bps,
                'commission_krw' => (int) $item->commission_krw,
            ])->values()->all(),
            'rule_snapshots' => $period->rule_snapshot ?? [],
        ];
    }

    /** @return list<int>|null */
    private function viewerGroupScope(): ?array
    {
        $context = $this->access->current();
        if ($context->isSuperAdmin() || $context->hasScope('bd_commissions.view', 'organization_read')) {
            return null;
        }

        return $context->hasScope('bd_commissions.view', 'group') ? $context->businessGroupIds : [];
    }

    /**
     * @param  list<int>|null  $groupIds
     * @return Collection<int, BdQuarterlyCommissionItem>
     */
    private function scopedStoredItems(BdQuarterlyCommission $period, ?array $groupIds): Collection
    {
        return $period->items()
            ->when($groupIds !== null, function ($query) use ($groupIds): void {
                $query->where(function ($scope) use ($groupIds): void {
                    if ($groupIds === []) {
                        $scope->whereRaw('1 = 0');

                        return;
                    }
                    foreach ($groupIds as $groupId) {
                        $scope->orWhereJsonContains('attribution_snapshot->business_group->business_group_id', $groupId);
                    }
                });
            })
            ->orderBy('order_id')
            ->get();
    }

    /**
     * @param  list<int>|null  $groupIds
     * @return Collection<int, BdCommissionAdjustment>
     */
    private function scopedStoredAdjustments(BdQuarterlyCommission $period, ?array $groupIds): Collection
    {
        if ($groupIds === null) {
            return $period->adjustments()->orderBy('id')->get();
        }

        return $period->adjustments()
            ->where(function ($query) use ($groupIds): void {
                $this->applyGroupAdjustmentScope($query, $groupIds);
            })
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  Builder<covariant Model>  $query
     * @param  list<int>  $groupIds
     */
    private function applyGroupAdjustmentScope(Builder $query, array $groupIds): void
    {
        if ($groupIds === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereIn('business_group_id', $groupIds);
    }

    /**
     * @param  list<int>|null  $groupIds
     * @return array{total_krw: int, rows: list<array{id: int, source_order_id: int|null, bd_user_id: int|null, business_group_id: int|null, bd_name: string, amount_krw: int, target_period_id: int, target_quarter_start: string, target_quarter_end: string, reason: string, created_at: string}>}
     */
    private function carriedAdjustmentsForPeriod(BdQuarterlyCommission $period, ?array $groupIds): array
    {
        $query = BdCommissionAdjustment::query()
            ->with('quarterlyCommission')
            ->where('source_quarterly_commission_id', $period->id)
            ->where('source', 'reviewed_drift_carry')
            ->orderBy('id');

        if ($groupIds !== null) {
            $this->applyGroupAdjustmentScope($query, $groupIds);
        }

        $rows = $query->get();
        $names = collect($this->users->eligibleUsers())->keyBy('id');

        return [
            'total_krw' => (int) $rows->sum('amount_krw'),
            'rows' => $rows->map(fn (BdCommissionAdjustment $adjustment): array => [
                'id' => (int) $adjustment->id,
                'source_order_id' => $adjustment->source_order_id === null ? null : (int) $adjustment->source_order_id,
                'bd_user_id' => $adjustment->bd_user_id === null ? null : (int) $adjustment->bd_user_id,
                'business_group_id' => $adjustment->business_group_id === null ? null : (int) $adjustment->business_group_id,
                'bd_name' => $names->get((int) $adjustment->bd_user_id)['name'] ?? __('settlements.bd_commission.unknown_bd'),
                'amount_krw' => (int) $adjustment->amount_krw,
                'target_period_id' => (int) $adjustment->quarterly_commission_id,
                'target_quarter_start' => $adjustment->quarterlyCommission?->quarter_start?->format('Y-m-d') ?? '',
                'target_quarter_end' => $adjustment->quarterlyCommission?->quarter_end?->format('Y-m-d') ?? '',
                'reason' => (string) $adjustment->reason,
                'created_at' => $adjustment->created_at?->toDateTimeString() ?? '',
            ])->values()->all(),
        ];
    }

    private function period(CarbonImmutable $quarterStart, bool $lock = false): ?BdQuarterlyCommission
    {
        $bounds = $this->quarter($quarterStart);
        $query = BdQuarterlyCommission::query()
            ->whereDate('quarter_start', $bounds['start']->toDateString())
            ->whereDate('quarter_end', $bounds['end']->toDateString());

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    private function draftPeriod(CarbonImmutable $quarterStart): BdQuarterlyCommission
    {
        $candidateStart = $quarterStart->startOfQuarter();
        while (true) {
            $existing = $this->period($candidateStart, true);
            if ($existing === null) {
                $bounds = $this->quarter($candidateStart);

                return BdQuarterlyCommission::query()->create([
                    'quarter_start' => $bounds['start']->toDateString(),
                    'quarter_end' => $bounds['end']->toDateString(),
                    'status' => 'draft',
                    'currency' => 'KRW',
                ]);
            }
            if (! in_array((string) $existing->status, ['reviewed', 'confirmed'], true)) {
                return $existing;
            }

            $candidateStart = $candidateStart->addMonths(3)->startOfQuarter();
        }
    }

    private function assertNoOrderAdjustment(int $orderId): void
    {
        if (BdCommissionAdjustment::query()->where('source_order_id', $orderId)->exists()) {
            throw new DomainException(__('settlements.bd_commission.errors.order_already_adjusted'));
        }
    }

    /**
     * @param  array<string, mixed>|null  $snapshot
     * @return array{bd_user_id: int|null, business_group_id: int|null}
     */
    private function attribution(?array $snapshot): array
    {
        $group = is_array($snapshot['business_group'] ?? null) ? $snapshot['business_group'] : [];
        $bd = is_array($group['bd_manager'] ?? null) ? $group['bd_manager'] : [];

        return [
            'bd_user_id' => isset($bd['user_id']) && (int) $bd['user_id'] > 0 ? (int) $bd['user_id'] : null,
            'business_group_id' => isset($group['business_group_id']) && (int) $group['business_group_id'] > 0 ? (int) $group['business_group_id'] : null,
        ];
    }

    /** @param array<string, mixed> $snapshot */
    private function snapshotBdId(array $snapshot): ?int
    {
        return $this->attribution($snapshot)['bd_user_id'];
    }

    /** @return array{bd_user_id: int|null, business_group_id: int|null, commission_krw: int} */
    private function contribution(BdCommissionOrderData $order): array
    {
        if (! $order->active) {
            return ['bd_user_id' => null, 'business_group_id' => null, 'commission_krw' => 0];
        }
        $attribution = $this->attribution($order->attributionSnapshot);
        if ($attribution['bd_user_id'] === null) {
            throw new DomainException(__('settlements.bd_commission.errors.attribution_missing', ['order_id' => $order->orderId]));
        }
        $rule = $this->ruleFor($order->occurredOn);
        if ($rule === null) {
            throw new DomainException(__('settlements.bd_commission.errors.rule_missing', ['date' => $order->occurredOn->toDateString()]));
        }

        return [
            ...$attribution,
            'commission_krw' => $this->calculateAmount($order->amountKrw, (int) $rule->rate_bps),
        ];
    }

    private function ruleFor(CarbonImmutable $date): ?BdCommissionRule
    {
        return BdCommissionRule::query()
            ->whereDate('effective_from', '<=', $date->toDateString())
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();
    }

    private function calculateAmount(int $basis, int $rateBps): int
    {
        return BigDecimal::of($basis)
            ->multipliedBy($rateBps)
            ->dividedBy(10000, 0, RoundingMode::HalfUp)
            ->toInt();
    }

    private function createCorrectionAdjustment(
        BdQuarterlyCommission $target,
        ?int $bdUserId,
        ?int $businessGroupId,
        int $amountKrw,
        BdQuarterlyCommission $sourcePeriod,
        int $orderId,
        string $reason,
        int $actorId,
    ): void {
        if (in_array((string) $target->status, ['reviewed', 'confirmed'], true)) {
            throw new DomainException(__('settlements.bd_commission.errors.period_locked'));
        }
        if ((string) $sourcePeriod->status !== 'confirmed') {
            throw new DomainException(__('settlements.bd_commission.errors.period_locked'));
        }
        if ($amountKrw === 0) {
            return;
        }
        $target->adjustments()->create([
            'bd_user_id' => $bdUserId,
            'business_group_id' => $businessGroupId,
            'amount_krw' => $amountKrw,
            'currency' => 'KRW',
            'source' => 'order_correction',
            'source_order_id' => $orderId,
            'source_quarterly_commission_id' => $sourcePeriod->id,
            'reason' => $reason,
            'created_by' => $actorId,
        ]);
    }

    private function refreshTotals(BdQuarterlyCommission $period): void
    {
        $items = $period->items()->selectRaw('COALESCE(SUM(basis_krw), 0) AS basis, COALESCE(SUM(commission_krw), 0) AS commission')->first();
        $adjustment = (int) $period->adjustments()->sum('amount_krw');
        $period->update([
            'total_basis_krw' => (int) ($items->basis ?? 0),
            'total_adjustment_krw' => $adjustment,
            'total_commission_krw' => (int) ($items->commission ?? 0) + $adjustment,
        ]);
    }

    private function adjustmentTotal(?BdQuarterlyCommission $period): int
    {
        if ($period === null) {
            return 0;
        }

        return (int) $this->scopedStoredAdjustments($period, $this->viewerGroupScope())->sum('amount_krw');
    }

    /** @param list<int> $groupIds */
    private function scopePeriodGroupTotals(BdQuarterlyCommission $period, array $groupIds): void
    {
        $itemRows = $this->scopedStoredItems($period, $groupIds);
        $adjustmentRows = $this->scopedStoredAdjustments($period, $groupIds);
        $period->setRelation('items', $itemRows);
        $period->setRelation('adjustments', $adjustmentRows);
        $adjustmentTotal = (int) $adjustmentRows->sum('amount_krw');
        $period->forceFill([
            'items_count' => $itemRows->count(),
            'adjustments_count' => $adjustmentRows->count(),
            'total_basis_krw' => (int) $itemRows->sum('basis_krw'),
            'total_adjustment_krw' => $adjustmentTotal,
            'total_commission_krw' => (int) $itemRows->sum('commission_krw') + $adjustmentTotal,
        ]);
    }

    private function scopePeriodTotals(BdQuarterlyCommission $period, int $userId): void
    {
        $items = $period->items()->where('bd_user_id', $userId)
            ->selectRaw('COALESCE(SUM(basis_krw), 0) AS basis, COALESCE(SUM(commission_krw), 0) AS commission')
            ->first();
        $adjustment = (int) $period->adjustments()->where('bd_user_id', $userId)->sum('amount_krw');
        $period->forceFill([
            'items_count' => (int) $period->items()->where('bd_user_id', $userId)->count(),
            'adjustments_count' => (int) $period->adjustments()->where('bd_user_id', $userId)->count(),
            'total_basis_krw' => (int) ($items->basis ?? 0),
            'total_adjustment_krw' => $adjustment,
            'total_commission_krw' => (int) ($items->commission ?? 0) + $adjustment,
        ]);
    }

    private function scopeLoadedPeriodTotals(BdQuarterlyCommission $period): void
    {
        $items = $period->items;
        $adjustments = $period->adjustments;
        $period->forceFill([
            'items_count' => $items->count(),
            'adjustments_count' => $adjustments->count(),
            'total_basis_krw' => (int) $items->sum('basis_krw'),
            'total_adjustment_krw' => (int) $adjustments->sum('amount_krw'),
            'total_commission_krw' => (int) $items->sum('commission_krw') + (int) $adjustments->sum('amount_krw'),
        ]);
    }

    private function recordLifecycleAudit(BdQuarterlyCommission $period, string $event, int $actorId, ?string $ipAddress, string $description): void
    {
        $this->audit->record(
            description: $description,
            properties: ['period_id' => $period->id, 'status' => $event],
            causerId: $actorId,
            subject: $period,
            logName: 'bd-commission',
            event: $event,
            ipAddress: $ipAddress,
        );
    }

    private function assertReadAccess(): void
    {
        $context = $this->access->current();
        $context->authorize('bd_commissions.view');
    }
}
