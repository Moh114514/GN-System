<?php

namespace App\Modules\Settlement\Application\Services;

use App\Infrastructure\Reporting\ReportDataVersion;
use App\Infrastructure\Time\BusinessClock;
use App\Models\User;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Settlement\Infrastructure\Models\Settlement;
use App\Modules\Settlement\Infrastructure\Models\SettlementAdjustment;
use App\Modules\Settlement\Infrastructure\Models\SettlementRun;
use App\Modules\Settlement\Infrastructure\Models\SettlementRunMember;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class SettlementWorkflow
{
    /** @var list<string> */
    private const DOCUMENTABLE_STATUSES = ['approved', 'settled'];

    /** @var list<string> */
    private const HISTORICAL_DOCUMENTABLE_STATUSES = ['paid', 'reconciled'];

    public function __construct(
        private SettlementDocumentGenerator $documents,
        private AuditRecorder $audit,
        private SettlementGenerator $generator,
        private SettlementCalculationService $calculation,
        private SettlementRunSummaryUpdater $summary,
        private SettlementFreshnessChecker $freshness,
        private BusinessClock $clock,
    ) {}

    public function reject(int $settlementId, string $reason, int $actorId, ?string $ipAddress): void
    {
        app(SettlementReadScope::class)->authorizeOperation($settlementId, 'settlements.reject', $actorId);
        $reason = trim($reason);
        if ($reason === '') {
            throw new DomainException(__('settlements.errors.rejection_reason_required'));
        }
        $period = $this->periodForSettlement($settlementId);
        DB::transaction(function () use ($settlementId, $reason, $actorId, $ipAddress, $period): void {
            $this->calculation->lockPeriod($period['agent_id'], $period['start'], $period['end']);
            $settlement = Settlement::query()->lockForUpdate()->findOrFail($settlementId);
            if ($settlement->status !== 'pending_review') {
                throw new DomainException(__('settlements.errors.only_pending_review_reject'));
            }
            $settlement->update([
                'status' => 'rejected',
                'rejection_reason' => $reason,
                'reviewed_by' => $actorId,
                'reviewed_at' => now(),
            ]);
            $this->record($settlement, 'settlements.audit.rejected', 'rejected', $actorId, $ipAddress);
        });
        ReportDataVersion::bumpAfterCommit();
    }

    public function approve(int $settlementId, string $exchangeRate, int $actorId, ?string $ipAddress, string $currency = 'CNY'): void
    {
        app(SettlementReadScope::class)->authorizeOperation($settlementId, 'settlements.approve', $actorId);
        $currency = strtoupper(trim($currency));
        if (! in_array($currency, ['KRW', 'CNY'], true)) {
            throw new DomainException(__('settlements.errors.invalid_currency'));
        }
        $rate = $currency === 'CNY' ? $this->normaliseRate($exchangeRate) : null;
        $period = $this->periodForSettlement($settlementId);
        DB::transaction(function () use ($settlementId, $rate, $actorId, $ipAddress, $currency, $period): void {
            // Serialize with order writes and re-read the settlement state under
            // the agent + consumption-month mutex before checking freshness.
            $this->calculation->lockPeriod($period['agent_id'], $period['start'], $period['end']);
            $settlement = Settlement::query()->lockForUpdate()->findOrFail($settlementId);
            if (! in_array($settlement->status, ['pending_review', 'rejected'], true)) {
                throw new DomainException(__('settlements.errors.invalid_approval_status'));
            }
            if ($settlement->generation_status !== 'generated') {
                throw new DomainException(__('settlements.errors.generation_required'));
            }
            if ($currency === 'CNY') {
                $manualOverride = $settlement->exchange_rate_quote_status !== 'available'
                    || $settlement->exchange_rate_krw_per_cny === null
                    || (string) $settlement->exchange_rate_krw_per_cny !== (string) $rate;
                if ($manualOverride) {
                    app(AccessContextResolver::class)->forUserId($actorId)->authorize('config.settlement_exchange_rates.manage');
                }
            }
            $this->assertFresh($settlement);
            if ($currency === 'KRW') {
                $settlement->update([
                    'settlement_currency' => 'KRW',
                    'exchange_rate' => null,
                    'exchange_rate_krw_per_cny' => null,
                    'exchange_rate_date' => null,
                    'exchange_rate_source' => null,
                    'payout_amount_cny_fen' => 0,
                    'exchange_rate_manual_override' => false,
                    'status' => 'approved',
                    'reviewed_by' => $actorId,
                    'reviewed_at' => now(),
                    'rejection_reason' => null,
                ]);
                $this->documents->generate($settlement->fresh());
                $this->record($settlement->fresh(), 'settlements.audit.approved', 'approved', $actorId, $ipAddress, ['settlement_currency' => 'KRW']);

                return;
            }
            $manualOverride = $settlement->exchange_rate_quote_status !== 'available'
                || $settlement->exchange_rate_krw_per_cny === null
                || (string) $settlement->exchange_rate_krw_per_cny !== (string) $rate;
            $payoutFen = BigDecimal::of($settlement->total_commission_krw)
                ->dividedBy($rate, 8, RoundingMode::HalfUp)
                ->multipliedBy(100)
                ->toScale(0, RoundingMode::HalfUp)
                ->toInt();
            $payoutFen = max(0, $payoutFen);
            $settlement->update([
                'status' => 'approved',
                'settlement_currency' => 'CNY',
                'exchange_rate' => (string) $rate,
                'exchange_rate_krw_per_cny' => (string) $rate,
                'exchange_rate_date' => $settlement->exchange_rate_date?->toDateString() ?? $this->clock->now()->toDateString(),
                'exchange_rate_source' => $settlement->exchange_rate_source ?: ($manualOverride ? 'manual' : $settlement->exchange_rate_quote_source),
                'exchange_rate_manual_override' => $manualOverride,
                'payout_amount_cny_fen' => $payoutFen,
                'reviewed_by' => $actorId,
                'reviewed_at' => now(),
                'rejection_reason' => null,
            ]);
            $this->documents->generate($settlement);
            $this->record($settlement, 'settlements.audit.approved', 'approved', $actorId, $ipAddress, [
                'exchange_rate_krw_per_cny' => (string) $rate,
                'exchange_rate_quote_source' => $settlement->exchange_rate_quote_source,
                'exchange_rate_quoted_at' => $settlement->exchange_rate_quoted_at?->toIso8601String(),
                'exchange_rate_manual_override' => $manualOverride,
            ]);
        });
        ReportDataVersion::bumpAfterCommit();
    }

    public function settle(int $settlementId, int $actorId, ?string $ipAddress): void
    {
        app(SettlementReadScope::class)->authorizeOperation($settlementId, 'settlements.payment.record', $actorId);
        $period = $this->periodForSettlement($settlementId);
        DB::transaction(function () use ($settlementId, $actorId, $ipAddress, $period): void {
            $this->calculation->lockPeriod($period['agent_id'], $period['start'], $period['end']);
            $settlement = Settlement::query()->lockForUpdate()->findOrFail($settlementId);
            if ($settlement->status !== 'approved') {
                throw new DomainException(__('settlements.errors.only_approved_settle'));
            }
            $this->assertFresh($settlement);
            $settlement->update([
                'status' => 'settled',
                'settled_on' => $this->clock->now()->toDateString(),
                'settled_by' => $actorId,
                'confirmed_at' => now(),
            ]);
            $this->record($settlement, 'settlements.audit.settled', 'settled', $actorId, $ipAddress);
        });
        ReportDataVersion::bumpAfterCommit();
    }

    public function correctStatus(int $settlementId, string $targetStatus, string $reason, int $actorId, ?string $ipAddress): void
    {
        app(SettlementReadScope::class)->authorizeOperation($settlementId, 'settlements.status.correct', $actorId);
        $targetStatus = trim($targetStatus);
        $reason = trim($reason);
        if ($reason === '') {
            throw new DomainException(__('settlements.errors.correction_reason_required'));
        }
        if (! in_array($targetStatus, ['pending_review', 'approved', 'settled'], true)) {
            throw new DomainException(__('settlements.errors.invalid_correction_status'));
        }

        $period = $this->periodForSettlement($settlementId);
        DB::transaction(function () use ($settlementId, $targetStatus, $reason, $actorId, $ipAddress, $period): void {
            $this->calculation->lockPeriod($period['agent_id'], $period['start'], $period['end']);
            $settlement = Settlement::query()->lockForUpdate()->findOrFail($settlementId);
            if ($settlement->status !== 'approved') {
                throw new DomainException(__('settlements.errors.correction_not_allowed'));
            }
            if ($settlement->status === $targetStatus) {
                throw new DomainException(__('settlements.errors.same_correction_status'));
            }
            if (in_array($targetStatus, ['approved', 'settled'], true)) {
                $this->assertFresh($settlement);
            }

            $before = $this->statusSnapshot($settlement);
            $itemsRemoved = 0;
            $documentsRemoved = 0;
            if ($targetStatus === 'pending_review') {
                $itemsRemoved = DB::table('settlement_items')->where('settlement_id', $settlement->id)->delete();
                SettlementAdjustment::query()
                    ->where('target_settlement_id', $settlement->id)
                    ->update(['target_settlement_id' => null]);
                $documentsRemoved = $this->documents->discard((int) $settlement->id);
                SettlementRunMember::query()
                    ->where('settlement_id', $settlement->id)
                    ->where('outcome', 'generated')
                    ->update([
                        'settlement_id' => null,
                        'outcome' => 'pending',
                        'error_message_key' => null,
                        'error_parameters' => null,
                        'processed_at' => null,
                    ]);
            }
            $attributes = match ($targetStatus) {
                'settled' => [
                    'status' => 'settled',
                    'settled_on' => $this->clock->now()->toDateString(),
                    'settled_by' => $actorId,
                    'confirmed_at' => now(),
                ],
                default => [
                    'status' => 'pending_review',
                    'settled_on' => null,
                    'settled_by' => null,
                    'confirmed_at' => null,
                    'reviewed_by' => null,
                    'reviewed_at' => null,
                    'rejection_reason' => null,
                    'total_consumption_krw' => 0,
                    'total_commission_krw' => 0,
                    'payout_amount_cny_fen' => 0,
                    'generation_status' => 'pending',
                    'generated_at' => null,
                    'item_count' => 0,
                ],
            };
            $settlement->update($attributes);
            $settlement->refresh();
            $this->audit->record(
                description: __('settlements.audit.status_corrected'),
                properties: [
                    'settlement_id' => $settlement->id,
                    'before' => $before,
                    'after' => $this->statusSnapshot($settlement),
                    'reason' => $reason,
                    'items_removed' => $itemsRemoved,
                    'documents_removed' => $documentsRemoved,
                ],
                causerId: $actorId,
                subject: $settlement,
                logName: 'settlement',
                event: 'status_corrected',
                ipAddress: $ipAddress,
                messageKey: 'settlements.audit.status_corrected',
            );
        });
        ReportDataVersion::bumpAfterCommit();
    }

    public function regenerateDocuments(int $settlementId): void
    {
        app(SettlementReadScope::class)->authorizeOperation($settlementId, 'settlements.documents.regenerate', null);
        $settlement = Settlement::query()->findOrFail($settlementId);
        $historicalDocumentStatus = in_array($settlement->status, self::HISTORICAL_DOCUMENTABLE_STATUSES, true)
            && $settlement->generation_status === 'not_applicable';
        if (! in_array($settlement->status, self::DOCUMENTABLE_STATUSES, true) && ! $historicalDocumentStatus) {
            throw new DomainException(__('settlements.errors.only_approved_documents'));
        }
        $this->documents->generate($settlement);
    }

    public function refreshSettlement(int $settlementId, string $reason, int $actorId, ?string $ipAddress): void
    {
        app(SettlementReadScope::class)->authorizeOperation($settlementId, 'settlements.refresh', $actorId);
        $reason = trim($reason);
        if ($reason === '') {
            throw new DomainException(__('settlements.refresh.errors.reason_required'));
        }
        if (mb_strlen($reason) > 2000) {
            throw new DomainException(__('settlements.refresh.errors.reason_too_long'));
        }

        $period = $this->periodForSettlement($settlementId);
        DB::transaction(function () use ($settlementId, $reason, $actorId, $ipAddress, $period): void {
            // Lock the agent + consumption-month mutex before the settlement row
            // and adjustment locks so refresh cannot interleave with order writes
            // or another settlement operation for the same period.
            $this->calculation->lockPeriod($period['agent_id'], $period['start'], $period['end']);
            $settlement = Settlement::query()->lockForUpdate()->findOrFail($settlementId);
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
            $oldOrderIds = DB::table('settlement_items')
                ->where('settlement_id', $settlement->id)
                ->get(['rule_snapshot'])
                ->map(static function (object $item): int {
                    $snapshot = is_string($item->rule_snapshot) ? json_decode($item->rule_snapshot, true) : $item->rule_snapshot;

                    return (int) data_get($snapshot, 'order.id');
                })
                ->filter(static fn (int $id): bool => $id > 0)
                ->unique()
                ->sort()
                ->values()
                ->all();

            $periodStart = CarbonImmutable::parse($settlement->period_start);
            $periodEnd = CarbonImmutable::parse($settlement->period_end);
            $calculation = $this->calculation->calculate((int) $settlement->agent_id, $periodStart, $periodEnd, lockAdjustments: true);
            $orders = $calculation['orders'];
            $commissions = $calculation['commissions'];
            $adjustments = $calculation['adjustments'];
            $totalConsumption = $calculation['total_consumption_krw'];
            $totalCommission = $calculation['total_commission_krw'];
            $now = now();
            $snapshot = is_array($settlement->snapshot) ? $settlement->snapshot : [];
            if ($historicalImportDraft) {
                $snapshot['last_refreshed_at'] = $now->toIso8601String();
            } else {
                $snapshot['generated_at'] = $now->toIso8601String();
            }
            $snapshot['adjustments'] = $adjustments->map(static fn (SettlementAdjustment $adjustment): array => [
                'id' => (int) $adjustment->id,
                'key' => (string) $adjustment->adjustment_key,
                'consumption_delta_krw' => (int) $adjustment->consumption_delta_krw,
                'commission_delta_krw' => (int) $adjustment->commission_delta_krw,
                'reason' => (string) $adjustment->reason,
            ])->all();
            $settlement->update([
                'total_consumption_krw' => $totalConsumption,
                'total_commission_krw' => $totalCommission,
                'payout_amount_cny_fen' => 0,
                'item_count' => count($orders) + $adjustments->count(),
                'generated_at' => $historicalImportDraft ? $settlement->generated_at : $now,
                'snapshot' => $snapshot,
            ]);
            $snapshot['adjustment_count'] = $adjustments->count();
            $settlement->update(['snapshot' => $snapshot]);
            if ($adjustments->isNotEmpty()) {
                SettlementAdjustment::query()
                    ->whereKey($adjustments->modelKeys())
                    ->update(['target_settlement_id' => $settlement->id]);
            }
            DB::table('settlement_items')->where('settlement_id', $settlement->id)->delete();
            foreach ($orders as $order) {
                $commission = $commissions[$order->orderId];
                DB::table('settlement_items')->insert([
                    'settlement_id' => $settlement->id,
                    'order_commission_id' => $commission->id,
                    'consumption_krw' => $order->amountKrw,
                    'commission_krw' => $commission->amount_krw,
                    'rule_snapshot' => json_encode([
                        ...$commission->rule_snapshot,
                        'order' => [
                            'id' => $order->orderId,
                            'customer_id' => $order->customerId,
                            'project_name' => $order->projectName,
                            'occurred_on' => $order->completedOn->toDateString(),
                            'completed_on' => $order->completedOn->toDateString(),
                        ],
                    ], JSON_THROW_ON_ERROR),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
            $this->updateCarryForward($settlement, $totalCommission, $periodEnd);

            $newOrderIds = array_values(array_map(static fn ($order): int => $order->orderId, $orders));
            sort($newOrderIds);
            if ($settlement->settlement_run_id !== null) {
                $this->summary->update(SettlementRun::query()->lockForUpdate()->findOrFail($settlement->settlement_run_id));
            }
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
                    'refreshed_at' => $now->toIso8601String(),
                ],
                causerId: $actorId,
                subject: $settlement,
                logName: 'settlement',
                event: 'refreshed',
                ipAddress: $ipAddress,
                messageKey: 'settlements.refresh.audit',
            );
        }, 3);
        ReportDataVersion::bumpAfterCommit();
    }

    public function recoverUnverifiedAsHistorical(int $settlementId, string $basis, int $actorId, ?string $ipAddress): void
    {
        app(SettlementReadScope::class)->authorizeOperation($settlementId, 'settlements.recovery.historical', $actorId);
        $basis = $this->normaliseRecoveryBasis($basis);

        $period = $this->periodForSettlement($settlementId);
        DB::transaction(function () use ($settlementId, $basis, $actorId, $ipAddress, $period): void {
            $this->calculation->lockPeriod($period['agent_id'], $period['start'], $period['end']);
            $settlement = Settlement::query()->lockForUpdate()->findOrFail($settlementId);
            if ($settlement->generation_status !== 'unverified') {
                throw new DomainException(__('settlements.errors.only_unverified_recovery'));
            }
            $before = $this->generationSnapshot($settlement);
            $settlement->update([
                'generation_status' => 'not_applicable',
                'generated_at' => null,
            ]);
            $settlement->refresh();
            $this->audit->record(
                description: __('settlements.audit.generation_recovered'),
                properties: [
                    'settlement_id' => $settlement->id,
                    'recovery_action' => 'mark_not_applicable',
                    'recovery_basis' => $basis,
                    'before' => $before,
                    'after' => $this->generationSnapshot($settlement),
                ],
                causerId: $actorId,
                subject: $settlement,
                logName: 'settlement',
                event: 'generation_recovered',
                ipAddress: $ipAddress,
                messageKey: 'settlements.audit.generation_recovered',
            );
        });
    }

    public function recoverUnverifiedWithBatch(int $settlementId, string $basis, int $actorId, ?string $ipAddress): void
    {
        app(SettlementReadScope::class)->authorizeOperation($settlementId, 'settlements.recovery.batch', $actorId);
        $this->assertSuperAdmin($actorId);
        $basis = $this->normaliseRecoveryBasis($basis);

        $period = $this->periodForSettlement($settlementId);
        DB::transaction(function () use ($settlementId, $basis, $actorId, $ipAddress, $period): void {
            // Acquire the agent + period mutex before the settlement, run and
            // member row locks taken here and by the nested generator call.
            $this->calculation->lockPeriod($period['agent_id'], $period['start'], $period['end']);
            $settlement = Settlement::query()->lockForUpdate()->findOrFail($settlementId);
            if ($settlement->generation_status !== 'unverified' || ! in_array($settlement->status, ['pending_review', 'rejected'], true)) {
                throw new DomainException(__('settlements.errors.invalid_recovery_status'));
            }
            if ($settlement->settlement_run_id !== null) {
                throw new DomainException(__('settlements.errors.recovery_batch_exists'));
            }

            $run = SettlementRun::query()
                ->whereDate('period_start', $settlement->period_start)
                ->whereDate('period_end', $settlement->period_end)
                ->lockForUpdate()
                ->first();
            if ($run === null) {
                $run = SettlementRun::query()->create([
                    'period_start' => $settlement->period_start,
                    'period_end' => $settlement->period_end,
                    'trigger_source' => 'recovery',
                    'status' => 'running',
                    'total_agents' => 1,
                    'progress_key' => 'settlement:recovery:'.Str::uuid(),
                    ...app(SettlementTaskAuthorization::class)->capture('settlements.recovery.batch'),
                    'started_at' => now(),
                ]);
            }
            $run->update(app(SettlementTaskAuthorization::class)->capture('settlements.recovery.batch'));
            $before = $this->generationSnapshot($settlement);
            $settlement->update(['settlement_run_id' => $run->id]);
            $this->generator->generate((string) $run->id, (int) $settlement->agent_id);
            $settlement->refresh();
            $this->audit->record(
                description: __('settlements.audit.recovery_batch_created'),
                properties: [
                    'settlement_id' => $settlement->id,
                    'recovery_action' => 'create_recovery_run',
                    'recovery_basis' => $basis,
                    'recovery_run_id' => $run->id,
                    'before' => $before,
                    'after' => $this->generationSnapshot($settlement),
                ],
                causerId: $actorId,
                subject: $settlement,
                logName: 'settlement',
                event: 'generation_recovered',
                ipAddress: $ipAddress,
                messageKey: 'settlements.audit.recovery_batch_created',
            );
        });
    }

    /**
     * Non-locking pre-read used to choose the advisory lock scope before any
     * row lock is taken. Authoritative checks always re-read the settlement
     * with lockForUpdate() inside the transaction.
     *
     * @return array{agent_id: int, start: CarbonImmutable, end: CarbonImmutable}
     */
    private function periodForSettlement(int $settlementId): array
    {
        $settlement = Settlement::query()->findOrFail($settlementId);

        return [
            'agent_id' => (int) $settlement->agent_id,
            'start' => CarbonImmutable::parse($settlement->period_start),
            'end' => CarbonImmutable::parse($settlement->period_end),
        ];
    }

    /** @param array<string, mixed> $properties */
    private function record(Settlement $settlement, string $messageKey, string $event, int $actorId, ?string $ipAddress, array $properties = []): void
    {
        $this->audit->record(
            description: __($messageKey),
            properties: [
                'status' => $settlement->status,
                'settlement_id' => $settlement->id,
                ...$properties,
            ],
            causerId: $actorId,
            subject: $settlement,
            logName: 'settlement',
            event: $event,
            ipAddress: $ipAddress,
            messageKey: $messageKey,
        );
    }

    private function normaliseRate(string $exchangeRate): BigDecimal
    {
        try {
            $rate = BigDecimal::of(trim($exchangeRate))->toScale(6, RoundingMode::HalfUp);
        } catch (MathException) {
            throw new DomainException(__('settlements.errors.invalid_exchange_rate'));
        }
        if ($rate->isLessThanOrEqualTo(0)) {
            throw new DomainException(__('settlements.errors.positive_exchange_rate'));
        }

        return $rate;
    }

    private function assertFresh(Settlement $settlement): void
    {
        if ($this->freshness->check($settlement)->isStale()) {
            throw new DomainException(__('settlements.detail.freshness_description'));
        }
    }

    private function assertSuperAdmin(int $actorId): void
    {
        $actor = User::query()->find($actorId);
        if ($actor?->isSuperAdmin() !== true) {
            throw new DomainException(__('settlements.errors.super_admin_recovery_only'));
        }
    }

    private function normaliseRecoveryBasis(string $basis): string
    {
        $basis = trim($basis);
        if ($basis === '') {
            throw new DomainException(__('settlements.errors.recovery_basis_required'));
        }
        if (mb_strlen($basis) > 2000) {
            throw new DomainException(__('settlements.errors.recovery_basis_too_long'));
        }

        return $basis;
    }

    /** @return array{status: string, generation_status: string, generated_at: string|null, item_count: int, settlement_run_id: string|null} */
    private function generationSnapshot(Settlement $settlement): array
    {
        return [
            'status' => $settlement->status,
            'generation_status' => $settlement->generation_status,
            'generated_at' => $settlement->generated_at?->toIso8601String(),
            'item_count' => (int) $settlement->item_count,
            'settlement_run_id' => $settlement->settlement_run_id,
        ];
    }

    /** @return array{status: string, settled_on: string|null, settled_by: int|null, confirmed_at: string|null} */
    private function statusSnapshot(Settlement $settlement): array
    {
        return [
            'status' => $settlement->status,
            'settled_on' => $settlement->settled_on?->toDateString(),
            'settled_by' => $settlement->settled_by === null ? null : (int) $settlement->settled_by,
            'confirmed_at' => $settlement->confirmed_at?->toIso8601String(),
        ];
    }

    private function updateCarryForward(Settlement $settlement, int $netCommission, CarbonImmutable $periodEnd): void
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
                throw new DomainException(__('settlements.errors.carry_forward_target_locked'));
            }
            if ((int) $carry->commission_delta_krw !== $expectedCarry
                || $carry->eligible_period_start->toDateString() !== $nextPeriodStart) {
                $carry->update([
                    'commission_delta_krw' => $expectedCarry,
                    'eligible_period_start' => $nextPeriodStart,
                    'snapshot' => [...(array) $carry->snapshot, 'balance_krw' => $expectedCarry],
                ]);
            }

            return;
        }
        if ($netCommission >= 0) {
            return;
        }

        SettlementAdjustment::query()->create([
            'agent_id' => $settlement->agent_id,
            'original_settlement_id' => $settlement->id,
            'adjustment_key' => $key,
            'eligible_period_start' => $nextPeriodStart,
            'commission_delta_krw' => $netCommission,
            'reason' => __('settlements.adjustments.negative_balance_carry'),
            'snapshot' => [
                'source' => 'negative_balance_carry',
                'source_settlement_id' => (int) $settlement->id,
                'balance_krw' => $netCommission,
            ],
        ]);
    }
}
