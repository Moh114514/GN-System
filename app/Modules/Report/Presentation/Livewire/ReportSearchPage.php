<?php

namespace App\Modules\Report\Presentation\Livewire;

use App\Models\User;
use App\Modules\Report\Application\Services\ReportExportManager;
use App\Modules\Report\Application\Services\ReportPermissionAccess;
use App\Modules\Report\Application\Services\ReportSearch;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class ReportSearchPage extends Component
{
    public string $dateField = 'occurred_on';

    public string $dateFrom = '';

    public string $dateTo = '';

    /** Legacy URL parameters: mapped to completed_at/first-registration mode on mount. */
    public string $completedFrom = '';

    public string $completedTo = '';

    public string $timeFrom = '';

    public string $timeTo = '';

    public bool $legacyDateMode = false;

    public string $customerId = '';

    public string $agentId = '';

    public string $projectName = '';

    public string $institutionId = '';

    public string $translatorName = '';

    public string $amountMin = '';

    public string $amountMax = '';

    public string $passport = '';

    public string $sortField = 'occurred_on';

    public string $sortDirection = 'desc';

    public int $perPage = 50;

    public int $page = 1;

    /** @var array<string, array<int, array{id: int, name: string}>> */
    public array $options = [];

    /** @var array<string, array<string, mixed>> */
    protected array $queryString = [
        'dateField' => ['except' => 'occurred_on'],
        'dateFrom' => ['except' => ''],
        'dateTo' => ['except' => ''],
        'completedFrom' => ['except' => ''],
        'completedTo' => ['except' => ''],
        'timeFrom' => ['except' => ''],
        'timeTo' => ['except' => ''],
        'customerId' => ['except' => ''],
        'agentId' => ['except' => ''],
        'projectName' => ['except' => ''],
        'institutionId' => ['except' => ''],
        'translatorName' => ['except' => ''],
        'amountMin' => ['except' => ''],
        'amountMax' => ['except' => ''],
        'sortField' => ['except' => 'occurred_on'],
        'sortDirection' => ['except' => 'desc'],
        'page' => ['except' => 1],
    ];

    public function mount(ReportSearch $search): void
    {
        $this->options = $search->options();
        $this->perPage = $search->defaultPerPage();

        $query = request()->query();
        $hasExplicitDateField = array_key_exists('dateField', $query);
        $hasLegacyDate = array_key_exists('completedFrom', $query) || array_key_exists('completedTo', $query);
        $hasLegacyTime = array_key_exists('timeFrom', $query) || array_key_exists('timeTo', $query);
        if (! $hasExplicitDateField && ($hasLegacyDate || $hasLegacyTime)) {
            $this->dateField = 'completed_at';
            $this->dateFrom = $this->completedFrom !== '' ? $this->completedFrom : $this->dateFrom;
            $this->dateTo = $this->completedTo !== '' ? $this->completedTo : $this->dateTo;
            $this->completedFrom = '';
            $this->completedTo = '';
            $this->legacyDateMode = true;
            if (! array_key_exists('sortField', $query)) {
                $this->sortField = 'completed_at';
            }
        }
    }

    public function updated(string $property): void
    {
        if ($property === 'page') {
            return;
        }
        $this->page = 1;
        if ($property === 'dateField') {
            $this->timeFrom = '';
            $this->timeTo = '';
            $this->completedFrom = '';
            $this->completedTo = '';
            $this->legacyDateMode = false;
        }
    }

    public function clearFilters(): void
    {
        $this->reset([
            'dateFrom', 'dateTo', 'completedFrom', 'completedTo', 'timeFrom', 'timeTo', 'customerId',
            'agentId', 'projectName', 'institutionId', 'translatorName',
            'amountMin', 'amountMax', 'passport',
        ]);
        $this->dateField = 'occurred_on';
        $this->legacyDateMode = false;
        $this->sortField = 'occurred_on';
        $this->sortDirection = 'desc';
        $this->page = 1;
    }

    public function previousPage(): void
    {
        $this->page = max(1, $this->page - 1);
    }

    public function nextPage(int $lastPage): void
    {
        $this->page = min(max(1, $lastPage), $this->page + 1);
    }

    public function downloadExport(ReportExportManager $manager): void
    {
        $export = $manager->startSearch($this->user(), $this->criteria());

        if ($export->status === 'queued') {
            Flux::toast(variant: 'success', text: __('search.page.toast.queued'));

            return;
        }

        if ($export->status !== 'completed') {
            Flux::toast(variant: 'danger', text: __('search.page.toast.failure', [
                'reason' => $manager->presentFailure($export) ?? __('search.page.toast.failure_default'),
            ]));

            return;
        }

        $this->redirectRoute('reports.exports.download', ['export' => $export]);
    }

    public function retryExport(string $id, ReportExportManager $manager): void
    {
        $manager->retry($this->user(), $id);
        Flux::toast(variant: 'success', text: __('search.page.toast.retry'));
    }

    public function render(
        ReportSearch $search,
        ReportExportManager $exports,
        ReportPermissionAccess $access,
    ): View {
        $result = $search->paginate($this->criteria(), $this->perPage, $this->page);
        $recentExports = $exports->recent($this->user());
        $recentExports->each(function ($export) use ($exports): void {
            $export->setAttribute('localized_failure_reason', $exports->presentFailure($export));
        });

        return view('livewire.reports.search', [
            'result' => $result,
            'recentExports' => $recentExports,
            'canFilterAgents' => $access->allows('offline.agents.view'),
        ])->title(__('search.page.title'));
    }

    /** @return array<string, int|string|null> */
    private function criteria(): array
    {
        return [
            'date_field' => $this->dateField,
            'date_from' => $this->dateFrom,
            'date_to' => $this->dateTo,
            'time_from' => $this->timeFrom,
            'time_to' => $this->timeTo,
            'customer_id' => $this->customerId,
            'agent_id' => $this->agentId,
            'project_name' => $this->projectName,
            'institution_id' => $this->institutionId,
            'translator_name' => $this->translatorName,
            'amount_min' => $this->amountMin,
            'amount_max' => $this->amountMax,
            'passport' => $this->passport,
            'sort_field' => $this->sortField,
            'sort_direction' => $this->sortDirection,
        ];
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
