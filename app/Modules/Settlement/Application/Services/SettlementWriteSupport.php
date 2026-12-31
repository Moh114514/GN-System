<?php

namespace App\Modules\Settlement\Application\Services;

use App\Modules\Settlement\Application\Exceptions\StructuredSettlementFailure;
use App\Modules\Settlement\Infrastructure\Models\OrderCommission;
use App\Modules\Settlement\Infrastructure\Models\Settlement;
use App\Modules\Settlement\Infrastructure\Models\SettlementAdjustment;
use App\Modules\Settlement\Infrastructure\Models\SettlementRun;
use App\Modules\Settlement\Infrastructure\Models\SettlementRunMember;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Shared persistence steps for generation, refresh, supplement and late-case
 * posting. Callers own authorization, locking and transaction boundaries.
 */
final readonly class SettlementWriteSupport
{
    public function __construct(
        private SettlementRunSummaryUpdater $summary,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $orders
     * @param  array<int, OrderCommission>  $commissions
     */
    public function replaceItems(Settlement $settlement, array $orders, array $commissions, CarbonImmutable $now, ?string $importBatchId = null): void
    {
        DB::table('settlement_items')->where('settlement_id', $settlement->id)->delete();
        foreach ($orders as $order) {
            $orderId = (int) $order['order_id'];
            $commission = $commissions[$orderId] ?? null;
            if (! $commission instanceof OrderCommission) {
                throw new StructuredSettlementFailure('settlements.failure_reasons.missing_commission_snapshot', ['order_id' => $orderId]);
            }
            $occurredOn = (string) ($order['occurred_on'] ?? $order['completed_on'] ?? '');
            $completedOn = (string) ($order['completed_on'] ?? $occurredOn);
            DB::table('settlement_items')->insert([
                'settlement_id' => $settlement->id,
                'order_commission_id' => $commission->id,
                'consumption_krw' => (int) ($order['amount_krw'] ?? 0),
                'commission_krw' => (int) $commission->amount_krw,
                'rule_snapshot' => json_encode([
                    ...$commission->rule_snapshot,
                    'order' => [
                        'id' => $orderId,
                        'customer_id' => (int) ($order['customer_id'] ?? 0),
                        'project_name' => (string) ($order['project_name'] ?? ''),
                        'occurred_on' => $occurredOn,
                        'completed_on' => $completedOn,
                    ],
                ], JSON_THROW_ON_ERROR),
                'import_batch_id' => $importBatchId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    /**
     * Throw before any normal monthly write if one of the orders is already
     * occupied by another bill, an active late case or a late adjustment.
     *
     * @param  list<int>  $orderIds
     */
    public function assertOrdersNotOccupied(int $agentId, array $orderIds, ?int $allowSettlementId = null): void
    {
        if ($orderIds === []) {
            return;
        }
        $commissionIds = DB::table('order_commissions')
            ->whereIn('order_id', $orderIds)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $item = DB::table('settlement_items as item')
            ->join('order_commissions as commission', 'commission.id', '=', 'item.order_commission_id')
            ->join('settlements as settlement', 'settlement.id', '=', 'item.settlement_id')
            ->whereIn('commission.order_id', $orderIds)
            ->when($allowSettlementId !== null, fn ($query) => $query->where('settlement.id', '!=', $allowSettlementId))
            ->orderBy('settlement.id')
            ->select(['settlement.id as settlement_id', 'commission.order_id'])
            ->first();
        if ($item !== null) {
            throw new DomainException(__('settlements.errors.order_occupied_by_other_settlement', [
                'order_id' => (int) $item->order_id,
                'settlement_id' => (int) $item->settlement_id,
            ]));
        }

        $lateAdjustment = SettlementAdjustment::query()
            ->whereIn('kind', ['late_order', 'late_reversal'])
            ->where(function ($query) use ($orderIds, $commissionIds): void {
                $query->whereIn('source_order_id', $orderIds);
                if ($commissionIds !== []) {
                    $query->orWhereIn('order_commission_id', $commissionIds);
                }
            })
            ->orderBy('id')
            ->first();
        if ($lateAdjustment !== null) {
            throw new DomainException(__('settlements.errors.order_occupied_by_late_adjustment', [
                'order_id' => (int) ($lateAdjustment->source_order_id ?? 0),
                'adjustment_id' => (int) $lateAdjustment->id,
            ]));
        }

        $lateCase = DB::table('settlement_late_cases')
            ->where(function ($query) use ($orderIds, $commissionIds): void {
                $query->whereIn('source_order_id', $orderIds);
                if ($commissionIds !== []) {
                    $query->orWhereIn('order_commission_id', $commissionIds);
                }
            })
            ->where('status', '!=', 'dismissed')
            ->orderBy('id')
            ->first(['id', 'source_order_id', 'status']);
        if ($lateCase !== null) {
            throw new DomainException(__('settlements.errors.order_occupied_by_late_case', [
                'order_id' => (int) $lateCase->source_order_id,
                'case_id' => (int) $lateCase->id,
            ]));
        }
    }

    /**
     * @param  Collection<int, SettlementAdjustment>  $adjustments
     * @return list<array<string, mixed>>
     */
    public function adjustmentFacts(Collection $adjustments): array
    {
        return $adjustments->map(static fn (SettlementAdjustment $adjustment): array => [
            'id' => (int) $adjustment->id,
            'key' => (string) $adjustment->adjustment_key,
            'consumption_delta_krw' => (int) $adjustment->consumption_delta_krw,
            'commission_delta_krw' => (int) $adjustment->commission_delta_krw,
            'reason' => (string) $adjustment->reason,
        ])->values()->all();
    }

    public function updateCarryForward(Settlement $settlement, int $netCommission, CarbonImmutable $periodEnd): void
    {
        $key = 'carry:settlement:'.$settlement->id;
        $carry = SettlementAdjustment::query()->where('adjustment_key', $key)->lockForUpdate()->first();
        $nextPeriodStart = $periodEnd->addDay()->startOfMonth()->toDateString();
        if ($carry !== null) {
            $target = $carry->target_settlement_id === null
                ? null
                : Settlement::query()->lockForUpdate()->find($carry->target_settlement_id);
            $expectedCarry = min(0, $netCommission);
            if ($target !== null && ! in_array($target->status, ['pending_review', 'rejected'], true)
                && (int) $carry->commission_delta_krw !== $expectedCarry) {
                throw new DomainException(__('settlements.errors.carry_forward_target_locked_target', ['id' => $target->id]));
            }
            $attributes = [];
            if ((int) $carry->commission_delta_krw !== $expectedCarry
                || $carry->eligible_period_start->toDateString() !== $nextPeriodStart) {
                $attributes = [
                    'commission_delta_krw' => $expectedCarry,
                    'eligible_period_start' => $nextPeriodStart,
                    'snapshot' => [...(array) $carry->snapshot, 'balance_krw' => $expectedCarry],
                ];
            }
            if ($carry->kind === 'unknown') {
                $attributes['kind'] = 'negative_balance_carry';
            }
            if ($attributes !== []) {
                $carry->update($attributes);
            }

            return;
        }
        if ($netCommission >= 0) {
            return;
        }

        SettlementAdjustment::query()->create([
            'agent_id' => $settlement->agent_id,
            'source_order_id' => null,
            'order_commission_id' => null,
            'original_settlement_id' => $settlement->id,
            'target_settlement_id' => null,
            'adjustment_key' => $key,
            'kind' => 'negative_balance_carry',
            'eligible_period_start' => $nextPeriodStart,
            'consumption_delta_krw' => 0,
            'commission_delta_krw' => $netCommission,
            'reason' => __('settlements.adjustments.negative_balance_carry'),
            'created_by' => null,
            'snapshot' => [
                'source' => 'negative_balance_carry',
                'source_settlement_id' => (int) $settlement->id,
                'balance_krw' => $netCommission,
            ],
        ]);
    }

    public function syncRunsForSettlement(Settlement $settlement): void
    {
        $runIds = SettlementRunMember::query()
            ->where('settlement_id', $settlement->id)
            ->pluck('settlement_run_id')
            ->map(static fn ($id): string => (string) $id)
            ->all();
        if ($settlement->settlement_run_id !== null) {
            $runIds[] = (string) $settlement->settlement_run_id;
        }
        $runIds = array_values(array_unique($runIds));
        sort($runIds);
        foreach ($runIds as $runId) {
            $run = SettlementRun::query()->lockForUpdate()->find($runId);
            if ($run !== null) {
                $this->summary->recalculate($run, allowNotification: false);
            }
        }
    }
}
