<?php

namespace App\Modules\Settlement\Application\Services;

use App\Infrastructure\Reporting\ReportDataVersion;
use App\Modules\Auth\Application\Contracts\PermissionChecker;
use App\Modules\Settlement\Domain\SettlementDueDate;
use App\Modules\Settlement\Infrastructure\Models\Settlement;
use App\Modules\Settlement\Infrastructure\Models\SettlementRunMember;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Throwable;

final readonly class SettlementGenerator
{
    public function __construct(
        private SettlementCalculationService $calculation,
        private SettlementRunSummaryUpdater $summary,
        private SettlementWriteSupport $support,
    ) {}

    /** Generate the settlement represented by one run member. */
    public function generate(string $memberId, ?int $legacyAgentId = null): void
    {
        app(PermissionChecker::class)->authorize('settlements.generate');
        $member = $this->resolveMember($memberId, $legacyAgentId, false);
        $run = $member->run()->firstOrFail();
        app(SettlementTaskAuthorization::class)->execute($run, fn () => $this->generateAuthorized($memberId, $legacyAgentId));
    }

    /** @param array<string, mixed>|null $authorization */
    public function generateQueued(string $memberId, ?int $legacyAgentId, ?array $authorization): void
    {
        if ($authorization === null) {
            throw new AuthorizationException('Legacy queue delivery has no authorization provenance.');
        }
        $member = $this->resolveMember($memberId, $legacyAgentId, false);
        $run = $member->run()->firstOrFail();
        app(SettlementTaskAuthorization::class)->execute($run, fn () => $this->generateAuthorized($memberId, $legacyAgentId), $authorization);
    }

    public function regenerate(int $settlementId): void
    {
        app(SettlementReadScope::class)->authorizeOperation($settlementId, 'settlements.generation.regenerate');
        $scope = Settlement::query()->findOrFail($settlementId);
        $agentId = (int) $scope->agent_id;
        $periodStart = CarbonImmutable::parse($scope->period_start);
        $periodEnd = CarbonImmutable::parse($scope->period_end);
        DB::transaction(function () use ($settlementId, $agentId, $periodStart, $periodEnd): void {
            // Acquire the agent + consumption-month mutex before taking the
            // settlement row lock, then re-read the state under both locks.
            $this->calculation->lockPeriod($agentId, $periodStart, $periodEnd);
            $settlement = Settlement::query()->lockForUpdate()->findOrFail($settlementId);
            if (! in_array($settlement->status, ['pending_review', 'rejected'], true)
                || ! in_array($settlement->generation_status, ['pending', 'unverified'], true)
                || $settlement->settlement_run_id === null) {
                throw new DomainException(__('settlements.toasts.regeneration_unavailable'));
            }
            $member = SettlementRunMember::query()
                ->where('settlement_run_id', $settlement->settlement_run_id)
                ->where('agent_id', $settlement->agent_id)
                ->lockForUpdate()
                ->first();
            if ($member === null || ! in_array($member->outcome, ['pending', 'generated'], true)) {
                throw new DomainException(__('settlements.toasts.regeneration_unavailable'));
            }
            if ($member->settlement_id !== null && (int) $member->settlement_id !== (int) $settlement->id) {
                throw new DomainException(__('settlements.toasts.regeneration_unavailable'));
            }
            $run = $member->run()->firstOrFail();
            if ($run->period_start->toDateString() !== $settlement->period_start->toDateString()
                || $run->period_end->toDateString() !== $settlement->period_end->toDateString()) {
                throw new DomainException(__('settlements.toasts.regeneration_unavailable'));
            }
            if ($member->outcome === 'generated') {
                $member->update([
                    'settlement_id' => null,
                    'outcome' => 'pending',
                    'error_message_key' => null,
                    'error_parameters' => null,
                    'processed_at' => null,
                ]);
            }
            $this->generateAuthorized((string) $member->id, null);
        });
    }

    private function generateAuthorized(string $memberId, ?int $legacyAgentId = null): void
    {
        $member = $this->resolveMember($memberId, $legacyAgentId, false);
        if (in_array($member->outcome, ['generated', 'existing'], true)) {
            return;
        }
        // Non-locking pre-read: only used to discover the lock keys. The member,
        // run and settlement rows are locked and re-read after the advisory
        // mutex is acquired below.
        $runPreview = $member->run()->firstOrFail();
        $agentId = (int) $member->agent_id;
        $periodStart = CarbonImmutable::parse($runPreview->period_start);
        $periodEnd = CarbonImmutable::parse($runPreview->period_end);
        $member->increment('attempt_count');

        $generated = false;
        DB::transaction(function () use ($memberId, $legacyAgentId, $agentId, $periodStart, $periodEnd, &$generated): void {
            $lockedScopes = $this->calculation->lockPeriod($agentId, $periodStart, $periodEnd);
            $member = $this->resolveMember($memberId, $legacyAgentId, true);
            if (in_array($member->outcome, ['generated', 'existing'], true)) {
                return;
            }

            $run = $member->run()->lockForUpdate()->firstOrFail();
            $periodStart = CarbonImmutable::parse($run->period_start);
            $periodEnd = CarbonImmutable::parse($run->period_end);
            // The run period is immutable in practice; if it ever changed
            // between the pre-read and the row lock, extend the mutex to every
            // month of the authoritative period before reading any facts.
            $this->calculation->ensurePeriodLocked((int) $member->agent_id, $periodStart, $periodEnd, $lockedScopes);
            $existing = Settlement::query()
                ->where('agent_id', $member->agent_id)
                ->whereDate('period_start', $run->period_start)
                ->whereDate('period_end', $run->period_end)
                ->lockForUpdate()
                ->first();

            if ($existing !== null && $existing->settlement_run_id !== $run->id) {
                $this->markExisting($member, $existing);

                return;
            }
            if ($existing !== null && $existing->generation_status === 'not_applicable') {
                $this->markExisting($member, $existing);

                return;
            }

            if ($existing !== null && (! in_array($existing->generation_status, ['pending', 'unverified'], true)
                || ! in_array($existing->status, ['pending_review', 'rejected'], true))) {
                return;
            }

            $calculation = $this->calculation->calculate((int) $member->agent_id, $periodStart, $periodEnd, lockAdjustments: true);
            $agent = $calculation['agent'];
            $orders = $calculation['orders'];
            $commissions = $calculation['commissions'];
            $adjustments = $calculation['adjustments'];
            $totalConsumption = (int) $calculation['total_consumption_krw'];
            $totalCommission = (int) $calculation['total_commission_krw'];
            $orderIds = array_values(array_map(static fn ($order): int => (int) $order->orderId, $orders));
            $this->support->assertOrdersNotOccupied((int) $member->agent_id, $orderIds, $existing?->id === null ? null : (int) $existing->id);

            $now = now();
            $settlement = Settlement::query()->updateOrCreate(
                ['agent_id' => $member->agent_id, 'period_start' => $periodStart, 'period_end' => $periodEnd],
                [
                    'settlement_run_id' => $run->id,
                    'payment_due_on' => SettlementDueDate::forConsumptionMonth($periodEnd),
                    'total_consumption_krw' => $totalConsumption,
                    'total_commission_krw' => $totalCommission,
                    'payout_amount_cny_fen' => 0,
                    'status' => 'pending_review',
                    'generation_status' => 'generated',
                    'generated_at' => $now,
                    'item_count' => $calculation['item_count'],
                    'snapshot' => [
                        'source' => 'phase_five_generation',
                        'agent' => ['id' => $agent->id, 'code' => $agent->code, 'name' => $agent->name],
                        'policy_system_id' => $agent->policySystemId,
                        'policy_grade' => ['id' => $agent->currentGradeId, 'name' => $agent->currentGradeName],
                        'generated_at' => $now->toIso8601String(),
                        'adjustment_count' => $adjustments->count(),
                        'adjustments' => $this->support->adjustmentFacts($adjustments),
                    ],
                    'reviewed_by' => null,
                    'reviewed_at' => null,
                    'rejection_reason' => null,
                ],
            );
            if ($adjustments->isNotEmpty()) {
                SettlementAdjustmentEligibility::claimForSettlement($settlement, $adjustments);
            }
            $this->support->updateCarryForward($settlement, $totalCommission, $periodEnd);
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

            $member->update([
                'settlement_id' => $settlement->id,
                'outcome' => 'generated',
                'error_message_key' => null,
                'error_parameters' => null,
                'processed_at' => $now,
            ]);
            $this->summary->update($run);
            $generated = true;
        }, 3);

        if ($generated) {
            app(ReportDataVersion::class)->bumpAfterCommit();
        }
    }

    /** Supports the pre-member API during the compatibility window. */
    public function markFailed(string $memberIdOrRunId, int|Throwable $agentIdOrException, ?Throwable $legacyException = null): void
    {
        $exception = $legacyException ?? ($agentIdOrException instanceof Throwable ? $agentIdOrException : null);
        if (! $exception instanceof Throwable) {
            throw new DomainException('A settlement generation failure must include an exception.');
        }
        app(SettlementFailureRecorder::class)->record(
            $memberIdOrRunId,
            $exception,
            $legacyException === null ? null : (int) $agentIdOrException,
        );
    }

    private function resolveMember(string $memberIdOrRunId, ?int $legacyAgentId, bool $forUpdate): SettlementRunMember
    {
        if ($legacyAgentId === null) {
            $query = SettlementRunMember::query();
            if ($forUpdate) {
                $query->lockForUpdate();
            }

            return $query->findOrFail((int) $memberIdOrRunId);
        }
        $query = SettlementRunMember::query()
            ->where('settlement_run_id', $memberIdOrRunId)
            ->where('agent_id', $legacyAgentId);
        if ($forUpdate) {
            $query->lockForUpdate();
        }

        return $query->first() ?? SettlementRunMember::query()->create([
            'settlement_run_id' => $memberIdOrRunId,
            'agent_id' => $legacyAgentId,
            'outcome' => 'pending',
        ]);
    }

    private function markExisting(SettlementRunMember $member, Settlement $settlement): void
    {
        $member->update([
            'settlement_id' => $settlement->id,
            'outcome' => 'existing',
            'error_message_key' => null,
            'error_parameters' => null,
            'processed_at' => now(),
        ]);
        $this->summary->update($member->run()->firstOrFail());
    }
}
