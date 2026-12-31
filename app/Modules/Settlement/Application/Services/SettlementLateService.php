<?php

namespace App\Modules\Settlement\Application\Services;

use App\Infrastructure\Concurrency\SettlementPeriodLock;
use App\Infrastructure\Reporting\ReportDataVersion;
use App\Infrastructure\Time\BusinessClock;
use App\Modules\Agent\Application\Contracts\AgentReferenceReader;
use App\Modules\Agent\Application\Contracts\SettlementAgentGateway;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Data\AccessContext;
use App\Modules\Order\Application\Data\SettlementPeriodOrderFactData;
use App\Modules\Settlement\Infrastructure\Models\OrderCommission;
use App\Modules\Settlement\Infrastructure\Models\Settlement;
use App\Modules\Settlement\Infrastructure\Models\SettlementAdjustment;
use App\Modules\Settlement\Infrastructure\Models\SettlementLateCase;
use App\Modules\Settlement\Infrastructure\Models\SettlementLateCaseEvent;
use App\Modules\Settlement\Infrastructure\Models\SettlementLateRequest;
use App\Modules\Settlement\Infrastructure\Models\SettlementRun;
use App\Modules\Settlement\Infrastructure\Models\SettlementUpdatePreview;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Phase 2 late/missed-order workflow: submit, finance review, offline payment
 * confirmation, target selection, posting, later revision and reversal.
 */
