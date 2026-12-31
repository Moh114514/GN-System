<?php

namespace App\Modules\Settlement\Presentation\Livewire;

use App\Models\User;
use App\Modules\Settlement\Application\Services\BdQuarterlyCommissionService;
use App\Modules\Settlement\Application\Services\SettlementPermissionAccess;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class BdQuarterlyCommissionCenter extends Component
{
    public string $quarterStart = '';

    public ?int $selectedPeriodId = null;

    public string $selectedBdUserId = '';

    public string $selectedMonth = '';

    public string $ruleEffectiveFrom = '';

    public string $ruleRateBps = '';

    public string $ruleReason = '';

    public string $adjustmentBdUserId = '';

    public string $adjustmentAmountKrw = '';

    public string $adjustmentReason = '';

    public string $driftCarryReason = '';

    /** @var array<string, mixed> */
    public array $previewData = [];

    public ?string $error = null;

    public function mount(): void
    {
        $this->quarterStart = CarbonImmutable::now('Asia/Shanghai')->startOfQuarter()->toDateString();
        $this->ruleEffectiveFrom = CarbonImmutable::now('Asia/Shanghai')->startOfQuarter()->toDateString();
    }

    public function updatedQuarterStart(): void
    {
        $this->previewData = [];
        $this->selectedPeriodId = null;
        $this->selectedBdUserId = '';
        $this->selectedMonth = '';
        $this->driftCarryReason = '';
        $this->error = null;
    }

    public function preview(BdQuarterlyCommissionService $service): void
    {
        $this->previewData = [];
        $this->selectedPeriodId = null;
        $this->selectedBdUserId = '';
        $this->selectedMonth = '';
        $this->driftCarryReason = '';

        $this->run(function () use ($service): void {
            $quarterDate = $this->date($this->quarterStart);
            $this->previewData = $service->preview($quarterDate);
            $this->selectedPeriodId = $this->periodIdForDate($service, $quarterDate);
        });
    }

    public function updatedSelectedPeriodId(): void
    {
        $this->selectedBdUserId = '';
        $this->selectedMonth = '';
        $this->driftCarryReason = '';

        if ($this->selectedPeriodId === null) {
            return;
        }

        $period = app(BdQuarterlyCommissionService::class)
            ->visiblePeriods()
            ->firstWhere('id', $this->selectedPeriodId);
        if ($period !== null) {
            $periodStart = $period->quarter_start->format('Y-m-d');
            $this->quarterStart = $periodStart;
            if (($this->previewData['period_start'] ?? null) !== $periodStart) {
                $this->previewData = [];
            }
        }
    }

    public function carryReviewedDrift(BdQuarterlyCommissionService $service): void
    {
        $this->run(function () use ($service): void {
            $service->carryReviewedDriftToNextQuarter(
                $this->selectedPeriodIdOrFail($service),
                $this->driftCarryReason,
                $this->user()->id,
                request()->ip(),
            );
            $this->driftCarryReason = '';
            if ($this->previewData !== []) {
                $this->previewData = $service->preview($this->date($this->quarterStart));
            }
        });
    }

    public function generate(BdQuarterlyCommissionService $service): void
    {
        $this->run(function () use ($service): void {
            $period = $service->generate($this->date($this->quarterStart), $this->user()->id, request()->ip());
            $this->selectedPeriodId = (int) $period->id;
            $this->selectedBdUserId = '';
            $this->previewData = $service->preview($this->date($this->quarterStart));
        });
    }

    public function submitReview(BdQuarterlyCommissionService $service): void
    {
        $this->run(function () use ($service): void {
            $service->review($this->selectedPeriodIdOrFail($service), $this->user()->id, request()->ip());
            if ($this->previewData !== []) {
                $this->previewData = $service->preview($this->date($this->quarterStart));
            }
        });
    }

    public function confirm(BdQuarterlyCommissionService $service): void
    {
        $this->run(function () use ($service): void {
            $service->confirm($this->selectedPeriodIdOrFail($service), $this->user()->id, request()->ip());
            if ($this->previewData !== []) {
                $this->previewData = $service->preview($this->date($this->quarterStart));
            }
        });
    }

    public function saveRule(BdQuarterlyCommissionService $service): void
    {
        $this->run(function () use ($service): void {
            $service->saveRule(
                'order_amount_krw',
                'KRW',
                (int) $this->ruleRateBps,
                $this->date($this->ruleEffectiveFrom),
                $this->ruleReason,
                $this->user()->id,
                request()->ip(),
            );
            $this->ruleReason = '';
        });
    }

    public function addAdjustment(BdQuarterlyCommissionService $service): void
    {
        $this->run(function () use ($service): void {
            $service->addAdjustment(
                $this->selectedPeriodIdOrFail($service),
                $this->adjustmentBdUserId === '' ? null : (int) $this->adjustmentBdUserId,
                (int) $this->adjustmentAmountKrw,
                $this->adjustmentReason,
                $this->user()->id,
                request()->ip(),
            );
            $this->adjustmentAmountKrw = '';
            $this->adjustmentReason = '';
            if ($this->previewData !== []) {
                $this->previewData = $service->preview($this->date($this->quarterStart));
            }
        });
    }

    public function render(BdQuarterlyCommissionService $service, SettlementPermissionAccess $access): View
    {
        $canFilterBd = $access->isSuperAdmin()
            || $access->hasScope('bd_commissions.view', 'group')
            || $access->hasScope('bd_commissions.view', 'organization_read');
        $canManageRules = $access->allows('config.bd_commission_rules.manage');
        $canPreview = $access->allows('bd_commissions.preview');
        $periods = $service->visiblePeriods();
        $fullDetail = $this->selectedPeriodId === null ? null : $service->visibleDetail($this->selectedPeriodId);
        $detail = $fullDetail;
        $selectedBdUserId = $this->selectedBdUserId === '' ? null : (int) $this->selectedBdUserId;
        if ($fullDetail !== null && $selectedBdUserId !== null && $canFilterBd) {
            $detail = $service->visibleDetail($this->selectedPeriodId, $selectedBdUserId);
        }
        $availableBdUsers = $fullDetail === null ? [] : collect($fullDetail['items'])
            ->concat($fullDetail['adjustments'])
            ->filter(fn (array $item): bool => isset($item['bd_user_id']))
            ->map(fn (array $item): array => ['id' => (int) $item['bd_user_id'], 'name' => (string) $item['bd_name']])
            ->unique('id')->values()->all();
        $monthOptions = [];
        if ($detail !== null) {
            $month = CarbonImmutable::parse($detail['period']->quarter_start)->startOfMonth();
            $quarterEnd = CarbonImmutable::parse($detail['period']->quarter_end)->startOfMonth();
            while ($month <= $quarterEnd) {
                $monthOptions[] = $month->format('Y-m');
                $month = $month->addMonth();
            }
        }
        /** @var Collection<int, array{order_id: int, bd_user_id: int|null, bd_name: string, occurred_on: string, business_group_id: int|null, business_group_name: string, agent_name: string, basis_krw: int, rate_bps: int, commission_krw: int}> $visibleItems */
        $visibleItems = collect($detail['items'] ?? []);
        if ($this->selectedMonth !== '') {
            $visibleItems = $visibleItems
                ->filter(fn (array $item): bool => str_starts_with($item['occurred_on'], $this->selectedMonth))
                ->values();
        }
        $monthlyPerformance = $visibleItems
            ->groupBy(fn (array $item): string => substr($item['occurred_on'], 0, 7).'|'.($item['bd_user_id'] ?? 'unassigned'))
            ->map(function ($items): array {
                $first = $items->first();

                return [
                    'month' => substr($first['occurred_on'], 0, 7),
                    'bd_name' => $first['bd_name'],
                    'orders' => $items->count(),
                    'basis_krw' => $items->sum('basis_krw'),
                    'commission_krw' => $items->sum('commission_krw'),
                ];
            })
            ->sortBy([['month', 'asc'], ['bd_name', 'asc']])
            ->values();

        $canManageQuarter = $access->isSuperAdmin();
        $signoffPeriod = $fullDetail['period'] ?? null;
        $quarterMatchesSelection = false;
        if ($signoffPeriod !== null) {
            try {
                $expectedStart = $service->quarter($this->date($this->quarterStart))['start']->toDateString();
                $quarterMatchesSelection = $signoffPeriod->quarter_start->format('Y-m-d') === $expectedStart;
            } catch (DomainException) {
                $quarterMatchesSelection = false;
            }
        }
        $detailDrift = null;
        $detailDriftError = null;
        if ($signoffPeriod !== null && $canManageQuarter && in_array((string) $signoffPeriod->status, ['generated', 'reviewed', 'confirmed'], true)) {
            try {
                $detailDrift = $service->driftForPeriod($signoffPeriod);
            } catch (DomainException $exception) {
                $detailDriftError = $exception->getMessage();
            }
        }

        return view('livewire.settlements.bd-quarterly-commission-center', [
            'periods' => $periods,
            'detail' => $detail,
            'signoffPeriod' => $signoffPeriod,
            'quarterMatchesSelection' => $quarterMatchesSelection,
            'detailDrift' => $detailDrift,
            'detailDriftError' => $detailDriftError,
            'rules' => $canManageRules ? $service->rules() : collect(),
            'users' => $canManageRules ? $service->eligibleBdUsers() : [],
            'availableBdUsers' => $availableBdUsers,
            'monthOptions' => $monthOptions,
            'visibleItems' => $visibleItems,
            'monthlyPerformance' => $monthlyPerformance,
            'canFilterBd' => $canFilterBd,
            'canManageRules' => $canManageRules,
            'canManageQuarter' => $canManageQuarter,
            'canPreview' => $canPreview,
            'canExportBdCommissions' => $access->allows('bd_commissions.export'),
        ])->title(__('settlements.bd_commission.title'));
    }

    private function run(callable $callback): void
    {
        $this->error = null;
        try {
            $callback();
        } catch (DomainException $exception) {
            $this->error = $exception->getMessage();
        }
    }

    private function date(string $value): CarbonImmutable
    {
        $value = trim($value);
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value);
        } catch (\Throwable) {
            $date = false;
        }
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new DomainException(__('settlements.bd_commission.errors.date_invalid'));
        }

        return $date;
    }

    private function periodIdForDate(BdQuarterlyCommissionService $service, CarbonImmutable $date): ?int
    {
        $targetStart = $service->quarter($date)['start']->toDateString();
        $period = $service->visiblePeriods()->first(fn ($period): bool => $period->quarter_start->format('Y-m-d') === $targetStart);

        return $period?->id === null ? null : (int) $period->id;
    }

    private function selectedPeriodIdOrFail(BdQuarterlyCommissionService $service): int
    {
        if ($this->selectedPeriodId === null) {
            throw new DomainException(__('settlements.bd_commission.errors.period_required'));
        }
        $quarterDate = $this->date($this->quarterStart);
        $expectedStart = $service->quarter($quarterDate)['start']->toDateString();
        $period = $service->visiblePeriods()->firstWhere('id', $this->selectedPeriodId);
        if ($period === null || $period->quarter_start->format('Y-m-d') !== $expectedStart) {
            throw new DomainException(__('settlements.bd_commission.errors.quarter_mismatch'));
        }

        return (int) $period->id;
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
