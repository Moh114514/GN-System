<?php

namespace App\Modules\Settlement\Application\Services;

use App\Modules\Agent\Application\Contracts\AgentReferenceReader;
use App\Modules\Agent\Application\Contracts\SettlementAgentGateway;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Order\Application\Contracts\SettlementOrderReader;
use App\Modules\Order\Application\Data\SettlementPeriodOrderFactData;
use App\Modules\Settlement\Infrastructure\Models\OrderCommission;
use App\Modules\Settlement\Infrastructure\Models\Settlement;
use App\Modules\Settlement\Infrastructure\Models\SettlementAdjustment;
use App\Modules\Settlement\Infrastructure\Models\SettlementLateCase;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Read-only coverage assessment for terminal settled months. It never changes
 * bills, orders or adjustments; late-case writes live in SettlementLateService.
 */
final readonly class SettlementCoverageReader
{
    public function __construct(
        private SettlementOrderReader $orders,
        private SettlementReconciliationService $reconciliation,
        private SettlementReadScope $scope,
        private AccessContextResolver $access,
        private SettlementAgentGateway $agents,
        private AgentReferenceReader $agentReferences,
        private SettlementLateProgressService $progress,
    ) {}

    /**
     * @return array{
     *   period_start: string, period_end: string, run_id: string|null, checked_at: string,
     *   rows: list<array<string, mixed>>, missing_bills: list<array<string, mixed>>,
     *   summary: array<string, int>
     * }
     */
    public function inspectPeriod(string $periodEnd = '', ?string $runId = null, ?int $ignoreCaseId = null): array
    {
        $context = $this->access->current();
        $context->authorize('settlements.view');
        $resolved = $this->reconciliation->resolvePeriod($periodEnd, $runId);
        $start = $resolved['start'];
        $end = $resolved['end'];
        $organizationWide = $this->scope->canReadOrganizationWide();
        $visibleAgents = $organizationWide ? null : $this->scope->agentIds();
        $orderRestrict = $organizationWide ? null : $visibleAgents;

        $periodOrders = $this->orders->periodOrderFacts($start, $end, $orderRestrict);
        $settlementsQuery = Settlement::query()->whereDate('period_start', $start)->whereDate('period_end', $end);
        if (! $organizationWide) {
            $settlementsQuery->whereIn('agent_id', $visibleAgents ?? []);
        }
        $exactSettlements = $settlementsQuery->orderBy('id')->get();
        $settlementByAgent = [];
        $terminalByAgent = [];
        foreach ($exactSettlements as $settlement) {
            $agentId = (int) $settlement->agent_id;
            $settlementByAgent[$agentId] = $settlement;
            if (in_array($settlement->status, ['settled', 'paid', 'reconciled'], true)) {
                $terminalByAgent[$agentId] = $settlement;
            }
        }

        $terminalIds = array_map(static fn (Settlement $s): int => (int) $s->id, array_values($terminalByAgent));
        $terminalItems = [];
        $snapshotOrderIds = [];
        if ($terminalIds !== []) {
            foreach (DB::table('settlement_items')->whereIn('settlement_id', $terminalIds)->orderBy('id')->get() as $item) {
                $terminalItems[(int) $item->settlement_id][] = $item;
                $snapshot = is_string($item->rule_snapshot) ? json_decode($item->rule_snapshot, true) : $item->rule_snapshot;
                $orderId = (int) data_get($snapshot, 'order.id');
                if ($orderId > 0) {
                    $snapshotOrderIds[] = $orderId;
                }
            }
        }
        $periodOrderIds = array_map(static fn (SettlementPeriodOrderFactData $o): int => $o->orderId, $periodOrders);
        $allOrderIds = array_values(array_unique([...$periodOrderIds, ...$snapshotOrderIds]));
        sort($allOrderIds);
        $factsById = [];
        if ($allOrderIds !== []) {
            $factsById = $this->orders->orderFactsByIds($allOrderIds, $orderRestrict);
        }
        $commissionsByOrder = [];
        $commissionsById = [];
        if ($allOrderIds !== []) {
            foreach (OrderCommission::query()->whereIn('order_id', $allOrderIds)->get() as $commission) {
                $commissionsByOrder[(int) $commission->order_id] = $commission;
                $commissionsById[(int) $commission->id] = $commission;
            }
        }
        $commissionIds = array_keys($commissionsById);
        $itemsByOrder = [];
        $allItemRows = [];
        if ($commissionIds !== []) {
            $allItemRows = DB::table('settlement_items as item')
                ->join('order_commissions as commission', 'commission.id', '=', 'item.order_commission_id')
                ->join('settlements as settlement', 'settlement.id', '=', 'item.settlement_id')
                ->whereIn('commission.order_id', $allOrderIds)
                ->orderBy('item.id')
                ->get([
                    'item.id as item_id', 'item.settlement_id', 'item.order_commission_id', 'item.consumption_krw', 'item.commission_krw', 'item.rule_snapshot',
                    'commission.order_id', 'settlement.agent_id as settlement_agent_id', 'settlement.status as settlement_status',
                    'settlement.period_start', 'settlement.period_end',
                ]);
            foreach ($allItemRows as $row) {
                $row->visible = $organizationWide || in_array((int) $row->settlement_agent_id, $visibleAgents ?? [], true);
                $itemsByOrder[(int) $row->order_id][] = $row;
            }
        }
        $adjustmentsByOrder = [];
        if ($allOrderIds !== [] || $commissionIds !== []) {
            $adjustmentQuery = SettlementAdjustment::query()->where(function ($query) use ($allOrderIds, $commissionIds): void {
                if ($allOrderIds !== []) {
                    $query->whereIn('source_order_id', $allOrderIds);
                }
                if ($commissionIds !== []) {
                    $method = $allOrderIds === [] ? 'whereIn' : 'orWhereIn';
                    $query->{$method}('order_commission_id', $commissionIds);
                }
            })->orderBy('id');
            foreach ($adjustmentQuery->get() as $adjustment) {
                if ($adjustment->source_order_id !== null) {
                    $adjustmentsByOrder[(int) $adjustment->source_order_id][] = $adjustment;
                }
            }
        }
        $casesByOrder = [];
        if ($allOrderIds !== []) {
            foreach (SettlementLateCase::query()->whereIn('source_order_id', $allOrderIds)->when($ignoreCaseId !== null, fn ($q) => $q->where('id', '!=', $ignoreCaseId))->orderBy('id')->get() as $case) {
                $casesByOrder[(int) $case->source_order_id] = $case;
            }
        }
        $caseIds = array_map(static fn (SettlementLateCase $c): int => (int) $c->id, array_values($casesByOrder));
        $lateAdjustmentsByCase = [];
        if ($caseIds !== []) {
            foreach (SettlementAdjustment::query()->whereIn('late_case_id', $caseIds)->orderBy('id')->get() as $adjustment) {
                $lateAdjustmentsByCase[(int) $adjustment->late_case_id][] = $adjustment;
            }
        }

        $progressByCaseId = [];
        $caseTargetStatuses = [];
        if ($casesByOrder !== []) {
            $uniqueCases = array_values($casesByOrder);
            $progressByCaseId = $this->progress->forCases($uniqueCases);
            $caseTargetIds = [];
            foreach ($uniqueCases as $case) {
                if ($case->target_settlement_id !== null) {
                    $caseTargetIds[(int) $case->target_settlement_id] = true;
                }
            }
            if ($caseTargetIds !== []) {
                foreach (Settlement::query()->whereIn('id', array_keys($caseTargetIds))->get(['id', 'status']) as $caseTarget) {
                    $caseTargetStatuses[(int) $caseTarget->id] = (string) $caseTarget->status;
                }
            }
        }

        $billIssues = [];
        foreach ($terminalByAgent as $agentId => $settlement) {
            $billIssues[$agentId] = $this->billIssues($settlement, $terminalItems[(int) $settlement->id] ?? [], $adjustmentsByOrder);
        }

        $agentsById = [];
        $rows = [];
        $assessedOrderIds = [];
        foreach ($periodOrders as $order) {
            if (! $order->qualifiesForAgentSettlement() || $order->agentId === null) {
                continue;
            }
            $agentId = $order->agentId;
            if (! isset($terminalByAgent[$agentId])) {
                continue;
            }
            $rows[] = $this->assessOrder(
                $order->orderId, $agentId, $start, $end, $terminalByAgent[$agentId], $factsById,
                $commissionsByOrder, $itemsByOrder, $adjustmentsByOrder, $casesByOrder, $lateAdjustmentsByCase,
                $billIssues[$agentId] ?? [], $terminalItems, $agentsById,
                $progressByCaseId, $caseTargetStatuses,
            );
            $assessedOrderIds[$order->orderId] = true;
        }
        // Original bill items whose order moved out of the period or disappeared.
        foreach ($terminalByAgent as $agentId => $settlement) {
            foreach ($terminalItems[(int) $settlement->id] ?? [] as $item) {
                $snapshot = is_string($item->rule_snapshot) ? json_decode($item->rule_snapshot, true) : $item->rule_snapshot;
                $orderId = (int) data_get($snapshot, 'order.id');
                if ($orderId <= 0 || isset($assessedOrderIds[$orderId])) {
                    continue;
                }
                $assessedOrderIds[$orderId] = true;
                $rows[] = $this->assessOrder(
                    $orderId, $agentId, $start, $end, $settlement, $factsById,
                    $commissionsByOrder, $itemsByOrder, $adjustmentsByOrder, $casesByOrder, $lateAdjustmentsByCase,
                    $billIssues[$agentId] ?? [], $terminalItems, $agentsById,
                    $progressByCaseId, $caseTargetStatuses,
                );
            }
        }
        // Reverse anomalies where the snapshot order has no current commission chain.
        foreach ($billIssues as $agentId => $issues) {
            foreach ($issues['orphan_item_orders'] as $orphan) {
                if (isset($assessedOrderIds[(int) $orphan['order_id']])) {
                    continue;
                }
                $assessedOrderIds[(int) $orphan['order_id']] = true;
                $rows[] = [
                    'order_id' => (int) $orphan['order_id'],
                    'order_commission_id' => null,
                    'agent_id' => (int) $agentId,
                    'agent' => $this->agentDisplay($agentId, $agentsById),
                    'classification' => 'reverse_anomaly',
                    'selectable' => false,
                    'occurred_on' => null,
                    'registered_at' => null,
                    'amount_krw' => (int) $orphan['consumption_krw'],
                    'commission_krw' => (int) $orphan['commission_krw'],
                    'source_settlement_id' => (int) ($terminalByAgent[$agentId]->id ?? 0),
                    'evidence' => [['type' => 'settlement_item', 'settlement_id' => (int) $orphan['settlement_id'], 'item_id' => (int) $orphan['item_id']]],
                    'case' => null,
                    'issues' => ['order_missing_from_commission_chain'],
                    'delta_consumption_krw' => null,
                    'delta_commission_krw' => null,
                ];
            }
        }
        usort($rows, static fn (array $a, array $b): int => strcmp($a['agent']['code'].' '.$a['agent']['name'], $b['agent']['code'].' '.$b['agent']['name'])
            ?: ($a['order_id'] <=> $b['order_id']));

        $missingBills = [];
        foreach ($periodOrders as $order) {
            if (! $order->qualifiesForAgentSettlement() || $order->agentId === null) {
                continue;
            }
            $agentId = $order->agentId;
            if (isset($settlementByAgent[$agentId])) {
                continue;
            }
            $missingBills[$agentId][] = $order->orderId;
        }
        $missingRows = [];
        foreach ($missingBills as $agentId => $orderIds) {
            $activeCase = SettlementLateCase::query()
                ->where('agent_id', $agentId)
                ->whereIn('source_order_id', $orderIds)
                ->whereIn('status', ['pending_review', 'returned', 'awaiting_target', 'posted'])
                ->exists();
            $offlineOrAdjusted = SettlementLateCase::query()
                ->where('agent_id', $agentId)
                ->whereIn('source_order_id', $orderIds)
                ->where('status', 'offline_paid')
                ->exists()
                || SettlementAdjustment::query()->whereIn('source_order_id', $orderIds)->exists();
            $eligible = in_array($agentId, $this->agents->eligibleForPeriod($start, $end), true);
            $route = $activeCase
                ? 'existing_case'
                : ($offlineOrAdjusted || ! $eligible ? 'manual_review' : 'supplement_original');
            $missingRows[] = [
                'agent_id' => $agentId,
                'agent' => $this->agentDisplay($agentId, $agentsById),
                'order_ids' => $orderIds,
                'order_count' => count($orderIds),
                'route' => $route,
                'eligible' => $eligible,
            ];
        }

        return [
            'period_start' => $start->toDateString(),
            'period_end' => $end->toDateString(),
            'run_id' => $resolved['run']?->id,
            'checked_at' => now()->toIso8601String(),
            'rows' => $rows,
            'missing_bills' => $missingRows,
            'summary' => $this->summarize($rows, $missingRows),
        ];
    }

    /**
     * @param  array<int, SettlementPeriodOrderFactData>  $factsById
     * @param  array<int, OrderCommission>  $commissionsByOrder
     * @param  array<int, list<object>>  $itemsByOrder
     * @param  array<int, list<SettlementAdjustment>>  $adjustmentsByOrder
     * @param  array<int, SettlementLateCase>  $casesByOrder
     * @param  array<int, list<SettlementAdjustment>>  $lateAdjustmentsByCase
     * @param  array<string, mixed>  $billIssues
     * @param  array<int, list<object>>  $terminalItems
     * @param  array<int, array{id: int, code: string, name: string}>  $agentsById
     * @param  array<int, array<string, mixed>|null>  $progressByCaseId
     * @param  array<int, string>  $caseTargetStatuses
     * @return array<string, mixed>
     */
    private function assessOrder(
        int $orderId,
        int $agentId,
        CarbonImmutable $periodStart,
        CarbonImmutable $periodEnd,
        Settlement $terminal,
        array $factsById,
        array $commissionsByOrder,
        array $itemsByOrder,
        array $adjustmentsByOrder,
        array $casesByOrder,
        array $lateAdjustmentsByCase,
        array $billIssues,
        array $terminalItems,
        array &$agentsById,
        array $progressByCaseId,
        array $caseTargetStatuses,
    ): array {
        $fact = $factsById[$orderId] ?? null;
        $fact = $fact instanceof SettlementPeriodOrderFactData ? $fact : null;
        $commission = $commissionsByOrder[$orderId] ?? null;
        $commission = $commission instanceof OrderCommission ? $commission : null;
        $case = $casesByOrder[$orderId] ?? null;
        $orderItems = $itemsByOrder[$orderId] ?? [];
        $originalItem = null;
        $originalSnapshot = [];
        foreach ($terminalItems[(int) $terminal->id] ?? [] as $item) {
            $snapshot = is_string($item->rule_snapshot) ? json_decode($item->rule_snapshot, true) : $item->rule_snapshot;
            $snapshot = is_array($snapshot) ? $snapshot : [];
            $snapshotOrderId = (int) data_get($snapshot, 'order.id');
            if ($snapshotOrderId === $orderId || ($commission !== null && (int) $item->order_commission_id === (int) $commission->id)) {
                $originalItem = $item;
                $originalSnapshot = $snapshot;
                break;
            }
        }
        $evidence = [];
        foreach ($orderItems as $itemRow) {
            if (($itemRow->visible ?? true) !== true) {
                continue;
            }
            $evidence[] = [
                'type' => 'settlement_item',
                'settlement_id' => (int) $itemRow->settlement_id,
                'item_id' => (int) $itemRow->item_id,
                'status' => (string) $itemRow->settlement_status,
                'period_start' => (string) $itemRow->period_start,
                'period_end' => (string) $itemRow->period_end,
            ];
        }
        $adjustments = collect($adjustmentsByOrder[$orderId] ?? []);
        $lateAdjustments = $adjustments->filter(static fn (SettlementAdjustment $a): bool => in_array((string) $a->kind, ['late_order', 'late_reversal'], true))->values();
        foreach ($lateAdjustments as $adjustment) {
            $evidence[] = [
                'type' => 'late_adjustment',
                'adjustment_id' => (int) $adjustment->id,
                'kind' => (string) $adjustment->kind,
                'late_case_id' => $adjustment->late_case_id === null ? null : (int) $adjustment->late_case_id,
                'target_settlement_id' => $adjustment->target_settlement_id === null ? null : (int) $adjustment->target_settlement_id,
            ];
        }
        $base = [
            'order_id' => $orderId,
            'order_commission_id' => $commission?->id === null ? null : (int) $commission->id,
            'agent_id' => $agentId,
            'agent' => $this->agentDisplay($agentId, $agentsById),
            'occurred_on' => $fact?->occurredOn?->toDateString(),
            'registered_at' => $fact?->registeredAt?->toDateTimeString(),
            'amount_krw' => $fact?->amountKrw,
            'commission_krw' => $commission?->amount_krw === null ? null : (int) $commission->amount_krw,
            'rate_bps' => $commission?->rate_bps === null ? null : (int) $commission->rate_bps,
            'source_settlement_id' => (int) $terminal->id,
            'evidence' => $evidence,
            'case' => $case === null ? null : $this->caseSummary($case, $lateAdjustmentsByCase, $progressByCaseId, $caseTargetStatuses),
            'issues' => [],
            'delta_consumption_krw' => null,
            'delta_commission_krw' => null,
            'selectable' => false,
        ];
        if ($case !== null) {
            return [
                ...$base,
                'classification' => $case->status === 'offline_paid' ? 'offline_paid' : 'case_exists',
            ];
        }
        if ($fact === null) {
            return [
                ...$base,
                'classification' => 'reverse_anomaly',
                'issues' => ['order_missing_or_attribution_changed'],
            ];
        }
        $validForPeriod = $fact->qualifiesForAgentSettlement()
            && $fact->agentId === $agentId
            && $fact->occurredOn !== null
            && $fact->occurredOn->toDateString() >= $periodStart->toDateString()
            && $fact->occurredOn->toDateString() <= $periodEnd->toDateString();
        $corrections = $adjustments->filter(function (SettlementAdjustment $a): bool {
            return $a->kind === 'paid_order_correction'
                || ($a->kind === 'unknown' && $a->original_settlement_id !== null
                    && data_get($a->snapshot, 'before') !== null && data_get($a->snapshot, 'after') !== null);
        })->sortBy('id')->values();
        $latestCorrection = $corrections->last();
        $correctionMatches = false;
        if ($latestCorrection instanceof SettlementAdjustment && $commission !== null && $fact->occurredOn !== null) {
            $after = data_get($latestCorrection->snapshot, 'after', []);
            $afterAmount = data_get($after, 'amount_krw');
            $afterCommission = data_get($after, 'commission_krw');
            $afterRate = data_get($after, 'rate_bps');
            $correctionMatches = is_array($after)
                && is_numeric($afterAmount) && is_numeric($afterCommission) && is_numeric($afterRate)
                && (int) $afterAmount === (int) $fact->amountKrw
                && (int) $afterRate >= 0
                && (string) data_get($after, 'occurred_on') === $fact->occurredOn->toDateString()
                && BigDecimal::of((int) $afterAmount)->multipliedBy((int) $afterRate)->dividedBy(10000, 0, RoundingMode::HalfUp)->toInt() === (int) $afterCommission
                && (int) $latestCorrection->source_order_id === $orderId
                && ($latestCorrection->order_commission_id === null || (int) $latestCorrection->order_commission_id === (int) $commission->id);
        }
        if ($correctionMatches) {
            foreach ($corrections as $correction) {
                $evidence[] = ['type' => 'paid_order_correction', 'adjustment_id' => (int) $correction->id];
            }

            return [
                ...$base,
                'evidence' => $evidence,
                'classification' => 'covered_corrected',
                'delta_consumption_krw' => (int) $corrections->sum('consumption_delta_krw'),
                'delta_commission_krw' => (int) $corrections->sum('commission_delta_krw'),
            ];
        }
        if ($originalItem !== null) {
            $itemSettlementIds = array_values(array_unique(array_map(static fn (object $row): int => (int) $row->settlement_id, $orderItems)));
            if (count($itemSettlementIds) > 1) {
                return [...$base, 'classification' => 'source_conflict', 'issues' => ['order_in_multiple_settlements']];
            }
            if (count($orderItems) > 1) {
                return [...$base, 'classification' => 'manual_review', 'issues' => ['duplicate_settlement_items']];
            }
            if (! $validForPeriod) {
                return [...$base, 'classification' => 'reverse_anomaly', 'issues' => ['order_no_longer_qualifies_for_source_bill']];
            }
            if ($commission === null) {
                return [...$base, 'classification' => 'manual_review', 'issues' => ['missing_commission_snapshot']];
            }
            $snapshotOrderId = (int) data_get($originalSnapshot, 'order.id');
            $storedOccurred = data_get($originalSnapshot, 'order.occurred_on', data_get($originalSnapshot, 'order.completed_on'));
            $storedSnapshot = $originalSnapshot;
            unset($storedSnapshot['order']);
            if (($storedSnapshot['source'] ?? null) === 'historical_import') {
                unset($storedSnapshot['source']);
            }
            $snapshotMatches = $snapshotOrderId === $orderId
                && (int) $originalItem->consumption_krw === (int) $fact->amountKrw
                && (int) $originalItem->commission_krw === (int) $commission->amount_krw
                && is_string($storedOccurred) && $storedOccurred === $fact->occurredOn->toDateString()
                && SettlementFactHasher::normaliseSnapshot($storedSnapshot) === SettlementFactHasher::normaliseSnapshot($commission->rule_snapshot);
            if ($snapshotMatches) {
                return [...$base, 'classification' => 'covered'];
            }

            return [...$base, 'classification' => 'manual_review', 'issues' => ['unexplained_item_mismatch']];
        }

        if ($orderItems !== []) {
            return [...$base, 'classification' => 'source_conflict', 'issues' => ['order_in_other_settlement']];
        }
        if ($lateAdjustments->isNotEmpty()) {
            return [...$base, 'classification' => 'already_posted'];
        }
        if (($billIssues['untrusted'] ?? false) === true) {
            return [
                ...$base,
                'classification' => 'manual_review',
                'issues' => ['untrusted_terminal_bill', ...($billIssues['reasons'] ?? [])],
            ];
        }
        $unknownAdjustments = $adjustments->where('kind', 'unknown');
        if ($unknownAdjustments->isNotEmpty()) {
            return [...$base, 'classification' => 'manual_review', 'issues' => ['unrecognized_adjustment']];
        }
        if (! $validForPeriod) {
            return [...$base, 'classification' => 'manual_review', 'issues' => ['order_not_in_source_period']];
        }
        if ($commission === null) {
            return [...$base, 'classification' => 'manual_review', 'issues' => ['missing_commission_snapshot']];
        }
        $issues = [];
        if ((int) $commission->agent_id !== $agentId) {
            $issues[] = 'commission_agent_mismatch';
        }
        if (! in_array($agentId, $this->agents->eligibleForPeriod($fact->occurredOn, $fact->occurredOn), true)) {
            $issues[] = 'agent_ineligible_for_order_month';
        }
        $expectedCommission = BigDecimal::of($fact->amountKrw)
            ->multipliedBy((int) $commission->rate_bps)
            ->dividedBy(10000, 0, RoundingMode::HalfUp)
            ->toInt();
        if ($expectedCommission !== (int) $commission->amount_krw) {
            $issues[] = 'commission_amount_inconsistent';
        }
        if ($issues !== []) {
            return [...$base, 'classification' => 'manual_review', 'issues' => $issues];
        }

        return [...$base, 'classification' => 'uncovered_candidate', 'selectable' => true];
    }

    /**
     * @param  list<object>  $items
     * @param  array<int, list<SettlementAdjustment>>  $adjustmentsByOrder
     * @return array{untrusted: bool, reasons: list<string>, orphan_item_orders: list<array<string, mixed>>}
     */
    private function billIssues(Settlement $settlement, array $items, array $adjustmentsByOrder): array
    {
        $reasons = [];
        $orphanItems = [];
        $commissionIds = [];
        $orderIds = [];
        foreach ($items as $item) {
            $commissionIds[] = (int) $item->order_commission_id;
            $snapshot = is_string($item->rule_snapshot) ? json_decode($item->rule_snapshot, true) : $item->rule_snapshot;
            $orderId = (int) data_get($snapshot, 'order.id');
            if ($orderId > 0) {
                $orderIds[] = $orderId;
            } else {
                $reasons[] = 'missing_item_order_snapshot';
            }
        }
        $commissions = $commissionIds === [] ? collect() : OrderCommission::query()->whereIn('id', array_values(array_unique($commissionIds)))->get()->keyBy('id');
        foreach ($items as $item) {
            $snapshot = is_string($item->rule_snapshot) ? json_decode($item->rule_snapshot, true) : $item->rule_snapshot;
            $snapshotOrderId = (int) data_get($snapshot, 'order.id');
            $commission = $commissions->get((int) $item->order_commission_id);
            if ($commission === null || (int) $commission->order_id !== $snapshotOrderId) {
                $orphanItems[] = [
                    'order_id' => $snapshotOrderId,
                    'settlement_id' => (int) $item->settlement_id,
                    'item_id' => (int) $item->id,
                    'consumption_krw' => (int) $item->consumption_krw,
                    'commission_krw' => (int) $item->commission_krw,
                ];
                $reasons[] = 'orphan_or_mismatched_item_chain';
            }
        }
        if (count($orderIds) !== count(array_unique($orderIds)) || count($commissionIds) !== count(array_unique($commissionIds))) {
            $reasons[] = 'duplicate_order_items';
        }
        $targeted = SettlementAdjustment::query()
            ->where(function ($query) use ($settlement): void {
                $query->where('target_settlement_id', $settlement->id)
                    ->orWhere(function ($reserved) use ($settlement): void {
                        $reserved->whereNull('target_settlement_id')
                            ->where('reserved_target_settlement_id', $settlement->id);
                    });
            })->orderBy('id')->get();
        if ($targeted->contains(static fn (SettlementAdjustment $a): bool => $a->kind === 'unknown')) {
            $reasons[] = 'unrecognized_targeted_adjustment';
        }
        $computedConsumption = (int) collect($items)->sum('consumption_krw') + (int) $targeted->sum('consumption_delta_krw');
        $computedCommission = (int) collect($items)->sum('commission_krw') + (int) $targeted->sum('commission_delta_krw');
        $computedCount = count($items) + $targeted->count();
        if ($computedConsumption !== (int) $settlement->total_consumption_krw
            || $computedCommission !== (int) $settlement->total_commission_krw
            || $computedCount !== (int) $settlement->item_count) {
            $reasons[] = 'header_items_mismatch';
        }
        if ($settlement->import_batch_id !== null
            && Settlement::query()->where('import_batch_id', $settlement->import_batch_id)->where('id', '!=', $settlement->id)->exists()) {
            $reasons[] = 'possible_duplicate_import';
        }
        $overlap = Settlement::query()
            ->where('agent_id', $settlement->agent_id)
            ->where('id', '!=', $settlement->id)
            ->whereDate('period_start', '<=', $settlement->period_end)
            ->whereDate('period_end', '>=', $settlement->period_start)
            ->exists();
        if ($overlap) {
            $reasons[] = 'overlapping_settlement';
        }

        return [
            'untrusted' => $reasons !== [],
            'reasons' => array_values(array_unique($reasons)),
            'orphan_item_orders' => $orphanItems,
        ];
    }

    /**
     * @param  array<int, list<SettlementAdjustment>>  $lateAdjustmentsByCase
     * @param  array<int, array<string, mixed>|null>  $progressByCaseId
     * @param  array<int, string>  $caseTargetStatuses
     * @return array<string, mixed>
     */
    private function caseSummary(SettlementLateCase $case, array $lateAdjustmentsByCase, array $progressByCaseId, array $caseTargetStatuses): array
    {
        $targetStatus = $case->target_settlement_id === null
            ? null
            : ($caseTargetStatuses[(int) $case->target_settlement_id] ?? null);
        $derived = match ((string) $case->status) {
            'pending_review' => 'submitted',
            'returned' => 'returned',
            'awaiting_target' => 'awaiting_target',
            'offline_paid' => 'offline_paid',
            'reversed' => 'reversed',
            'dismissed' => 'dismissed',
            'posted' => in_array($targetStatus, ['settled', 'paid', 'reconciled'], true)
                ? 'target_settled'
                : ($targetStatus === 'approved' ? 'posted_awaiting_payment' : 'posted_awaiting_review'),
            default => (string) $case->status,
        };

        return [
            'id' => (int) $case->id,
            'status' => (string) $case->status,
            'derived_status' => $derived,
            'posting_progress' => $progressByCaseId[(int) $case->id] ?? null,
            'revision' => (int) $case->revision,
            'target_settlement_id' => $case->target_settlement_id === null ? null : (int) $case->target_settlement_id,
            'target_status' => $targetStatus,
            'confirmed_consumption_krw' => (int) $case->confirmed_consumption_krw,
            'confirmed_commission_krw' => (int) $case->confirmed_commission_krw,
            'adjustment_ids' => array_map(
                static fn (SettlementAdjustment $a): int => (int) $a->id,
                $lateAdjustmentsByCase[(int) $case->id] ?? [],
            ),
        ];
    }

    /**
     * @param  array<int, array{id: int, code: string, name: string}>  $agentsById
     * @return array{id: int, code: string, name: string}
     */
    private function agentDisplay(int $agentId, array &$agentsById): array
    {
        if (! isset($agentsById[$agentId])) {
            $reference = $this->agentReferences->agentsByIds([$agentId])[$agentId] ?? null;
            $agentsById[$agentId] = [
                'id' => $agentId,
                'code' => (string) ($reference['code'] ?? ''),
                'name' => (string) ($reference['name'] ?? __('settlements.labels.unknown_agent').' #'.$agentId),
            ];
        }

        return $agentsById[$agentId];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $missingRows
     * @return array<string, int>
     */
    private function summarize(array $rows, array $missingRows): array
    {
        $summary = [
            'total_count' => count($rows),
            'covered_count' => 0,
            'candidate_count' => 0,
            'case_count' => 0,
            'manual_review_count' => 0,
            'conflict_count' => 0,
            'reverse_count' => 0,
            'missing_bill_count' => count($missingRows),
        ];
        foreach ($rows as $row) {
            match ((string) $row['classification']) {
                'covered', 'covered_corrected' => $summary['covered_count']++,
                'uncovered_candidate' => $summary['candidate_count']++,
                'case_exists', 'offline_paid', 'already_posted' => $summary['case_count']++,
                'source_conflict' => $summary['conflict_count']++,
                'reverse_anomaly' => $summary['reverse_count']++,
                default => $summary['manual_review_count']++,
            };
        }

        return $summary;
    }

    /**
     * Canonical source facts for case submission/review. Caller enforces
     * visibility and feature flags.
     *
     * @param  list<int>|null  $restrictAgentIds
     * @return array{order: SettlementPeriodOrderFactData|null, commission: OrderCommission|null, fingerprint: string, facts: array<string, mixed>}
     */
    public function sourceFactsForOrder(int $orderId, ?array $restrictAgentIds = null): array
    {
        $fact = $this->orders->orderFactsByIds([$orderId], $restrictAgentIds)[$orderId] ?? null;
        $commission = OrderCommission::query()->where('order_id', $orderId)->first();
        $facts = [
            'order' => $fact?->toArray(),
            'commission' => $commission === null ? null : [
                'id' => (int) $commission->id,
                'agent_id' => (int) $commission->agent_id,
                'rate_bps' => (int) $commission->rate_bps,
                'amount_krw' => (int) $commission->amount_krw,
                'rule_snapshot' => SettlementFactHasher::normaliseSnapshot($commission->rule_snapshot),
            ],
        ];

        return [
            'order' => $fact,
            'commission' => $commission,
            'fingerprint' => SettlementFactHasher::hash($facts),
            'facts' => $facts,
        ];
    }
}
