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
