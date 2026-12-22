<?php

namespace App\Modules\Report\Presentation\Livewire;

use App\Models\User;
use App\Modules\Report\Application\Services\DashboardExportGenerator;
use App\Modules\Report\Application\Services\DashboardRangeFactory;
use App\Modules\Report\Application\Services\DashboardService;
use App\Modules\Report\Application\Services\DashboardSnapshotPresenter;
use App\Modules\Report\Application\Services\ReportPermissionAccess;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class Dashboard extends Component
{
    public string $date = '';

    public string $preset = 'month';

    public string $customFrom = '';

    public string $customTo = '';

    /** @var array<string, mixed> */
    public array $snapshot = [];

    public ?string $rangeError = null;

    public int $refreshSeconds = 300;

    /** @var array<string, array<string, string>> */
    protected array $queryString = [
        'date' => ['except' => ''],
    ];

    public function mount(DashboardRangeFactory $ranges, DashboardService $dashboard): void
    {
        if ($this->date !== '') {
            $this->preset = 'custom';
            $this->customFrom = $this->date;
            $this->customTo = $this->date;
        }
        $this->refreshSeconds = $dashboard->refreshSeconds();
        $this->loadSnapshot($ranges, $dashboard);
    }

    public function updatedPreset(DashboardRangeFactory $ranges, DashboardService $dashboard): void
    {
        if ($this->preset !== 'custom') {
            $this->loadSnapshot($ranges, $dashboard);
        }
    }

    public function applyCustomRange(DashboardRangeFactory $ranges, DashboardService $dashboard): void
    {
        $this->loadSnapshot($ranges, $dashboard);
    }

    public function refreshDashboard(DashboardRangeFactory $ranges, DashboardService $dashboard): void
    {
        $this->loadSnapshot($ranges, $dashboard, true);
    }

    public function export(
        string $format,
        DashboardExportGenerator $generator,
        DashboardRangeFactory $ranges,
        DashboardService $dashboard,
    ): void {
        abort_if($this->snapshot === [], 422);
        $from = CarbonImmutable::parse((string) data_get($this->snapshot, 'range.from'))->setTimezone('Asia/Shanghai')->toDateString();
        $to = CarbonImmutable::parse((string) data_get($this->snapshot, 'range.to'))->setTimezone('Asia/Shanghai')->toDateString();
        $trustedSnapshot = $dashboard->snapshot($ranges->make('custom', $from, $to), true)->toArray();
        $export = $generator->generate($this->user(), $format, $trustedSnapshot);

        $this->redirectRoute('reports.exports.download', ['export' => $export]);
    }

    public function render(ReportPermissionAccess $access): View
    {
        return view('livewire.reports.dashboard', [
            'accessContext' => $access,
        ])->title(__('dashboard.title'));
    }

    private function loadSnapshot(
        DashboardRangeFactory $ranges,
        DashboardService $dashboard,
        bool $force = false,
    ): void {
        try {
            $range = $ranges->make($this->preset, $this->customFrom, $this->customTo);
            $this->snapshot = app(DashboardSnapshotPresenter::class)->present(
                $dashboard->snapshot($range, $force)->toArray(),
            );
            $this->rangeError = null;
            $this->dispatch('dashboard-updated');
        } catch (DomainException $exception) {
            $this->rangeError = $exception->getMessage();
        }
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
