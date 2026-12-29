<?php

namespace App\Modules\Settlement\Presentation\Livewire;

use App\Modules\Settlement\Application\Services\SettlementLateService;
use DomainException;
use Flux\Flux;
use Illuminate\Contracts\View\View;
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

    public string $newConsumption = '';

    public string $newCommission = '';

    public string $revisionReason = '';

    public string $reverseReason = '';

    public bool $reverseConfirmed = false;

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

    public function revise(SettlementLateService $late): void
    {
        if (! is_numeric($this->newConsumption) || ! is_numeric($this->newCommission)) {
            Flux::toast(variant: 'danger', text: __('settlements.late.errors.amounts_non_negative'));

            return;
        }
        $consumption = (int) $this->newConsumption;
        $commission = (int) $this->newCommission;
        $this->runAction(function () use ($late, $consumption, $commission): void {
            $late->revisePosted($this->caseId, $consumption, $commission, $this->revisionReason);
            $this->revisionReason = '';
        }, __('settlements.late.audit.late_case_revised'), $late);
    }

    public function reverse(SettlementLateService $late): void
    {
        if (! $this->reverseConfirmed) {
            Flux::toast(variant: 'danger', text: __('settlements.reconciliation.errors.confirmation_required'));

            return;
        }
        $this->runAction(function () use ($late): void {
            $late->reversePosted($this->caseId, $this->reverseReason);
            $this->reverseReason = '';
            $this->reverseConfirmed = false;
        }, __('settlements.late.audit.late_case_reversed'), $late);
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
    }
}
