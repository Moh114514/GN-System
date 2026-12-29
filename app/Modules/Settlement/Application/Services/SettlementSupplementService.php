<?php

namespace App\Modules\Settlement\Application\Services;

use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Settlement\Domain\SettlementDueDate;
use App\Modules\Settlement\Infrastructure\Models\Settlement;
use App\Modules\Settlement\Infrastructure\Models\SettlementAdjustment;
use App\Modules\Settlement\Infrastructure\Models\SettlementRun;
use App\Modules\Settlement\Infrastructure\Models\SettlementRunMember;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Create a missing agent bill inside an existing completed run, or link an
 * already existing legal bill without touching its content. Callers own the
 * transaction, period mutex and employee authorization.
 */
final readonly class SettlementSupplementService
{
    public function __construct(
        private SettlementCalculationService $calculation,
        private SettlementWriteSupport $support,
        private SettlementRunSummaryUpdater $summary,
        private AuditRecorder $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $auditContext
     * @return array{settlement: Settlement, run: SettlementRun, outcome: string, before: array<string, mixed>, after: array<string, mixed>}
     */
    public function supplementLocked(SettlementRun $run, int $agentId, string $reason, int $actorId, ?string $ipAddress, array $auditContext = []): array
    {
        $this->assertRunReady($run);
        $run = SettlementRun::query()->lockForUpdate()->findOrFail($run->id);
        $periodStart = CarbonImmutable::parse($run->period_start);
        $periodEnd = CarbonImmutable::parse($run->period_end);
        $member = SettlementRunMember::query()
            ->where('settlement_run_id', $run->id)
            ->where('agent_id', $agentId)
            ->lockForUpdate()
            ->first();
        if ($member !== null) {
            throw new DomainException(__('settlements.errors.supplement_member_exists'));
        }
        $existing = Settlement::query()
            ->where('agent_id', $agentId)
            ->whereDate('period_start', $run->period_start)
            ->whereDate('period_end', $run->period_end)
            ->lockForUpdate()
            ->first();
        if ($existing !== null) {
            throw new DomainException(__('settlements.errors.supplement_settlement_exists'));
        }
        if (! in_array($agentId, $this->calculation->eligibleAgentIds($periodStart, $periodEnd), true)) {
            throw new DomainException(__('settlements.errors.supplement_agent_ineligible'));
        }

        $calculation = $this->calculation->calculate($agentId, $periodStart, $periodEnd, lockAdjustments: true);
        $agent = $calculation['agent'];
        $orders = $calculation['orders'];
        $commissions = $calculation['commissions'];
        $adjustments = $calculation['adjustments'];
        $orderIds = array_values(array_map(static fn ($order): int => (int) $order->orderId, $orders));
        $this->support->assertOrdersNotOccupied($agentId, $orderIds, null);

        $now = now();
        $settlement = Settlement::query()->create([
            'agent_id' => $agentId,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'settlement_run_id' => $run->id,
            'payment_due_on' => SettlementDueDate::forConsumptionMonth($periodEnd),
            'total_consumption_krw' => (int) $calculation['total_consumption_krw'],
            'total_commission_krw' => (int) $calculation['total_commission_krw'],
            'payout_amount_cny_fen' => 0,
            'status' => 'pending_review',
            'generation_status' => 'generated',
            'generated_at' => $now,
            'item_count' => (int) $calculation['item_count'],
            'snapshot' => [
                'source' => 'phase_five_generation',
                'agent' => ['id' => $agent->id, 'code' => $agent->code, 'name' => $agent->name],
                'policy_system_id' => $agent->policySystemId,
                'policy_grade' => ['id' => $agent->currentGradeId, 'name' => $agent->currentGradeName],
                'generated_at' => $now->toIso8601String(),
                'adjustment_count' => $adjustments->count(),
                'adjustments' => $this->support->adjustmentFacts($adjustments),
                'supplement' => [
                    'run_id' => $run->id,
                    'actor_id' => $actorId,
                    'reason' => $reason,
                    'at' => $now->toIso8601String(),
                ],
            ],
        ]);
        if ($adjustments->isNotEmpty()) {
            SettlementAdjustmentEligibility::claimForSettlement($settlement, $adjustments);
        }
        $this->support->updateCarryForward($settlement, (int) $calculation['total_commission_krw'], $periodEnd);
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
        );
        try {
            SettlementRunMember::query()->create([
                'settlement_run_id' => $run->id,
                'agent_id' => $agentId,
                'settlement_id' => $settlement->id,
                'outcome' => 'generated',
                'processed_at' => $now,
            ]);
        } catch (QueryException $exception) {
            if ($this->isUniqueViolation($exception)) {
                throw new DomainException(__('settlements.errors.supplement_member_exists'));
            }
            throw $exception;
        }
        $run = $this->summary->recalculate($run, allowNotification: false);
        $settlement->refresh();
        $this->audit->record(
            description: __('settlements.audit.supplemented'),
            properties: [
                'settlement_id' => $settlement->id,
                'settlement_run_id' => $run->id,
                'agent_id' => $agentId,
                'reason' => $reason,
                'before' => null,
                'after' => [
                    'item_count' => (int) $settlement->item_count,
                    'total_consumption' => (int) $settlement->total_consumption_krw,
                    'total_commission' => (int) $settlement->total_commission_krw,
                ],
                'order_ids' => $orderIds,
                'adjustment_ids' => $adjustments->modelKeys(),
                'generated_at' => $now->toIso8601String(),
                ...$auditContext,
            ],
            causerId: $actorId,
            subject: $settlement,
            logName: 'settlement',
            event: 'supplemented',
            ipAddress: $ipAddress,
            messageKey: 'settlements.audit.supplemented',
        );

        return [
            'settlement' => $settlement->fresh(),
            'run' => $run,
            'outcome' => 'generated',
            'before' => ['exists' => false, 'member' => false],
            'after' => [
                'settlement_id' => (int) $settlement->id,
                'item_count' => (int) $settlement->item_count,
                'total_consumption' => (int) $settlement->total_consumption_krw,
                'total_commission' => (int) $settlement->total_commission_krw,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $auditContext
     * @return array{settlement: Settlement, run: SettlementRun, outcome: string, before: array<string, mixed>, after: array<string, mixed>}
     */
    public function linkLocked(SettlementRun $run, int $agentId, string $reason, int $actorId, ?string $ipAddress, array $auditContext = []): array
    {
        $this->assertRunReady($run);
        $run = SettlementRun::query()->lockForUpdate()->findOrFail($run->id);
        $member = SettlementRunMember::query()
            ->where('settlement_run_id', $run->id)
            ->where('agent_id', $agentId)
            ->lockForUpdate()
            ->first();
        if ($member !== null) {
            throw new DomainException(__('settlements.errors.link_member_exists'));
        }
        $settlement = Settlement::query()
            ->where('agent_id', $agentId)
            ->whereDate('period_start', $run->period_start)
            ->whereDate('period_end', $run->period_end)
            ->lockForUpdate()
            ->first();
        if ($settlement === null) {
            throw new DomainException(__('settlements.errors.link_settlement_missing'));
        }
        if ($settlement->settlement_run_id !== null && $settlement->settlement_run_id !== $run->id) {
            throw new DomainException(__('settlements.errors.link_other_run'));
        }
        $snapshotAgentId = data_get($settlement->snapshot, 'agent.id');
        if ($snapshotAgentId !== null && (int) $snapshotAgentId !== $agentId) {
            throw new DomainException(__('settlements.errors.link_attribution_conflict'));
        }

        if ($settlement->settlement_run_id === $run->id) {
            $provenGenerated = $settlement->generation_status === 'generated'
                && data_get($settlement->snapshot, 'source') === 'phase_five_generation'
                && $settlement->generated_at !== null
                && $this->headerMatchesItems($settlement);
            if (! $provenGenerated) {
                throw new DomainException(__('settlements.errors.link_evidence_insufficient'));
            }
            $outcome = 'generated';
        } else {
            $provenIndependent = $settlement->settlement_run_id === null
                && ($settlement->generation_status === 'not_applicable'
                    || $settlement->import_batch_id !== null
                    || data_get($settlement->snapshot, 'source') === 'historical_import'
                    || in_array($settlement->status, ['draft', 'paid', 'reconciled'], true));
            if (! $provenIndependent) {
                throw new DomainException(__('settlements.errors.link_evidence_insufficient'));
            }
            $outcome = 'existing';
        }

        SettlementRunMember::query()->create([
            'settlement_run_id' => $run->id,
            'agent_id' => $agentId,
            'settlement_id' => $settlement->id,
            'outcome' => $outcome,
            'processed_at' => now(),
        ]);
        $run = $this->summary->recalculate($run, allowNotification: false);
        $this->audit->record(
            description: __('settlements.audit.linked'),
            properties: [
                'settlement_id' => $settlement->id,
                'settlement_run_id' => $run->id,
                'agent_id' => $agentId,
                'outcome' => $outcome,
                'reason' => $reason,
                'before' => ['member' => false],
                'after' => ['member' => true, 'outcome' => $outcome],
                ...$auditContext,
            ],
            causerId: $actorId,
            subject: $settlement,
            logName: 'settlement',
            event: 'linked',
            ipAddress: $ipAddress,
            messageKey: 'settlements.audit.linked',
        );

        return [
            'settlement' => $settlement->fresh(),
            'run' => $run,
            'outcome' => $outcome,
            'before' => ['member' => false],
            'after' => ['member' => true, 'outcome' => $outcome],
        ];
    }

    private function assertRunReady(SettlementRun $run): void
    {
        if ($run->status !== 'completed') {
            throw new DomainException(__('settlements.errors.run_not_ready_for_supplement'));
        }
        $blocked = SettlementRunMember::query()
            ->where('settlement_run_id', $run->id)
            ->whereIn('outcome', ['pending', 'failed'])
            ->exists();
        if ($blocked) {
            throw new DomainException(__('settlements.errors.run_has_unfinished_members'));
        }
    }

    private function headerMatchesItems(Settlement $settlement): bool
    {
        $items = DB::table('settlement_items')->where('settlement_id', $settlement->id)->get();
        $adjustments = SettlementAdjustmentEligibility::assignedTo(
            SettlementAdjustment::query(),
            (int) $settlement->id,
        )->get();
        if (count($items) + $adjustments->count() !== (int) $settlement->item_count) {
            return false;
        }
        $consumption = (int) $items->sum('consumption_krw') + (int) $adjustments->sum('consumption_delta_krw');
        $commission = (int) $items->sum('commission_krw') + (int) $adjustments->sum('commission_delta_krw');

        return $consumption === (int) $settlement->total_consumption_krw
            && $commission === (int) $settlement->total_commission_krw;
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return (string) $exception->getCode() === '23505'
            || str_contains($exception->getMessage(), 'SQLSTATE[23505]');
    }
}
