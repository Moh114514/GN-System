<?php

namespace App\Modules\Settlement\Presentation\Livewire;

use App\Modules\Settlement\Application\Services\SettlementPermissionAccess;
use App\Modules\Settlement\Application\Services\SettlementRunFailureReader;
use App\Modules\Settlement\Application\Services\SettlementRunManager;
use App\Modules\Settlement\Infrastructure\Models\SettlementRun;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class SettlementRunFailureDetail extends Component
{
    public string $runId;

    public function mount(string $run): void
    {
        $this->runId = $run;
    }

    public function retryAll(SettlementRunManager $manager): void
    {
        $manager->retryFailed($this->runId);
        Flux::toast(variant: 'success', text: __('settlements.toasts.retry_all_failed'));
    }

    public function render(SettlementRunFailureReader $reader, SettlementPermissionAccess $access): View
    {
        $run = $reader->scopedRun(SettlementRun::query()->findOrFail($this->runId));

        return view('livewire.settlements.settlement-run-failure-detail', [
            'run' => $run,
            'failures' => $reader->read($run),
            'canDownload' => $access->allows('settlements.exceptions.download'),
            'canRetry' => $access->allows('settlements.runs.retry'),
        ])->title(__('settlements.titles.failure_detail'));
    }
}
