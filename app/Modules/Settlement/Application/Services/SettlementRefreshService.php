<?php

namespace App\Modules\Settlement\Application\Services;

use App\Infrastructure\Reporting\ReportDataVersion;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Settlement\Infrastructure\Models\OrderCommission;
use App\Modules\Settlement\Infrastructure\Models\Settlement;
use App\Modules\Settlement\Infrastructure\Models\SettlementAdjustment;
use App\Modules\Settlement\Infrastructure\Models\SettlementRun;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lock-protected refresh write path shared by the detail page and batch
 * reconciliation operations. Authorization and preview verification belong
 * to the caller; this service owns the financial write and audit trail.
 */
final readonly class SettlementRefreshService
{
    public function __construct(
        private SettlementCalculationService $calculation,
        private SettlementWriteSupport $support,
        private AuditRecorder $audit,
        private SettlementReconciliationService $reconciliation,
    ) {}

    /**
     * @param  array<string, mixed>  $auditContext
     * @return array<string, mixed>
     */
    public function refresh(int $settlementId, string $reason, int $actorId, ?string $ipAddress, array $auditContext = []): array
    {
        $reason = $this->normaliseReason($reason);
        $scope = Settlement::query()->findOrFail($settlementId);
        $periodStart = CarbonImmutable::parse($scope->period_start);
        $periodEnd = CarbonImmutable::parse($scope->period_end);

        $result = DB::transaction(function () use ($settlementId, $reason, $actorId, $ipAddress, $auditContext, $scope, $periodStart, $periodEnd): array {
            $this->calculation->lockPeriod((int) $scope->agent_id, $periodStart, $periodEnd);
            $settlement = Settlement::query()->lockForUpdate()->findOrFail($settlementId);

            return $this->refreshLocked($settlement, $reason, $actorId, $ipAddress, $auditContext);
        }, 3);
        ReportDataVersion::bumpAfterCommit();

        return $result;
    }

    /**
     * Refresh an already locked settlement row while holding the agent +
     * period advisory lock and an open database transaction.
     *
     * @param  array<string, mixed>  $auditContext
     * @return array{settlement: Settlement, before: array<string, mixed>, after: array<string, mixed>, added_order_ids: list<int>, removed_order_ids: list<int>, changed: bool}
     */
    public function refreshLocked(Settlement $settlement, string $reason, int $actorId, ?string $ipAddress, array $auditContext = [], bool $skipIntegrityCheck = false): array
    {
        $reason = $this->normaliseReason($reason);
        $historicalImportDraft = $settlement->status === 'draft'
            && $settlement->generation_status === 'not_applicable'
            && $settlement->settlement_run_id === null
            && $settlement->import_batch_id !== null
            && data_get($settlement->snapshot, 'source') === 'historical_import';
        if (! in_array($settlement->status, ['pending_review', 'rejected'], true) && ! $historicalImportDraft) {
            throw new DomainException(__('settlements.refresh.errors.status_unavailable'));
        }
        if (! $historicalImportDraft && ($settlement->generation_status !== 'generated' || $settlement->settlement_run_id === null)) {
            throw new DomainException(__('settlements.refresh.errors.generation_required'));
        }

        $before = [
            'item_count' => (int) $settlement->item_count,
            'total_consumption' => (int) $settlement->total_consumption_krw,
            'total_commission' => (int) $settlement->total_commission_krw,
        ];
        $oldItems = DB::table('settlement_items')->where('settlement_id', $settlement->id)->get();
        $oldOrderIds = $oldItems
            ->map(static function (object $item): int {
                $snapshot = is_string($item->rule_snapshot) ? json_decode($item->rule_snapshot, true) : $item->rule_snapshot;

                return (int) data_get($snapshot, 'order.id');
            })
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->sort()
            ->values()
            ->all();
        $oldAdjustments = SettlementAdjustmentEligibility::assignedTo(SettlementAdjustment::query(), (int) $settlement->id)
            ->orderBy('id')
            ->get();

        $periodStart = CarbonImmutable::parse($settlement->period_start);
        $periodEnd = CarbonImmutable::parse($settlement->period_end);
        $run = $settlement->settlement_run_id === null ? null : SettlementRun::query()->find($settlement->settlement_run_id);
        if (! $skipIntegrityCheck) {
            $inspected = $this->reconciliation->inspectAgent($periodStart, $periodEnd, (int) $settlement->agent_id, $run);
            if ($inspected['issues'] !== []) {
                $firstIssue = $inspected['issues'][0];
                throw new DomainException(__($firstIssue['message_key'], $firstIssue['parameters']));
            }
        }
        $calculation = $this->calculation->calculate((int) $settlement->agent_id, $periodStart, $periodEnd, lockAdjustments: true);
        $orders = $calculation['orders'];
        $commissions = $calculation['commissions'];
        $adjustments = $calculation['adjustments'];
        $orderIds = array_values(array_map(static fn ($order): int => (int) $order->orderId, $orders));
        sort($orderIds);
        $this->support->assertOrdersNotOccupied((int) $settlement->agent_id, $orderIds, (int) $settlement->id);

        $totalConsumption = (int) $calculation['total_consumption_krw'];
        $totalCommission = (int) $calculation['total_commission_krw'];
        $now = now();
        $snapshot = is_array($settlement->snapshot) ? $settlement->snapshot : [];
        if ($historicalImportDraft) {
            $snapshot['last_refreshed_at'] = $now->toIso8601String();
        } else {
            $snapshot['generated_at'] = $now->toIso8601String();
        }
        $snapshot['adjustments'] = $this->support->adjustmentFacts($adjustments);
        $snapshot['adjustment_count'] = $adjustments->count();

        $changed = $oldOrderIds !== $orderIds
            || (int) $settlement->total_consumption_krw !== $totalConsumption
            || (int) $settlement->total_commission_krw !== $totalCommission
            || (int) $settlement->item_count !== count($orders) + $adjustments->count()
            || $this->support->adjustmentFacts($oldAdjustments) !== $snapshot['adjustments']
            || $this->itemsDiffer($oldItems, $orders, $commissions);

        $settlement->update([
            'total_consumption_krw' => $totalConsumption,
            'total_commission_krw' => $totalCommission,
            'payout_amount_cny_fen' => 0,
            'item_count' => count($orders) + $adjustments->count(),
            'generated_at' => $historicalImportDraft ? $settlement->generated_at : $now,
            'snapshot' => $snapshot,
        ]);
        if ($adjustments->isNotEmpty()) {
            SettlementAdjustmentEligibility::claimForSettlement($settlement, $adjustments);
        }
        $this->support->replaceItems(
            $settlement,
            array_map(static fn ($order): array => [
                'order_id' => (int) $order->orderId,
                'customer_id' => (int) $order->customerId,
                'project_name' => (string) $order->projectName,
                'amount_krw' => (int) $order->amountKrw,
                'occurred_on' => $order->completedOn->toDateString(),
                'completed_on' => $order->completedOn->toDateString(),
            ], $orders),
            $commissions,
            $now,
            $historicalImportDraft ? $settlement->import_batch_id : null,
        );
        $this->support->updateCarryForward($settlement, $totalCommission, $periodEnd);

        $affectedRunIds = DB::table('settlement_run_members')
            ->where('settlement_id', $settlement->id)
            ->pluck('settlement_run_id')
            ->map(static fn ($id): string => (string) $id)
            ->all();
        if ($settlement->settlement_run_id !== null) {
            $affectedRunIds[] = (string) $settlement->settlement_run_id;
        }
        $affectedRunIds = array_values(array_unique($affectedRunIds));
        $this->support->syncRunsForSettlement($settlement);

        $newOrderIds = array_values(array_map(static fn ($order): int => (int) $order->orderId, $orders));
        sort($newOrderIds);
        $settlement->refresh();
        $this->audit->record(
            description: __('settlements.refresh.audit'),
            properties: [
                'settlement_id' => $settlement->id,
                'settlement_run_id' => $settlement->settlement_run_id,
                'import_batch_id' => $settlement->import_batch_id,
                'reason' => $reason,
                'before' => $before,
                'after' => [
                    'item_count' => (int) $settlement->item_count,
                    'total_consumption' => (int) $settlement->total_consumption_krw,
                    'total_commission' => (int) $settlement->total_commission_krw,
                ],
                'added_order_ids' => array_values(array_diff($newOrderIds, $oldOrderIds)),
                'removed_order_ids' => array_values(array_diff($oldOrderIds, $newOrderIds)),
                'adjustment_ids' => $adjustments->modelKeys(),
                'previous_adjustment_ids' => $oldAdjustments->modelKeys(),
                'affected_run_ids' => $affectedRunIds,
                'refreshed_at' => $now->toIso8601String(),
                ...$auditContext,
            ],
            causerId: $actorId,
            subject: $settlement,
            logName: 'settlement',
            event: 'refreshed',
            ipAddress: $ipAddress,
            messageKey: 'settlements.refresh.audit',
        );

        return [
            'settlement' => $settlement->fresh(),
            'before' => $before,
            'after' => [
                'item_count' => (int) $settlement->item_count,
                'total_consumption' => (int) $settlement->total_consumption_krw,
                'total_commission' => (int) $settlement->total_commission_krw,
            ],
            'added_order_ids' => array_values(array_diff($newOrderIds, $oldOrderIds)),
            'removed_order_ids' => array_values(array_diff($oldOrderIds, $newOrderIds)),
            'changed' => $changed,
        ];
    }

    /**
     * Capture pre-change facts immediately before creating the signed late
     * adjustment. Must be called after period/case/target locks and after the
     * target has been verified clean.
     *
     * @return array{
     *   header: array{total_consumption_krw:int,total_commission_krw:int,item_count:int,status:string,generation_status:string},
     *   items: array<int, array{order_commission_id:int,consumption_krw:int,commission_krw:int,rule_snapshot_normalized:mixed,import_batch_id:string|null}>,
     *   snapshot_adjustments: list<array<string, mixed>>,
     *   snapshot_adjustment_count: int,
     *   assigned_adjustments: array<int, array<string, mixed>>,
     *   claimable_unclaimed_ids: list<int>,
     *   agent_adjustments: array<int, array<string, mixed>>,
     *   carry: array<string, mixed>|null
     * }
     */
    public function captureLateRefreshFacts(Settlement $settlement): array
    {
        $fresh = Settlement::query()->findOrFail($settlement->id);
        $snapshot = is_array($fresh->snapshot) ? $fresh->snapshot : [];
        $assigned = SettlementAdjustmentEligibility::assignedTo(SettlementAdjustment::query(), (int) $fresh->id)
            ->orderBy('id')
            ->get();
        $assignedFacts = [];
        foreach ($assigned as $adjustment) {
            $assignedFacts[(int) $adjustment->id] = $this->lateAdjustmentFacts($adjustment);
        }
        $claimable = SettlementAdjustmentEligibility::claimable(
            SettlementAdjustment::query(),
            (int) $fresh->agent_id,
            CarbonImmutable::parse($fresh->period_start),
            (int) $fresh->id,
        )->orderBy('id')->get();
        $claimableUnclaimed = [];
        foreach ($claimable as $adjustment) {
            if (! isset($assignedFacts[(int) $adjustment->id])) {
                $claimableUnclaimed[] = (int) $adjustment->id;
            }
        }
        $agentAdjustments = [];
        foreach (SettlementAdjustment::query()->where('agent_id', $fresh->agent_id)->orderBy('id')->get() as $adjustment) {
            $agentAdjustments[(int) $adjustment->id] = $this->lateAdjustmentFacts($adjustment);
        }
        $carry = SettlementAdjustment::query()->where('adjustment_key', 'carry:settlement:'.$fresh->id)->first();

        return [
            'header' => [
                'total_consumption_krw' => (int) $fresh->total_consumption_krw,
                'total_commission_krw' => (int) $fresh->total_commission_krw,
                'item_count' => (int) $fresh->item_count,
                'status' => (string) $fresh->status,
                'generation_status' => (string) $fresh->generation_status,
            ],
            'items' => $this->lateItemFacts((int) $fresh->id),
            'snapshot_adjustments' => SettlementFactHasher::canonical((array) ($snapshot['adjustments'] ?? [])),
            'snapshot_adjustment_count' => (int) ($snapshot['adjustment_count'] ?? 0),
            'assigned_adjustments' => $assignedFacts,
            'claimable_unclaimed_ids' => $claimableUnclaimed,
            'agent_adjustments' => $agentAdjustments,
            'carry' => $carry === null ? null : $this->lateCarryFacts($carry),
        ];
    }

    /**
     * Refresh a locked, clean target for one signed late adjustment and verify
     * that only the signed adjustment (plus allowed carry recalculation) changed.
     *
     * @param  array<string, mixed>  $beforeFacts  from captureLateRefreshFacts()
     * @param  array<string, mixed>  $auditContext
     * @return array<string, mixed>
     */
    public function refreshLockedForLateAdjustment(
        Settlement $settlement,
        SettlementAdjustment $signedAdjustment,
        array $beforeFacts,
        string $reason,
        int $actorId,
        ?string $ipAddress,
        array $auditContext = [],
    ): array {
        $reason = $this->normaliseReason($reason);
        if (! in_array($settlement->status, ['pending_review', 'rejected'], true)) {
            throw new DomainException(__('settlements.refresh.errors.status_unavailable'));
        }
        if ($settlement->generation_status !== 'generated' || $settlement->settlement_run_id === null) {
            throw new DomainException(__('settlements.refresh.errors.generation_required'));
        }
        $result = $this->refreshLocked($settlement, $reason, $actorId, $ipAddress, [
            ...$auditContext,
            'late_adjustment_id' => (int) $signedAdjustment->id,
        ], skipIntegrityCheck: true);

        $fresh = Settlement::query()->findOrFail($settlement->id);
        $signed = SettlementAdjustment::query()->find($signedAdjustment->id);
        if ($signed === null) {
            $this->unexpectedLateRefresh();
        }
        $beforeHeader = (array) $beforeFacts['header'];
        $expectedConsumption = (int) $beforeHeader['total_consumption_krw'] + (int) $signed->consumption_delta_krw;
        $expectedCommission = (int) $beforeHeader['total_commission_krw'] + (int) $signed->commission_delta_krw;
        if ((int) $fresh->total_consumption_krw !== $expectedConsumption
            || (int) $fresh->total_commission_krw !== $expectedCommission
            || (int) $fresh->item_count !== (int) $beforeHeader['item_count'] + 1
            || (string) $fresh->status !== (string) $beforeHeader['status']
            || (string) $fresh->generation_status !== (string) $beforeHeader['generation_status']) {
            $this->unexpectedLateRefresh();
        }

        // Orders/items must be identical row for row, even if totals happen to match.
        if (! $this->sameLateFacts($this->lateItemFacts((int) $fresh->id), (array) $beforeFacts['items'])) {
            $this->unexpectedLateRefresh();
        }

        $assignedAfter = SettlementAdjustmentEligibility::assignedTo(SettlementAdjustment::query(), (int) $fresh->id)
            ->orderBy('id')
            ->get();
        $assignedAfterFacts = [];
        foreach ($assignedAfter as $adjustment) {
            $assignedAfterFacts[(int) $adjustment->id] = $this->lateAdjustmentFacts($adjustment);
        }
        $beforeAssigned = (array) $beforeFacts['assigned_adjustments'];
        $expectedIds = array_keys($beforeAssigned);
        $expectedIds[] = (int) $signed->id;
        sort($expectedIds);
        $actualIds = array_keys($assignedAfterFacts);
        sort($actualIds);
        if ($actualIds !== $expectedIds) {
            $this->unexpectedLateRefresh();
        }
        foreach ($beforeAssigned as $id => $facts) {
            $afterFacts = $assignedAfterFacts[(int) $id] ?? null;
            if (! is_array($afterFacts)
                || ! $this->latePreservedAssignedFacts((array) $facts, $afterFacts, (int) $fresh->id)) {
                $this->unexpectedLateRefresh();
            }
        }
        if (! $this->sameLateFacts($assignedAfterFacts[(int) $signed->id], $this->lateAdjustmentFacts($signedAdjustment))) {
            $this->unexpectedLateRefresh();
        }
        foreach ((array) $beforeFacts['claimable_unclaimed_ids'] as $claimableId) {
            if (isset($assignedAfterFacts[(int) $claimableId])) {
                $this->unexpectedLateRefresh();
            }
        }

        // Snapshot must match the post assigned adjustment set and count.
        $freshSnapshot = is_array($fresh->snapshot) ? $fresh->snapshot : [];
        $freshSnapshotAdjustments = SettlementFactHasher::canonical((array) ($freshSnapshot['adjustments'] ?? []));
        $expectedSnapshotAdjustments = SettlementFactHasher::canonical($this->support->adjustmentFacts($assignedAfter));
        if (! $this->sameLateFacts($freshSnapshotAdjustments, $expectedSnapshotAdjustments)
            || (int) ($freshSnapshot['adjustment_count'] ?? 0) !== $assignedAfter->count()) {
            $this->unexpectedLateRefresh();
        }

        $nextPeriodStart = CarbonImmutable::parse($fresh->period_end)->addDay()->startOfMonth()->toDateString();
        $this->assertLateCarryFact((array) ($beforeFacts['carry'] ?? ['__null' => true]), $fresh, $nextPeriodStart);

        // No other adjustment in the agent scope may be created, changed or deleted.
        $afterAgentAdjustments = [];
        foreach (SettlementAdjustment::query()->where('agent_id', $fresh->agent_id)->orderBy('id')->get() as $adjustment) {
            $afterAgentAdjustments[(int) $adjustment->id] = $this->lateAdjustmentFacts($adjustment);
        }
        $beforeAgent = (array) $beforeFacts['agent_adjustments'];
        $carryRow = SettlementAdjustment::query()->where('adjustment_key', 'carry:settlement:'.$fresh->id)->first();
        $allowedIds = array_map('intval', array_keys($beforeAgent));
        $allowedIds[] = (int) $signed->id;
        if ($carryRow !== null) {
            $allowedIds[] = (int) $carryRow->id;
        }
        $allowedIds = array_values(array_unique($allowedIds));
        sort($allowedIds);
        $actualAgentIds = array_keys($afterAgentAdjustments);
        sort($actualAgentIds);
        if ($actualAgentIds !== $allowedIds) {
            $this->unexpectedLateRefresh();
        }
        $beforeCarryId = isset($beforeFacts['carry']['id']) ? (int) $beforeFacts['carry']['id'] : null;
        foreach ($beforeAgent as $id => $facts) {
            if ($beforeCarryId !== null && (int) $id === $beforeCarryId) {
                continue;
            }
            $afterFacts = $afterAgentAdjustments[(int) $id] ?? null;
            if (! is_array($afterFacts)) {
                $this->unexpectedLateRefresh();
            }
            $preserved = isset($beforeAssigned[(int) $id])
                ? $this->latePreservedAssignedFacts((array) $facts, $afterFacts, (int) $fresh->id)
                : $this->sameLateFacts($afterFacts, (array) $facts);
            if (! $preserved) {
                $this->unexpectedLateRefresh();
            }
        }
        if (! $this->sameLateFacts($afterAgentAdjustments[(int) $signed->id], $this->lateAdjustmentFacts($signedAdjustment))) {
            $this->unexpectedLateRefresh();
        }

        // Header/detail consistency of the refreshed target.
        $items = $this->lateItemFacts((int) $fresh->id);
        $itemConsumption = array_sum(array_map(static fn (array $item): int => (int) $item['consumption_krw'], $items));
        $itemCommission = array_sum(array_map(static fn (array $item): int => (int) $item['commission_krw'], $items));
        $adjustmentConsumption = (int) $assignedAfter->sum('consumption_delta_krw');
        $adjustmentCommission = (int) $assignedAfter->sum('commission_delta_krw');
        if ((int) $fresh->total_consumption_krw !== $itemConsumption + $adjustmentConsumption
            || (int) $fresh->total_commission_krw !== $itemCommission + $adjustmentCommission
            || (int) $fresh->item_count !== count($items) + $assignedAfter->count()) {
            $this->unexpectedLateRefresh();
        }

        return [
            ...$result,
            'settlement' => $fresh,
            'adjustment_id' => (int) $signed->id,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function lateItemFacts(int $settlementId): array
    {
        $items = [];
        $rows = DB::table('settlement_items')->where('settlement_id', $settlementId)->orderBy('id')->get();
        foreach ($rows as $row) {
            $snapshot = is_string($row->rule_snapshot) ? json_decode($row->rule_snapshot, true) : $row->rule_snapshot;
            $orderId = (int) data_get($snapshot, 'order.id');
            $items[$orderId] = [
                'order_commission_id' => (int) $row->order_commission_id,
                'consumption_krw' => (int) $row->consumption_krw,
                'commission_krw' => (int) $row->commission_krw,
                'rule_snapshot_normalized' => SettlementFactHasher::canonical(SettlementFactHasher::normaliseSnapshot($snapshot)),
                'import_batch_id' => $row->import_batch_id === null ? null : (string) $row->import_batch_id,
            ];
        }
        ksort($items);

        return $items;
    }

    /** @return array<string, mixed> */
    private function lateAdjustmentFacts(SettlementAdjustment $adjustment): array
    {
        return [
            'id' => (int) $adjustment->id,
            'adjustment_key' => (string) $adjustment->adjustment_key,
            'kind' => (string) $adjustment->kind,
            'agent_id' => (int) $adjustment->agent_id,
            'source_order_id' => $adjustment->source_order_id === null ? null : (int) $adjustment->source_order_id,
            'order_commission_id' => $adjustment->order_commission_id === null ? null : (int) $adjustment->order_commission_id,
            'original_settlement_id' => $adjustment->original_settlement_id === null ? null : (int) $adjustment->original_settlement_id,
            'target_settlement_id' => $adjustment->target_settlement_id === null ? null : (int) $adjustment->target_settlement_id,
            'reserved_target_settlement_id' => $adjustment->reserved_target_settlement_id === null ? null : (int) $adjustment->reserved_target_settlement_id,
            'late_case_id' => $adjustment->late_case_id === null ? null : (int) $adjustment->late_case_id,
            'revision' => $adjustment->revision === null ? null : (int) $adjustment->revision,
            'eligible_period_start' => $adjustment->eligible_period_start->toDateString(),
            'consumption_delta_krw' => (int) $adjustment->consumption_delta_krw,
            'commission_delta_krw' => (int) $adjustment->commission_delta_krw,
            'reason' => (string) $adjustment->reason,
            'snapshot' => SettlementFactHasher::canonical($adjustment->snapshot),
        ];
    }

    /** @return array<string, mixed> */
    private function lateCarryFacts(SettlementAdjustment $adjustment): array
    {
        return [
            'id' => (int) $adjustment->id,
            'adjustment_key' => (string) $adjustment->adjustment_key,
            'kind' => (string) $adjustment->kind,
            'agent_id' => (int) $adjustment->agent_id,
            'original_settlement_id' => $adjustment->original_settlement_id === null ? null : (int) $adjustment->original_settlement_id,
            'late_case_id' => $adjustment->late_case_id === null ? null : (int) $adjustment->late_case_id,
            'revision' => $adjustment->revision === null ? null : (int) $adjustment->revision,
            'created_by' => $adjustment->created_by === null ? null : (int) $adjustment->created_by,
            'consumption_delta_krw' => (int) $adjustment->consumption_delta_krw,
            'commission_delta_krw' => (int) $adjustment->commission_delta_krw,
            'reason' => (string) $adjustment->reason,
            'eligible_period_start' => $adjustment->eligible_period_start->toDateString(),
            'target_settlement_id' => $adjustment->target_settlement_id === null ? null : (int) $adjustment->target_settlement_id,
            'reserved_target_settlement_id' => $adjustment->reserved_target_settlement_id === null ? null : (int) $adjustment->reserved_target_settlement_id,
            'snapshot' => SettlementFactHasher::canonical($adjustment->snapshot),
        ];
    }

    /**
     * Pre-migration adjustment rows may have target_settlement_id set while
     * reserved_target_settlement_id is null. claimForSettlement() fills only
     * that legacy reservation for the same target; every other fact must match.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function latePreservedAssignedFacts(array $before, array $after, int $targetId): bool
    {
        if ($this->sameLateFacts($before, $after)) {
            return true;
        }
        if (($before['target_settlement_id'] ?? null) === $targetId
            && ($before['reserved_target_settlement_id'] ?? null) === null) {
            $expected = $before;
            $expected['reserved_target_settlement_id'] = $targetId;

            return $this->sameLateFacts($expected, $after);
        }

        return false;
    }

    /** @param array<string, mixed> $beforeCarry */
    private function assertLateCarryFact(array $beforeCarry, Settlement $fresh, string $nextPeriodStart): void
    {
        $carryAfter = SettlementAdjustment::query()->where('adjustment_key', 'carry:settlement:'.$fresh->id)->first();
        $afterFacts = $carryAfter === null ? null : $this->lateCarryFacts($carryAfter);
        $expectedCarry = min(0, (int) $fresh->total_commission_krw);
        $beforeExists = ! array_key_exists('__null', $beforeCarry);
        if (! $beforeExists) {
            if ($afterFacts === null) {
                return;
            }
            $expectedSnapshot = [
                'source' => 'negative_balance_carry',
                'source_settlement_id' => (int) $fresh->id,
                'balance_krw' => $expectedCarry,
            ];
            $valid = $afterFacts['adjustment_key'] === 'carry:settlement:'.$fresh->id
                && $afterFacts['kind'] === 'negative_balance_carry'
                && $afterFacts['original_settlement_id'] === (int) $fresh->id
                && $afterFacts['agent_id'] === (int) $fresh->agent_id
                && $afterFacts['late_case_id'] === null
                && $afterFacts['revision'] === null
                && $afterFacts['created_by'] === null
                && $afterFacts['reason'] === __('settlements.adjustments.negative_balance_carry')
                && $afterFacts['consumption_delta_krw'] === 0
                && $afterFacts['commission_delta_krw'] === $expectedCarry
                && $afterFacts['target_settlement_id'] === null
                && $afterFacts['reserved_target_settlement_id'] === null
                && $afterFacts['eligible_period_start'] === $nextPeriodStart
                && $this->sameLateFacts((array) $afterFacts['snapshot'], SettlementFactHasher::canonical($expectedSnapshot));
            if (! $valid) {
                $this->unexpectedLateRefresh();
            }

            return;
        }
        if ($afterFacts === null) {
            $this->unexpectedLateRefresh();
        }
        $beforeSnapshot = is_array($beforeCarry['snapshot'] ?? null) ? $beforeCarry['snapshot'] : [];
        $expectedSnapshot = SettlementFactHasher::canonical([...$beforeSnapshot, 'balance_krw' => $expectedCarry]);
        $expectedKind = (string) $beforeCarry['kind'] === 'unknown' ? 'negative_balance_carry' : (string) $beforeCarry['kind'];
        $valid = $afterFacts['id'] === (int) $beforeCarry['id']
            && $afterFacts['adjustment_key'] === (string) $beforeCarry['adjustment_key']
            && $afterFacts['agent_id'] === (int) $beforeCarry['agent_id']
            && $afterFacts['original_settlement_id'] === $beforeCarry['original_settlement_id']
            && $afterFacts['late_case_id'] === $beforeCarry['late_case_id']
            && $afterFacts['revision'] === $beforeCarry['revision']
            && $afterFacts['created_by'] === $beforeCarry['created_by']
            && $afterFacts['reason'] === (string) $beforeCarry['reason']
            && $afterFacts['consumption_delta_krw'] === (int) $beforeCarry['consumption_delta_krw']
            && $afterFacts['target_settlement_id'] === $beforeCarry['target_settlement_id']
            && $afterFacts['reserved_target_settlement_id'] === $beforeCarry['reserved_target_settlement_id']
            && $afterFacts['kind'] === $expectedKind
            && $afterFacts['commission_delta_krw'] === $expectedCarry
            && $afterFacts['eligible_period_start'] === $nextPeriodStart
            && $this->sameLateFacts((array) $afterFacts['snapshot'], $expectedSnapshot);
        if (! $valid) {
            $this->unexpectedLateRefresh();
        }
    }

    /** @param mixed $left @param mixed $right */
    private function sameLateFacts(mixed $left, mixed $right): bool
    {
        return SettlementFactHasher::hash($left) === SettlementFactHasher::hash(SettlementFactHasher::canonical($right));
    }

    private function unexpectedLateRefresh(): never
    {
        throw new DomainException(__('settlements.late.errors.refresh_unexpected_change'));
    }

    private function normaliseReason(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new DomainException(__('settlements.refresh.errors.reason_required'));
        }
        if (mb_strlen($reason) > 2000) {
            throw new DomainException(__('settlements.refresh.errors.reason_too_long'));
        }

        return $reason;
    }

    /**
     * @param  Collection<int, \stdClass>  $oldItems
     * @param  array<int, object>  $orders
     * @param  array<int, OrderCommission>  $commissions
     */
    private function itemsDiffer($oldItems, array $orders, array $commissions): bool
    {
        if ($oldItems->count() !== count($orders)) {
            return true;
        }
        $byOrder = [];
        foreach ($oldItems as $item) {
            $snapshot = is_string($item->rule_snapshot) ? json_decode($item->rule_snapshot, true) : $item->rule_snapshot;
            $orderId = (int) data_get($snapshot, 'order.id');
            $byOrder[$orderId] = [
                'order_commission_id' => (int) $item->order_commission_id,
                'consumption_krw' => (int) $item->consumption_krw,
                'commission_krw' => (int) $item->commission_krw,
            ];
        }
        foreach ($orders as $order) {
            $orderId = (int) $order->orderId;
            $commission = $commissions[$orderId] ?? null;
            if ($commission === null || ! isset($byOrder[$orderId])) {
                return true;
            }
            if ($byOrder[$orderId] !== [
                'order_commission_id' => (int) $commission->id,
                'consumption_krw' => (int) $order->amountKrw,
                'commission_krw' => (int) $commission->amount_krw,
            ]) {
                return true;
            }
        }

        return false;
    }
}
