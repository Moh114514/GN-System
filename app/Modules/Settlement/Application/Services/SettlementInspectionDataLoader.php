<?php

namespace App\Modules\Settlement\Application\Services;

use App\Modules\Order\Application\Contracts\SettlementOrderReader;
use App\Modules\Order\Application\Data\SettlementPeriodOrderFactData;
use App\Modules\Settlement\Infrastructure\Models\OrderCommission;
use App\Modules\Settlement\Infrastructure\Models\Settlement;
use App\Modules\Settlement\Infrastructure\Models\SettlementAdjustment;
use App\Modules\Settlement\Infrastructure\Models\SettlementLateCase;
use App\Modules\Settlement\Infrastructure\Models\SettlementRun;
use App\Modules\Settlement\Infrastructure\Models\SettlementRunMember;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Batch-loads all read-only facts needed to inspect a period without
 * per-agent detail queries.
 */
final readonly class SettlementInspectionDataLoader
{
    public function __construct(private SettlementOrderReader $orders) {}

    /**
     * @param  list<int>  $candidateAgentIds
     * @param  list<int>|null  $orderRestrictAgentIds
     * @param  array<int, SettlementPeriodOrderFactData>|null  $periodOrders
     * @return array<string, mixed>
     */
    public function load(
        CarbonImmutable $start,
        CarbonImmutable $end,
        ?SettlementRun $run,
        array $candidateAgentIds,
        ?array $orderRestrictAgentIds,
        ?array $periodOrders = null,
    ): array {
        $candidates = array_values(array_unique(array_map('intval', $candidateAgentIds)));
        sort($candidates);
        $orders = $periodOrders ?? $this->orders->periodOrderFacts($start, $end, $orderRestrictAgentIds);
        $ordersByAgent = [];
        $orderIds = [];
        foreach ($orders as $order) {
            $orderIds[] = $order->orderId;
            if ($order->agentId !== null) {
                $ordersByAgent[$order->agentId][] = $order;
            }
        }
        $orderIds = array_values(array_unique($orderIds));
        $commissionsByOrder = $orderIds === []
            ? []
            : OrderCommission::query()->whereIn('order_id', $orderIds)->get()
                ->keyBy(static fn (OrderCommission $commission): int => (int) $commission->order_id)->all();
        $commissionsById = [];
        foreach ($commissionsByOrder as $commission) {
            $commissionsById[(int) $commission->id] = $commission;
        }

        $overlapByAgent = [];
        $exactByAgent = [];
        $membersByAgent = [];
        $membersBySettlement = [];
        $itemsBySettlement = [];
        $lateCasesByOrder = [];
        $lateAdjustmentsByOrder = [];
        $adjustmentsByAgent = [];

        if ($candidates !== []) {
            $overlap = Settlement::query()
                ->whereIn('agent_id', $candidates)
                ->whereDate('period_start', '<=', $end)
                ->whereDate('period_end', '>=', $start)
                ->orderBy('id')
                ->get();
            foreach ($overlap as $settlement) {
                $agentId = (int) $settlement->agent_id;
                $overlapByAgent[$agentId][] = $settlement;
                if ($settlement->period_start->toDateString() === $start->toDateString()
                    && $settlement->period_end->toDateString() === $end->toDateString()) {
                    $exactByAgent[$agentId] = $settlement;
                }
            }
            $exactIds = array_map(static fn (Settlement $s): int => (int) $s->id, array_values($exactByAgent));
            if ($exactIds !== []) {
                foreach (DB::table('settlement_items')->whereIn('settlement_id', $exactIds)->orderBy('id')->get() as $item) {
                    $itemsBySettlement[(int) $item->settlement_id][] = $item;
                }
                foreach (SettlementRunMember::query()->whereIn('settlement_id', $exactIds)->orderBy('id')->get() as $member) {
                    $membersBySettlement[(int) $member->settlement_id][] = $member;
                }
            }
            foreach (SettlementAdjustment::query()->whereIn('agent_id', $candidates)->orderBy('id')->get() as $adjustment) {
                $adjustmentsByAgent[(int) $adjustment->agent_id][] = $adjustment;
            }
            if ($run !== null) {
                foreach ($run->members()->whereIn('agent_id', $candidates)->orderBy('agent_id')->get() as $member) {
                    $membersByAgent[(int) $member->agent_id] = $member;
                }
            }
            $lateOrderIds = array_values(array_unique($orderIds));
            if ($lateOrderIds !== []) {
                foreach (SettlementLateCase::query()->whereIn('source_order_id', $lateOrderIds)->orderBy('id')->get() as $case) {
                    $lateCasesByOrder[(int) $case->source_order_id][] = $case;
                }
                foreach (SettlementAdjustment::query()->whereIn('kind', ['late_order', 'late_reversal'])
                    ->whereIn('source_order_id', $lateOrderIds)->orderBy('id')->get() as $adjustment) {
                    $lateAdjustmentsByOrder[(int) $adjustment->source_order_id][] = $adjustment;
                }
            }
        }

        // Stored item snapshots may reference commissions whose orders are not
        // part of the current qualifying period. Load them for chain checks.
        $itemCommissionIds = [];
        foreach ($itemsBySettlement as $items) {
            foreach ($items as $item) {
                $itemCommissionIds[] = (int) $item->order_commission_id;
            }
        }
        $itemCommissionIds = array_values(array_unique($itemCommissionIds));
        if ($itemCommissionIds !== []) {
            $missingIds = array_diff($itemCommissionIds, array_keys($commissionsById));
            if ($missingIds !== []) {
                foreach (OrderCommission::query()->whereIn('id', array_values($missingIds))->get() as $commission) {
                    $commissionsById[(int) $commission->id] = $commission;
                    if (! isset($commissionsByOrder[(int) $commission->order_id])) {
                        $commissionsByOrder[(int) $commission->order_id] = $commission;
                    }
                }
            }
        }
        $externalItemsByCommission = [];
        $allCommissionIds = array_values(array_unique(array_merge($itemCommissionIds, array_keys($commissionsById))));
        if ($allCommissionIds !== []) {
            foreach (DB::table('settlement_items')->whereIn('order_commission_id', $allCommissionIds)
                ->orderBy('id')->get(['id', 'settlement_id', 'order_commission_id']) as $item) {
                $externalItemsByCommission[(int) $item->order_commission_id][] = $item;
            }
        }

        return [
            'orders_by_agent' => $ordersByAgent,
            'commissions_by_order' => $commissionsByOrder,
            'commissions_by_id' => $commissionsById,
            'overlap_by_agent' => $overlapByAgent,
            'exact_settlement_by_agent' => $exactByAgent,
            'items_by_settlement' => $itemsBySettlement,
            'members_by_agent' => $membersByAgent,
            'members_by_settlement' => $membersBySettlement,
            'adjustments_by_agent' => $adjustmentsByAgent,
            'late_cases_by_order' => $lateCasesByOrder,
            'late_adjustments_by_order' => $lateAdjustmentsByOrder,
            'external_items_by_commission' => $externalItemsByCommission,
            'run_has_unfinished_members' => $run !== null && SettlementRunMember::query()
                ->where('settlement_run_id', $run->id)
                ->whereIn('outcome', ['pending', 'failed'])
                ->exists(),
        ];
    }
}
