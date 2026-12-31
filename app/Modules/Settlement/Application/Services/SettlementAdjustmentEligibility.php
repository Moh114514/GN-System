<?php

namespace App\Modules\Settlement\Application\Services;

use App\Modules\Settlement\Infrastructure\Models\Settlement;
use App\Modules\Settlement\Infrastructure\Models\SettlementAdjustment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Single shared predicate for adjustment ownership and reservation.
 *
 * target_settlement_id and reserved_target_settlement_id both reserve an
 * adjustment for one settlement. A rollback keeps both values so another
 * period can never claim the adjustment merely because target was cleared.
 */
final class SettlementAdjustmentEligibility
{
    /**
     * @param  Builder<SettlementAdjustment>  $query
     * @return Builder<SettlementAdjustment>
     */
    public static function claimable(Builder $query, int $agentId, CarbonImmutable $periodStart, ?int $settlementId = null): Builder
    {
        return $query
            ->where('agent_id', $agentId)
            ->whereDate('eligible_period_start', '<=', $periodStart)
            ->where(function (Builder $scope) use ($settlementId): void {
                if ($settlementId !== null) {
                    $scope->where(function (Builder $unclaimed): void {
                        $unclaimed->whereNull('target_settlement_id')
                            ->whereNull('reserved_target_settlement_id');
                    })->orWhere('target_settlement_id', $settlementId)
                        ->orWhere(function (Builder $reserved) use ($settlementId): void {
                            $reserved->whereNull('target_settlement_id')
                                ->where('reserved_target_settlement_id', $settlementId);
                        });
                } else {
                    $scope->whereNull('target_settlement_id')
                        ->whereNull('reserved_target_settlement_id');
                }
            });
    }

    /**
     * @param  Builder<SettlementAdjustment>  $query
     * @return Builder<SettlementAdjustment>
     */
    public static function assignedTo(Builder $query, int $settlementId): Builder
    {
        return $query->where(function (Builder $scope) use ($settlementId): void {
            $scope->where('target_settlement_id', $settlementId)
                ->orWhere(function (Builder $reserved) use ($settlementId): void {
                    $reserved->whereNull('target_settlement_id')
                        ->where('reserved_target_settlement_id', $settlementId);
                });
        });
    }

    /** @param Collection<int, SettlementAdjustment> $adjustments */
    public static function claimForSettlement(Settlement $settlement, Collection $adjustments): void
    {
        foreach ($adjustments as $adjustment) {
            $attributes = ['target_settlement_id' => $settlement->id];
            if ($adjustment->reserved_target_settlement_id === null) {
                $attributes['reserved_target_settlement_id'] = $settlement->id;
            }
            $adjustment->update($attributes);
        }
    }

    public static function effectiveTargetId(SettlementAdjustment $adjustment): ?int
    {
        return $adjustment->target_settlement_id !== null
            ? (int) $adjustment->target_settlement_id
            : ($adjustment->reserved_target_settlement_id !== null ? (int) $adjustment->reserved_target_settlement_id : null);
    }
}
