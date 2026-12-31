<?php

namespace App\Modules\Settlement\Application\Services;

use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Customer\Application\Contracts\CustomerOrderReferenceReader;
use App\Modules\Order\Application\Contracts\ReportOrderReader;
use App\Modules\Settlement\Application\Contracts\OrderFinancialReader;
use App\Modules\Settlement\Domain\SettlementDueDate;
use App\Modules\Settlement\Infrastructure\Models\DirectOrderCommission;
use App\Modules\Settlement\Infrastructure\Models\OrderCommission;
use App\Modules\Settlement\Infrastructure\Models\SettlementAdjustment;
use App\Modules\Settlement\Infrastructure\Models\SettlementLateCase;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

final class DatabaseOrderFinancialReader implements OrderFinancialReader
{
    public function __construct(
        private readonly AccessContextResolver $access,
        private readonly CustomerOrderReferenceReader $customers,
        private readonly SettlementLateProgressService $progress,
    ) {}

    public function forOrder(int $orderId, int $customerId, ?int $currentOrderAmountKrw = null): array
    {
        abort_unless(app(ReportOrderReader::class)->visibleOrderIds([$orderId]) !== [], 404);
        $commission = OrderCommission::query()->where('order_id', $orderId)->first();
        $directCommission = DirectOrderCommission::query()->where('order_id', $orderId)->where('status', 'active')->first();
        $corrections = SettlementAdjustment::query()
            ->where('source_order_id', $orderId)
            ->whereNotNull('original_settlement_id')
            ->where('kind', 'paid_order_correction')
            ->orderBy('id')
            ->get();
        $lateCases = SettlementLateCase::query()
            ->where(function ($query) use ($orderId, $commission): void {
                $query->where('source_order_id', $orderId);
                if ($commission !== null) {
                    $query->orWhere('order_commission_id', $commission->id);
                }
            })
            ->orderBy('id')
            ->get();
        $lateLocked = $lateCases->contains(static fn (SettlementLateCase $case): bool => in_array((string) $case->status, ['awaiting_target', 'posted', 'offline_paid'], true));
        $lateProgress = $this->progress->forCases($lateCases);
        $lateTargetStatuses = $lateCases->pluck('target_settlement_id')->filter()->unique()->values()->all();
        $targetStatuses = $lateTargetStatuses === [] ? [] : DB::table('settlements')->whereIn('id', $lateTargetStatuses)->pluck('status', 'id')->all();
        $correction = $corrections->last();
        $context = $this->access->current();
        if ($directCommission !== null) {
            $this->customers->customerForOrder($customerId);
        }
        $directCommissionVisible = $directCommission !== null
            && $context->canAccess('direct.commissions.view', ownerId: (int) $directCommission->owner_id);
        $item = DB::table('settlement_items')
            ->join('settlements', 'settlements.id', '=', 'settlement_items.settlement_id')
            ->where('settlement_items.order_commission_id', $commission === null ? 0 : $commission->id)
            ->select([
                'settlements.id as settlement_id',
                'settlement_items.id as item_id',
                'settlements.period_start',
                'settlements.period_end',
                'settlements.status',
                'settlement_items.consumption_krw',
                'settlement_items.commission_krw',
            ])
            ->first();

        $snapshotState = $commission === null
            ? ['valid' => false, 'issue' => 'missing', 'rule_source' => null, 'rule_id' => null, 'effective_month' => null]
            : $this->commissionSnapshotState($commission->rule_snapshot, $commission->rate_bps, $commission->amount_krw, $item, $corrections, $currentOrderAmountKrw);
        $effectiveAfter = $correction === null ? null : data_get($correction->snapshot, 'after');
        $effectiveRate = (int) data_get($effectiveAfter, 'rate_bps', $commission === null ? 0 : $commission->rate_bps);
        $effectiveCommission = (int) data_get($effectiveAfter, 'commission_krw', $commission === null ? 0 : $commission->amount_krw);
        $effectiveOrderAmount = (int) data_get($effectiveAfter, 'amount_krw', data_get($commission?->rule_snapshot, 'order_amount_krw', 0));

        return [
            'commission_visible' => $commission !== null || $directCommissionVisible,
            'commission' => $commission !== null ? [
                'id' => (int) $commission->id,
                'rate_bps' => $effectiveRate,
                'amount_krw' => $effectiveCommission,
                'order_amount_krw' => $effectiveOrderAmount,
                'rule_source' => data_get($effectiveAfter, 'rule_source', $snapshotState['rule_source']),
                'rule_id' => data_get($effectiveAfter, 'rule_id', $snapshotState['rule_id']),
                'effective_month' => data_get($effectiveAfter, 'rule_effective_month', $snapshotState['effective_month']),
                'snapshot_valid' => $snapshotState['valid'],
                'snapshot_issue' => $snapshotState['issue'],
                'rule_snapshot' => $commission->rule_snapshot,
            ] : ($directCommission === null || ! $directCommissionVisible ? null : [
                'id' => (int) $directCommission->id,
                'rate_bps' => (int) $directCommission->rate_bps,
                'amount_krw' => (int) $directCommission->commission_amount_krw,
                'rule_snapshot' => $directCommission->rule_snapshot,
            ]),
            'settlement' => $item === null ? null : [
                'id' => (int) $item->settlement_id,
                'item_id' => (int) $item->item_id,
                'period_start' => (string) $item->period_start,
                'period_end' => (string) $item->period_end,
                'status' => (string) $item->status,
            ],
            'correction' => $correction === null ? null : [
                'delta_consumption_krw' => (int) $correction->consumption_delta_krw,
                'delta_commission_krw' => (int) $correction->commission_delta_krw,
                'eligible_period_start' => $correction->eligible_period_start->toDateString(),
                'target_settlement_id' => $correction->target_settlement_id === null ? null : (int) $correction->target_settlement_id,
                'reason' => (string) $correction->reason,
            ],
            'corrections' => $corrections->map(static fn (SettlementAdjustment $adjustment): array => [
                'id' => (int) $adjustment->id,
                'original_settlement_id' => $adjustment->original_settlement_id === null ? null : (int) $adjustment->original_settlement_id,
                'target_settlement_id' => $adjustment->target_settlement_id === null ? null : (int) $adjustment->target_settlement_id,
                'eligible_period_start' => $adjustment->eligible_period_start->toDateString(),
                'delta_consumption_krw' => (int) $adjustment->consumption_delta_krw,
                'delta_commission_krw' => (int) $adjustment->commission_delta_krw,
                'reason' => (string) $adjustment->reason,
                'actor_id' => data_get($adjustment->snapshot, 'actor_id') === null
                    ? ($adjustment->created_by === null ? null : (int) $adjustment->created_by)
                    : (int) data_get($adjustment->snapshot, 'actor_id'),
                'before' => data_get($adjustment->snapshot, 'before', []),
                'after' => data_get($adjustment->snapshot, 'after', []),
            ])->all(),
            'late_locked' => $lateLocked,
            'late_cases' => $lateCases->map(static function (SettlementLateCase $case) use ($targetStatuses, $lateProgress): array {
                $targetStatus = $case->target_settlement_id === null ? null : ($targetStatuses[(int) $case->target_settlement_id] ?? null);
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
                    'posting_progress' => $lateProgress[(int) $case->id] ?? null,
                    'revision' => (int) $case->revision,
                    'source_period_start' => $case->source_period_start->toDateString(),
                    'source_period_end' => $case->source_period_end->toDateString(),
                    'confirmed_consumption_krw' => (int) $case->confirmed_consumption_krw,
                    'confirmed_commission_krw' => (int) $case->confirmed_commission_krw,
                    'target_settlement_id' => $case->target_settlement_id === null ? null : (int) $case->target_settlement_id,
                    'target_status' => $targetStatus,
                ];
            })->all(),
        ];
    }

    public function settlementDates(array $orders): array
    {
        if ($orders === []) {
            return [];
        }

        $visible = array_intersect_key($orders, array_flip(app(ReportOrderReader::class)->visibleOrderIds(array_keys($orders))));
        $agentOrderIds = array_keys(array_filter($visible, static fn (array $order): bool => $order['source_type'] === 'agent'));
        // settlement_items is unique per (settlement, commission), so one order may belong to more than one
        // settlement. Order deterministically and keep the newest one; settlements has no voided status
        // (draft / pending_review / settled), so period + id ordering is the authoritative selection.
        $dueDates = [];
        if ($agentOrderIds !== []) {
            $settlementRows = DB::table('order_commissions')
                ->join('settlement_items', 'settlement_items.order_commission_id', '=', 'order_commissions.id')
                ->join('settlements', 'settlements.id', '=', 'settlement_items.settlement_id')
                ->whereIn('order_commissions.order_id', $agentOrderIds)
                ->orderBy('settlements.period_start')
                ->orderBy('settlements.id')
                ->get(['order_commissions.order_id', 'settlements.payment_due_on']);
            foreach ($settlementRows as $settlementRow) {
                $dueDates[(int) $settlementRow->order_id] = $settlementRow->payment_due_on;
            }
        }

        $dates = [];
        foreach ($visible as $id => $order) {
            if (array_key_exists($id, $dueDates)) {
                $dates[$id] = $dueDates[$id] === null
                    ? ['date' => null, 'state' => 'unverified']
                    : ['date' => (string) $dueDates[$id], 'state' => 'confirmed'];
            } elseif ($order['occurred_on'] !== null) {
                $dates[$id] = [
                    'date' => SettlementDueDate::forConsumptionMonth(CarbonImmutable::parse($order['occurred_on'])),
                    'state' => 'expected',
                ];
            }
        }

        return $dates;
    }

    public function lifecycleLockFacts(int $orderId): array
    {
        $orderCommission = OrderCommission::query()->where('order_id', $orderId)->first();
        $orderCommissionId = $orderCommission === null ? null : (int) $orderCommission->id;

        $settlementRefs = DB::table('order_commissions as commission')
            ->join('settlement_items as item', 'item.order_commission_id', '=', 'commission.id')
            ->join('settlements as settlement', 'settlement.id', '=', 'item.settlement_id')
            ->where('commission.order_id', $orderId)
            ->orderBy('settlement.id')
            ->orderBy('item.id')
            ->get([
                'settlement.id as settlement_id',
                'item.id as item_id',
                'settlement.status',
                'settlement.period_start',
                'settlement.period_end',
            ])
            ->map(static fn (object $row): array => [
                'settlement_id' => (int) $row->settlement_id,
                'item_id' => (int) $row->item_id,
                'status' => (string) $row->status,
                'period_start' => CarbonImmutable::parse((string) $row->period_start)->toDateString(),
                'period_end' => CarbonImmutable::parse((string) $row->period_end)->toDateString(),
            ])
            ->all();

        $settlementAdjustments = SettlementAdjustment::query()
            ->where(function ($query) use ($orderId, $orderCommissionId): void {
                $query->where('source_order_id', $orderId);
                if ($orderCommissionId !== null) {
                    $query->orWhere('order_commission_id', $orderCommissionId);
                }
            })
            ->orderBy('id')
            ->get()
            ->map(static fn (SettlementAdjustment $adjustment): array => [
                'id' => (int) $adjustment->id,
                'adjustment_key' => (string) $adjustment->adjustment_key,
                'target_settlement_id' => $adjustment->target_settlement_id === null ? null : (int) $adjustment->target_settlement_id,
                'eligible_period_start' => $adjustment->eligible_period_start->toDateString(),
                'commission_delta_krw' => (int) $adjustment->commission_delta_krw,
            ])
            ->all();
        $lifecycleLateCases = SettlementLateCase::query()
            ->where(function ($query) use ($orderId, $orderCommissionId): void {
                $query->where('source_order_id', $orderId);
                if ($orderCommissionId !== null) {
                    $query->orWhere('order_commission_id', $orderCommissionId);
                }
            })
            ->orderBy('id')
            ->get();
        $lifecycleLateProgress = $this->progress->forCases($lifecycleLateCases);
        $lateCases = $lifecycleLateCases
            ->map(static fn (SettlementLateCase $case): array => [
                'id' => (int) $case->id,
                'status' => (string) $case->status,
                'revision' => (int) $case->revision,
                'target_settlement_id' => $case->target_settlement_id === null ? null : (int) $case->target_settlement_id,
                'confirmed_consumption_krw' => (int) $case->confirmed_consumption_krw,
                'confirmed_commission_krw' => (int) $case->confirmed_commission_krw,
                'posting_progress' => $lifecycleLateProgress[(int) $case->id] ?? null,
            ])
            ->all();
        $lateLocked = collect($lateCases)->contains(static fn (array $case): bool => in_array($case['status'], ['awaiting_target', 'posted', 'offline_paid'], true));

        $bdItems = DB::table('bd_quarterly_commission_items as item')
            ->join('bd_quarterly_commissions as period', 'period.id', '=', 'item.quarterly_commission_id')
            ->where('item.order_id', $orderId)
            ->orderBy('item.id')
            ->get([
                'item.id',
                'item.quarterly_commission_id',
                'period.quarter_start',
                'period.status',
                'item.commission_krw',
                'item.bd_user_id',
            ])
            ->map(static fn (object $row): array => [
                'id' => (int) $row->id,
                'quarterly_commission_id' => (int) $row->quarterly_commission_id,
                'quarter_start' => CarbonImmutable::parse((string) $row->quarter_start)->toDateString(),
                'status' => (string) $row->status,
                'commission_krw' => (int) $row->commission_krw,
                'bd_user_id' => $row->bd_user_id === null ? null : (int) $row->bd_user_id,
            ])
            ->all();

        $bdAdjustments = DB::table('bd_commission_adjustments')
            ->where('source_order_id', $orderId)
            ->orderBy('id')
            ->get(['id', 'quarterly_commission_id', 'source_order_id', 'amount_krw'])
            ->map(static fn (object $row): array => [
                'id' => (int) $row->id,
                'quarterly_commission_id' => (int) $row->quarterly_commission_id,
                'source_order_id' => $row->source_order_id === null ? null : (int) $row->source_order_id,
                'amount_krw' => (int) $row->amount_krw,
            ])
            ->all();

        $bdLocked = collect($bdItems)->contains(static fn (array $item): bool => in_array($item['status'], ['reviewed', 'confirmed'], true))
            || $bdAdjustments !== [];

        $directCommissions = DirectOrderCommission::query()
            ->where('order_id', $orderId)
            ->orderBy('id')
            ->get();
        $directActive = $directCommissions
            ->where('status', 'active')
            ->values()
            ->map(static fn (DirectOrderCommission $commission): array => [
                'id' => (int) $commission->id,
                'owner_id' => (int) ($commission->owner_id ?? 0),
                'rate_bps' => (int) $commission->rate_bps,
                'order_amount_krw' => (int) $commission->order_amount_krw,
                'commission_amount_krw' => (int) $commission->commission_amount_krw,
                'completed_at' => $commission->completed_at->toIso8601String(),
                'rule_snapshot' => is_array($commission->getAttribute('rule_snapshot')) ? $commission->getAttribute('rule_snapshot') : null,
            ])
            ->all();
        $directVoided = $directCommissions
            ->where('status', 'voided')
            ->values()
            ->map(static fn (DirectOrderCommission $commission): array => [
                'id' => (int) $commission->id,
                'owner_id' => (int) ($commission->owner_id ?? 0),
                'rate_bps' => (int) $commission->rate_bps,
                'order_amount_krw' => (int) $commission->order_amount_krw,
                'commission_amount_krw' => (int) $commission->commission_amount_krw,
                'completed_at' => $commission->completed_at->toIso8601String(),
                'rule_snapshot' => is_array($commission->getAttribute('rule_snapshot')) ? $commission->getAttribute('rule_snapshot') : null,
                'void_reason' => $commission->void_reason === null ? null : (string) $commission->void_reason,
            ])
            ->all();

        return [
            'settlement_refs' => $settlementRefs,
            'settlement_adjustments' => $settlementAdjustments,
            'late_cases' => $lateCases,
            'late_locked' => $lateLocked,
            'bd_locked' => $bdLocked,
            'bd_items' => $bdItems,
            'bd_adjustments' => $bdAdjustments,
            'direct_commission' => [
                'active' => $directActive,
                'voided' => $directVoided,
            ],
            'order_commission' => $orderCommission === null ? null : [
                'id' => (int) $orderCommission->id,
                'agent_id' => (int) $orderCommission->agent_id,
                'rate_bps' => (int) $orderCommission->rate_bps,
                'amount_krw' => (int) $orderCommission->amount_krw,
                'rule_snapshot' => is_array($orderCommission->getAttribute('rule_snapshot')) ? $orderCommission->getAttribute('rule_snapshot') : null,
                'override_reason' => $orderCommission->getAttribute('override_reason') === null
                    ? null
                    : (string) $orderCommission->getAttribute('override_reason'),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $ruleSnapshot
     * @param  Collection<int, SettlementAdjustment>  $corrections
     * @return array{valid: bool, issue: string|null, rule_source: string|null, rule_id: int|null, effective_month: string|null}
     */
    private function commissionSnapshotState(?array $ruleSnapshot, int $rateBps, int $commissionKrw, ?object $settlementItem, Collection $corrections, ?int $currentOrderAmountKrw): array
    {
        $ruleSource = data_get($ruleSnapshot, 'rule_source', data_get($ruleSnapshot, 'source'));
        $ruleId = data_get($ruleSnapshot, 'rule_id');
        $effectiveMonth = data_get($ruleSnapshot, 'rule_effective_month');
        $snapshotRate = data_get($ruleSnapshot, 'rate_bps');
        $snapshotAmount = data_get($ruleSnapshot, 'order_amount_krw');
        $snapshotCommission = data_get($ruleSnapshot, 'commission_amount_krw');
        $firstCorrection = $corrections->first();
        $baseAmount = $settlementItem !== null
            ? (int) $settlementItem->consumption_krw
            : (int) data_get($firstCorrection?->snapshot, 'before.amount_krw', $currentOrderAmountKrw ?? $snapshotAmount ?? 0);
        $baseCommission = $settlementItem !== null
            ? (int) $settlementItem->commission_krw
            : $commissionKrw;

        $historicalImport = $ruleSource === 'historical_import';
        $snapshotAmount ??= $baseAmount;
        $snapshotCommission ??= $baseCommission;
        $valid = is_string($ruleSource)
            && $ruleSource !== ''
            && ($historicalImport || (is_numeric($ruleId) && (int) $ruleId > 0))
            && ($historicalImport || (is_string($effectiveMonth) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $effectiveMonth) === 1))
            && is_numeric($snapshotRate)
            && (int) $snapshotRate === $rateBps
            && is_numeric($snapshotAmount)
            && (int) $snapshotAmount === $baseAmount
            && is_numeric($snapshotCommission)
            && (int) $snapshotCommission === $baseCommission
            && $this->commissionAmount($baseAmount, $rateBps) === $baseCommission;

        $lastAfter = $corrections->last() === null ? null : data_get($corrections->last()->snapshot, 'after');
        if ($valid && $lastAfter !== null) {
            $latestAmount = data_get($lastAfter, 'amount_krw');
            $latestCommission = data_get($lastAfter, 'commission_krw');
            $latestRate = data_get($lastAfter, 'rate_bps');
            $latestMonth = data_get($lastAfter, 'rule_effective_month');
            $valid = is_numeric($latestAmount)
                && is_numeric($latestCommission)
                && is_numeric($latestRate)
                && is_string(data_get($lastAfter, 'rule_source'))
                && (string) data_get($lastAfter, 'rule_source') !== ''
                && (data_get($lastAfter, 'rule_source') === 'historical_import'
                    || (is_numeric(data_get($lastAfter, 'rule_id')) && (int) data_get($lastAfter, 'rule_id') > 0))
                && (data_get($lastAfter, 'rule_source') === 'historical_import'
                    || (is_string($latestMonth) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $latestMonth) === 1))
                && $this->commissionAmount((int) $latestAmount, (int) $latestRate) === (int) $latestCommission;
        }

        if ($valid && $currentOrderAmountKrw !== null) {
            $effectiveAmount = $lastAfter === null ? $baseAmount : (int) data_get($lastAfter, 'amount_krw', 0);
            $valid = $effectiveAmount === $currentOrderAmountKrw;
        }

        return [
            'valid' => $valid,
            'issue' => $valid ? null : 'incomplete_or_inconsistent',
            'rule_source' => is_string($ruleSource) ? $ruleSource : null,
            'rule_id' => is_numeric($ruleId) ? (int) $ruleId : null,
            'effective_month' => is_string($effectiveMonth) ? $effectiveMonth : null,
        ];
    }

    private function commissionAmount(int $orderAmountKrw, int $rateBps): int
    {
        return BigDecimal::of($orderAmountKrw)
            ->multipliedBy($rateBps)
            ->dividedBy(10000, 0, RoundingMode::HalfUp)
            ->toInt();
    }
}
