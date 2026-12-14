<?php

namespace App\Modules\Config\Presentation\Livewire;

use App\Modules\Config\Application\Services\ConfigurationHistoryCoordinator;
use DomainException;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class ConfigurationHistory extends Component
{
    public string $reason = '';

    public ?string $selectedOwner = null;

    public ?int $selectedSnapshotId = null;

    /** @var array<string, array{changed: bool, target_count: int, current_count: int, target: array<int, array<string, mixed>>, current: array<int, array<string, mixed>>}> */
    public array $diff = [];

    public function showDiff(string $owner, int $snapshotId, ConfigurationHistoryCoordinator $history): void
    {
        $this->selectedOwner = $owner;
        $this->selectedSnapshotId = $snapshotId;
        $this->diff = $history->diff($owner, $snapshotId);
    }

    public function rollback(string $owner, int $snapshotId, ConfigurationHistoryCoordinator $history): void
    {
        try {
            $this->validate(['reason' => ['required', 'string', 'max:2000']]);
            $history->rollback($owner, $snapshotId, (int) Auth::id(), request()->ip(), $this->reason);
            $this->showDiff($owner, $snapshotId, $history);
            Flux::toast(variant: 'success', text: __('config.configuration_history.toast.rollback_success'));
        } catch (DomainException $exception) {
            Flux::toast(variant: 'danger', text: $exception->getMessage());
        }
    }

    public function render(ConfigurationHistoryCoordinator $history): View
    {
        return view('livewire.configuration.configuration-history', ['history' => $history->history()])
            ->title(__('config.configuration_history.title'));
    }
}