final readonly class SettlementLateService
{
    private const PREVIEW_VERSION = 2;

    public function __construct(
        private SettlementCoverageReader $coverage,
        private SettlementReconciliationService $reconciliation,
        private SettlementCalculationService $calculation,
        private SettlementRefreshService $refresh,
        private SettlementLateProgressService $progress,
        private SettlementReadScope $scope,
        private AccessContextResolver $access,
        private AuditRecorder $audit,
        private BusinessClock $clock,
    ) {}

    public function submitCase(int $orderId, string $reason, ?string $sourcePeriodEnd = null, ?string $evidenceReference = null): SettlementLateCase
    {
        $context = $this->access->current();
        $context->authorize('settlements.view');
        $reason = $this->normaliseReason($reason);
        $source = $this->resolveSourceForOrder($orderId, $sourcePeriodEnd);
        $context->authorizeResource('settlements.view', agentId: $source['agent_id']);
        $context->authorizeResource('settlements.late.submit', agentId: $source['agent_id']);
        $this->assertWritesEnabled();
        if ($context->userId === null) {
            throw new AuthorizationException('Late case submission requires an employee.');
        }

        $coverage = $this->coverage->inspectPeriod($source['period_end'], $source['run_id']);
        $row = collect($coverage['rows'])->first(static fn (array $r): bool => (int) $r['order_id'] === $orderId);
        if ($row === null) {
            throw new DomainException(__('settlements.late.errors.order_not_in_coverage'));
        }
        $existing = SettlementLateCase::query()->where('source_order_id', $orderId)->first();
        if ($existing !== null) {
            throw new DomainException(__('settlements.late.errors.case_exists', ['id' => $existing->id]));
        }
        if (($row['classification'] ?? null) !== 'uncovered_candidate' || ($row['selectable'] ?? false) !== true) {
            throw new DomainException(__('settlements.late.errors.not_candidate'));
        }
        $facts = $this->coverage->sourceFactsForOrder($orderId, [$source['agent_id']]);
        if ($facts['order'] === null || $facts['commission'] === null) {
            throw new DomainException(__('settlements.late.errors.source_incomplete'));
        }
        $this->assertSourceSelfConsistent($facts['order'], $facts['commission'], $source['agent_id']);

        $case = DB::transaction(function () use ($orderId, $source, $facts, $reason, $evidenceReference, $context): SettlementLateCase {
            $this->lockPeriods([[$source['agent_id'], $source['start'], $source['end']]]);
            $recheck = $this->coverage->inspectPeriod($source['period_end'], $source['run_id']);
            $freshRow = collect($recheck['rows'])->first(static fn (array $r): bool => (int) $r['order_id'] === $orderId);
            if ($freshRow === null || ($freshRow['classification'] ?? null) !== 'uncovered_candidate' || ($freshRow['selectable'] ?? false) !== true) {
                throw new DomainException(__('settlements.late.errors.not_candidate'));
            }
            $freshFacts = $this->coverage->sourceFactsForOrder($orderId, [$source['agent_id']]);
            if ($freshFacts['order'] === null || $freshFacts['commission'] === null
                || $freshFacts['fingerprint'] !== $facts['fingerprint']) {
                throw new DomainException(__('settlements.late.errors.source_changed'));
            }
            $case = SettlementLateCase::query()->create([
                'source_order_id' => $orderId,
                'order_commission_id' => (int) $freshFacts['commission']->id,
                'agent_id' => $source['agent_id'],
                'source_period_start' => $freshRow['source_period_start'] ?? $source['start'],
                'source_period_end' => $freshRow['source_period_end'] ?? $source['end'],
                'source_settlement_id' => $freshRow['source_settlement_id'] ?? null,
                'source_fingerprint' => $freshFacts['fingerprint'],
                'source_facts' => $freshFacts['facts'],
                'source_consumption_krw' => (int) $freshFacts['order']->amountKrw,
                'source_commission_krw' => (int) $freshFacts['commission']->amount_krw,
                'confirmed_consumption_krw' => (int) $freshFacts['order']->amountKrw,
                'confirmed_commission_krw' => (int) $freshFacts['commission']->amount_krw,
                'status' => 'pending_review',
                'revision' => 1,
                'submitted_by' => (int) $context->userId,
                'submitted_at' => now(),
                'evidence_reference' => $this->normaliseOptionalText($evidenceReference),
            ]);
            $this->recordEvent($case, 'submitted', (int) $context->userId, null, null, 'pending_review', null, $this->caseSnapshot($case), $reason);
            $this->recordAudit($case, 'settlements.audit.late_case_submitted', 'late_case_submitted', (int) $context->userId, [
                'reason' => $reason,
                'source_order_id' => $orderId,
                'source_settlement_id' => $case->source_settlement_id,
            ]);

            return $case->fresh();
        }, 3);

        return $case;
    }

    public function resubmitCase(int $caseId, string $reason, ?string $evidenceReference = null): SettlementLateCase
    {
        $case = SettlementLateCase::query()->findOrFail($caseId);
        $context = $this->authoriseCase($case, 'settlements.late.submit');
        $this->assertWritesEnabled();
        $reason = $this->normaliseReason($reason);
        if ($context->userId === null) {
            throw new AuthorizationException('Late case submission requires an employee.');
        }
        if ($case->status !== 'returned') {
            throw new DomainException(__('settlements.late.errors.resubmit_only_returned'));
        }

        $start = CarbonImmutable::parse($case->source_period_start);
        $end = CarbonImmutable::parse($case->source_period_end);

        return DB::transaction(function () use ($case, $reason, $evidenceReference, $context, $start, $end): SettlementLateCase {
            $this->lockPeriods([[(int) $case->agent_id, $start, $end]]);
            $case = SettlementLateCase::query()->lockForUpdate()->findOrFail($case->id);
            if ($case->status !== 'returned') {
                throw new DomainException(__('settlements.late.errors.resubmit_only_returned'));
            }
            $facts = $this->coverage->sourceFactsForOrder((int) $case->source_order_id, [(int) $case->agent_id]);
            if ($facts['order'] === null || $facts['commission'] === null) {
                throw new DomainException(__('settlements.late.errors.source_changed'));
            }
            $this->assertSourceSelfConsistent($facts['order'], $facts['commission'], (int) $case->agent_id);
            $run = $this->reconciliation->runForPeriod($start, $end);
            $coverage = $this->coverage->inspectPeriod($end->toDateString(), $run?->id, (int) $case->id);
            $row = collect($coverage['rows'])->first(static fn (array $r): bool => (int) $r['order_id'] === (int) $case->source_order_id);
            if ($row === null || ($row['classification'] ?? null) !== 'uncovered_candidate') {
                throw new DomainException(__('settlements.late.errors.coverage_changed'));
            }
            $before = $this->caseSnapshot($case);
            $attributes = [
                'status' => 'pending_review',
                'return_reason' => null,
                'source_fingerprint' => $facts['fingerprint'],
                'source_facts' => $facts['facts'],
                'source_consumption_krw' => (int) $facts['order']->amountKrw,
                'source_commission_krw' => (int) $facts['commission']->amount_krw,
                'confirmed_consumption_krw' => (int) $facts['order']->amountKrw,
                'confirmed_commission_krw' => (int) $facts['commission']->amount_krw,
                'submitted_at' => now(),
            ];
            $evidence = $this->normaliseOptionalText($evidenceReference);
            if ($evidence !== null) {
                $attributes['evidence_reference'] = $evidence;
            }
            $case->update($attributes);
            $this->recordEvent($case, 'resubmitted', (int) $context->userId, null, 'returned', 'pending_review', $before, $this->caseSnapshot($case), $reason);
            $this->recordAudit($case, 'settlements.audit.late_case_resubmitted', 'late_case_resubmitted', (int) $context->userId, [
                'reason' => $reason,
                'before' => $before,
                'after' => $this->caseSnapshot($case),
            ]);

            return $case->fresh();
        }, 3);
    }

    public function returnCase(int $caseId, string $reason): SettlementLateCase
    {
        $case = SettlementLateCase::query()->findOrFail($caseId);
        $context = $this->authoriseCase($case, 'settlements.late.review');
        $this->assertWritesEnabled();
        $this->assertSeparateReviewer($case, (int) $context->userId);
        $reason = $this->normaliseReason($reason);

        return DB::transaction(function () use ($case, $reason, $context): SettlementLateCase {
            $case = SettlementLateCase::query()->lockForUpdate()->findOrFail($case->id);
            if ($case->status !== 'pending_review') {
                throw new DomainException(__('settlements.late.errors.review_only_pending'));
            }
            $before = $this->caseSnapshot($case);
            $case->update([
                'status' => 'returned',
                'return_reason' => $reason,
                'reviewed_by' => (int) $context->userId,
                'reviewed_at' => now(),
            ]);
            $this->recordEvent($case, 'returned', (int) $context->userId, null, 'pending_review', 'returned', $before, $this->caseSnapshot($case), $reason);
            $this->recordAudit($case, 'settlements.audit.late_case_returned', 'late_case_returned', (int) $context->userId, [
                'reason' => $reason,
                'before' => $before,
                'after' => $this->caseSnapshot($case),
            ]);

            return $case->fresh();
        }, 3);
    }

    /**
     * @param  array{payment_date: string, currency: string, amount: string|int|float, payee: string, payee_matches_agent: bool, exchange_rate?: string|int|float|null, evidence_reference: string}  $payment
     */
    public function confirmOfflinePaid(int $caseId, array $payment, ?string $note = null): SettlementLateCase
    {
        $case = SettlementLateCase::query()->findOrFail($caseId);
        $context = $this->authoriseCase($case, 'settlements.late.review');
        $this->assertWritesEnabled();
        $this->assertSeparateReviewer($case, (int) $context->userId);
        $normalised = $this->validateOfflinePayment($case, $payment);
        $note = $this->normaliseOptionalText($note);

        $start = CarbonImmutable::parse($case->source_period_start);
        $end = CarbonImmutable::parse($case->source_period_end);

        return DB::transaction(function () use ($case, $normalised, $note, $context, $start, $end): SettlementLateCase {
            $this->lockPeriods([[(int) $case->agent_id, $start, $end]]);
            $case = SettlementLateCase::query()->lockForUpdate()->findOrFail($case->id);
            if ($case->status !== 'pending_review') {
                throw new DomainException(__('settlements.late.errors.review_only_pending'));
            }
            $this->recheckReviewSource($case);
            $before = $this->caseSnapshot($case);
            $case->update([
                'status' => 'offline_paid',
                'reviewed_by' => (int) $context->userId,
                'reviewed_at' => now(),
                'review_note' => $note,
                'evidence_reference' => $normalised['evidence_reference'],
                'offline_payment_date' => $normalised['payment_date'],
                'offline_currency' => $normalised['currency'],
                'offline_amount' => $normalised['amount'],
                'offline_exchange_rate' => $normalised['exchange_rate'],
                'offline_payee' => $normalised['payee'],
                'offline_payee_matches_agent' => true,
                'offline_confirmed_by' => (int) $context->userId,
                'offline_confirmed_at' => now(),
            ]);
            $this->recordEvent($case, 'offline_paid', (int) $context->userId, null, 'pending_review', 'offline_paid', $before, $this->caseSnapshot($case), $note ?? $normalised['evidence_reference']);
            $this->recordAudit($case, 'settlements.audit.late_case_offline_paid', 'late_case_offline_paid', (int) $context->userId, [
                'before' => $before,
                'after' => $this->caseSnapshot($case),
                'payment' => $normalised,
            ]);

            return $case->fresh();
        }, 3);
    }

    public function approveForTarget(int $caseId, ?string $note = null): SettlementLateCase
    {
        $case = SettlementLateCase::query()->findOrFail($caseId);
        $context = $this->authoriseCase($case, 'settlements.late.review');
        $this->assertWritesEnabled();
        $this->assertSeparateReviewer($case, (int) $context->userId);
        $note = $this->normaliseOptionalText($note);

        $start = CarbonImmutable::parse($case->source_period_start);
        $end = CarbonImmutable::parse($case->source_period_end);

        return DB::transaction(function () use ($case, $note, $context, $start, $end): SettlementLateCase {
            $this->lockPeriods([[(int) $case->agent_id, $start, $end]]);
            $case = SettlementLateCase::query()->lockForUpdate()->findOrFail($case->id);
            if ($case->status !== 'pending_review') {
                throw new DomainException(__('settlements.late.errors.review_only_pending'));
            }
            $this->recheckReviewSource($case);
            $before = $this->caseSnapshot($case);
            $case->update([
                'status' => 'awaiting_target',
                'reviewed_by' => (int) $context->userId,
                'reviewed_at' => now(),
                'review_note' => $note,
                'return_reason' => null,
            ]);
            $this->recordEvent($case, 'approved_for_target', (int) $context->userId, null, 'pending_review', 'awaiting_target', $before, $this->caseSnapshot($case), $note);
            $this->recordAudit($case, 'settlements.audit.late_case_approved', 'late_case_approved', (int) $context->userId, [
                'before' => $before,
                'after' => $this->caseSnapshot($case),
            ]);

            return $case->fresh();
        }, 3);
    }

    public function dismissCase(int $caseId, string $reason): SettlementLateCase
    {
        $case = SettlementLateCase::query()->findOrFail($caseId);
        $context = $this->authoriseCase($case, 'settlements.late.review');
        $this->assertWritesEnabled();
        $this->assertSeparateReviewer($case, (int) $context->userId);
        $reason = $this->normaliseReason($reason);

        return DB::transaction(function () use ($case, $reason, $context): SettlementLateCase {
            $case = SettlementLateCase::query()->lockForUpdate()->findOrFail($case->id);
            if (! in_array($case->status, ['pending_review', 'returned'], true)) {
                throw new DomainException(__('settlements.late.errors.dismiss_only_open'));
            }
            $before = $this->caseSnapshot($case);
            $case->update(['status' => 'dismissed', 'reviewed_by' => (int) $context->userId, 'reviewed_at' => now(), 'return_reason' => $reason]);
            $this->recordEvent($case, 'dismissed', (int) $context->userId, null, $before['status'], 'dismissed', $before, $this->caseSnapshot($case), $reason);
            $this->recordAudit($case, 'settlements.audit.late_case_dismissed', 'late_case_dismissed', (int) $context->userId, [
                'reason' => $reason,
                'before' => $before,
                'after' => $this->caseSnapshot($case),
            ]);

            return $case->fresh();
        }, 3);
    }

    /** @return list<array<string, mixed>> */
    public function targetCandidates(SettlementLateCase $case): array
    {
        $this->authoriseCaseView($case);

        return $this->targetCandidatesInternal($case);
    }

    public function selectTarget(int $caseId, int $targetSettlementId, ?string $skipReason = null): SettlementLateCase
    {
        $case = SettlementLateCase::query()->findOrFail($caseId);
        $context = $this->authoriseCase($case, 'settlements.late.post');
        $this->assertWritesEnabled();
        $this->assertSeparateReviewer($case, (int) $context->userId);
        $skipReason = $this->normaliseOptionalText($skipReason);
        if ($skipReason !== null && mb_strlen($skipReason) > 2000) {
            throw new DomainException(__('settlements.refresh.errors.reason_too_long'));
        }

        return DB::transaction(function () use ($case, $targetSettlementId, $skipReason, $context): SettlementLateCase {
            $case = SettlementLateCase::query()->lockForUpdate()->findOrFail($case->id);
            if ($case->status !== 'awaiting_target') {
                throw new DomainException(__('settlements.late.errors.target_only_approved'));
            }
            if ($case->target_settlement_id === $targetSettlementId
                && ($case->skip_reason ?? null) === $skipReason) {
                return $case;
            }
            $candidates = $this->targetCandidates($case);
            $chosenIndex = null;
            foreach ($candidates as $index => $candidate) {
                if ((int) $candidate['settlement_id'] === $targetSettlementId) {
                    $chosenIndex = $index;
                    break;
                }
            }
            if ($chosenIndex === null) {
                throw new DomainException(__('settlements.late.errors.target_not_available'));
            }
            if ($chosenIndex > 0 && $skipReason === null) {
                throw new DomainException(__('settlements.late.errors.skip_reason_required'));
            }
            $target = Settlement::query()->lockForUpdate()->findOrFail($targetSettlementId);
            if (! in_array($target->status, ['pending_review', 'rejected'], true)
                || $target->generation_status !== 'generated' || $target->settlement_run_id === null) {
                throw new DomainException(__('settlements.late.errors.target_not_available'));
            }
            $before = $this->caseSnapshot($case);
            $case->update([
                'target_settlement_id' => $targetSettlementId,
                'skip_reason' => $chosenIndex > 0 ? $skipReason : null,
                'target_selected_by' => (int) $context->userId,
                'target_selected_at' => now(),
            ]);
            $this->recordEvent($case, 'target_selected', (int) $context->userId, null, 'awaiting_target', 'awaiting_target', $before, $this->caseSnapshot($case), $skipReason);
            $this->recordAudit($case, 'settlements.audit.late_case_target_selected', 'late_case_target_selected', (int) $context->userId, [
                'target_settlement_id' => $targetSettlementId,
                'skip_reason' => $skipReason,
                'before' => $before,
                'after' => $this->caseSnapshot($case),
            ]);

            return $case->fresh();
        }, 3);
    }

    /** @return array<string, mixed> */
    public function previewTargetPost(int $caseId, ?int $targetSettlementId = null, ?string $skipReason = null): array
    {
        $case = SettlementLateCase::query()->findOrFail($caseId);
        $this->authoriseCase($case, 'settlements.late.post');
        $this->assertWritesEnabled();
        if ($targetSettlementId !== null && (int) $case->target_settlement_id !== $targetSettlementId) {
            $case = $this->selectTarget($caseId, $targetSettlementId, $skipReason);
        } elseif ($targetSettlementId === null && $case->target_settlement_id === null) {
            throw new DomainException(__('settlements.late.errors.target_not_selected'));
        }
        if ($case->status !== 'awaiting_target' || $case->target_settlement_id === null) {
            throw new DomainException(__('settlements.late.errors.target_only_approved'));
        }
        $context = $this->access->current();
        $target = Settlement::query()->findOrFail($case->target_settlement_id);
        $this->assertTargetStillCandidate($case, $target);
        $this->recheckReviewSource($case);
        $sourceStart = CarbonImmutable::parse($case->source_period_start);
        $sourceEnd = CarbonImmutable::parse($case->source_period_end);
        $run = $this->reconciliation->runForPeriod($sourceStart, $sourceEnd);
        $coverage = $this->coverage->inspectPeriod($sourceEnd->toDateString(), $run?->id, $case->id);
        $row = collect($coverage['rows'])->first(static fn (array $r): bool => (int) $r['order_id'] === (int) $case->source_order_id);
        if ($row === null || ($row['classification'] ?? null) !== 'uncovered_candidate') {
            throw new DomainException(__('settlements.late.errors.coverage_changed'));
        }
        $targetStart = CarbonImmutable::parse($target->period_start);
        $targetEnd = CarbonImmutable::parse($target->period_end);
        $targetRow = $this->assertRefreshTargetClean($case, $target);
        $beforeConsumption = (int) $target->total_consumption_krw;
        $beforeCommission = (int) $target->total_commission_krw;
        $beforeCount = (int) $target->item_count;
        $afterConsumption = $beforeConsumption + (int) $case->confirmed_consumption_krw;
        $afterCommission = $beforeCommission + (int) $case->confirmed_commission_krw;
        $afterCount = $beforeCount + 1;
        $downstream = $this->downstreamCarryPreview($target, $afterCommission);
        $key = 'late:order:'.$case->source_order_id.':principal';
        $previewFingerprint = SettlementFactHasher::hash([
            'preview_version' => self::PREVIEW_VERSION,
            'action' => 'late_post',
            'actor_id' => (int) $context->userId,
            'case_id' => (int) $case->id,
            'case_revision' => (int) $case->revision,
            'source_fingerprint' => (string) $case->source_fingerprint,
            'confirmed_consumption_krw' => (int) $case->confirmed_consumption_krw,
            'confirmed_commission_krw' => (int) $case->confirmed_commission_krw,
            'target_id' => (int) $target->id,
            'target_agent_id' => (int) $target->agent_id,
            'target_status' => (string) $target->status,
            'target_generation_status' => (string) $target->generation_status,
            'target_period_start' => $targetStart->toDateString(),
            'target_period_end' => $targetEnd->toDateString(),
            'target_input_hash' => (string) $targetRow['input_hash'],
            'target_before' => [
                'consumption_krw' => $beforeConsumption,
                'commission_krw' => $beforeCommission,
                'item_count' => $beforeCount,
            ],
            'downstream' => $downstream,
        ]);
        $token = bin2hex(random_bytes(32));
        $ttl = max(1, (int) config('settlements.preview_ttl_minutes', 30));
        $expiresAt = CarbonImmutable::now()->addMinutes($ttl);
        $afterPreview = [
            'order_count' => (int) ($targetRow['after']['order_count'] ?? 0),
            'adjustment_count' => (int) ($targetRow['after']['adjustment_count'] ?? 0) + 1,
            'item_count' => $afterCount,
            'consumption_krw' => $afterConsumption,
            'commission_krw' => $afterCommission,
        ];
        $beforePreview = [
            'order_count' => (int) ($targetRow['before']['order_count'] ?? 0),
            'adjustment_count' => (int) ($targetRow['before']['adjustment_count'] ?? 0),
            'item_count' => $beforeCount,
            'consumption_krw' => $beforeConsumption,
            'commission_krw' => $beforeCommission,
        ];
        $newAdjustment = [
            'key' => $key,
            'kind' => 'late_order',
            'revision' => 1,
            'consumption_delta_krw' => (int) $case->confirmed_consumption_krw,
            'commission_delta_krw' => (int) $case->confirmed_commission_krw,
        ];
        SettlementUpdatePreview::query()->create([
            'token' => $token,
            'actor_id' => (int) $context->userId,
            'action' => 'late_post',
            'period_start' => $targetStart->toDateString(),
            'period_end' => $targetEnd->toDateString(),
            'agent_id' => (int) $case->agent_id,
            'settlement_id' => (int) $target->id,
            'settlement_run_id' => $target->settlement_run_id,
            'before_hash' => $previewFingerprint,
            'after_hash' => SettlementFactHasher::hash($afterPreview),
            'payload' => [
                'preview_version' => self::PREVIEW_VERSION,
                'action' => 'late_post',
                'actor_id' => (int) $context->userId,
                'case_id' => (int) $case->id,
                'case_revision' => (int) $case->revision,
                'target_settlement_id' => (int) $target->id,
                'target_agent_id' => (int) $target->agent_id,
                'target_status' => (string) $target->status,
                'target_generation_status' => (string) $target->generation_status,
                'target_period_start' => $targetStart->toDateString(),
                'target_period_end' => $targetEnd->toDateString(),
                'target_input_hash' => (string) $targetRow['input_hash'],
                'before' => $beforePreview,
                'after' => $afterPreview,
                'new_adjustment' => $newAdjustment,
                'downstream' => $downstream,
            ],
            'expires_at' => $expiresAt,
        ]);

        return [
            'case_id' => (int) $case->id,
            'preview_token' => $token,
            'expires_at' => $expiresAt->toIso8601String(),
            'target_settlement_id' => (int) $target->id,
            'target_period_start' => $targetStart->toDateString(),
            'target_period_end' => $targetEnd->toDateString(),
            'skip_reason' => $case->skip_reason,
            'source' => $this->caseSnapshot($case),
            'before' => $beforePreview,
            'after' => $afterPreview,
            'delta' => [
                'order_count' => 0,
                'adjustment_count' => 1,
                'item_count' => 1,
                'consumption_krw' => (int) $case->confirmed_consumption_krw,
                'commission_krw' => (int) $case->confirmed_commission_krw,
            ],
            'new_adjustment' => $newAdjustment,
            'downstream' => $downstream,
            'mixed_changes' => false,
            'requires_confirmation' => false,
        ];
    }

    public function postToTarget(int $caseId, string $previewToken, string $reason): SettlementLateCase
    {
        $case = SettlementLateCase::query()->findOrFail($caseId);
        $context = $this->authoriseCase($case, 'settlements.late.post');
        $this->assertWritesEnabled();
        $this->assertSeparateReviewer($case, (int) $context->userId);
        $reason = $this->normaliseReason($reason);
        $preview = SettlementUpdatePreview::query()->whereKey($previewToken)->first();
        if ($preview === null || $preview->action !== 'late_post') {
            throw new DomainException(__('settlements.reconciliation.errors.preview_invalid'));
        }
        if ((int) $preview->actor_id !== (int) $context->userId) {
            throw new AuthorizationException('Preview credentials belong to another actor.');
        }
        if ($preview->consumed_at !== null) {
            throw new DomainException(__('settlements.reconciliation.errors.preview_used'));
        }
        if ($preview->expires_at->isPast()) {
            throw new DomainException(__('settlements.reconciliation.errors.preview_expired'));
        }
        $payload = $preview->payload;
        if ((int) ($payload['preview_version'] ?? 0) !== self::PREVIEW_VERSION
            || ($payload['action'] ?? null) !== 'late_post'
            || (int) ($payload['case_id'] ?? 0) !== $caseId
            || (int) ($payload['case_revision'] ?? 0) !== (int) $case->revision
            || ! is_array($payload['before'] ?? null) || ! is_array($payload['after'] ?? null)
            || ! is_array($payload['new_adjustment'] ?? null)) {
            throw new DomainException(__('settlements.late.errors.preview_stale'));
        }
        $targetId = (int) ($payload['target_settlement_id'] ?? 0);
        $targetPre = Settlement::query()->find($targetId);
        if ($targetPre === null) {
            throw new DomainException(__('settlements.late.errors.target_not_available'));
        }
        $sourceStart = CarbonImmutable::parse($case->source_period_start);
        $sourceEnd = CarbonImmutable::parse($case->source_period_end);
        $targetPreStart = CarbonImmutable::parse($targetPre->period_start);
        $targetPreEnd = CarbonImmutable::parse($targetPre->period_end);

        $lockedCaseId = DB::transaction(function () use ($case, $context, $reason, $preview, $payload, $targetId, $sourceStart, $sourceEnd, $targetPreStart, $targetPreEnd): int {
            $this->lockPeriods([
                [(int) $case->agent_id, $sourceStart, $sourceEnd],
                [(int) $case->agent_id, $targetPreStart, $targetPreEnd],
            ]);
            $lockedPreview = SettlementUpdatePreview::query()->lockForUpdate()->find($preview->token);
            if ($lockedPreview === null || $lockedPreview->consumed_at !== null) {
                throw new DomainException(__('settlements.reconciliation.errors.preview_used'));
            }
            if ($lockedPreview->expires_at->isPast()) {
                throw new DomainException(__('settlements.reconciliation.errors.preview_expired'));
            }
            if (! hash_equals((string) $lockedPreview->before_hash, (string) $preview->before_hash)
                || ! hash_equals((string) $lockedPreview->after_hash, (string) $preview->after_hash)) {
                throw new DomainException(__('settlements.late.errors.preview_stale'));
            }
            $case = SettlementLateCase::query()->lockForUpdate()->findOrFail($case->id);
            if ($case->status !== 'awaiting_target') {
                throw new DomainException(__('settlements.late.errors.target_only_approved'));
            }
            if ($case->target_settlement_id === null || (int) $case->target_settlement_id !== $targetId) {
                throw new DomainException(__('settlements.late.errors.target_not_selected'));
            }
            $target = Settlement::query()->lockForUpdate()->findOrFail($targetId);
            $this->assertTargetStillCandidate($case, $target);
            $targetStart = CarbonImmutable::parse($target->period_start);
            $targetEnd = CarbonImmutable::parse($target->period_end);
            if ((string) $target->status !== (string) ($payload['target_status'] ?? '')
                || (string) $target->generation_status !== (string) ($payload['target_generation_status'] ?? '')
                || (int) $target->agent_id !== (int) ($payload['target_agent_id'] ?? -1)
                || $targetStart->toDateString() !== (string) ($payload['target_period_start'] ?? '')
                || $targetEnd->toDateString() !== (string) ($payload['target_period_end'] ?? '')) {
                throw new DomainException(__('settlements.late.errors.preview_stale'));
            }
            $facts = $this->coverage->sourceFactsForOrder((int) $case->source_order_id, [$case->agent_id]);
            if ($facts['order'] === null || $facts['commission'] === null || $facts['fingerprint'] !== $case->source_fingerprint) {
                throw new DomainException(__('settlements.late.errors.source_changed'));
            }
            $this->assertSourceSelfConsistent($facts['order'], $facts['commission'], (int) $case->agent_id);
            $sourceRun = $this->reconciliation->runForPeriod($sourceStart, $sourceEnd);
            $coverage = $this->coverage->inspectPeriod($sourceEnd->toDateString(), $sourceRun?->id, (int) $case->id);
            $row = collect($coverage['rows'])->first(static fn (array $r): bool => (int) $r['order_id'] === (int) $case->source_order_id);
            if ($row === null || ($row['classification'] ?? null) !== 'uncovered_candidate') {
                throw new DomainException(__('settlements.late.errors.coverage_changed'));
            }
            $targetRow = $this->assertRefreshTargetClean($case, $target);
            if ((string) $targetRow['input_hash'] !== (string) ($payload['target_input_hash'] ?? '')) {
                throw new DomainException(__('settlements.late.errors.preview_stale'));
            }
            $beforeConsumption = (int) $target->total_consumption_krw;
            $beforeCommission = (int) $target->total_commission_krw;
            $beforeCount = (int) $target->item_count;
            $afterCommission = $beforeCommission + (int) $case->confirmed_commission_krw;
            $downstream = $this->downstreamCarryPreview($target, $afterCommission);
            $recomputed = SettlementFactHasher::hash([
                'preview_version' => self::PREVIEW_VERSION,
                'action' => 'late_post',
                'actor_id' => (int) $context->userId,
                'case_id' => (int) $case->id,
                'case_revision' => (int) $case->revision,
                'source_fingerprint' => (string) $case->source_fingerprint,
                'confirmed_consumption_krw' => (int) $case->confirmed_consumption_krw,
                'confirmed_commission_krw' => (int) $case->confirmed_commission_krw,
                'target_id' => (int) $target->id,
                'target_agent_id' => (int) $target->agent_id,
                'target_status' => (string) $target->status,
                'target_generation_status' => (string) $target->generation_status,
                'target_period_start' => $targetStart->toDateString(),
                'target_period_end' => $targetEnd->toDateString(),
                'target_input_hash' => (string) $targetRow['input_hash'],
                'target_before' => [
                    'consumption_krw' => $beforeConsumption,
                    'commission_krw' => $beforeCommission,
                    'item_count' => $beforeCount,
                ],
                'downstream' => $downstream,
            ]);
            if (! hash_equals((string) $lockedPreview->before_hash, $recomputed)) {
                throw new DomainException(__('settlements.late.errors.preview_stale'));
            }
            $key = 'late:order:'.$case->source_order_id.':principal';
            if (SettlementAdjustment::query()->where('adjustment_key', $key)->exists()
                || SettlementAdjustment::query()->where('late_case_id', $case->id)->exists()) {
                throw new DomainException(__('settlements.late.errors.already_posted'));
            }
            $beforeTarget = [
                'total_consumption_krw' => (int) $target->total_consumption_krw,
                'total_commission_krw' => (int) $target->total_commission_krw,
                'item_count' => (int) $target->item_count,
                'status' => (string) $target->status,
            ];
            $beforeFacts = $this->refresh->captureLateRefreshFacts($target);
            $adjustment = $this->createLateAdjustment($case, $target, 'late_order', $key, 1, (int) $case->confirmed_consumption_krw, (int) $case->confirmed_commission_krw, $reason, (int) $context->userId, [
                'source' => 'late_order',
                'mode' => 'principal',
                'source_period_start' => $sourceStart->toDateString(),
                'source_period_end' => $sourceEnd->toDateString(),
                'source_settlement_id' => $case->source_settlement_id,
                'target_settlement_id' => (int) $target->id,
                'target_period_start' => $targetStart->toDateString(),
                'target_period_end' => $targetEnd->toDateString(),
                'source_facts' => $case->source_facts,
                'source_fingerprint' => $case->source_fingerprint,
                'revision' => 1,
                'before' => $beforeTarget,
                'after' => [
                    'total_consumption_krw' => (int) $target->total_consumption_krw + (int) $case->confirmed_consumption_krw,
                    'total_commission_krw' => (int) $target->total_commission_krw + (int) $case->confirmed_commission_krw,
                    'item_count' => (int) $target->item_count + 1,
                ],
            ]);
            $beforeCase = $this->caseSnapshot($case);
            $refreshResult = $this->refresh->refreshLockedForLateAdjustment($target, $adjustment, $beforeFacts, $reason, (int) $context->userId, null, [
                'late_case_id' => (int) $case->id,
                'late_revision' => 1,
                'authorization_source' => 'late_case_posting',
            ]);
            $target->refresh();
            $case->update([
                'status' => 'posted',
                'target_settlement_id' => (int) $target->id,
                'posted_by' => (int) $context->userId,
                'posted_at' => now(),
            ]);
            $freshCase = $case->fresh();
            $this->recordEvent($freshCase, 'posted', (int) $context->userId, 1, 'awaiting_target', 'posted', $beforeCase, [
                ...$this->caseSnapshot($freshCase),
                'adjustment_id' => (int) $adjustment->id,
                'adjustment_key' => $key,
                'target_before' => $beforeTarget,
                'target_after' => $refreshResult['after'],
            ], $reason);
            $this->recordAudit($freshCase, 'settlements.audit.late_case_posted', 'late_case_posted', (int) $context->userId, [
                'reason' => $reason,
                'adjustment_id' => (int) $adjustment->id,
                'adjustment_key' => $key,
                'target_settlement_id' => (int) $target->id,
                'before' => $beforeCase,
                'after' => $this->caseSnapshot($freshCase),
                'target_before' => $beforeTarget,
                'target_after' => $refreshResult['after'],
            ]);
            $lockedPreview->update(['consumed_at' => now()]);

            return (int) $case->id;
        }, 3);
        ReportDataVersion::bumpAfterCommit();

        return SettlementLateCase::query()->findOrFail($lockedCaseId);
    }

    /** @return array<string, mixed> */
    public function previewRevision(
        int $caseId,
        int $newConsumptionKrw,
        int $newCommissionKrw,
        int $expectedRevision,
    ): array {
        $case = SettlementLateCase::query()->findOrFail($caseId);
        $context = $this->authoriseCase($case, 'settlements.late.reverse');
        $this->assertWritesEnabled();
        $this->assertSeparateReviewer($case, (int) $context->userId);
        if ($case->status !== 'posted' || $case->target_settlement_id === null) {
            throw new DomainException(__('settlements.late.errors.revise_only_posted'));
        }
        if ($expectedRevision !== (int) $case->revision) {
            throw new DomainException(__('settlements.late.errors.revision_stale'));
        }
        if ($newConsumptionKrw < 0 || $newCommissionKrw < 0) {
            throw new DomainException(__('settlements.late.errors.amounts_non_negative'));
        }
        $target = Settlement::query()->find($case->target_settlement_id);
        if ($target === null) {
            throw new DomainException(__('settlements.late.errors.target_not_available'));
        }
        $validation = $this->validateLateTargetForChange($case, $target);
        $this->progress->assertCaseStructureValid($case);
        $newConfirmed = ['consumption_krw' => $newConsumptionKrw, 'commission_krw' => $newCommissionKrw];

        return $this->createLateChangePreview($case, $target, $validation, 'revise', $newConfirmed, $expectedRevision, (int) $context->userId);
    }

    /** @return array<string, mixed> */
    public function previewReversal(
        int $caseId,
        int $expectedRevision,
    ): array {
        $case = SettlementLateCase::query()->findOrFail($caseId);
        $context = $this->authoriseCase($case, 'settlements.late.reverse');
        $this->assertWritesEnabled();
        $this->assertSeparateReviewer($case, (int) $context->userId);
        if ($case->status !== 'posted' || $case->target_settlement_id === null) {
            throw new DomainException(__('settlements.late.errors.reverse_only_posted'));
        }
        if ($expectedRevision !== (int) $case->revision) {
            throw new DomainException(__('settlements.late.errors.revision_stale'));
        }
        $target = Settlement::query()->find($case->target_settlement_id);
        if ($target === null) {
            throw new DomainException(__('settlements.late.errors.target_not_available'));
        }
        $validation = $this->validateLateTargetForChange($case, $target);
        $this->progress->assertCaseStructureValid($case);
        $newConfirmed = ['consumption_krw' => 0, 'commission_krw' => 0];

        return $this->createLateChangePreview($case, $target, $validation, 'reverse', $newConfirmed, $expectedRevision, (int) $context->userId);
    }

    public function revisePosted(
        int $caseId,
        int $newConsumptionKrw,
        int $newCommissionKrw,
        string $reason,
        int $expectedRevision,
        string $requestId,
        string $previewToken,
    ): SettlementLateCase {
        return $this->executeLateChange(
            'revise',
            $caseId,
            $newConsumptionKrw,
            $newCommissionKrw,
            $reason,
            $expectedRevision,
            $requestId,
            $previewToken,
        );
    }

    public function reversePosted(
        int $caseId,
        string $reason,
        int $expectedRevision,
        string $requestId,
        string $previewToken,
    ): SettlementLateCase {
        return $this->executeLateChange(
            'reverse',
            $caseId,
            null,
            null,
            $reason,
            $expectedRevision,
            $requestId,
            $previewToken,
        );
    }

    /**
     * @param  array{mode:string, target:Settlement, run:SettlementRun|null, eligible_period_start:string|null}  $validation
     * @param  array{consumption_krw:int, commission_krw:int}  $newConfirmed
     * @return array<string, mixed>
     */
    private function createLateChangePreview(
        SettlementLateCase $case,
        Settlement $target,
        array $validation,
        string $action,
        array $newConfirmed,
        int $expectedRevision,
        int $actorId,
    ): array {
        $inspection = null;
        if ($validation['mode'] === 'refresh_target') {
            $inspection = $this->assertRefreshTargetClean($case, $target);
        }
        $computation = $this->lateChangeComputation($case, $target, $validation, $action, $newConfirmed, $actorId, $inspection);
        $token = bin2hex(random_bytes(32));
        $ttl = max(1, (int) config('settlements.preview_ttl_minutes', 30));
        $expiresAt = CarbonImmutable::now()->addMinutes($ttl);
        $payload = [
            'preview_version' => self::PREVIEW_VERSION,
            'action' => $action,
            'case_id' => (int) $case->id,
            'case_revision' => $expectedRevision,
            'source_period_start' => $computation['source_period_start'],
            'source_period_end' => $computation['source_period_end'],
            'source_fingerprint' => $computation['source_fingerprint'],
            'confirmed_before' => $computation['confirmed_before'],
            'recorded_net_before' => $computation['recorded_net'],
            'new_confirmed' => $newConfirmed,
            'delta' => $computation['delta'],
            'target_settlement_id' => (int) $target->id,
            'target_agent_id' => (int) $target->agent_id,
            'target_status' => (string) $target->status,
            'target_generation_status' => (string) $target->generation_status,
            'target_period_start' => $target->period_start->toDateString(),
            'target_period_end' => $target->period_end->toDateString(),
            'mode' => $validation['mode'],
            'target_input_hash' => $computation['target_binding']['target_input_hash'],
            'target_fingerprint' => $computation['target_binding']['target_fingerprint'],
            'eligible_period_start' => $computation['eligible_period_start'],
            'existing_unposted' => $computation['existing_unposted'],
            'existing_unposted_net' => $computation['existing_unposted_net'],
            'downstream' => $computation['downstream'],
            'no_change' => $computation['no_change'],
            'target_before' => $computation['target_before'],
            'target_after' => $computation['target_after'],
            'adjustment_key' => $computation['adjustment_key'],
            'new_revision' => $computation['new_revision'],
            'issued_at' => now()->toIso8601String(),
        ];
        SettlementUpdatePreview::query()->create([
            'token' => $token,
            'actor_id' => $actorId,
            'action' => $action === 'revise' ? 'late_revise' : 'late_reverse',
            'period_start' => $target->period_start->toDateString(),
            'period_end' => $target->period_end->toDateString(),
            'agent_id' => (int) $case->agent_id,
            'settlement_id' => (int) $target->id,
            'settlement_run_id' => $target->settlement_run_id,
            'before_hash' => $computation['before_hash'],
            'after_hash' => $computation['after_hash'],
            'payload' => $payload,
            'expires_at' => $expiresAt,
        ]);

        $delta = $computation['delta'];

        return [
            'case_id' => (int) $case->id,
            'preview_token' => $token,
            'expires_at' => $expiresAt->toIso8601String(),
            'action' => $action,
            'expected_revision' => $expectedRevision,
            'source_period_start' => $computation['source_period_start'],
            'source_period_end' => $computation['source_period_end'],
            'target' => [
                'settlement_id' => (int) $target->id,
                'period_start' => $target->period_start->toDateString(),
                'period_end' => $target->period_end->toDateString(),
                'status' => (string) $target->status,
                'mode' => $validation['mode'],
            ],
            'before' => [
                'recorded_net_consumption_krw' => $computation['recorded_net']['consumption_krw'],
                'recorded_net_commission_krw' => $computation['recorded_net']['commission_krw'],
                'confirmed_consumption_krw' => $computation['confirmed_before']['consumption_krw'],
                'confirmed_commission_krw' => $computation['confirmed_before']['commission_krw'],
            ],
            'after' => [
                'net_consumption_krw' => $newConfirmed['consumption_krw'],
                'net_commission_krw' => $newConfirmed['commission_krw'],
                'new_confirmed_consumption_krw' => $newConfirmed['consumption_krw'],
                'new_confirmed_commission_krw' => $newConfirmed['commission_krw'],
            ],
            'delta' => $delta,
            'no_change' => $computation['no_change'],
            'pending' => [
                'mode' => $validation['mode'] === 'locked_target_next_period' ? 'locked_target_next_period' : 'none',
                'eligible_period_start' => $computation['eligible_period_start'],
                'new_adjustment_key' => $computation['adjustment_key'],
                'new_delta' => $delta,
                'existing_unposted' => $computation['existing_unposted'],
                'existing_unposted_net' => $computation['existing_unposted_net'],
                'total_pending_after' => $computation['total_pending_after'],
            ],
            'target_before' => $computation['target_before'],
            'target_after' => $computation['target_after'],
            'downstream' => $computation['downstream'],
        ];
    }

    /**
     * Shared preview/execution computation for revision and reversal. Every
     * field bound by before_hash/after_hash is recomputed from locked rows.
     *
     * @param  array{mode:string, target:Settlement, run:SettlementRun|null, eligible_period_start:string|null}  $validation
     * @param  array{consumption_krw:int, commission_krw:int}  $newConfirmed
     * @param  array<string, mixed>|null  $inspection
     * @return array<string, mixed>
     */
    private function lateChangeComputation(
        SettlementLateCase $case,
        Settlement $target,
        array $validation,
        string $action,
        array $newConfirmed,
        int $actorId,
        ?array $inspection,
    ): array {
        $mode = (string) $validation['mode'];
        $recordedNet = $this->recordedNet((int) $case->id);
        $delta = [
            'consumption_krw' => $newConfirmed['consumption_krw'] - $recordedNet['consumption_krw'],
            'commission_krw' => $newConfirmed['commission_krw'] - $recordedNet['commission_krw'],
        ];
        $noChange = $delta['consumption_krw'] === 0 && $delta['commission_krw'] === 0;
        $newRevision = $noChange ? (int) $case->revision : (int) $case->revision + 1;
        $adjustmentKey = $noChange ? null : 'late:case:'.$case->id.':revision:'.$newRevision;
        $eligiblePeriodStart = $mode === 'locked_target_next_period'
            ? (string) $validation['eligible_period_start']
            : null;
        $confirmedBefore = [
            'consumption_krw' => (int) $case->confirmed_consumption_krw,
            'commission_krw' => (int) $case->confirmed_commission_krw,
        ];
        $targetBinding = $this->lateTargetBinding($case, $target, $inspection, $mode);
        $assignedCount = SettlementAdjustmentEligibility::assignedTo(SettlementAdjustment::query(), (int) $target->id)->count();
        $targetBefore = [
            'consumption_krw' => (int) $target->total_consumption_krw,
            'commission_krw' => (int) $target->total_commission_krw,
            'item_count' => (int) $target->item_count,
            'adjustment_count' => $assignedCount,
        ];
        if ($mode === 'refresh_target') {
            $downstream = $this->downstreamCarryPreview($target, (int) $target->total_commission_krw + $delta['commission_krw']);
            $targetAfter = [
                'consumption_krw' => $targetBefore['consumption_krw'] + $delta['consumption_krw'],
                'commission_krw' => $targetBefore['commission_krw'] + $delta['commission_krw'],
                'item_count' => $targetBefore['item_count'] + 1,
                'adjustment_count' => $targetBefore['adjustment_count'] + 1,
            ];
        } else {
            $downstream = null;
            $targetAfter = $targetBefore;
        }
        $existing = $this->unpostedCaseAdjustments($case);
        $existingUnpostedNet = $existing['net'];
        $totalPendingAfter = [
            'consumption_krw' => $existingUnpostedNet['consumption_krw'] + ($noChange ? 0 : $delta['consumption_krw']),
            'commission_krw' => $existingUnpostedNet['commission_krw'] + ($noChange ? 0 : $delta['commission_krw']),
        ];
        $binding = [
            'preview_version' => self::PREVIEW_VERSION,
            'actor_id' => $actorId,
            'action' => $action,
            'case_id' => (int) $case->id,
            'case_revision' => (int) $case->revision,
            'source_period_start' => $case->source_period_start->toDateString(),
            'source_period_end' => $case->source_period_end->toDateString(),
            'source_fingerprint' => (string) $case->source_fingerprint,
            'confirmed_before' => $confirmedBefore,
            'recorded_net_before' => $recordedNet,
            'new_confirmed' => $newConfirmed,
            'delta' => $delta,
            'target_settlement_id' => (int) $target->id,
            'target_agent_id' => (int) $target->agent_id,
            'target_status' => (string) $target->status,
            'target_generation_status' => (string) $target->generation_status,
            'target_period_start' => $target->period_start->toDateString(),
            'target_period_end' => $target->period_end->toDateString(),
            'target_input_hash' => $targetBinding['target_input_hash'],
            'target_fingerprint' => $targetBinding['target_fingerprint'],
            'mode' => $mode,
            'eligible_period_start' => $eligiblePeriodStart,
            'existing_unposted' => $existing['list'],
            'existing_unposted_net' => $existingUnpostedNet,
            'no_change' => $noChange,
            'new_revision' => $newRevision,
            'adjustment_key' => $adjustmentKey,
        ];
        $afterFacts = [
            'action' => $action,
            'case_id' => (int) $case->id,
            'no_change' => $noChange,
            'new_revision' => $newRevision,
            'adjustment_key' => $adjustmentKey,
            'new_confirmed' => $newConfirmed,
            'new_recorded_net' => $newConfirmed,
            'status' => $action === 'reverse' ? 'reversed' : 'posted',
            'target_after' => $targetAfter,
        ];

        return [
            'action' => $action,
            'mode' => $mode,
            'recorded_net' => $recordedNet,
            'delta' => $delta,
            'no_change' => $noChange,
            'new_revision' => $newRevision,
            'adjustment_key' => $adjustmentKey,
            'eligible_period_start' => $eligiblePeriodStart,
            'confirmed_before' => $confirmedBefore,
            'source_period_start' => $case->source_period_start->toDateString(),
            'source_period_end' => $case->source_period_end->toDateString(),
            'source_fingerprint' => (string) $case->source_fingerprint,
            'target_before' => $targetBefore,
            'target_after' => $targetAfter,
            'target_binding' => $targetBinding,
            'existing_unposted' => $existing['list'],
            'existing_unposted_net' => $existingUnpostedNet,
            'total_pending_after' => $totalPendingAfter,
            'downstream' => $downstream,
            'binding' => $binding,
            'before_hash' => SettlementFactHasher::hash($binding),
            'after_hash' => SettlementFactHasher::hash($afterFacts),
        ];
    }

    private function executeLateChange(
        string $action,
        int $caseId,
        ?int $newConsumptionKrw,
        ?int $newCommissionKrw,
        string $reason,
        int $expectedRevision,
        string $requestId,
        string $previewToken,
    ): SettlementLateCase {
        $case = SettlementLateCase::query()->findOrFail($caseId);
        $context = $this->authoriseCase($case, 'settlements.late.reverse');
        $this->assertSeparateReviewer($case, (int) $context->userId);
        if (! Str::isUuid($requestId)) {
            throw new DomainException(__('settlements.reconciliation.errors.request_id_required'));
        }
        $reason = $this->normaliseReason($reason);
        if ($expectedRevision < 1) {
            throw new DomainException(__('settlements.late.errors.revision_stale'));
        }
        $newConfirmed = ['consumption_krw' => 0, 'commission_krw' => 0];
        if ($action === 'revise') {
            if ($newConsumptionKrw === null || $newCommissionKrw === null || $newConsumptionKrw < 0 || $newCommissionKrw < 0) {
                throw new DomainException(__('settlements.late.errors.amounts_non_negative'));
            }
            $newConfirmed = ['consumption_krw' => $newConsumptionKrw, 'commission_krw' => $newCommissionKrw];
        }
        if ($previewToken === '') {
            throw new DomainException(__('settlements.reconciliation.errors.preview_invalid'));
        }
        $userId = (int) $context->userId;
        $previewRead = SettlementUpdatePreview::query()->whereKey($previewToken)->first();
        $payloadHash = $this->lateRequestHash(
            $userId,
            $caseId,
            $action,
            $expectedRevision,
            $newConsumptionKrw,
            $newCommissionKrw,
            $reason,
            $previewToken,
            $previewRead,
        );
        $existing = SettlementLateRequest::query()
            ->where('actor_id', $userId)
            ->where('request_id', $requestId)
            ->first();
        if ($existing !== null) {
            return $this->replayLateRequest($existing, $payloadHash, $caseId, $action);
        }

        $this->assertWritesEnabled();
        $expectedPreviewAction = $action === 'revise' ? 'late_revise' : 'late_reverse';
        $payload = $this->validateLatePreview($previewRead, $action, $expectedPreviewAction, $userId, $caseId, $expectedRevision, $newConfirmed);
        $targetId = (int) ($payload['target_settlement_id'] ?? 0);
        if ($case->target_settlement_id === null || (int) $case->target_settlement_id !== $targetId) {
            throw new DomainException(__($action === 'revise' ? 'settlements.late.errors.revise_only_posted' : 'settlements.late.errors.reverse_only_posted'));
        }
        $targetPre = Settlement::query()->find($targetId);
        if ($targetPre === null) {
            throw new DomainException(__('settlements.late.errors.target_not_available'));
        }
        $sourceStart = CarbonImmutable::parse($case->source_period_start);
        $sourceEnd = CarbonImmutable::parse($case->source_period_end);
        $targetPreStart = CarbonImmutable::parse($targetPre->period_start);
        $targetPreEnd = CarbonImmutable::parse($targetPre->period_end);

        try {
            $outcome = DB::transaction(function () use ($case, $reason, $previewRead, $payloadHash, $action, $caseId, $expectedRevision, $requestId, $previewToken, $userId, $newConfirmed, $expectedPreviewAction, $sourceStart, $sourceEnd, $targetPreStart, $targetPreEnd): array {
                $this->lockPeriods([
                    [(int) $case->agent_id, $sourceStart, $sourceEnd],
                    [(int) $case->agent_id, $targetPreStart, $targetPreEnd],
                ]);
                $existingLocked = SettlementLateRequest::query()
                    ->where('actor_id', $userId)
                    ->where('request_id', $requestId)
                    ->lockForUpdate()
                    ->first();
                if ($existingLocked !== null) {
                    if (! hash_equals((string) $existingLocked->payload_hash, $payloadHash)
                        || (int) $existingLocked->case_id !== $caseId
                        || (string) $existingLocked->action !== $action) {
                        throw new DomainException(__('settlements.reconciliation.errors.idempotency_conflict'));
                    }

                    return ['replay' => $this->hydrateReplayedCase($existingLocked), 'changed' => false, 'case' => null];
                }
                $lockedPreview = SettlementUpdatePreview::query()->lockForUpdate()->find($previewToken);
                $payload = $this->validateLatePreview($lockedPreview, $action, $expectedPreviewAction, $userId, $caseId, $expectedRevision, $newConfirmed);
                if ($previewRead === null
                    || ! hash_equals((string) $lockedPreview->before_hash, (string) $previewRead->before_hash)
                    || ! hash_equals((string) $lockedPreview->after_hash, (string) $previewRead->after_hash)) {
                    throw new DomainException(__('settlements.late.errors.preview_stale'));
                }
                $case = SettlementLateCase::query()->lockForUpdate()->findOrFail($caseId);
                if ($case->target_settlement_id === null || (string) $case->status !== 'posted') {
                    throw new DomainException(__($action === 'revise' ? 'settlements.late.errors.revise_only_posted' : 'settlements.late.errors.reverse_only_posted'));
                }
                if ((int) $case->revision !== $expectedRevision) {
                    throw new DomainException(__('settlements.late.errors.revision_stale'));
                }
                $target = Settlement::query()->lockForUpdate()->find($case->target_settlement_id);
                if ($target === null) {
                    throw new DomainException(__('settlements.late.errors.target_not_available'));
                }
                if ((string) $target->status !== (string) ($payload['target_status'] ?? '')
                    || (string) $target->generation_status !== (string) ($payload['target_generation_status'] ?? '')
                    || (int) $target->agent_id !== (int) ($payload['target_agent_id'] ?? -1)
                    || $target->period_start->toDateString() !== (string) ($payload['target_period_start'] ?? '')
                    || $target->period_end->toDateString() !== (string) ($payload['target_period_end'] ?? '')
                    || (int) $target->id !== (int) ($payload['target_settlement_id'] ?? -1)) {
                    throw new DomainException(__('settlements.late.errors.preview_stale'));
                }
                $validation = $this->validateLateTargetForChange($case, $target);
                $mode = (string) $validation['mode'];
                if ($mode !== (string) ($payload['mode'] ?? '')) {
                    throw new DomainException(__('settlements.late.errors.preview_stale'));
                }
                $inspection = null;
                if ($mode === 'refresh_target') {
                    $inspection = $this->assertRefreshTargetClean($case, $target);
                    if (($inspection['input_hash'] ?? null) !== ($payload['target_input_hash'] ?? null)) {
                        throw new DomainException(__('settlements.late.errors.preview_stale'));
                    }
                }
                $this->progress->assertCaseStructureValid($case);
                $computation = $this->lateChangeComputation($case, $target, $validation, $action, $newConfirmed, $userId, $inspection);
                if (! hash_equals((string) $lockedPreview->before_hash, (string) $computation['before_hash'])
                    || ! hash_equals((string) $lockedPreview->after_hash, (string) $computation['after_hash'])
                    || ! $this->sameLatePayloadFacts($computation['recorded_net'], $payload['recorded_net_before'] ?? null)
                    || ! $this->sameLatePayloadFacts($computation['delta'], $payload['delta'] ?? null)) {
                    throw new DomainException(__('settlements.late.errors.preview_stale'));
                }

                $before = $this->caseSnapshot($case);
                $freshCase = $case;
                $event = null;
                $adjustment = null;
                $changed = false;
                $delta = $computation['delta'];
                $noChange = (bool) $computation['no_change'];
                $newRevision = (int) $computation['new_revision'];
                $key = $computation['adjustment_key'];
                $targetAfterResult = null;
                $eligiblePeriodStart = $computation['eligible_period_start'];
                $targetLocked = $mode === 'locked_target_next_period';
                $statusChanged = false;

                if ($noChange) {
                    if ($action === 'revise') {
                        if ((int) $case->confirmed_consumption_krw !== $newConfirmed['consumption_krw']
                            || (int) $case->confirmed_commission_krw !== $newConfirmed['commission_krw']) {
                            $case->update([
                                'confirmed_consumption_krw' => $newConfirmed['consumption_krw'],
                                'confirmed_commission_krw' => $newConfirmed['commission_krw'],
                            ]);
                            $changed = true;
                        }
                    } else {
                        $case->update([
                            'status' => 'reversed',
                            'reversed_by' => $userId,
                            'reversed_at' => now(),
                            'reversal_reason' => $reason,
                        ]);
                        $freshCase = $case->fresh();
                        $afterSnapshot = [
                            ...$this->caseSnapshot($freshCase),
                            'adjustment_id' => null,
                            'adjustment_key' => null,
                            'reversal_net' => ['consumption_krw' => 0, 'commission_krw' => 0],
                            'target_meta' => ['mode' => 'zero_delta'],
                        ];
                        $event = $this->recordEvent($freshCase, 'reversed', $userId, (int) $freshCase->revision, 'posted', 'reversed', $before, $afterSnapshot, $reason);
                        $this->recordAudit($freshCase, 'settlements.audit.late_case_reversed', 'late_case_reversed', $userId, [
                            'reason' => $reason,
                            'revision' => (int) $freshCase->revision,
                            'adjustment_id' => null,
                            'before' => $before,
                            'after' => $this->caseSnapshot($freshCase),
                            'target_meta' => ['mode' => 'zero_delta'],
                        ]);
                        $statusChanged = true;
                        $changed = true;
                    }
                } else {
                    if ($key === null || SettlementAdjustment::query()->where('adjustment_key', $key)->exists()) {
                        throw new DomainException(__('settlements.late.errors.revision_conflict'));
                    }
                    $kind = ($delta['consumption_krw'] < 0 || $delta['commission_krw'] < 0) ? 'late_reversal' : 'late_order';
                    $metadata = [
                        'source' => $action === 'revise' ? 'late_revision' : 'late_reversal',
                        'mode' => $action === 'revise'
                            ? ($targetLocked ? 'revision_after_target_locked' : 'revision')
                            : ($targetLocked ? 'reverse_after_target_locked' : 'reverse'),
                        'case_id' => (int) $case->id,
                        'original_target_settlement_id' => (int) $target->id,
                        'original_target_status' => (string) $target->status,
                        'before_confirmed' => [
                            'consumption_krw' => (int) $case->confirmed_consumption_krw,
                            'commission_krw' => (int) $case->confirmed_commission_krw,
                        ],
                        'recorded_net_before' => $computation['recorded_net'],
                        'delta' => $delta,
                        'revision' => $newRevision,
                    ];
                    if ($action === 'revise') {
                        $metadata['after_confirmed'] = $newConfirmed;
                    }
                    if ($targetLocked) {
                        if ($eligiblePeriodStart === null) {
                            throw new DomainException(__('settlements.late.errors.target_not_available'));
                        }
                        $metadata['eligible_period_start'] = $eligiblePeriodStart;
                        $adjustment = $this->createLateAdjustment(
                            $case,
                            null,
                            $kind,
                            $key,
                            $newRevision,
                            $delta['consumption_krw'],
                            $delta['commission_krw'],
                            $reason,
                            $userId,
                            $metadata,
                            $eligiblePeriodStart,
                        );
                    } else {
                        $beforeFacts = $this->refresh->captureLateRefreshFacts($target);
                        $adjustment = $this->createLateAdjustment(
                            $case,
                            $target,
                            $kind,
                            $key,
                            $newRevision,
                            $delta['consumption_krw'],
                            $delta['commission_krw'],
                            $reason,
                            $userId,
                            $metadata,
                        );
                        $refreshResult = $this->refresh->refreshLockedForLateAdjustment(
                            $target,
                            $adjustment,
                            $beforeFacts,
                            $reason,
                            $userId,
                            null,
                            [
                                'late_case_id' => (int) $case->id,
                                'late_revision' => $newRevision,
                                'authorization_source' => $action === 'revise' ? 'late_case_revision' : 'late_case_reversal',
                            ],
                        );
                        $target->refresh();
                        $targetAfterResult = $refreshResult['after'];
                        $metadata['target_after'] = $refreshResult['after'];
                    }
                    if ($action === 'revise') {
                        $case->update([
                            'confirmed_consumption_krw' => $newConfirmed['consumption_krw'],
                            'confirmed_commission_krw' => $newConfirmed['commission_krw'],
                            'revision' => $newRevision,
                        ]);
                        $freshCase = $case->fresh();
                        $afterSnapshot = [
                            ...$this->caseSnapshot($freshCase),
                            'adjustment_id' => (int) $adjustment->id,
                            'adjustment_key' => $key,
                        ];
                        if ($targetLocked) {
                            $afterSnapshot['eligible_period_start'] = $eligiblePeriodStart;
                            $afterSnapshot['target_locked'] = true;
                        } else {
                            $afterSnapshot['target_after'] = $targetAfterResult;
                        }
                        $event = $this->recordEvent($freshCase, 'revised', $userId, $newRevision, 'posted', 'posted', $before, $afterSnapshot, $reason);
                        $audit = [
                            'reason' => $reason,
                            'revision' => $newRevision,
                            'adjustment_id' => (int) $adjustment->id,
                            'before' => $before,
                            'after' => $this->caseSnapshot($freshCase),
                        ];
                        if ($targetLocked) {
                            $audit['target_locked'] = true;
                        }
                        $this->recordAudit($freshCase, 'settlements.audit.late_case_revised', 'late_case_revised', $userId, $audit);
                    } else {
                        $case->update([
                            'status' => 'reversed',
                            'reversed_by' => $userId,
                            'reversed_at' => now(),
                            'reversal_reason' => $reason,
                            'revision' => $newRevision,
                        ]);
                        $freshCase = $case->fresh();
                        $afterSnapshot = [
                            ...$this->caseSnapshot($freshCase),
                            'adjustment_id' => (int) $adjustment->id,
                            'adjustment_key' => $key,
                            'reversal_net' => $delta,
                            'target_meta' => $metadata,
                        ];
                        $event = $this->recordEvent($freshCase, 'reversed', $userId, $newRevision, 'posted', 'reversed', $before, $afterSnapshot, $reason);
                        $this->recordAudit($freshCase, 'settlements.audit.late_case_reversed', 'late_case_reversed', $userId, [
                            'reason' => $reason,
                            'revision' => $newRevision,
                            'adjustment_id' => (int) $adjustment->id,
                            'before' => $before,
                            'after' => $this->caseSnapshot($freshCase),
                            'target_meta' => $metadata,
                        ]);
                        $statusChanged = true;
                    }
                    $changed = true;
                }

                $freshCase = SettlementLateCase::query()->findOrFail($case->id);
                $snapshot = [
                    'action' => $action,
                    'case_id' => (int) $case->id,
                    'status' => (string) $freshCase->status,
                    'result_revision' => (int) $freshCase->revision,
                    'confirmed_consumption_krw' => (int) $freshCase->confirmed_consumption_krw,
                    'confirmed_commission_krw' => (int) $freshCase->confirmed_commission_krw,
                    'event_id' => $event === null ? null : (int) $event->id,
                    'adjustment_id' => $adjustment === null ? null : (int) $adjustment->id,
                    'adjustment_key' => $adjustment?->adjustment_key,
                    'adjustment_kind' => $adjustment?->kind,
                    'delta' => $delta,
                    'recorded_net_after' => $this->recordedNet((int) $case->id),
                    'no_change' => $noChange,
                    'status_changed' => $statusChanged,
                    'target_after' => $targetAfterResult,
                    'eligible_period_start' => $eligiblePeriodStart,
                    'target_locked' => $targetLocked,
                    'case' => $freshCase->getAttributes(),
                ];
                SettlementLateRequest::query()->create([
                    'actor_id' => $userId,
                    'request_id' => $requestId,
                    'case_id' => (int) $case->id,
                    'action' => $action,
                    'payload_hash' => $payloadHash,
                    'preview_token' => $previewToken,
                    'expected_revision' => $expectedRevision,
                    'result_revision' => (int) $freshCase->revision,
                    'result_status' => (string) $freshCase->status,
                    'result_event_id' => $event === null ? null : (int) $event->id,
                    'result_adjustment_id' => $adjustment === null ? null : (int) $adjustment->id,
                    'result_adjustment_key' => $adjustment?->adjustment_key,
                    'result_snapshot' => $snapshot,
                ]);
                $lockedPreview->update(['consumed_at' => now()]);

                return ['replay' => null, 'changed' => $changed, 'case' => $freshCase];
            }, 3);
        } catch (QueryException $exception) {
            if ($this->isUniqueViolation($exception)) {
                $winner = SettlementLateRequest::query()
                    ->where('actor_id', $userId)
                    ->where('request_id', $requestId)
                    ->first();
                if ($winner !== null) {
                    return $this->replayLateRequest($winner, $payloadHash, $caseId, $action);
                }
                $message = $exception->getMessage();
                if (str_contains($message, 'settlement_adjustments_adjustment_key_unique') || str_contains($message, 'adjustment_key')) {
                    throw new DomainException(__('settlements.late.errors.revision_conflict'));
                }
            }
            throw $exception;
        }

        if ($outcome['replay'] instanceof SettlementLateCase) {
            return $outcome['replay'];
        }
        if ((bool) $outcome['changed']) {
            ReportDataVersion::bumpAfterCommit();
        }

        return $outcome['case'];
    }

    /**
     * @param  array{consumption_krw:int, commission_krw:int}  $newConfirmed
     * @return array<string, mixed> validated preview payload
     */
    private function validateLatePreview(
        ?SettlementUpdatePreview $preview,
        string $action,
        string $expectedPreviewAction,
        int $userId,
        int $caseId,
        int $expectedRevision,
        array $newConfirmed,
    ): array {
        if ($preview === null || $preview->action !== $expectedPreviewAction) {
            throw new DomainException(__('settlements.reconciliation.errors.preview_invalid'));
        }
        if ((int) $preview->actor_id !== $userId) {
            throw new AuthorizationException('Preview credentials belong to another actor.');
        }
        if ($preview->consumed_at !== null) {
            throw new DomainException(__('settlements.reconciliation.errors.preview_used'));
        }
        if ($preview->expires_at->isPast()) {
            throw new DomainException(__('settlements.reconciliation.errors.preview_expired'));
        }
        $payload = $preview->payload;
        if ((int) ($payload['preview_version'] ?? 0) !== self::PREVIEW_VERSION
            || ($payload['action'] ?? null) !== $action
            || (int) ($payload['case_id'] ?? 0) !== $caseId
            || (int) ($payload['case_revision'] ?? 0) !== $expectedRevision
            || ! is_array($payload['new_confirmed'] ?? null)
            || ! is_array($payload['delta'] ?? null)
            || ! is_array($payload['recorded_net_before'] ?? null)) {
            throw new DomainException(__('settlements.late.errors.preview_stale'));
        }
        if (! $this->sameLatePayloadFacts($payload['new_confirmed'], $newConfirmed)) {
            throw new DomainException(__('settlements.late.errors.preview_stale'));
        }

        return $payload;
    }

    private function sameLatePayloadFacts(mixed $left, mixed $right): bool
    {
        return is_array($left) && is_array($right)
            && SettlementFactHasher::hash(SettlementFactHasher::canonical($left)) === SettlementFactHasher::hash(SettlementFactHasher::canonical($right));
    }

    private function lateRequestHash(
        int $actorId,
        int $caseId,
        string $action,
        int $expectedRevision,
        ?int $newConsumptionKrw,
        ?int $newCommissionKrw,
        string $reason,
        string $previewToken,
        ?SettlementUpdatePreview $preview,
    ): string {
        return SettlementFactHasher::hash([
            'actor_id' => $actorId,
            'case_id' => $caseId,
            'action' => $action,
            'expected_revision' => $expectedRevision,
            'new_consumption_krw' => $action === 'revise' ? $newConsumptionKrw : null,
            'new_commission_krw' => $action === 'revise' ? $newCommissionKrw : null,
            'reason' => $reason,
            'preview_token' => $previewToken,
            'preview_before_hash' => $preview?->before_hash,
            'preview_after_hash' => $preview?->after_hash,
        ]);
    }

    private function replayLateRequest(SettlementLateRequest $request, string $payloadHash, int $caseId, string $action): SettlementLateCase
    {
        if (! hash_equals((string) $request->payload_hash, $payloadHash)
            || (int) $request->case_id !== $caseId
            || (string) $request->action !== $action) {
            throw new DomainException(__('settlements.reconciliation.errors.idempotency_conflict'));
        }

        return $this->hydrateReplayedCase($request);
    }

    private function hydrateReplayedCase(SettlementLateRequest $request): SettlementLateCase
    {
        $snapshot = $request->result_snapshot;
        $attributes = is_array($snapshot['case'] ?? null) ? $snapshot['case'] : [];
        if ($attributes === []) {
            $attributes = [
                'id' => (int) $request->case_id,
                'status' => (string) $request->result_status,
                'revision' => (int) $request->result_revision,
            ];
        }
        $model = new SettlementLateCase;
        $model->setRawAttributes($attributes, true);
        $model->exists = true;

        return $model;
    }

    /**
     * @return array{mode:'refresh_target'|'locked_target_next_period', target:Settlement, run:SettlementRun|null, eligible_period_start:string|null}
     */
    private function validateLateTargetForChange(SettlementLateCase $case, Settlement $target): array
    {
        if ((int) $target->agent_id !== (int) $case->agent_id
            || $target->period_start->toDateString() <= $case->source_period_end->toDateString()) {
            throw new DomainException(__('settlements.late.errors.target_not_available'));
        }
        $status = (string) $target->status;
        if ($status === 'approved') {
            throw new DomainException(__('settlements.late.errors.target_requires_rollback'));
        }
        if (in_array($status, ['pending_review', 'rejected'], true)) {
            if ((string) $target->generation_status !== 'generated' || $target->settlement_run_id === null) {
                throw new DomainException(__('settlements.late.errors.target_not_available'));
            }
            $run = SettlementRun::query()->find($target->settlement_run_id);

            return [
                'mode' => 'refresh_target',
                'target' => $target,
                'run' => $run,
                'eligible_period_start' => null,
            ];
        }
        if (in_array($status, ['settled', 'paid', 'reconciled'], true)) {
            $eligible = CarbonImmutable::parse($target->period_end)->addDay()->startOfMonth()->toDateString();

            return [
                'mode' => 'locked_target_next_period',
                'target' => $target,
                'run' => null,
                'eligible_period_start' => $eligible,
            ];
        }
        throw new DomainException(__('settlements.late.errors.target_not_available'));
    }

    /** @return array<string, mixed> */
    private function assertRefreshTargetClean(SettlementLateCase $case, Settlement $target): array
    {
        $run = $target->settlement_run_id === null ? null : SettlementRun::query()->find($target->settlement_run_id);
        $row = $this->reconciliation->inspectAgent($target->period_start, $target->period_end, (int) $case->agent_id, $run);
        if (($row['action'] ?? null) !== 'none'
            || ($row['issues'] ?? []) !== []
            || ($row['changes_detected'] ?? true) !== false) {
            throw new DomainException(__('settlements.late.errors.target_has_pending_changes'));
        }

        return $row;
    }

    /**
     * @param  array<string, mixed>|null  $inspectionRow
     * @return array{target_fingerprint:string, target_input_hash:string|null, target_status:string, target_agent_id:int, target_period_start:string, target_period_end:string, target_generation_status:string}
     */
    private function lateTargetBinding(SettlementLateCase $case, Settlement $target, ?array $inspectionRow, string $mode): array
    {
        $inputHash = $inspectionRow !== null && isset($inspectionRow['input_hash']) ? (string) $inspectionRow['input_hash'] : null;

        return [
            'target_fingerprint' => SettlementFactHasher::hash([
                'id' => (int) $target->id,
                'agent_id' => (int) $target->agent_id,
                'period_start' => $target->period_start->toDateString(),
                'period_end' => $target->period_end->toDateString(),
                'status' => (string) $target->status,
                'generation_status' => (string) $target->generation_status,
                'total_consumption_krw' => (int) $target->total_consumption_krw,
                'total_commission_krw' => (int) $target->total_commission_krw,
                'item_count' => (int) $target->item_count,
            ]),
            'target_input_hash' => $mode === 'refresh_target' ? $inputHash : null,
            'target_status' => (string) $target->status,
            'target_agent_id' => (int) $target->agent_id,
            'target_period_start' => $target->period_start->toDateString(),
            'target_period_end' => $target->period_end->toDateString(),
            'target_generation_status' => (string) $target->generation_status,
        ];
    }

    /** @return array{carry_exists:bool, carry_before_krw:int|null, carry_after_krw:int, carry_target_settlement_id:int|null, carry_target_locked:bool} */
    private function downstreamCarryPreview(Settlement $target, int $afterCommission): array
    {
        $carry = SettlementAdjustment::query()->where('adjustment_key', 'carry:settlement:'.$target->id)->first();
        $carryAfter = min(0, $afterCommission);
        $downstream = [
            'carry_exists' => $carry !== null,
            'carry_before_krw' => $carry === null ? null : (int) $carry->commission_delta_krw,
            'carry_after_krw' => $carryAfter,
            'carry_target_settlement_id' => $carry?->target_settlement_id === null ? null : (int) $carry->target_settlement_id,
            'carry_target_locked' => false,
        ];
        if ($carry !== null && $carry->target_settlement_id !== null && (int) $carry->commission_delta_krw !== $carryAfter) {
            $carryTarget = Settlement::query()->find($carry->target_settlement_id);
            if ($carryTarget !== null && ! in_array($carryTarget->status, ['pending_review', 'rejected'], true)) {
                throw new DomainException(__('settlements.late.errors.target_downstream_carry_locked', ['id' => $carryTarget->id]));
            }
        }

        return $downstream;
    }

    /**
     * @return array{list: list<array{adjustment_id:int,revision:int|null,kind:string,consumption_delta_krw:int,commission_delta_krw:int,eligible_period_start:string,target_settlement_id:int|null}>, net: array{consumption_krw:int,commission_krw:int}}
     */
    private function unpostedCaseAdjustments(SettlementLateCase $case): array
    {
        $adjustments = SettlementAdjustment::query()->where('late_case_id', $case->id)->orderBy('id')->get();
        $targetIds = [];
        foreach ($adjustments as $adjustment) {
            if ($adjustment->target_settlement_id !== null) {
                $targetIds[(int) $adjustment->target_settlement_id] = true;
            }
            if ($adjustment->reserved_target_settlement_id !== null) {
                $targetIds[(int) $adjustment->reserved_target_settlement_id] = true;
            }
        }
        $settlements = $targetIds === [] ? collect() : Settlement::query()->whereIn('id', array_keys($targetIds))->get()->keyBy('id');
        $itemCounts = [];
        if ($targetIds !== []) {
            foreach (DB::table('settlement_items')
                ->selectRaw('settlement_id, count(*) as rows')
                ->whereIn('settlement_id', array_keys($targetIds))
                ->groupBy('settlement_id')
                ->get() as $row) {
                $itemCounts[(int) $row->settlement_id] = (int) $row->rows;
            }
        }
        $list = [];
        $net = ['consumption_krw' => 0, 'commission_krw' => 0];
        foreach ($adjustments as $adjustment) {
            $effectiveTargetId = $adjustment->target_settlement_id !== null
                ? (int) $adjustment->target_settlement_id
                : ($adjustment->reserved_target_settlement_id !== null ? (int) $adjustment->reserved_target_settlement_id : null);
            $posted = false;
            if ($effectiveTargetId !== null && $settlements->has($effectiveTargetId)) {
                $target = $settlements->get($effectiveTargetId);
                $rolledBack = in_array((string) $target->status, ['pending_review', 'rejected'], true)
                    && in_array((string) $target->generation_status, ['pending', 'unverified'], true)
                    && (int) $target->item_count === 0
                    && ($itemCounts[$effectiveTargetId] ?? 0) === 0
                    && (int) $target->total_consumption_krw === 0
                    && (int) $target->total_commission_krw === 0
                    && $target->generated_at === null;
                $posted = ! $rolledBack && (string) $target->generation_status === 'generated';
            }
            if ($posted) {
                continue;
            }
            $list[] = [
                'adjustment_id' => (int) $adjustment->id,
                'revision' => $adjustment->revision === null ? null : (int) $adjustment->revision,
                'kind' => (string) $adjustment->kind,
                'consumption_delta_krw' => (int) $adjustment->consumption_delta_krw,
                'commission_delta_krw' => (int) $adjustment->commission_delta_krw,
                'eligible_period_start' => $adjustment->eligible_period_start->toDateString(),
                'target_settlement_id' => $adjustment->target_settlement_id === null ? null : (int) $adjustment->target_settlement_id,
            ];
            $net['consumption_krw'] += (int) $adjustment->consumption_delta_krw;
            $net['commission_krw'] += (int) $adjustment->commission_delta_krw;
        }

        return ['list' => $list, 'net' => $net];
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return (string) $exception->getCode() === '23505'
            || str_contains($exception->getMessage(), 'SQLSTATE[23505]');
    }

    /** @return array<string, mixed> */
    public function caseDetail(int $caseId): array
    {
        $case = SettlementLateCase::query()->findOrFail($caseId);
        $context = $this->authoriseCaseView($case);
        $agentRef = app(AgentReferenceReader::class)->agentsByIds([(int) $case->agent_id])[(int) $case->agent_id] ?? null;
        $events = SettlementLateCaseEvent::query()->where('late_case_id', $case->id)->orderBy('id')->get();
        $adjustments = SettlementAdjustment::query()->where('late_case_id', $case->id)->orderBy('id')->get();
        $target = $case->target_settlement_id === null ? null : Settlement::query()->find($case->target_settlement_id);
        $targetStatus = $target?->status;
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
        $progress = $this->progress->forCase($case);
        /** @var list<array<string, mixed>> $progressItemRows */
        $progressItemRows = is_array($progress['items'] ?? null) ? $progress['items'] : [];
        $progressItems = collect($progressItemRows)->keyBy('adjustment_id');
        $differentReviewer = $context->userId !== null && (int) $context->userId !== (int) $case->submitted_by;
        $can = [
            'resubmit' => $case->status === 'returned' && $context->canAccess('settlements.late.submit', agentId: (int) $case->agent_id),
            'review' => $case->status === 'pending_review' && $differentReviewer && $context->canAccess('settlements.late.review', agentId: (int) $case->agent_id),
            'post' => $case->status === 'awaiting_target' && $differentReviewer && $context->canAccess('settlements.late.post', agentId: (int) $case->agent_id),
            'reverse' => $case->status === 'posted' && $differentReviewer && $context->canAccess('settlements.late.reverse', agentId: (int) $case->agent_id),
            'review_separation_ok' => $differentReviewer,
        ];
        $coverageRow = null;
        try {
            $start = CarbonImmutable::parse($case->source_period_start);
            $end = CarbonImmutable::parse($case->source_period_end);
            $run = $this->reconciliation->runForPeriod($start, $end);
            $coverage = $this->coverage->inspectPeriod($end->toDateString(), $run?->id);
            $coverageRow = collect($coverage['rows'])->first(static fn (array $r): bool => (int) $r['order_id'] === (int) $case->source_order_id);
        } catch (\Throwable) {
            $coverageRow = null;
        }

        return [
            'case' => [
                ...$this->caseSnapshot($case),
                'source_order_id' => (int) $case->source_order_id,
                'order_commission_id' => $case->order_commission_id === null ? null : (int) $case->order_commission_id,
                'agent_id' => (int) $case->agent_id,
                'agent' => [
                    'id' => (int) $case->agent_id,
                    'code' => (string) ($agentRef['code'] ?? ''),
                    'name' => (string) ($agentRef['name'] ?? __('settlements.labels.unknown_agent').' #'.$case->agent_id),
                ],
                'source_period_start' => $case->source_period_start->toDateString(),
                'source_period_end' => $case->source_period_end->toDateString(),
                'source_settlement_id' => $case->source_settlement_id === null ? null : (int) $case->source_settlement_id,
                'source_consumption_krw' => (int) $case->source_consumption_krw,
                'source_commission_krw' => (int) $case->source_commission_krw,
                'source_facts' => $case->source_facts,
                'submitted_by' => (int) $case->submitted_by,
                'submitted_at' => $case->submitted_at->toIso8601String(),
                'reviewed_by' => $case->reviewed_by === null ? null : (int) $case->reviewed_by,
                'reviewed_at' => $case->reviewed_at?->toIso8601String(),
                'review_note' => $case->review_note,
                'return_reason' => $case->return_reason,
                'evidence_reference' => $case->evidence_reference,
                'skip_reason' => $case->skip_reason,
                'target_selected_by' => $case->target_selected_by === null ? null : (int) $case->target_selected_by,
                'target_selected_at' => $case->target_selected_at?->toIso8601String(),
                'posted_by' => $case->posted_by === null ? null : (int) $case->posted_by,
                'posted_at' => $case->posted_at?->toIso8601String(),
                'reversed_by' => $case->reversed_by === null ? null : (int) $case->reversed_by,
                'reversed_at' => $case->reversed_at?->toIso8601String(),
                'reversal_reason' => $case->reversal_reason,
                'derived_status' => $derived,
                'posting_progress' => $progress,
                'target_status' => $targetStatus,
                'offline_payment' => [
                    'date' => $case->offline_payment_date?->toDateString(),
                    'currency' => $case->offline_currency,
                    'amount' => $case->offline_amount,
                    'exchange_rate' => $case->offline_exchange_rate,
                    'payee' => $case->offline_payee,
                    'payee_matches_agent' => (bool) $case->offline_payee_matches_agent,
                    'confirmed_by' => $case->offline_confirmed_by === null ? null : (int) $case->offline_confirmed_by,
                    'confirmed_at' => $case->offline_confirmed_at?->toIso8601String(),
                ],
            ],
            'events' => $events->map(static fn (SettlementLateCaseEvent $event): array => [
                'id' => (int) $event->id,
                'event' => (string) $event->event,
                'actor_id' => $event->actor_id === null ? null : (int) $event->actor_id,
                'revision' => $event->revision === null ? null : (int) $event->revision,
                'from_status' => $event->from_status,
                'to_status' => $event->to_status,
                'before' => $event->before,
                'after' => $event->after,
                'reason' => $event->reason,
                'created_at' => $event->created_at->toIso8601String(),
            ])->all(),
            'adjustments' => $adjustments->map(static function (SettlementAdjustment $a) use ($progressItems): array {
                $item = $progressItems->get((int) $a->id);
                $item = is_array($item) ? $item : null;

                return [
                    'id' => (int) $a->id,
                    'key' => (string) $a->adjustment_key,
                    'kind' => (string) $a->kind,
                    'revision' => $a->revision === null ? null : (int) $a->revision,
                    'target_settlement_id' => $a->target_settlement_id === null ? null : (int) $a->target_settlement_id,
                    'reserved_target_settlement_id' => $a->reserved_target_settlement_id === null ? null : (int) $a->reserved_target_settlement_id,
                    'eligible_period_start' => $a->eligible_period_start->toDateString(),
                    'consumption_delta_krw' => (int) $a->consumption_delta_krw,
                    'commission_delta_krw' => (int) $a->commission_delta_krw,
                    'reason' => (string) $a->reason,
                    'created_by' => $a->created_by === null ? null : (int) $a->created_by,
                    'posting_state' => $item['state'] ?? null,
                    'target_period_start' => $item['target_period_start'] ?? null,
                    'target_period_end' => $item['target_period_end'] ?? null,
                    'target_status' => $item['target_status'] ?? null,
                    'progress_reason_code' => $item['reason_code'] ?? null,
                ];
            })->all(),
            'recorded_net' => $this->recordedNet((int) $case->id),
            'target' => $target === null ? null : [
                'id' => (int) $target->id,
                'period_start' => $target->period_start->toDateString(),
                'period_end' => $target->period_end->toDateString(),
                'status' => (string) $target->status,
                'generation_status' => (string) $target->generation_status,
                'total_consumption_krw' => (int) $target->total_consumption_krw,
                'total_commission_krw' => (int) $target->total_commission_krw,
                'item_count' => (int) $target->item_count,
            ],
            'target_candidates' => in_array($case->status, ['awaiting_target', 'posted'], true) ? $this->targetCandidatesInternal($case) : [],
            'coverage_row' => $coverageRow,
            'can' => $can,
            'late_write_enabled' => (bool) config('settlements.late_write_enabled', false),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function targetCandidatesInternal(SettlementLateCase $case): array
    {
        $latestEnd = app(SettlementPeriodCalculator::class)->latestClosedPeriod($this->clock->now())->end->toDateString();
        $settlements = Settlement::query()
            ->where('agent_id', $case->agent_id)
            ->whereDate('period_start', '>', $case->source_period_end)
            ->whereIn('status', ['pending_review', 'rejected'])
            ->where('generation_status', 'generated')
            ->whereNotNull('settlement_run_id')
            ->orderBy('period_start')
            ->orderBy('id')
            ->get()
            ->filter(static fn (Settlement $s): bool => $s->period_end->toDateString() <= $latestEnd)
            ->values();
        $candidates = [];
        foreach ($settlements as $index => $settlement) {
            $candidates[] = [
                'settlement_id' => (int) $settlement->id,
                'period_start' => $settlement->period_start->toDateString(),
                'period_end' => $settlement->period_end->toDateString(),
                'status' => (string) $settlement->status,
                'generation_status' => (string) $settlement->generation_status,
                'settlement_run_id' => (string) $settlement->settlement_run_id,
                'total_consumption_krw' => (int) $settlement->total_consumption_krw,
                'total_commission_krw' => (int) $settlement->total_commission_krw,
                'item_count' => (int) $settlement->item_count,
                'payment_due_on' => $settlement->payment_due_on?->toDateString(),
                'is_earliest' => $index === 0,
                'selected' => $case->target_settlement_id !== null && (int) $case->target_settlement_id === (int) $settlement->id,
            ];
        }

        return $candidates;
    }

    /** @return array{agent_id: int, start: CarbonImmutable, end: CarbonImmutable, period_end: string, run_id: string|null, source_settlement_id: int|null} */
    private function resolveSourceForOrder(int $orderId, ?string $periodEnd): array
    {
        $context = $this->access->current();
        $restrict = $this->scope->canReadOrganizationWide() ? null : $this->scope->agentIds();
        $facts = $this->coverage->sourceFactsForOrder($orderId, $restrict);
        if ($facts['order'] === null || $facts['order']->agentId === null || $facts['order']->agentId <= 0) {
            throw new AuthorizationException('Order is outside the visible settlement scope.');
        }
        $agentId = (int) $facts['order']->agentId;
        $sourceSettlement = DB::table('settlement_items as item')
            ->join('order_commissions as commission', 'commission.id', '=', 'item.order_commission_id')
            ->join('settlements as settlement', 'settlement.id', '=', 'item.settlement_id')
            ->where('commission.order_id', $orderId)
            ->whereIn('settlement.status', ['settled', 'paid', 'reconciled'])
            ->orderBy('settlement.id')
            ->first([
                'settlement.id', 'settlement.agent_id', 'settlement.period_start', 'settlement.period_end',
                'settlement.settlement_run_id',
            ]);
        if ($sourceSettlement !== null) {
            $start = CarbonImmutable::parse($sourceSettlement->period_start);
            $end = CarbonImmutable::parse($sourceSettlement->period_end);
            $runId = $sourceSettlement->settlement_run_id === null ? null : (string) $sourceSettlement->settlement_run_id;
            if ($runId === null) {
                $run = $this->reconciliation->runForPeriod($start, $end);
                $runId = $run?->id;
            }

            return [
                'agent_id' => $agentId,
                'start' => $start,
                'end' => $end,
                'period_end' => $end->toDateString(),
                'run_id' => $runId,
                'source_settlement_id' => (int) $sourceSettlement->id,
            ];
        }
        $resolved = null;
        $start = null;
        $end = null;
        $run = null;
        if ($periodEnd !== null && trim($periodEnd) !== '') {
            $resolved = $this->reconciliation->resolvePeriod(trim($periodEnd));
            $run = $resolved['run'];
        } else {
            $occurred = $facts['order']->occurredOn ?? CarbonImmutable::now()->startOfMonth();
            $start = $occurred->startOfMonth();
            $end = $occurred->endOfMonth();
            $run = $this->reconciliation->runForPeriod($start, $end);
        }
        $start = $resolved['start'] ?? $start ?? $run?->period_start;
        $end = $resolved['end'] ?? $end ?? $run?->period_end;
        if (! $start instanceof CarbonImmutable || ! $end instanceof CarbonImmutable) {
            throw new DomainException(__('settlements.late.errors.source_incomplete'));
        }

        return [
            'agent_id' => $agentId,
            'start' => $start,
            'end' => $end,
            'period_end' => $end->toDateString(),
            'run_id' => $run?->id,
            'source_settlement_id' => null,
        ];
    }

    private function assertSourceSelfConsistent(SettlementPeriodOrderFactData $order, OrderCommission $commission, int $agentId): void
    {
        if (! $order->qualifiesForAgentSettlement() || $order->agentId !== $agentId
            || (int) $commission->agent_id !== $agentId || $order->occurredOn === null) {
            throw new DomainException(__('settlements.late.errors.not_candidate'));
        }
        $expected = BigDecimal::of($order->amountKrw)
            ->multipliedBy((int) $commission->rate_bps)
            ->dividedBy(10000, 0, RoundingMode::HalfUp)
            ->toInt();
        if ($expected !== (int) $commission->amount_krw) {
            throw new DomainException(__('settlements.late.errors.not_candidate'));
        }
        if (! in_array($agentId, $this->agentEligibleForDate($order->occurredOn), true)) {
            throw new DomainException(__('settlements.late.errors.not_candidate'));
        }
    }

    /** @return list<int> */
    private function agentEligibleForDate(CarbonImmutable $date): array
    {
        return array_map('intval', $this->agents()->eligibleForPeriod($date, $date));
    }

    private function agents(): SettlementAgentGateway
    {
        return app(SettlementAgentGateway::class);
    }

    private function recheckReviewSource(SettlementLateCase $case): void
    {
        $facts = $this->coverage->sourceFactsForOrder((int) $case->source_order_id, [(int) $case->agent_id]);
        if ($facts['order'] === null || $facts['commission'] === null
            || ! hash_equals((string) $case->source_fingerprint, (string) $facts['fingerprint'])) {
            throw new DomainException(__('settlements.late.errors.source_changed'));
        }
        $this->assertSourceSelfConsistent($facts['order'], $facts['commission'], (int) $case->agent_id);
        $start = CarbonImmutable::parse($case->source_period_start);
        $end = CarbonImmutable::parse($case->source_period_end);
        $run = $this->reconciliation->runForPeriod($start, $end);
        $coverage = $this->coverage->inspectPeriod($end->toDateString(), $run?->id, (int) $case->id);
        $row = collect($coverage['rows'])->first(static fn (array $r): bool => (int) $r['order_id'] === (int) $case->source_order_id);
        if ($row === null || ($row['classification'] ?? null) !== 'uncovered_candidate') {
            throw new DomainException(__('settlements.late.errors.coverage_changed'));
        }
    }

    /**
     * @param  array<string, mixed>  $payment
     * @return array{payment_date: string, currency: string, amount: string, exchange_rate: string|null, payee: string, evidence_reference: string}
     */
    private function validateOfflinePayment(SettlementLateCase $case, array $payment): array
    {
        $dateRaw = trim((string) ($payment['payment_date'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateRaw) !== 1) {
            throw new DomainException(__('settlements.late.errors.payment_date_required'));
        }
        try {
            $date = CarbonImmutable::parse($dateRaw, 'Asia/Shanghai');
        } catch (\Throwable) {
            throw new DomainException(__('settlements.late.errors.payment_date_required'));
        }
        if ($date->toDateString() > $this->clock->now()->toDateString()) {
            throw new DomainException(__('settlements.late.errors.payment_date_future'));
        }
        $currency = strtoupper(trim((string) ($payment['currency'] ?? '')));
        if (! in_array($currency, ['KRW', 'CNY'], true)) {
            throw new DomainException(__('settlements.late.errors.payment_currency_invalid'));
        }
        try {
            $amount = BigDecimal::of((string) ($payment['amount'] ?? ''));
        } catch (MathException) {
            throw new DomainException(__('settlements.late.errors.payment_amount_invalid'));
        }
        if ($amount->isLessThanOrEqualTo(0)) {
            throw new DomainException(__('settlements.late.errors.payment_amount_invalid'));
        }
        $payee = trim((string) ($payment['payee'] ?? ''));
        if ($payee === '' || mb_strlen($payee) > 255) {
            throw new DomainException(__('settlements.late.errors.payment_payee_required'));
        }
        $matches = filter_var($payment['payee_matches_agent'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (! $matches) {
            throw new DomainException(__('settlements.late.errors.payment_payee_mismatch'));
        }
        $evidence = $this->normaliseOptionalText((string) ($payment['evidence_reference'] ?? ''));
        if ($evidence === null) {
            throw new DomainException(__('settlements.late.errors.payment_evidence_required'));
        }
        if (mb_strlen($evidence) > 2000) {
            throw new DomainException(__('settlements.refresh.errors.reason_too_long'));
        }
        $rate = null;
        if ($currency === 'KRW') {
            $krw = $amount->toScale(0, RoundingMode::HalfUp)->toInt();
            $storedAmount = $amount->toScale(2, RoundingMode::HalfUp)->__toString();
        } else {
            try {
                $rate = BigDecimal::of((string) ($payment['exchange_rate'] ?? ''));
            } catch (MathException) {
                throw new DomainException(__('settlements.late.errors.payment_exchange_rate_required'));
            }
            if ($rate->isLessThanOrEqualTo(0)) {
                throw new DomainException(__('settlements.late.errors.payment_exchange_rate_required'));
            }
            if ($rate->toScale(6, RoundingMode::HalfUp)->isLessThanOrEqualTo(0)) {
                throw new DomainException(__('settlements.late.errors.payment_exchange_rate_required'));
            }
            $krw = $amount->multipliedBy($rate)->toScale(0, RoundingMode::HalfUp)->toInt();
            $storedAmount = $amount->toScale(2, RoundingMode::HalfUp)->__toString();
        }
        if ($krw !== (int) $case->confirmed_commission_krw) {
            throw new DomainException(__('settlements.late.errors.payment_not_full'));
        }

        return [
            'payment_date' => $date->toDateString(),
            'currency' => $currency,
            'amount' => $storedAmount,
            'exchange_rate' => $rate?->toScale(6, RoundingMode::HalfUp)->__toString(),
            'payee' => $payee,
            'evidence_reference' => $evidence,
        ];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function createLateAdjustment(
        SettlementLateCase $case,
        ?Settlement $target,
        string $kind,
        string $key,
        int $revision,
        int $consumptionDelta,
        int $commissionDelta,
        string $reason,
        int $actorId,
        array $snapshot,
        ?string $eligiblePeriodStart = null,
    ): SettlementAdjustment {
        $eligible = $eligiblePeriodStart ?? $target?->period_start?->toDateString();
        if ($eligible === null || $target === null && $eligiblePeriodStart === null) {
            throw new DomainException(__('settlements.late.errors.target_not_available'));
        }

        return SettlementAdjustment::query()->create([
            'agent_id' => $case->agent_id,
            'source_order_id' => $case->source_order_id,
            'order_commission_id' => $case->order_commission_id,
            'original_settlement_id' => null,
            'target_settlement_id' => $target?->id,
            'reserved_target_settlement_id' => $target?->id,
            'adjustment_key' => $key,
            'kind' => $kind,
            'late_case_id' => $case->id,
            'revision' => $revision,
            'eligible_period_start' => $eligible,
            'consumption_delta_krw' => $consumptionDelta,
            'commission_delta_krw' => $commissionDelta,
            'reason' => $reason,
            'created_by' => $actorId,
            'snapshot' => [
                ...$snapshot,
                'actor_id' => $actorId,
                'late_case_id' => (int) $case->id,
                'late_case_revision' => $revision,
                'adjustment_kind' => $kind,
                'source_order_id' => (int) $case->source_order_id,
                'order_commission_id' => $case->order_commission_id === null ? null : (int) $case->order_commission_id,
                'source_period_start' => $case->source_period_start->toDateString(),
                'source_period_end' => $case->source_period_end->toDateString(),
            ],
        ]);
    }

    /** @return array{consumption_krw: int, commission_krw: int} */
    private function recordedNet(int $caseId): array
    {
        $adjustments = SettlementAdjustment::query()->where('late_case_id', $caseId)->get();

        return [
            'consumption_krw' => (int) $adjustments->sum('consumption_delta_krw'),
            'commission_krw' => (int) $adjustments->sum('commission_delta_krw'),
        ];
    }

    private function assertTargetStillCandidate(SettlementLateCase $case, Settlement $target): void
    {
        if ($target->agent_id !== $case->agent_id
            || $target->period_start->toDateString() <= $case->source_period_end->toDateString()
            || ! in_array($target->status, ['pending_review', 'rejected'], true)
            || $target->generation_status !== 'generated'
            || $target->settlement_run_id === null) {
            throw new DomainException(__('settlements.late.errors.target_not_available'));
        }
        $candidateIds = array_map(static fn (array $c): int => (int) $c['settlement_id'], $this->targetCandidatesInternal($case));
        if (! in_array((int) $target->id, $candidateIds, true)) {
            throw new DomainException(__('settlements.late.errors.target_not_available'));
        }
    }

    private function authoriseCase(SettlementLateCase $case, string $permission): AccessContext
    {
        $context = $this->access->current();
        if (! $context->authenticated || $context->userId === null) {
            throw new AuthorizationException('A late-settlement action requires an authenticated employee.');
        }
        if (! $context->canAccess('settlements.view', agentId: (int) $case->agent_id)) {
            throw new AuthorizationException('Case is outside the visible settlement scope.');
        }
        if (! $context->canAccess($permission, agentId: (int) $case->agent_id)) {
            throw new AuthorizationException('Missing permission: '.$permission);
        }

        return $context;
    }

    private function authoriseCaseView(SettlementLateCase $case): AccessContext
    {
        $context = $this->access->current();
        if (! $context->authenticated || ! $context->canAccess('settlements.view', agentId: (int) $case->agent_id)
            || ! $context->canAccess('settlements.detail.view', agentId: (int) $case->agent_id)) {
            throw new AuthorizationException('Case is outside the visible settlement detail scope.');
        }

        return $context;
    }

    private function assertSeparateReviewer(SettlementLateCase $case, int $actorId): void
    {
        if ((int) $case->submitted_by === $actorId) {
            throw new DomainException(__('settlements.late.errors.self_review_forbidden'));
        }
    }

    private function assertWritesEnabled(): void
    {
        if (! (bool) config('settlements.late_write_enabled', false)) {
            throw new DomainException(__('settlements.late.errors.disabled'));
        }
    }

    /** @param list<array{0: int, 1: CarbonImmutable, 2: CarbonImmutable}> $periods */
    private function lockPeriods(array $periods): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('Late settlement locking requires an open transaction.');
        }
        $scopes = [];
        foreach ($periods as [$agentId, $start, $end]) {
            array_push($scopes, ...$this->calculation->lockScopesForPeriod($agentId, $start, $end));
        }
        $scopes = array_values(array_unique($scopes));
        sort($scopes);
        SettlementPeriodLock::lockScopes($scopes);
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

    private function normaliseOptionalText(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function recordEvent(
        SettlementLateCase $case,
        string $event,
        ?int $actorId,
        ?int $revision,
        ?string $fromStatus,
        ?string $toStatus,
        ?array $before,
        ?array $after,
        ?string $reason = null,
    ): SettlementLateCaseEvent {
        return SettlementLateCaseEvent::query()->create([
            'late_case_id' => $case->id,
            'event' => $event,
            'actor_id' => $actorId,
            'revision' => $revision,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'before' => $before,
            'after' => $after,
            'reason' => $reason,
            'created_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $properties */
    private function recordAudit(
        SettlementLateCase $case,
        string $messageKey,
        string $event,
        int $actorId,
        array $properties = [],
    ): void {
        $this->audit->record(
            description: __($messageKey),
            properties: [
                'late_case_id' => (int) $case->id,
                'source_order_id' => (int) $case->source_order_id,
                ...$properties,
            ],
            causerId: $actorId,
            subject: $case,
            logName: 'settlement',
            event: $event,
            ipAddress: app()->bound('request') ? request()->ip() : null,
            messageKey: $messageKey,
        );
    }

    /** @return array<string, mixed> */
    private function caseSnapshot(SettlementLateCase $case): array
    {
        return [
            'id' => (int) $case->id,
            'status' => (string) $case->status,
            'revision' => (int) $case->revision,
            'confirmed_consumption_krw' => (int) $case->confirmed_consumption_krw,
            'confirmed_commission_krw' => (int) $case->confirmed_commission_krw,
            'target_settlement_id' => $case->target_settlement_id === null ? null : (int) $case->target_settlement_id,
            'skip_reason' => $case->skip_reason,
            'return_reason' => $case->return_reason,
            'evidence_reference' => $case->evidence_reference,
            'offline_payment_date' => $case->offline_payment_date?->toDateString(),
            'offline_currency' => $case->offline_currency,
            'offline_amount' => $case->offline_amount,
            'offline_payee' => $case->offline_payee,
            'source_fingerprint' => (string) $case->source_fingerprint,
        ];
    }
}
