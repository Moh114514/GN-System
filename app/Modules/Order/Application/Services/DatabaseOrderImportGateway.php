<?php

namespace App\Modules\Order\Application\Services;

use App\Infrastructure\Concurrency\SettlementPeriodLock;
use App\Modules\Order\Application\Contracts\OrderImportGateway;
use App\Modules\Order\Application\Data\OrderImportData;
use App\Modules\Order\Infrastructure\Models\Appointment;
use App\Modules\Order\Infrastructure\Models\Order;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class DatabaseOrderImportGateway implements OrderImportGateway
{
    public function upsertOrder(OrderImportData $data): int
    {
        if (DB::transactionLevel() === 0) {
            return DB::transaction(fn (): int => $this->upsertOrder($data), 3);
        }

        SettlementPeriodLock::lockScopes([SettlementPeriodLock::forDate($data->agentId, $data->completedOn)]);

        $appointmentId = null;
        if ($data->scheduledAt !== null) {
            $appointment = Appointment::query()->firstOrCreate(
                [
                    'customer_id' => $data->customerId,
                    'institution_id' => $data->institutionId,
                    'scheduled_at' => $data->scheduledAt,
                ],
                [
                    'treatment_project_snapshot' => $data->projectName,
                    'translator_name' => $data->translatorName,
                    'status' => 'completed',
                    'notes' => $data->notes,
                    'import_batch_id' => $data->importBatchId,
                ],
            );
            $appointmentId = $appointment->id;
        }

        $order = Order::query()->updateOrCreate(
            [
                'customer_id' => $data->customerId,
                'institution_id' => $data->institutionId,
                'completed_on' => $data->completedOn,
                'occurred_on' => $data->completedOn,
                'amount_krw' => $data->amountKrw,
            ],
            [
                'appointment_id' => $appointmentId,
                'agent_id' => $data->agentId,
                'project_name' => $data->projectName,
                'treatment_project_snapshot' => $data->projectName,
                'translator_name' => $data->translatorName,
                'status' => 'completed',
                'completed_at' => CarbonImmutable::parse($data->completedOn->toDateString().' 00:00:00', 'Asia/Shanghai'),
                'completion_precision' => 'date',
                'notes' => $data->notes,
                'import_batch_id' => $data->importBatchId,
            ],
        );

        return $order->id;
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

        $deleted = Order::withTrashed()->where('import_batch_id', $batchId)->forceDelete();
        Appointment::query()->where('import_batch_id', $batchId)->delete();

        return $deleted;
    }

    public function rollbackBlockers(string $batchId, DateTimeInterface $completedAt): array
    {
        return $this->blockers($batchId, $completedAt);
    }

    /**
     * Block rollback when imported orders were modified or are referenced by
     * settlement facts, BD commission facts, lifecycle snapshots, reminders or
     * direct commissions. Deletion would either fail with a foreign-key error
     * or silently detach/null the referencing fact, so every reference is
     * reported before anything is deleted.
     *
     * @return list<string>
     */
    private function blockers(string $batchId, ?DateTimeInterface $completedAt): array
    {
        $blockers = [];

        $orders = DB::table('orders')
            ->where('import_batch_id', $batchId)
            ->orderBy('id')
            ->get(['id', 'customer_id', 'status', 'record_status', 'cancelled_at', 'deleted_at', 'updated_at']);
        $orderIds = [];
        $customerIds = [];
        foreach ($orders as $order) {
            $id = (int) $order->id;
            $orderIds[] = $id;
            $customerId = (int) $order->customer_id;
            if ($customerId > 0 && ! in_array($customerId, $customerIds, true)) {
                $customerIds[] = $customerId;
            }
            if ($this->updatedAfter($order->updated_at, $completedAt)) {
                $blockers[] = "orders:{$id}";
            }
            if ((string) $order->status !== 'completed'
                || (string) $order->record_status !== 'active'
                || $order->cancelled_at !== null
                || $order->deleted_at !== null) {
                $blockers[] = "orders:{$id}:state";
            }
        }

        $appointments = DB::table('appointments')
            ->where('import_batch_id', $batchId)
            ->orderBy('id')
            ->get(['id', 'updated_at']);
        $appointmentIds = [];
        foreach ($appointments as $appointment) {
            $id = (int) $appointment->id;
            $appointmentIds[] = $id;
            if ($this->updatedAfter($appointment->updated_at, $completedAt)) {
                $blockers[] = "appointments:{$id}";
            }
        }

        $commissionIds = DB::table('order_commissions')
            ->where('import_batch_id', $batchId)
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
        if ($orderIds !== []) {
            $orderCommissions = DB::table('order_commissions')
                ->whereIn('order_id', $orderIds)
                ->orderBy('id')
                ->get(['id', 'import_batch_id']);
            foreach ($orderCommissions as $commission) {
                $id = (int) $commission->id;
                if (! in_array($id, $commissionIds, true)) {
                    $commissionIds[] = $id;
                }
                if ($commission->import_batch_id === null || (string) $commission->import_batch_id !== $batchId) {
                    $blockers[] = "order_commissions:{$id}";
                }
            }
        }

        if ($orderIds !== []) {
            $snapshots = DB::table('order_lifecycle_snapshots')
                ->whereIn('order_id', $orderIds)
                ->orderBy('id')
                ->pluck('id');
            if ($snapshots->isNotEmpty()) {
                $blockers[] = sprintf(
                    'order_lifecycle_snapshots:%d 条（样本: %s）',
                    $snapshots->count(),
                    $snapshots->take(10)->implode(', '),
                );
            }

            foreach (DB::table('bd_quarterly_commission_items')->whereIn('order_id', $orderIds)->orderBy('id')->pluck('id') as $bdItemId) {
                $blockers[] = 'bd_quarterly_commission_items:'.(int) $bdItemId;
            }
            foreach (DB::table('bd_commission_adjustments')->whereIn('source_order_id', $orderIds)->orderBy('id')->pluck('id') as $bdAdjustmentId) {
                $blockers[] = 'bd_commission_adjustments:'.(int) $bdAdjustmentId;
            }
            foreach (DB::table('direct_order_commissions')->whereIn('order_id', $orderIds)->orderBy('id')->pluck('id') as $directCommissionId) {
                $blockers[] = 'direct_order_commissions:'.(int) $directCommissionId;
            }
        }

        $reminderConditions = [];
        if ($orderIds !== []) {
            $reminderConditions[] = ['order_id', $orderIds];
        }
        if ($appointmentIds !== []) {
            $reminderConditions[] = ['appointment_id', $appointmentIds];
        }
        if ($customerIds !== []) {
            $reminderConditions[] = ['customer_id', $customerIds];
        }
        if ($reminderConditions !== []) {
            $reminders = DB::table('reminders');
            $reminders->where(function ($query) use ($reminderConditions): void {
                foreach ($reminderConditions as $index => [$column, $values]) {
                    if ($index === 0) {
                        $query->whereIn($column, $values);
                    } else {
                        $query->orWhereIn($column, $values);
                    }
                }
            });
            foreach ($reminders->orderBy('id')->pluck('id') as $reminderId) {
                $blockers[] = 'reminders:'.(int) $reminderId;
            }
        }

        $settlementIds = DB::table('settlements')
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

        $adjustmentConditions = [];
        if ($orderIds !== []) {
            $adjustmentConditions[] = ['source_order_id', $orderIds];
        }
        if ($commissionIds !== []) {
            $adjustmentConditions[] = ['order_commission_id', $commissionIds];
        }
        if ($adjustmentConditions !== []) {
            $adjustments = DB::table('settlement_adjustments');
            $adjustments->where(function ($query) use ($adjustmentConditions): void {
                foreach ($adjustmentConditions as $index => [$column, $values]) {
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
        if ($orderIds !== []) {
            $lateConditions[] = ['source_order_id', $orderIds];
        }
        if ($commissionIds !== []) {
            $lateConditions[] = ['order_commission_id', $commissionIds];
        }
        if ($lateConditions !== []) {
            $lateCases = DB::table('settlement_late_cases');
            $lateCases->where(function ($query) use ($lateConditions): void {
                foreach ($lateConditions as $index => [$column, $values]) {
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

        return array_values(array_unique($blockers));
    }

    private function lockScopesForBatch(string $batchId): void
    {
        SettlementPeriodLock::lockScopes($this->scopesForBatch($batchId));
    }

    /**
     * Derive every protected agent + consumption-month key from the imported
     * orders and commissions currently stored for the batch.
     *
     * @return list<string>
     */
    private function scopesForBatch(string $batchId): array
    {
        $scopes = [];

        $orders = DB::table('orders')
            ->where('import_batch_id', $batchId)
            ->get(['agent_id', 'occurred_on']);
        foreach ($orders as $order) {
            if ($order->agent_id === null || $order->occurred_on === null || (string) $order->occurred_on === '') {
                continue;
            }
            $scopes[] = SettlementPeriodLock::forDate((int) $order->agent_id, (string) $order->occurred_on);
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
