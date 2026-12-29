<?php

namespace App\Modules\Settlement\Presentation\Livewire;

use App\Infrastructure\Time\BusinessClock;
use App\Modules\Settlement\Application\Services\SettlementCoverageReader;
use App\Modules\Settlement\Application\Services\SettlementLateService;
use App\Modules\Settlement\Application\Services\SettlementPeriodCalculator;
use App\Modules\Settlement\Application\Services\SettlementPermissionAccess;
use DomainException;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class SettlementLateCenter extends Component
{
    public string $selectedPeriodEnd = '';

    /** @var array<string, mixed> */
    public array $inspection = [];

    public string $classificationFilter = 'all';

    public ?int $submittingOrderId = null;

    public string $submitReason = '';

    public string $submitEvidence = '';

    /** @var array<string, array{except: string}> */
    protected array $queryString = [
        'selectedPeriodEnd' => ['except' => ''],
    ];

    public function mount(SettlementPeriodCalculator $periods, BusinessClock $clock): void
    {
        $latest = $periods->latestClosedPeriod($clock->now())->end->toDateString();
        if ($this->selectedPeriodEnd === '') {
            $this->selectedPeriodEnd = $latest;
        }
    }

    public function updatedSelectedPeriodEnd(): void
    {
        $this->inspection = [];
        $this->closeSubmit();
    }

    public function inspect(SettlementCoverageReader $coverage): void
    {
        try {
            $this->inspection = $coverage->inspectPeriod($this->selectedPeriodEnd);
            $this->closeSubmit();
        } catch (DomainException $exception) {
            Flux::toast(variant: 'danger', text: $exception->getMessage());
        }
    }

    public function openSubmit(int $orderId): void
    {
        $this->submittingOrderId = $orderId;
        $this->submitReason = '';
        $this->submitEvidence = '';
    }

    public function closeSubmit(): void
    {
        $this->submittingOrderId = null;
        $this->submitReason = '';
        $this->submitEvidence = '';
    }

    public function confirmSubmit(SettlementLateService $late, SettlementCoverageReader $coverage): void
    {
        if ($this->submittingOrderId === null) {
            return;
        }
        try {
            $case = $late->submitCase(
                $this->submittingOrderId,
                $this->submitReason,
                $this->inspection['period_end'] ?? $this->selectedPeriodEnd,
                $this->submitEvidence,
            );
            Flux::toast(variant: 'success', text: __('settlements.late.audit.late_case_submitted'));
            $this->closeSubmit();
            $this->inspection = $coverage->inspectPeriod($this->selectedPeriodEnd);
            $this->redirectRoute('settlements.late.show', ['lateCase' => $case->id], navigate: true);
        } catch (DomainException $exception) {
            Flux::toast(variant: 'danger', text: $exception->getMessage());
        }
    }

    public function render(
        SettlementPeriodCalculator $periods,
        BusinessClock $clock,
        SettlementCoverageReader $coverage,
        SettlementPermissionAccess $access,
    ): View {
        $recent = $periods->recentClosedPeriods($clock->now(), 25);
        $availableEnds = array_map(static fn ($period): string => $period->end->toDateString(), $recent);
        if (! in_array($this->selectedPeriodEnd, $availableEnds, true) && $availableEnds !== []) {
            $this->selectedPeriodEnd = $availableEnds[0];
        }
        if ($this->inspection === [] && $this->selectedPeriodEnd !== '') {
            try {
                $this->inspection = $coverage->inspectPeriod($this->selectedPeriodEnd);
            } catch (DomainException) {
                $this->inspection = [];
            }
        }
        $rows = is_array($this->inspection['rows'] ?? null) ? $this->inspection['rows'] : [];
        if ($this->classificationFilter !== 'all') {
            $rows = array_values(array_filter($rows, fn (array $row): bool => (string) $row['classification'] === $this->classificationFilter));
        }
        $periodOptions = [];
        foreach ($recent as $period) {
            $periodOptions[$period->end->toDateString()] = $period->start->toDateString().' ~ '.$period->end->toDateString();
        }
        $lateEnabled = (bool) config('settlements.late_write_enabled', false);
        $canSubmit = [];
        foreach ($rows as $row) {
            $canSubmit[(int) $row['order_id']] = $lateEnabled && $access->canAccess('settlements.late.submit', agentId: (int) $row['agent_id']);
        }

        return view('livewire.settlements.settlement-late-center', [
            'inspection' => $this->inspection,
            'rows' => $rows,
            'periodOptions' => $periodOptions,
            'lateEnabled' => $lateEnabled,
            'canSubmit' => $canSubmit,
            'canExport' => $access->allows('settlements.reconciliation.export'),
            'selectedPeriodEnd' => $this->selectedPeriodEnd,
            'classificationFilter' => $this->classificationFilter,
            'classificationOptions' => [
                'all' => __('settlements.reconciliation.all'),
                'uncovered_candidate' => __('settlements.late.classification.uncovered_candidate'),
                'covered' => __('settlements.late.classification.covered'),
                'covered_corrected' => __('settlements.late.classification.covered_corrected'),
                'case_exists' => __('settlements.late.classification.case_exists'),
                'offline_paid' => __('settlements.late.classification.offline_paid'),
                'source_conflict' => __('settlements.late.classification.source_conflict'),
                'manual_review' => __('settlements.late.classification.manual_review'),
                'reverse_anomaly' => __('settlements.late.classification.reverse_anomaly'),
                'already_posted' => __('settlements.late.classification.already_posted'),
            ],
        ])->title(__('settlements.late.title'));
    }
}
