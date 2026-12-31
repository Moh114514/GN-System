<?php

namespace App\Modules\Settlement\Application\Services;

use App\Modules\Settlement\Infrastructure\Models\OrderCommission;
use App\Modules\Settlement\Infrastructure\Models\Settlement;
use App\Modules\Settlement\Infrastructure\Models\SettlementAdjustment;
use Illuminate\Support\Facades\DB;

/**
 * Read-only comparison between persisted settlement header values and the
 * persisted items + adjustments counted by the current header rules.
 */
final readonly class SettlementHeaderConsistency
{
    /**
     * @param  list<array<string, mixed>>  $orderBasis
     * @param  iterable<SettlementAdjustment|array<string, mixed>>  $assignedAdjustments
     * @return array{
     *   matches: bool,
     *   expected: array{consumption_krw: int, commission_krw: int, item_count: int},
     *   actual: array{consumption_krw: int, commission_krw: int, item_count: int},
     *   issue_parameters: array<string, int>
     * }
     */
    public function evaluate(Settlement $settlement, array $orderBasis, iterable $assignedAdjustments): array
    {
        $deltas = $this->headerAdjustmentDeltas($settlement, $assignedAdjustments);
        $orderConsumption = 0;
        $orderCommission = 0;
        foreach ($orderBasis as $order) {
            $orderConsumption += (int) $order['consumption_krw'];
            $orderCommission += (int) $order['commission_krw'];
        }
        $adjustmentConsumption = 0;
        $adjustmentCommission = 0;
        foreach ($deltas as $delta) {
            $adjustmentConsumption += $delta['consumption_delta_krw'];
            $adjustmentCommission += $delta['commission_delta_krw'];
        }
        $expected = [
            'consumption_krw' => $orderConsumption + $adjustmentConsumption,
            'commission_krw' => $orderCommission + $adjustmentCommission,
            'item_count' => count($orderBasis) + count($deltas),
        ];
        $actual = [
            'consumption_krw' => (int) $settlement->total_consumption_krw,
            'commission_krw' => (int) $settlement->total_commission_krw,
            'item_count' => (int) $settlement->item_count,
        ];

        return [
            'matches' => $actual === $expected,
            'expected' => $expected,
            'actual' => $actual,
            'issue_parameters' => [
                'settlement_id' => (int) $settlement->id,
                'header_consumption_krw' => $actual['consumption_krw'],
                'computed_consumption_krw' => $expected['consumption_krw'],
                'header_commission_krw' => $actual['commission_krw'],
                'computed_commission_krw' => $expected['commission_krw'],
                'header_item_count' => $actual['item_count'],
                'computed_item_count' => $expected['item_count'],
            ],
        ];
    }

    /**
     * Check a persisted settlement by loading its persisted items, commissions
     * and assigned adjustments using the same basis rules as reconciliation.
     *
     * @return array{
     *   matches: bool,
     *   expected: array{consumption_krw: int, commission_krw: int, item_count: int},
     *   actual: array{consumption_krw: int, commission_krw: int, item_count: int},
     *   issue_parameters: array<string, int>
     * }
     */
    public function check(Settlement $settlement): array
    {
        $items = DB::table('settlement_items')
            ->where('settlement_id', $settlement->id)
            ->orderBy('id')
            ->get();
        $commissionIds = [];
        foreach ($items as $item) {
            $commissionIds[] = (int) $item->order_commission_id;
        }
        $commissionIds = array_values(array_unique($commissionIds));
        $existingCommissionIds = $commissionIds === []
            ? []
            : OrderCommission::query()->whereIn('id', $commissionIds)->pluck('id')
                ->map(static fn ($id): int => (int) $id)->all();
        $existingCommissionIds = array_flip($existingCommissionIds);
        $basisByOrder = [];
        foreach ($items as $item) {
            $snapshot = is_string($item->rule_snapshot) ? json_decode($item->rule_snapshot, true) : $item->rule_snapshot;
            $orderId = (int) data_get($snapshot, 'order.id');
            if ($orderId <= 0 || ! isset($existingCommissionIds[(int) $item->order_commission_id])) {
                continue;
            }
            $basisByOrder[$orderId] = [
                'consumption_krw' => (int) $item->consumption_krw,
                'commission_krw' => (int) $item->commission_krw,
            ];
        }
        $assigned = SettlementAdjustmentEligibility::assignedTo(SettlementAdjustment::query(), (int) $settlement->id)
            ->orderBy('id')
            ->get();

        return $this->evaluate($settlement, array_values($basisByOrder), $assigned);
    }

    /**
     * Header adjustment deltas exactly as counted by reconciliation: use the
     * stored snapshot adjustment list when it is complete, otherwise fall back
     * to the adjustments currently assigned to the settlement.
     *
     * @param  iterable<SettlementAdjustment|array<string, mixed>>  $assignedAdjustments
     * @return list<array{consumption_delta_krw: int, commission_delta_krw: int}>
     */
    public function headerAdjustmentDeltas(Settlement $settlement, iterable $assignedAdjustments): array
    {
        $assignedDeltas = [];
        foreach ($assignedAdjustments as $adjustment) {
            $assignedDeltas[] = $this->deltaOf($adjustment);
        }
        $snapshot = $settlement->snapshot;
        if (is_array($snapshot) && array_key_exists('adjustments', $snapshot)) {
            $snapshotAdjustments = is_array($snapshot['adjustments']) ? $snapshot['adjustments'] : [];
            $snapshotDeltas = [];
            $valid = true;
            foreach ($snapshotAdjustments as $snapshotAdjustment) {
                if (! is_array($snapshotAdjustment)
                    || ! array_key_exists('consumption_delta_krw', $snapshotAdjustment)
                    || ! array_key_exists('commission_delta_krw', $snapshotAdjustment)) {
                    $valid = false;
                    break;
                }
                $snapshotDeltas[] = [
                    'consumption_delta_krw' => (int) $snapshotAdjustment['consumption_delta_krw'],
                    'commission_delta_krw' => (int) $snapshotAdjustment['commission_delta_krw'],
                ];
            }
            if ($valid) {
                return $snapshotDeltas;
            }
        }

        return $assignedDeltas;
    }

    /**
     * @param  SettlementAdjustment|array<string, mixed>  $adjustment
     * @return array{consumption_delta_krw: int, commission_delta_krw: int}
     */
    private function deltaOf(SettlementAdjustment|array $adjustment): array
    {
        if ($adjustment instanceof SettlementAdjustment) {
            return [
                'consumption_delta_krw' => (int) $adjustment->consumption_delta_krw,
                'commission_delta_krw' => (int) $adjustment->commission_delta_krw,
            ];
        }

        return [
            'consumption_delta_krw' => (int) ($adjustment['consumption_delta_krw'] ?? 0),
            'commission_delta_krw' => (int) ($adjustment['commission_delta_krw'] ?? 0),
        ];
    }
}
