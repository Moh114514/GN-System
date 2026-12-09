<?php

namespace App\Modules\Config\Presentation\Livewire;

use App\Modules\Config\Application\Services\ConfigurationPermissionAccess;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class ConfigurationCenter extends Component
{
    public function render(ConfigurationPermissionAccess $context): View
    {
        return view('livewire.configuration.configuration-center', ['context' => $context])
            ->title(__('config.center.title'));
    }
}
