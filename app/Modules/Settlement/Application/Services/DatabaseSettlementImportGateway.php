<?php

namespace App\Modules\Settlement\Application\Services;

use App\Infrastructure\Concurrency\SettlementPeriodLock;
use App\Modules\Settlement\Application\Contracts\SettlementImportGateway;
use App\Modules\Settlement\Application\Data\CommissionImportData;
use App\Modules\Settlement\Application\Data\SettlementImportData;
use App\Modules\Settlement\Infrastructure\Models\OrderCommission;
use App\Modules\Settlement\Infrastructure\Models\Settlement;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use DomainException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class DatabaseSettlementImportGateway implements SettlementImportGateway
{
    public function __construct(private readonly SettlementWriteSupport $writeSupport) {}

    public function recordCommission(CommissionImportData $data): int
    {
        if (DB::transactionLevel() === 0) {
            return DB::transaction(fn (): int => $this->recordCommission($data), 3);
        }

        $order = DB::table('orders')->where('id', $data->orderId)->first(['agent_id', 'occurred_on']);
        $commissionId = (int) (DB::table('order_commissions')->where('order_id', $data->orderId)->value('id') ?? 0);
        $lockedLate = DB::table('settlement_late_cases')
            ->where(function ($query) use ($data, $commissionId): void {
                $query->where('source_order_id', $data->orderId);
                if ($commissionId > 0) {
                    $query->orWhere('order_commission_id', $commissionId);
                }
            })
            ->whereIn('status', ['awaiting_target', 'posted', 'offline_paid'])
            ->exists();
        if ($lockedLate) {
            throw new DomainException(__('settlements.late.errors.order_locked'));
        }
        if ($order !== null && $order->occurred_on !== null && (string) $order->occurred_on !== '') {
            $orderAgentId = $order->agent_id === null ? null : (int) $order->agent_id;
            $scopes = [];
            if ($orderAgentId !== null && $orderAgentId > 0) {
                $scopes[] = SettlementPeriodLock::forDate($orderAgentId, (string) $order->occurred_on);
            }
            if ($data->agentId > 0 && $data->agentId !== $orderAgentId) {
                $scopes[] = SettlementPeriodLock::forDate($data->agentId, (string) $order->occurred_on);
            }
            SettlementPeriodLock::lockScopes($scopes);
        }

        $commission = OrderCommission::query()->updateOrCreate(
            ['order_id' => $data->orderId],
            [
                'agent_id' => $data->agentId,
                'rate_bps' => $data->rateBps,
                'amount_krw' => $data->amountKrw,
                'rule_snapshot' => $data->ruleSnapshot,
                'override_reason' => $data->overrideReason,
                'import_batch_id' => $data->importBatchId,
            ],
        );

        return $commission->id;
    }

    public function upsertSettlement(SettlementImportData $data): int
    {
        if (DB::transactionLevel() === 0) {
            return DB::transaction(fn (): int => $this->upsertSettlement($data), 3);
        }

        SettlementPeriodLock::lockScopes($this->periodScopes($data->agentId, $data->periodStart, $data->periodEnd));

        $existing = Settlement::query()
            ->lockForUpdate()
            ->where('agent_id', $data->agentId)
            ->whereDate('period_start', $data->periodStart->toDateString())
            ->whereDate('period_end', $data->periodEnd->toDateString())
            ->first();

        $existingBatchId = $existing?->import_batch_id === null ? null : (string) $existing->import_batch_id;
        if ($existing !== null && $existingBatchId !== $data->importBatchId) {
            $hasDependencies = $this->hasSettlementDependencies($existing);
            $isProtected = $data->importBatchId !== null
                || (string) $existing->status !== 'draft'
                || (string) $existing->generation_status !== 'not_applicable'
                || $existing->settlement_run_id !== null
                || $hasDependencies;

            if ($isProtected) {
                throw new DomainException(__('settlements.errors.historical_import_conflict', [
                    'id' => $existing->id,
                    'status' => (string) $existing->status,
                ]));
            }
        }

        $attributes = [
            'settled_on' => $data->settledOn,
            'exchange_rate_krw_per_cny' => $data->exchangeRateKrwPerCny,
            'total_consumption_krw' => $data->totalConsumptionKrw,
            'total_commission_krw' => $data->totalCommissionKrw,
            'payout_amount_cny_fen' => $data->payoutAmountCnyFen,
            'status' => $data->status,
            'generation_status' => 'not_applicable',
            'generated_at' => null,
            'item_count' => 0,
            'snapshot' => [
                'source' => 'historical_import',
                ...($data->agentSnapshot === null ? [] : ['agent' => $data->agentSnapshot]),
            ],
            'import_batch_id' => $data->importBatchId,
        ];

        if ($existing !== null) {
            $existing->update($attributes);

            return (int) $existing->id;
        }

        $settlement = Settlement::query()->create([
            'agent_id' => $data->agentId,
            'period_start' => $data->periodStart,
            'period_end' => $data->periodEnd,
            ...$attributes,
        ]);

        return (int) $settlement->id;
    }

    public function materializeHistoricalItems(string $importBatchId): void
    {
        if (DB::transactionLevel() === 0) {
            DB::transaction(function () use ($importBatchId): void {
                $this->materializeHistoricalItems($importBatchId);
            }, 3);

            return;
        }

        $this->lockScopesForBatch($importBatchId);

        $settlements = Settlement::query()->where('import_batch_id', $importBatchId)->get();
        foreach ($settlements as $settlement) {
            $rows = DB::table('order_commissions as commission')
                ->join('orders as order', 'order.id', '=', 'commission.order_id')
                ->where('commission.import_batch_id', $importBatchId)
                ->where('commission.agent_id', $settlement->agent_id)
                ->whereBetween('order.occurred_on', [$settlement->period_start, $settlement->period_end])
                ->orderBy('commission.id')
                ->get([
                    'commission.id as order_commission_id',
                    'commission.amount_krw as commission_krw',
                    'commission.rule_snapshot',
                    'order.id as order_id',
                    'order.customer_id',
                    'order.project_name',
                    'order.occurred_on',
                    'order.amount_krw as consumption_krw',
                ]);
            $consumption = (int) $rows->sum('consumption_krw');
            $commission = (int) $rows->sum('commission_krw');
            if ($consumption !== (int) $settlement->total_consumption_krw || $commission !== (int) $settlement->total_commission_krw) {
                if ($rows->isNotEmpty() || (int) $settlement->total_consumption_krw !== 0 || (int) $settlement->total_commission_krw !== 0) {
                    throw new RuntimeException("历史月结 {$settlement->id} 与明细金额不一致，已阻止建立结算明细。");
                }
            }
            foreach ($rows as $row) {
                $this->writeSupport->assertOrdersNotOccupied((int) $settlement->agent_id, [(int) $row->order_id], (int) $settlement->id);
                $ruleSnapshot = is_string($row->rule_snapshot) ? json_decode($row->rule_snapshot, true, 512, JSON_THROW_ON_ERROR) : ($row->rule_snapshot ?? []);
                DB::table('settlement_items')->updateOrInsert(
                    ['settlement_id' => $settlement->id, 'order_commission_id' => $row->order_commission_id],
                    [
                        'consumption_krw' => $row->consumption_krw,
                        'commission_krw' => $row->commission_krw,
                        'rule_snapshot' => json_encode([
                            ...$ruleSnapshot,
                            'source' => 'historical_import',
                            'order' => ['id' => $row->order_id, 'customer_id' => $row->customer_id, 'project_name' => $row->project_name, 'occurred_on' => $row->occurred_on, 'completed_on' => $row->occurred_on],
                        ], JSON_THROW_ON_ERROR),
                        'import_batch_id' => $importBatchId,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ],
                );
            }
            $settlement->update(['item_count' => $rows->count()]);
        }
    }

    public function deleteImportedByBatch(string $batchId): int
    {
        if (DB::transactionLevel() === 0) {
            return DB::transaction(fn (): int => $this->deleteImportedByBatch($batchId), 3);
        }

        $this->lockScopesForBatch($batchId);
        $blockers = $this->blockers($batchId, $this->completedAtForBatch($batchId));
        if ($blockers !== []) {
            throw new RuntimeException(__('data_import.rollback_blocked', [
                'blockers' => implode('、', array_slice($blockers, 0, 50)),
            ]));
        }

        $deleted = Settlement::query()->where('import_batch_id', $batchId)->delete();
        OrderCommission::query()->where('import_batch_id', $batchId)->delete();

        return $deleted;
    }

    public function rollbackBlockers(string $batchId, DateTimeInterface $completedAt): array
    {
        return $this->blockers($batchId, $completedAt);
    }

    private function hasSettlementDependencies(Settlement $existing): bool
    {
        return DB::table('settlement_items')->where('settlement_id', $existing->id)->exists()
            || DB::table('settlement_run_members')->where('settlement_id', $existing->id)->exists()
            || DB::table('settlement_adjustments')
                ->where(function ($query) use ($existing): void {
                    $query->where('original_settlement_id', $existing->id)
                        ->orWhere('target_settlement_id', $existing->id)
                        ->orWhere('reserved_target_settlement_id', $existing->id);
                })
                ->exists()
            || DB::table('settlement_late_cases')
                ->where(function ($query) use ($existing): void {
                    $query->where('source_settlement_id', $existing->id)
                        ->orWhere('target_settlement_id', $existing->id);
                })
                ->exists();
    }

    /**
     * Block rollback while imported settlements are reviewed/settled/paid/
     * reconciled or still referenced by monthly runs, items, adjustments or
     * generated facts. The checks are independent of updated_at so historical
     * bills imported directly as paid/reconciled are protected even when they
     * were never modified after import.
     *
     * @return list<string>
     */
    private function blockers(string $batchId, ?DateTimeInterface $completedAt): array
    {
        $blockers = [];

        $settlements = DB::table('settlements')
            ->where('import_batch_id', $batchId)
            ->orderBy('id')
            ->get([
                'id',
                'status',
                'settlement_run_id',
                'reviewed_by',
                'reviewed_at',
                'settled_by',
                'confirmed_at',
                'rejection_reason',
                'payment_due_on',
                'updated_at',
            ]);
        $settlementIds = [];
        foreach ($settlements as $settlement) {
            $id = (int) $settlement->id;
            $settlementIds[] = $id;
            $status = (string) $settlement->status;
            if ($status !== 'draft') {
                $blockers[] = "settlements:{$id}:status:{$status}";
            }
            if ($settlement->reviewed_by !== null
                || $settlement->reviewed_at !== null
                || $settlement->settled_by !== null
                || $settlement->confirmed_at !== null
                || $settlement->rejection_reason !== null
                || $settlement->payment_due_on !== null) {
                $blockers[] = "settlements:{$id}:processing_facts";
            }
            if ($settlement->settlement_run_id !== null) {
                $blockers[] = "settlements:{$id}:run:{$settlement->settlement_run_id}";
            }
            if ($this->updatedAfter($settlement->updated_at, $completedAt)) {
                $blockers[] = "settlements:{$id}";
            }
        }

        $commissions = DB::table('order_commissions')
            ->where('import_batch_id', $batchId)
            ->orderBy('id')
            ->get(['id', 'updated_at']);
        $commissionIds = [];
        foreach ($commissions as $commission) {
            $id = (int) $commission->id;
            $commissionIds[] = $id;
            if ($this->updatedAfter($commission->updated_at, $completedAt)) {
                $blockers[] = "order_commissions:{$id}";
            }
        }

        $orderIds = DB::table('orders')
            ->where('import_batch_id', $batchId)
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        if ($commissionIds !== []) {
            $externalItems = DB::table('settlement_items')->whereIn('order_commission_id', $commissionIds);
            if ($settlementIds !== []) {
                $externalItems->whereNotIn('settlement_id', $settlementIds);
            }
            foreach ($externalItems->orderBy('id')->pluck('id') as $itemId) {
                $blockers[] = 'settlement_items:'.(int) $itemId;
            }
        }

        if ($settlementIds !== []) {
            $ownedItems = DB::table('settlement_items')
                ->whereIn('settlement_id', $settlementIds)
                ->orderBy('id')
                ->get(['id', 'import_batch_id', 'updated_at']);
            foreach ($ownedItems as $item) {
                $id = (int) $item->id;
                $foreign = $item->import_batch_id === null || (string) $item->import_batch_id !== $batchId;
                if ($foreign || $this->updatedAfter($item->updated_at, $completedAt)) {
                    $blockers[] = "settlement_items:{$id}";
                }
            }
        }

        $conditions = [];
        if ($settlementIds !== []) {
            $conditions[] = ['original_settlement_id', $settlementIds];
            $conditions[] = ['target_settlement_id', $settlementIds];
            $conditions[] = ['reserved_target_settlement_id', $settlementIds];
        }
        if ($commissionIds !== []) {
            $conditions[] = ['order_commission_id', $commissionIds];
        }
        if ($orderIds !== []) {
            $conditions[] = ['source_order_id', $orderIds];
        }
        if ($conditions !== []) {
            $adjustments = DB::table('settlement_adjustments');
            $adjustments->where(function ($query) use ($conditions): void {
                foreach ($conditions as $index => [$column, $values]) {
                    if ($index === 0) {
                        $query->whereIn($column, $values);
                    } else {
                        $query->orWhereIn($column, $values);
                    }
                }
            });
            foreach ($adjustments->orderBy('id')->pluck('id') as $adjustmentId) {
                $blockers[] = 'settlement_adjustments:'.(int) $adjustmentId;
            }
        }

        $lateConditions = [];
        if ($settlementIds !== []) {
            $lateConditions[] = ['source_order_id', $orderIds];
            $lateConditions[] = ['source_settlement_id', $settlementIds];
            $lateConditions[] = ['target_settlement_id', $settlementIds];
        }
        if ($commissionIds !== []) {
            $lateConditions[] = ['order_commission_id', $commissionIds];
        }
        if ($lateConditions !== []) {
            $lateCases = DB::table('settlement_late_cases')->where(function ($query) use ($lateConditions): void {
                foreach ($lateConditions as $index => [$column, $values]) {
                    if ($values === []) {
                        continue;
                    }
                    if ($index === 0) {
                        $query->whereIn($column, $values);
                    } else {
                        $query->orWhereIn($column, $values);
                    }
                }
            });
            foreach ($lateCases->orderBy('id')->pluck('id') as $lateCaseId) {
                $blockers[] = 'settlement_late_cases:'.(int) $lateCaseId;
            }
        }

        $runMemberIds = DB::table('settlement_run_members')
            ->join('settlements', 'settlements.id', '=', 'settlement_run_members.settlement_id')
            ->where('settlements.import_batch_id', $batchId)
            ->orderBy('settlement_run_members.id')
            ->pluck('settlement_run_members.id');
        foreach ($runMemberIds as $runMemberId) {
            $blockers[] = 'settlement_run_members:'.(int) $runMemberId;
        }

        return array_values(array_unique($blockers));
    }

    private function lockScopesForBatch(string $batchId): void
    {
        SettlementPeriodLock::lockScopes($this->scopesForBatch($batchId));
    }

    /**
     * Derive every protected agent + consumption-month key from the imported
     * settlements and commissions currently stored for the batch.
     *
     * @return list<string>
     */
    private function scopesForBatch(string $batchId): array
    {
        $scopes = [];

        $settlements = DB::table('settlements')
            ->where('import_batch_id', $batchId)
            ->get(['agent_id', 'period_start', 'period_end']);
        foreach ($settlements as $settlement) {
            array_push(
                $scopes,
                ...$this->periodScopes(
                    (int) $settlement->agent_id,
                    (string) $settlement->period_start,
                    (string) $settlement->period_end,
                ),
            );
        }

        $commissions = DB::table('order_commissions as commission')
            ->join('orders as order', 'order.id', '=', 'commission.order_id')
            ->where('commission.import_batch_id', $batchId)
            ->get([
                'commission.agent_id as commission_agent_id',
                'order.agent_id as order_agent_id',
                'order.occurred_on',
            ]);
        foreach ($commissions as $commission) {
            if ($commission->occurred_on === null || (string) $commission->occurred_on === '') {
                continue;
            }
            $agentIds = [];
            if ($commission->order_agent_id !== null && (int) $commission->order_agent_id > 0) {
                $agentIds[] = (int) $commission->order_agent_id;
            }
            if ($commission->commission_agent_id !== null) {
                $commissionAgentId = (int) $commission->commission_agent_id;
                if ($commissionAgentId > 0 && ! in_array($commissionAgentId, $agentIds, true)) {
                    $agentIds[] = $commissionAgentId;
                }
            }
            foreach ($agentIds as $agentId) {
                $scopes[] = SettlementPeriodLock::forDate($agentId, (string) $commission->occurred_on);
            }
        }

        return $scopes;
    }

    /**
     * @return list<string>
     */
    private function periodScopes(int $agentId, DateTimeInterface|string|null $start, DateTimeInterface|string|null $end): array
    {
        if ($agentId < 1 || $start === null || $start === '' || $end === null || $end === '') {
            return [];
        }
        try {
            $from = $this->monthOf($start);
            $to = $this->monthOf($end);
        } catch (\Throwable) {
            return [];
        }
        if ($from->gt($to)) {
            return [];
        }

        $scopes = [];
        for ($month = $from; $month->lte($to); $month = $month->addMonthNoOverflow()) {
            $scopes[] = SettlementPeriodLock::agentMonth($agentId, $month->format('Y-m'));
        }

        return $scopes;
    }

    private function monthOf(DateTimeInterface|string $value): CarbonImmutable
    {
        $date = $value instanceof DateTimeInterface
            ? CarbonImmutable::instance($value)
            : CarbonImmutable::parse($value, 'Asia/Shanghai');

        return $date->setTimezone('Asia/Shanghai')->startOfMonth();
    }

    private function completedAtForBatch(string $batchId): ?DateTimeInterface
    {
        $value = DB::table('import_batches')->where('id', $batchId)->value('completed_at');
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function updatedAfter(mixed $updatedAt, ?DateTimeInterface $completedAt): bool
    {
        if ($completedAt === null || ! is_string($updatedAt) || $updatedAt === '') {
            return false;
        }
        try {
            return CarbonImmutable::parse($updatedAt) > CarbonImmutable::instance($completedAt);
        } catch (\Throwable) {
            return false;
        }
    }
}
