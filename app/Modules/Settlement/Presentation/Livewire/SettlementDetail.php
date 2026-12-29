<?php

namespace App\Modules\Settlement\Presentation\Livewire;

use App\Modules\Settlement\Application\Services\ExchangeRateQuoteService;
use App\Modules\Settlement\Application\Services\SettlementDisplayReader;
use App\Modules\Settlement\Application\Services\SettlementFreshnessChecker;
use App\Modules\Settlement\Application\Services\SettlementGenerator;
use App\Modules\Settlement\Application\Services\SettlementOrderLinkReader;
use App\Modules\Settlement\Application\Services\SettlementPermissionAccess;
use App\Modules\Settlement\Application\Services\SettlementReadScope;
use App\Modules\Settlement\Application\Services\SettlementReconciliationService;
use App\Modules\Settlement\Application\Services\SettlementWorkflow;
use App\Modules\Settlement\Infrastructure\Models\Settlement;
use App\Modules\Settlement\Infrastructure\Models\SettlementAdjustment;
use App\Modules\Settlement\Infrastructure\Models\SettlementDocument;
use App\Modules\Settlement\Infrastructure\Models\SettlementRun;
use App\Modules\Settlement\Infrastructure\Models\SettlementRunMember;
use DomainException;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

#[Layout('layouts.app')]
class SettlementDetail extends Component
{
    public int $settlementId;

    public string $exchangeRate = '';

    public string $settlementCurrency = 'KRW';

    public string $rejectionReason = '';

    public string $correctionTarget = '';

    public string $correctionReason = '';

    public string $generationRecoveryBasis = '';

    public string $refreshReason = '';

    public function mount(int $settlement, SettlementReadScope $scope): void
    {
        $scope->authorizeOperation($settlement, 'settlements.detail.view');
        $record = $scope->visibleQuery()->findOrFail($settlement);
        $this->settlementId = $settlement;
        $this->settlementCurrency = (string) ($record->settlement_currency ?: 'KRW');
        $this->exchangeRate = (string) ($record->exchange_rate_krw_per_cny ?? '');
        $this->correctionTarget = $record->status === 'approved' ? 'settled' : 'pending_review';
        if ($this->hasBlockingGenerationState($record)) {
            $this->dispatch('business-alert-focus', alertId: 'settlement-generation-alert');
        }
    }

    public function reject(SettlementWorkflow $workflow): void
    {
        $this->validate(['rejectionReason' => ['required', 'string', 'max:2000']]);
        $this->run(fn () => $workflow->reject($this->settlementId, $this->rejectionReason, (int) Auth::id(), request()->ip()), __('settlements.toasts.rejected'));
    }

    public function approve(SettlementWorkflow $workflow): void
    {
        $this->validate([
            'settlementCurrency' => ['required', Rule::in(['KRW', 'CNY'])],
            'exchangeRate' => [$this->settlementCurrency === 'CNY' ? 'required' : 'nullable', 'numeric', 'gt:0'],
        ]);
        $this->run(fn () => $workflow->approve($this->settlementId, $this->exchangeRate, (int) Auth::id(), request()->ip(), $this->settlementCurrency), __('settlements.toasts.approved'));
    }

    public function updatedSettlementCurrency(SettlementReadScope $scope): void
    {
        $scope->authorizeOperation($this->settlementId, 'settlements.detail.view');
        $this->resetValidation('exchangeRate');
        $this->refreshExchangeRate(syncCurrency: false);
    }

    public function refreshExchangeRateQuote(ExchangeRateQuoteService $quotes, SettlementReadScope $scope): void
    {
        $scope->authorizeOperation($this->settlementId, 'settlements.detail.view');
        app(SettlementPermissionAccess::class)->authorize('config.settlement_exchange_rates.manage');
        try {
            $record = $quotes->refreshFor(Settlement::query()->findOrFail($this->settlementId), true);
            $this->refreshExchangeRate();
            if ($record->exchange_rate_quote_status === 'available') {
                Flux::toast(variant: 'success', text: __('settlements.toasts.quote_updated'));
            } elseif ($record->exchange_rate_quote_status === 'failed_retained_old_rate') {
                Flux::toast(variant: 'warning', text: __('settlements.toasts.quote_failed_retained'));
            } else {
                Flux::toast(variant: 'danger', text: __('settlements.toasts.quote_unavailable'));
            }
        } catch (DomainException $exception) {
            Flux::toast(variant: 'danger', text: $exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);
            Flux::toast(variant: 'danger', text: __('settlements.toasts.quote_error'));
        }
    }

    public function settle(SettlementWorkflow $workflow): void
    {
        $this->run(fn () => $workflow->settle($this->settlementId, (int) Auth::id(), request()->ip()), __('settlements.toasts.settled'));
    }

