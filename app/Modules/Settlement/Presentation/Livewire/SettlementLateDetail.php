<?php

namespace App\Modules\Settlement\Presentation\Livewire;

use App\Modules\Settlement\Application\Services\SettlementLateService;
use DomainException;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class SettlementLateDetail extends Component
{
    public int $caseId;

    public string $resubmitReason = '';

    public string $resubmitEvidence = '';

    public string $reviewReason = '';

    public string $reviewNote = '';

    public string $offlineDate = '';

    public string $offlineCurrency = 'KRW';

    public string $offlineAmount = '';

    public string $offlineRate = '';

    public string $offlinePayee = '';

    public bool $offlinePayeeMatches = false;

    public string $offlineEvidence = '';

    public string $skipReason = '';

    /** @var array<string, mixed>|null */
    public ?array $postPreview = null;

    public string $postReason = '';

    public int $expectedRevision = 0;

    public string $newConsumption = '';

    public string $newCommission = '';

    public string $revisionReason = '';

    /** @var array<string, mixed>|null */
    public ?array $revisionPreview = null;

    public ?string $revisionRequestId = null;

    public string $reverseReason = '';

    public bool $reverseConfirmed = false;

    /** @var array<string, mixed>|null */
    public ?array $reversalPreview = null;

    public ?string $reversalRequestId = null;

    public function mount(int $lateCase, SettlementLateService $late): void
    {
        $this->caseId = $lateCase;
        $detail = $late->caseDetail($lateCase);
        $this->fillAmounts($detail);
    }

    public function resubmit(SettlementLateService $late): void
    {
        $this->runAction(function () use ($late): void {
            $late->resubmitCase($this->caseId, $this->resubmitReason, $this->resubmitEvidence);
            $this->resubmitReason = '';
            $this->resubmitEvidence = '';
        }, __('settlements.late.audit.late_case_resubmitted'), $late);
    }

    public function returnCase(SettlementLateService $late): void
    {
        $this->runAction(fn () => $late->returnCase($this->caseId, $this->reviewReason), __('settlements.late.detail.events.returned'), $late);
    }

    public function approve(SettlementLateService $late): void
    {
        $this->runAction(fn () => $late->approveForTarget($this->caseId, $this->reviewNote), __('settlements.late.audit.late_case_approved'), $late);
    }

    public function dismiss(SettlementLateService $late): void
    {
        $this->runAction(fn () => $late->dismissCase($this->caseId, $this->reviewReason), __('settlements.late.audit.late_case_dismissed'), $late);
    }

    public function confirmOfflinePaid(SettlementLateService $late): void
    {
        $this->runAction(fn () => $late->confirmOfflinePaid($this->caseId, [
            'payment_date' => $this->offlineDate,
            'currency' => $this->offlineCurrency,
            'amount' => $this->offlineAmount,
            'exchange_rate' => $this->offlineCurrency === 'CNY' ? $this->offlineRate : null,
            'payee' => $this->offlinePayee,
            'payee_matches_agent' => $this->offlinePayeeMatches,
            'evidence_reference' => $this->offlineEvidence,
        ], $this->reviewNote), __('settlements.late.audit.late_case_offline_paid'), $late);
    }

    public function selectTarget(int $targetSettlementId, SettlementLateService $late): void
    {
        $this->runAction(fn () => $late->selectTarget($this->caseId, $targetSettlementId, $this->skipReason === '' ? null : $this->skipReason), __('settlements.late.audit.late_case_target_selected'), $late);
        $this->postPreview = null;
    }

    public function previewPost(?int $targetSettlementId, SettlementLateService $late): void
    {
        try {
            $this->postPreview = $late->previewTargetPost($this->caseId, $targetSettlementId, $this->skipReason === '' ? null : $this->skipReason);
            $this->postReason = '';
        } catch (DomainException $exception) {
            Flux::toast(variant: 'danger', text: $exception->getMessage());
        }
    }

    public function cancelPostPreview(): void
    {
        $this->postPreview = null;
        $this->postReason = '';
    }

    public function confirmPost(SettlementLateService $late): void
    {
        if ($this->postPreview === null) {
            return;
        }
        $this->runAction(function () use ($late): void {
            $late->postToTarget($this->caseId, (string) $this->postPreview['preview_token'], $this->postReason);
            $this->postPreview = null;
            $this->postReason = '';
        }, __('settlements.late.audit.late_case_posted'), $late);
    }

    public function previewRevise(SettlementLateService $late): void
    {
        $consumption = $this->strictNonNegativeInteger($this->newConsumption);
        $commission = $this->strictNonNegativeInteger($this->newCommission);
        if ($consumption === null || $commission === null) {
            Flux::toast(variant: 'danger', text: __('settlements.late.errors.amounts_non_negative'));

            return;
        }
        try {
            $this->revisionPreview = $late->previewRevision($this->caseId, $consumption, $commission, $this->expectedRevision);
            $this->revisionRequestId = (string) Str::uuid();
        } catch (DomainException $exception) {
            Flux::toast(variant: 'danger', text: $exception->getMessage());
            $this->clearRevisionPreview();
        }
    }

    public function confirmRevise(SettlementLateService $late): void
    {
        if ($this->revisionPreview === null || $this->revisionRequestId === null) {
            return;
        }
        $consumption = $this->strictNonNegativeInteger($this->newConsumption);
        $commission = $this->strictNonNegativeInteger($this->newCommission);
        if ($consumption === null || $commission === null) {
            Flux::toast(variant: 'danger', text: __('settlements.late.errors.amounts_non_negative'));

            return;
        }
        if (trim($this->revisionReason) === '') {
            Flux::toast(variant: 'danger', text: __('settlements.refresh.errors.reason_required'));

            return;
        }
        try {
            $late->revisePosted(
                $this->caseId,
                $consumption,
                $commission,
                $this->revisionReason,
                $this->expectedRevision,
                $this->revisionRequestId,
                (string) $this->revisionPreview['preview_token'],
            );
            Flux::toast(variant: 'success', text: __('settlements.late.audit.late_case_revised'));
            $this->revisionReason = '';
            $this->clearRevisionPreview();
            $this->fillAmounts($late->caseDetail($this->caseId));
        } catch (DomainException $exception) {
            Flux::toast(variant: 'danger', text: $exception->getMessage());
            if ($this->isStaleFailure($exception->getMessage())) {
                $this->clearRevisionPreview();
            }
        }
    }

    public function cancelRevisionPreview(): void
    {
        $this->clearRevisionPreview();
    }

    public function previewReverse(SettlementLateService $late): void
    {
        try {
            $this->reversalPreview = $late->previewReversal($this->caseId, $this->expectedRevision);
            $this->reversalRequestId = (string) Str::uuid();
        } catch (DomainException $exception) {
            Flux::toast(variant: 'danger', text: $exception->getMessage());
            $this->clearReversalPreview();
        }
    }

    public function confirmReverse(SettlementLateService $late): void
    {
        if (! $this->reverseConfirmed) {
            Flux::toast(variant: 'danger', text: __('settlements.reconciliation.errors.confirmation_required'));

            return;
        }
        if ($this->reversalPreview === null || $this->reversalRequestId === null) {
            return;
        }
        if (trim($this->reverseReason) === '') {
            Flux::toast(variant: 'danger', text: __('settlements.refresh.errors.reason_required'));

            return;
        }
        try {
            $late->reversePosted(
                $this->caseId,
                $this->reverseReason,
                $this->expectedRevision,
                $this->reversalRequestId,
                (string) $this->reversalPreview['preview_token'],
            );
            Flux::toast(variant: 'success', text: __('settlements.late.audit.late_case_reversed'));
            $this->reverseReason = '';
            $this->reverseConfirmed = false;
            $this->clearReversalPreview();
            $this->fillAmounts($late->caseDetail($this->caseId));
        } catch (DomainException $exception) {
            Flux::toast(variant: 'danger', text: $exception->getMessage());
            if ($this->isStaleFailure($exception->getMessage())) {
                $this->clearReversalPreview();
            }
        }
    }

    public function cancelReversalPreview(): void
    {
        $this->clearReversalPreview();
    }

    public function updatedNewConsumption(): void
    {
        $this->clearRevisionPreview();
    }

    public function updatedNewCommission(): void
    {
        $this->clearRevisionPreview();
    }

    public function updatedRevisionReason(): void
    {
        if ($this->revisionPreview !== null) {
            $this->revisionRequestId = (string) Str::uuid();
        }
    }

    public function updatedReverseReason(): void
    {
        if ($this->reversalPreview !== null) {
            $this->reversalRequestId = (string) Str::uuid();
        }
    }

    public function render(SettlementLateService $late): View
    {
        $detail = $late->caseDetail($this->caseId);
        $case = $detail['case'];
        $periodEnd = (string) $case['source_period_end'];

        return view('livewire.settlements.settlement-late-detail', [
            'detail' => $detail,
            'case' => $case,
            'backUrl' => route('settlements.late.index', ['selectedPeriodEnd' => $periodEnd]),
        ])->title(__('settlements.late.detail.title'));
    }

    private function strictNonNegativeInteger(string $value): ?int
    {
        $trimmed = trim($value);
        if (preg_match('/^\d+$/', $trimmed) !== 1) {
            return null;
        }

        return (int) $trimmed;
    }

    private function clearRevisionPreview(): void
    {
        $this->revisionPreview = null;
        $this->revisionRequestId = null;
    }

    private function clearReversalPreview(): void
    {
        $this->reversalPreview = null;
        $this->reversalRequestId = null;
    }

    private function isStaleFailure(string $message): bool
    {
        return in_array($message, [
            __('settlements.late.errors.revision_stale'),
            __('settlements.late.errors.preview_stale'),
            __('settlements.late.errors.revision_conflict'),
            __('settlements.late.errors.target_has_pending_changes'),
            __('settlements.late.errors.target_not_available'),
            __('settlements.late.errors.target_requires_rollback'),
            __('settlements.late.errors.target_downstream_carry_locked'),
            __('settlements.late.errors.case_needs_review'),
            __('settlements.reconciliation.errors.preview_invalid'),
            __('settlements.reconciliation.errors.preview_used'),
            __('settlements.reconciliation.errors.preview_expired'),
        ], true);
    }

    private function runAction(\Closure $action, string $message, SettlementLateService $late): void
    {
        try {
            $action();
            Flux::toast(variant: 'success', text: $message);
            $this->fillAmounts($late->caseDetail($this->caseId));
        } catch (DomainException $exception) {
            Flux::toast(variant: 'danger', text: $exception->getMessage());
        }
    }

    /** @param array<string, mixed> $detail */
    private function fillAmounts(array $detail): void
    {
        $case = $detail['case'];
        $this->newConsumption = (string) $case['confirmed_consumption_krw'];
        $this->newCommission = (string) $case['confirmed_commission_krw'];
        $this->expectedRevision = (int) $case['revision'];
        $this->clearRevisionPreview();
        $this->clearReversalPreview();
    }
}
