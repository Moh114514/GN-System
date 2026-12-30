<?php

namespace App\Modules\Report\Presentation\Livewire;

use App\Models\User;
use App\Modules\Report\Application\Services\InstitutionMonthlySalesService;
use App\Modules\Report\Application\Services\ReportExportManager;
use App\Modules\Report\Application\Services\ReportPermissionAccess;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class InstitutionMonthlySales extends Component
{
    public string $month = '';

    public string $institutionId = '';

    /** @var array<string, mixed> */
    public array $snapshot = [];

    /** @var array<string, array<string, string>> */
    protected array $queryString = [
        'month' => ['except' => ''],
        'institutionId' => ['except' => ''],
    ];

    public function mount(InstitutionMonthlySalesService $sales): void
    {
        $this->month = $sales->normalizeMonth($this->month !== '' ? $this->month : $sales->currentMonth());
        try {
            $this->refreshSnapshot($sales);
        } catch (\DomainException $exception) {
            $this->institutionId = '';
            $this->addError('institutionId', $exception->getMessage());
            $this->refreshSnapshot($sales);
        }
    }

    public function updatedMonth(InstitutionMonthlySalesService $sales): void
    {
        if ($this->month === '') {
            $this->month = $sales->currentMonth();
        }
        try {
            $this->month = $sales->normalizeMonth($this->month);
            $this->resetValidation('month');
            $this->refreshSnapshot($sales);
        } catch (\DomainException $exception) {
            $this->addError('month', $exception->getMessage());
        }
    }

    public function updatedInstitutionId(InstitutionMonthlySalesService $sales): void
    {
        try {
            $this->resetValidation('institutionId');
            $this->refreshSnapshot($sales);
        } catch (\DomainException $exception) {
            $this->addError('institutionId', $exception->getMessage());
            $this->institutionId = '';
            $this->refreshSnapshot($sales);
        }
    }

    public function selectMonth(string $month, InstitutionMonthlySalesService $sales): void
    {
        $this->month = $month;
        $this->updatedMonth($sales);
    }

    public function previousYear(InstitutionMonthlySalesService $sales): void
    {
        $this->shiftMonth(-12, $sales);
    }

    public function nextYear(InstitutionMonthlySalesService $sales): void
    {
        $this->shiftMonth(12, $sales);
    }

    public function previousMonth(InstitutionMonthlySalesService $sales): void
    {
        $this->shiftMonth(-1, $sales);
    }

    public function nextMonth(InstitutionMonthlySalesService $sales): void
    {
        $this->shiftMonth(1, $sales);
    }

    public function downloadExport(ReportExportManager $exports, string $format = 'xlsx'): void
    {
        $institutionId = $this->institutionId === '' ? null : (int) $this->institutionId;
        $export = $exports->startInstitutionMonthlySales($this->user(), $this->month, $institutionId, $format);
        if ($export->status !== 'completed') {
            Flux::toast(
                variant: 'danger',
                text: $exports->presentFailure($export) ?? __('institution_sales.errors.generic'),
            );

            return;
        }

        $this->redirectRoute('reports.exports.download', ['export' => $export]);
    }

    public function render(
        InstitutionMonthlySalesService $sales,
        ReportPermissionAccess $access,
        ReportExportManager $exports,
    ): View {
        return view('livewire.reports.institution-monthly-sales', [
            'summary' => $this->snapshot,
            'institutions' => $sales->institutionOptions(),
            'timelineMonths' => $this->timelineMonths($sales),
            'selectedYear' => $this->monthDate($this->normalizedMonth($sales))->format('Y'),
            'canViewDetail' => $access->allows('institutions.sales.detail'),
            'canExport' => $exports->canExportInstitutionMonthlySales(),
        ])->title(__('institution_sales.title'));
    }

    private function shiftMonth(int $months, InstitutionMonthlySalesService $sales): void
    {
        $this->selectMonth(
            $this->monthDate($this->normalizedMonth($sales))->addMonthsNoOverflow($months)->format('Y-m'),
            $sales,
        );
    }

    private function normalizedMonth(InstitutionMonthlySalesService $sales): string
    {
        try {
            return $sales->normalizeMonth($this->month);
        } catch (\DomainException) {
            return $sales->currentMonth();
        }
    }

    private function monthDate(string $month): CarbonImmutable
    {
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $month.'-01');
        if (! $date instanceof CarbonImmutable) {
            throw new \DomainException(__('institution_sales.errors.invalid_month'));
        }

        return $date;
    }

    /**
     * Fixed calendar-year months (Jan to Dec) for the selected year.
     *
     * @return list<array{value: string, month: int, year: string, show_year: bool, selected: bool}>
     */
    private function timelineMonths(InstitutionMonthlySalesService $sales): array
    {
        $selected = $this->normalizedMonth($sales);
        $last = $this->monthDate($selected);
        $year = (int) $last->format('Y');
        $yearString = (string) $year;
        $months = [];
        for ($monthNumber = 1; $monthNumber <= 12; $monthNumber++) {
            $value = sprintf('%04d-%02d', $year, $monthNumber);
            $months[] = [
                'value' => $value,
                'month' => $monthNumber,
                'year' => $yearString,
                'show_year' => $monthNumber === 1,
                'selected' => $value === $selected,
            ];
        }

        return $months;
    }

    private function refreshSnapshot(InstitutionMonthlySalesService $sales): void
    {
        $institutionId = $this->institutionId === '' ? null : (int) $this->institutionId;
        $this->snapshot = $sales->summary($this->month, $institutionId)->toArray();
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
