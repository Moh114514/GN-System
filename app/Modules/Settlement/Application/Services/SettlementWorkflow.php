<?php

namespace App\Modules\Settlement\Application\Services;

use App\Infrastructure\Concurrency\SettlementPeriodLock;
use App\Infrastructure\Reporting\ReportDataVersion;
use App\Infrastructure\Time\BusinessClock;
use App\Models\User;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Settlement\Infrastructure\Models\Settlement;
use App\Modules\Settlement\Infrastructure\Models\SettlementAdjustment;
use App\Modules\Settlement\Infrastructure\Models\SettlementDocument;
use App\Modules\Settlement\Infrastructure\Models\SettlementRun;
use App\Modules\Settlement\Infrastructure\Models\SettlementRunMember;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Closure;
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
        private SettlementRefreshService $refreshService,
        private SettlementHeaderConsistency $headers,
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
        $this->runFinalizationTransaction($settlementId, function () use ($settlementId, $rate, $actorId, $ipAddress, $currency): void {
            // Serialize with order writes and re-read the settlement state under
            // the agent + consumption-month mutex before checking facts.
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
            $this->assertReadyForFinalization($settlement);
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
        $this->runFinalizationTransaction($settlementId, function () use ($settlementId, $actorId, $ipAddress): void {
            $settlement = Settlement::query()->lockForUpdate()->findOrFail($settlementId);
            if ($settlement->status !== 'approved') {
                throw new DomainException(__('settlements.errors.only_approved_settle'));
            }
            $this->assertReadyForFinalization($settlement);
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

        $perform = function () use ($settlementId, $targetStatus, $reason, $actorId, $ipAddress): void {
            $settlement = Settlement::query()->lockForUpdate()->findOrFail($settlementId);
            if ($settlement->status !== 'approved') {
                throw new DomainException(__('settlements.errors.correction_not_allowed'));
            }
            if ($settlement->status === $targetStatus) {
                throw new DomainException(__('settlements.errors.same_correction_status'));
            }
            if ($targetStatus === 'settled') {
                $this->assertReadyForFinalization($settlement);
            }

            $before = $this->statusSnapshot($settlement);
            $before = [
                ...$before,
                'total_consumption_krw' => (int) $settlement->total_consumption_krw,
                'total_commission_krw' => (int) $settlement->total_commission_krw,
                'item_count' => (int) $settlement->item_count,
                'generation_status' => (string) $settlement->generation_status,
                'settlement_run_id' => $settlement->settlement_run_id,
                'snapshot' => $settlement->snapshot,
            ];
            $itemsRemoved = 0;
            $documentsRemoved = 0;
            $documentsBefore = [];
            $reservedAdjustments = [];
            $affectedRunId = '';
            if ($targetStatus === 'pending_review') {
                $member = SettlementRunMember::query()
                    ->where('settlement_id', $settlement->id)
                    ->where('settlement_run_id', $settlement->settlement_run_id)
                    ->where('outcome', 'generated')
                    ->lockForUpdate()
                    ->first();
                $otherMembers = SettlementRunMember::query()
                    ->where('settlement_id', $settlement->id)
                    ->when($member !== null, fn ($query) => $query->where('id', '!=', $member->id))
                    ->exists();
                $run = $settlement->settlement_run_id === null
                    ? null
                    : SettlementRun::query()->lockForUpdate()->find($settlement->settlement_run_id);
                if ($member === null || $otherMembers || $run === null
                    || $run->period_start->toDateString() !== $settlement->period_start->toDateString()
                    || $run->period_end->toDateString() !== $settlement->period_end->toDateString()) {
                    throw new DomainException(__('settlements.errors.correction_not_regenerable'));
                }
                $downstreamCarry = SettlementAdjustment::query()
                    ->where('adjustment_key', 'carry:settlement:'.$settlement->id)
                    ->lockForUpdate()
                    ->first();
                if ($downstreamCarry !== null && $downstreamCarry->target_settlement_id !== null) {
                    $downstream = Settlement::query()->lockForUpdate()->find($downstreamCarry->target_settlement_id);
                    if ($downstream !== null && ! in_array($downstream->status, ['pending_review', 'rejected'], true)) {
                        throw new DomainException(__('settlements.errors.downstream_carry_locked', ['id' => $downstream->id]));
                    }
                }
                $reservedAdjustments = SettlementAdjustmentEligibility::assignedTo(SettlementAdjustment::query(), (int) $settlement->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->map(static fn (SettlementAdjustment $adjustment): array => [
                        'id' => (int) $adjustment->id,
                        'key' => (string) $adjustment->adjustment_key,
                        'kind' => (string) $adjustment->kind,
                        'target_settlement_id' => $adjustment->target_settlement_id === null ? null : (int) $adjustment->target_settlement_id,
                        'reserved_target_settlement_id' => $adjustment->reserved_target_settlement_id === null ? null : (int) $adjustment->reserved_target_settlement_id,
                    ])->all();
                $documentsBefore = [];
                foreach (SettlementDocument::query()->where('settlement_id', $settlement->id)->orderBy('format')->get() as $document) {
                    $documentsBefore[] = [
                        'id' => (int) $document->id,
                        'format' => (string) $document->format,
                        'path' => (string) $document->path,
                        'sha256' => (string) $document->sha256,
                        'generated_at' => CarbonImmutable::parse((string) $document->generated_at)->toIso8601String(),
                    ];
                }
                $itemsRemoved = DB::table('settlement_items')->where('settlement_id', $settlement->id)->delete();
                // Keep target/reserved reservation intact during rollback so
                // another period cannot claim these adjustments.
                $this->documents->discard((int) $settlement->id);
                $documentsRemoved = count($documentsBefore);
                $affectedRunId = $member->settlement_run_id;
                $member->update([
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
            if ($targetStatus === 'pending_review' && $affectedRunId !== '') {
                $run = SettlementRun::query()->lockForUpdate()->find($affectedRunId);
                if ($run !== null) {
                    $this->summary->recalculate($run, allowNotification: false);
                }
            }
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
                    'documents_before' => $documentsBefore,
                    'reserved_adjustments' => $reservedAdjustments,
                ],
                causerId: $actorId,
                subject: $settlement,
                logName: 'settlement',
                event: 'status_corrected',
                ipAddress: $ipAddress,
                messageKey: 'settlements.audit.status_corrected',
            );
        };
        if ($targetStatus === 'settled') {
            $this->runFinalizationTransaction($settlementId, $perform);
        } else {
            $period = $this->periodForSettlement($settlementId);
            DB::transaction(function () use ($perform, $period): void {
                $this->calculation->lockPeriod($period['agent_id'], $period['start'], $period['end']);
                $perform();
            });
        }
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
        $this->refreshService->refresh($settlementId, $reason, $actorId, $ipAddress);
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
     * Run a finalization write under the unified period-lock order covering
     * the target settlement and every linked upstream settlement. The lock
     * scope is recomputed after locking; if a new upstream dependency appeared
     * before any row lock was taken, the empty transaction commits and retries
     * with the expanded scope instead of locking out of order.
     *
     * @param  Closure(): void  $callback
     */
    private function runFinalizationTransaction(int $settlementId, Closure $callback): void
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $scopes = $this->finalizationLockScopes($settlementId);
            $retry = false;
            DB::transaction(function () use ($settlementId, $scopes, $callback, &$retry): void {
                SettlementPeriodLock::lockScopes($scopes);
                $authoritative = $this->finalizationLockScopes($settlementId);
                if (array_diff($authoritative, $scopes) !== []) {
                    $retry = true;

                    return;
                }
                $callback();
            }, 3);
            if (! $retry) {
                return;
            }
        }
        throw new DomainException(__('settlements.errors.finalization_state_changed'));
    }

    /** @return list<string> */
    private function finalizationLockScopes(int $settlementId): array
    {
        $settlement = Settlement::query()->findOrFail($settlementId);
        $scopes = $this->calculation->lockScopesForPeriod(
            (int) $settlement->agent_id,
            CarbonImmutable::parse($settlement->period_start),
            CarbonImmutable::parse($settlement->period_end),
        );
        $sourceIds = SettlementAdjustmentEligibility::assignedTo(SettlementAdjustment::query(), $settlementId)
            ->whereNotNull('original_settlement_id')
            ->pluck('original_settlement_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->filter(static fn (int $id): bool => $id > 0 && $id !== $settlementId)
            ->values()
            ->all();
        if ($sourceIds !== []) {
            foreach (Settlement::query()->whereIn('id', $sourceIds)->get() as $source) {
                foreach ($this->calculation->lockScopesForPeriod(
                    (int) $source->agent_id,
                    CarbonImmutable::parse($source->period_start),
                    CarbonImmutable::parse($source->period_end),
                ) as $scope) {
                    $scopes[] = $scope;
                }
            }
        }
        $scopes = array_values(array_unique($scopes));
        sort($scopes, SORT_STRING);

        return $scopes;
    }

    private function assertReadyForFinalization(Settlement $settlement): void
    {
        if ($settlement->generation_status !== 'generated') {
            throw new DomainException(__('settlements.errors.generation_required'));
        }
        $header = $this->headers->check($settlement);
        if (! $header['matches']) {
            throw new DomainException(__(
                'settlements.reconciliation.issues.header_items_mismatch',
                $header['issue_parameters'],
            ));
        }
        $this->assertFresh($settlement);
        $this->assertUpstreamDependencies($settlement);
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

    private function assertUpstreamDependencies(Settlement $settlement): void
    {
        $sourceIds = SettlementAdjustmentEligibility::assignedTo(SettlementAdjustment::query(), (int) $settlement->id)
            ->whereNotNull('original_settlement_id')
            ->orderBy('id')
            ->pluck('original_settlement_id')
            ->map(static fn ($id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0 && $id !== (int) $settlement->id)
            ->unique()
            ->sort()
            ->values()
            ->all();
        if ($sourceIds === []) {
            return;
        }
        $sources = Settlement::query()
            ->whereIn('id', $sourceIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy(static fn (Settlement $source): int => (int) $source->id);
        foreach ($sourceIds as $sourceId) {
            $source = $sources->get($sourceId);
            if (! $source instanceof Settlement) {
                continue;
            }
            if (in_array($source->status, ['pending_review', 'rejected'], true)
                || in_array($source->generation_status, ['pending', 'unverified'], true)
                || ! in_array($source->status, ['approved', 'settled', 'paid', 'reconciled'], true)) {
                throw new DomainException(__('settlements.errors.upstream_settlement_pending', [
                    'id' => $source->id,
                    'settlement_id' => $source->id,
                ]));
            }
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
}