    public function correctStatus(SettlementWorkflow $workflow): void
    {
        $this->validate([
            'correctionTarget' => ['required', 'string', Rule::in(['pending_review', 'settled'])],
            'correctionReason' => ['required', 'string', 'max:2000'],
        ]);
        $this->run(
            fn () => $workflow->correctStatus($this->settlementId, $this->correctionTarget, $this->correctionReason, (int) Auth::id(), request()->ip()),
            $this->correctionTarget === 'pending_review'
                ? __('settlements.toasts.corrected_to_review')
                : __('settlements.toasts.corrected'),
        );
    }

    public function regenerateDocuments(SettlementWorkflow $workflow): void
    {
        $this->run(fn () => $workflow->regenerateDocuments($this->settlementId), __('settlements.toasts.documents_regenerated'));
    }

    public function refreshSettlement(SettlementWorkflow $workflow): void
    {
        $this->validate(['refreshReason' => ['required', 'string', 'max:2000']]);
        $this->run(
            fn () => $workflow->refreshSettlement($this->settlementId, $this->refreshReason, (int) Auth::id(), request()->ip()),
            __('settlements.refresh.toast'),
        );
        $this->refreshReason = '';
    }

    public function regenerateSettlement(SettlementGenerator $generator): void
    {
        app(SettlementReadScope::class)->authorizeOperation($this->settlementId, 'settlements.generation.regenerate');
        $record = Settlement::query()->findOrFail($this->settlementId);
        if (! in_array($record->status, ['pending_review', 'rejected'], true)
            || ! in_array($record->generation_status, ['pending', 'unverified'], true)
            || $record->settlement_run_id === null) {
            Flux::toast(variant: 'danger', text: __('settlements.toasts.regeneration_unavailable'));

            return;
        }
        $this->run(
            fn () => $generator->regenerate($this->settlementId),
            __('settlements.toasts.settlement_regenerated'),
        );
    }

    public function recoverUnverifiedAsHistorical(SettlementWorkflow $workflow): void
    {
        $this->validateRecoveryBasis();
        $this->run(
            fn () => $workflow->recoverUnverifiedAsHistorical($this->settlementId, $this->generationRecoveryBasis, (int) Auth::id(), request()->ip()),
            __('settlements.toasts.historical_recovered'),
        );
    }

    public function createRecoveryBatch(SettlementWorkflow $workflow): void
    {
        $this->validateRecoveryBasis();
        $this->run(
            fn () => $workflow->recoverUnverifiedWithBatch($this->settlementId, $this->generationRecoveryBasis, (int) Auth::id(), request()->ip()),
            __('settlements.toasts.recovery_batch_created'),
        );
    }

