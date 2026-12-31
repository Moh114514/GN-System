<?php

namespace App\Modules\Report\Presentation\Livewire;

use App\Models\User;
use App\Modules\Report\Application\Services\GlobalSearch;
use App\Modules\Report\Application\Services\ReportPermissionAccess;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class GlobalSearchPage extends Component
{
    public string $q = '';

    /** @var array<string, array<string, string>> */
    protected array $queryString = [
        'q' => ['except' => ''],
    ];

    public function render(GlobalSearch $search, ReportPermissionAccess $access): View
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);
        $query = trim($this->q);

        return view('livewire.reports.global-search', [
            'query' => $query,
            'results' => $search->search($query, $user->hasPermission('offline.agents.view')),
            'canViewOfflineCustomers' => $access->allows('offline.customers.view'),
            'canViewCustomers' => $access->allows('offline.customers.view') || $access->allows('direct.customers.view'),
            'canViewOrders' => $access->allows('offline.orders.view') || $access->allows('direct.orders.view'),
            'canQueryReports' => $access->allows('reports.query'),
        ])->title(__('search.title'));
    }
}
