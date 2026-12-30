<?php

namespace App\Modules\Config\Presentation\Livewire;

use App\Modules\Config\Application\Services\ConfigurationPermissionAccess;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class UserAndNotificationSettings extends Component
{
    public string $activeTab = 'users';

    public function mount(ConfigurationPermissionAccess $access): void
    {
        $available = $this->availableTabs($access);
        abort_if($available === [], 403);
        $requested = (string) request()->query('tab', $available[0]);
        $this->activeTab = in_array($requested, $available, true) ? $requested : $available[0];
    }

    public function selectTab(string $tab, ConfigurationPermissionAccess $access): void
    {
        abort_unless(in_array($tab, $this->availableTabs($access), true), 403);
        $this->activeTab = $tab;
    }

    public function render(ConfigurationPermissionAccess $access): View
    {
        $available = $this->availableTabs($access);
        abort_if($available === [], 403);
        if (! in_array($this->activeTab, $available, true)) {
            $this->activeTab = $available[0];
        }

        return view('livewire.configuration.user-and-notification-settings', [
            'availableTabs' => $available,
            'canViewAuditLogs' => $access->allows('audit.view'),
        ])
            ->title(__('config.center.cards.users.title'));
    }

    /** @return list<string> */
    private function availableTabs(ConfigurationPermissionAccess $access): array
    {
        $tabs = [];
        if ($access->allowsAny(['config.users.view', 'config.business_groups.view'])) {
            $tabs[] = 'users';
        }
        if ($access->allows('config.notification_recipients.manage')) {
            $tabs[] = 'notifications';
        }

        return $tabs;
    }
}