    public function render(SettlementDisplayReader $display, SettlementFreshnessChecker $freshnessChecker, SettlementOrderLinkReader $orders, SettlementReadScope $scope, SettlementReconciliationService $reconciliation): View
    {
        $scope->authorizeOperation($this->settlementId, 'settlements.detail.view');
        $settlement = $scope->visibleQuery()->findOrFail($this->settlementId);
        $access = app(SettlementPermissionAccess::class);
        $agentId = (int) $settlement->agent_id;
        $can = [];
        foreach ([
            'approve', 'reject', 'payment.record', 'status.correct', 'documents.regenerate', 'refresh',
            'generation.regenerate', 'recovery.historical', 'recovery.batch',
        ] as $operation) {
            $can[$operation] = $access->canAccess('settlements.'.$operation, agentId: $agentId);
        }
        $can['exchange_rate.manage'] = $access->allows('config.settlement_exchange_rates.manage');
        $items = DB::table('settlement_items')->where('settlement_id', $settlement->id)->orderBy('id')->get();
        $adjustments = SettlementAdjustment::query()
            ->where('target_settlement_id', $settlement->id)
            ->orderBy('id')
            ->get();
        $adjustmentOrderIds = $adjustments->pluck('source_order_id')
            ->filter()
            ->map(static fn ($id): int => (int) $id)
            ->all();
        $snapshotOrderIds = $items->map(function (object $item): int {
            $snapshot = is_string($item->rule_snapshot) ? json_decode($item->rule_snapshot, true) : $item->rule_snapshot;

            return (int) data_get($snapshot, 'order.id');
        })->filter(static fn (int $id): bool => $id > 0)->unique()->values()->all();
        $reconciliationRow = null;
        try {
            $runForInspect = $settlement->settlement_run_id === null
                ? null
                : SettlementRun::query()->find($settlement->settlement_run_id);
            $reconciliationRow = $reconciliation->inspectAgent(
                $settlement->period_start,
                $settlement->period_end,
                (int) $settlement->agent_id,
                $runForInspect,
            );
        } catch (Throwable) {
            $reconciliationRow = null;
        }
        $canRollbackToReview = false;
        if ($settlement->status === 'approved' && $settlement->settlement_run_id !== null) {
            $runForRollback = SettlementRun::query()->find($settlement->settlement_run_id);
            $generatedMember = SettlementRunMember::query()
                ->where('settlement_id', $settlement->id)
                ->where('settlement_run_id', $settlement->settlement_run_id)
                ->where('outcome', 'generated')
                ->first();
            $otherMember = SettlementRunMember::query()
                ->where('settlement_id', $settlement->id)
                ->when($generatedMember !== null, fn ($query) => $query->where('id', '!=', $generatedMember->id))
                ->exists();
            $canRollbackToReview = $runForRollback !== null
                && $generatedMember !== null
                && ! $otherMember
                && $runForRollback->period_start->toDateString() === $settlement->period_start->toDateString()
                && $runForRollback->period_end->toDateString() === $settlement->period_end->toDateString();
        }

        $previousSettlement = null;
        $nextSettlement = null;
        if ($settlement->settlement_run_id !== null) {
            $previousSettlement = $scope->visibleQuery()
                ->where('settlement_run_id', $settlement->settlement_run_id)
                ->where(function ($query) use ($settlement): void {
                    $query->where('agent_id', '<', $settlement->agent_id)
                        ->orWhere(function ($query) use ($settlement): void {
                            $query->where('agent_id', $settlement->agent_id)
                                ->where('id', '<', $settlement->id);
                        });
                })
                ->orderByDesc('agent_id')
                ->orderByDesc('id')
                ->first();
            $nextSettlement = $scope->visibleQuery()
                ->where('settlement_run_id', $settlement->settlement_run_id)
                ->where(function ($query) use ($settlement): void {
                    $query->where('agent_id', '>', $settlement->agent_id)
                        ->orWhere(function ($query) use ($settlement): void {
                            $query->where('agent_id', $settlement->agent_id)
                                ->where('id', '>', $settlement->id);
                        });
                })
                ->orderBy('agent_id')
                ->orderBy('id')
                ->first();
        }

        return view('livewire.settlements.settlement-detail', [
            'settlement' => $settlement,
            'agentDisplay' => $display->agent($settlement),
            'items' => $items,
            'adjustments' => $adjustments,
            'documents' => SettlementDocument::query()->where('settlement_id', $settlement->id)->get(),
            'previousSettlement' => $previousSettlement,
            'nextSettlement' => $nextSettlement,
            'freshness' => $settlement->generation_status === 'generated'
                || ($settlement->generation_status === 'not_applicable'
                    && $settlement->status === 'draft'
                    && $settlement->settlement_run_id === null
                    && $settlement->import_batch_id !== null
                    && data_get($settlement->snapshot, 'source') === 'historical_import')
                ? $freshnessChecker->check($settlement)
                : null,
            'existingOrderIds' => $orders->existingOrderIds(array_values(array_unique([...$snapshotOrderIds, ...$adjustmentOrderIds]))),
            'reconciliationRow' => $reconciliationRow,
            'canRollbackToReview' => $canRollbackToReview,
            'can' => $can,
            'isHistoricalArchive' => $settlement->settlement_run_id === null
                && ! SettlementRunMember::query()->where('settlement_id', $settlement->id)->exists(),
        ])->title(__('settlements.titles.detail'));
    }

    private function run(\Closure $operation, string $message): void
    {
        try {
            $operation();
            $this->refreshExchangeRate();
            Flux::toast(variant: 'success', text: $message);
        } catch (AuthorizationException|HttpExceptionInterface $exception) {
            throw $exception;
        } catch (DomainException $exception) {
            Flux::toast(variant: 'danger', text: $exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);
            Flux::toast(variant: 'danger', text: __('settlements.toasts.operation_failed'));
        }
    }

    private function refreshExchangeRate(bool $syncCurrency = true): void
    {
        $record = Settlement::query()->find($this->settlementId);
        $this->exchangeRate = $record === null || $this->settlementCurrency !== 'CNY'
            ? ''
            : (string) ($record->exchange_rate_krw_per_cny ?? '');
        if ($record !== null && $syncCurrency) {
            $this->settlementCurrency = (string) ($record->settlement_currency ?: 'KRW');
        }
    }

    private function validateRecoveryBasis(): void
    {
        $this->validate([
            'generationRecoveryBasis' => ['required', 'string', 'max:2000'],
        ]);
    }

    private function hasBlockingGenerationState(Settlement $settlement): bool
    {
        return $settlement->generation_status === 'unverified'
            || (in_array($settlement->status, ['pending_review', 'rejected'], true)
                && in_array($settlement->generation_status, ['pending', 'unverified'], true)
                && $settlement->settlement_run_id !== null);
    }
}
