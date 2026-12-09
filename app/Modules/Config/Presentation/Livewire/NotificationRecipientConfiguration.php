<?php

namespace App\Modules\Config\Presentation\Livewire;

use App\Models\User;
use App\Modules\Config\Infrastructure\Models\NotificationRecipientConfig;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class NotificationRecipientConfiguration extends Component
{
    public bool $embedded = false;

    /** @var list<int> */
    public array $internalUserIds = [];

    /** @var list<int> */
    public array $dingtalkUserIds = [];

    public function mount(): void
    {
        abort_unless(auth()->user()?->hasPermission('config.notification_recipients.manage'), 403);
        $this->loadSelections();
    }

    public function save(): void
    {
        abort_unless(auth()->user()?->hasPermission('config.notification_recipients.manage'), 403);
        $this->validate([
            'internalUserIds' => ['array'],
            'internalUserIds.*' => ['integer', 'exists:users,id'],
            'dingtalkUserIds' => ['array'],
            'dingtalkUserIds.*' => ['integer', 'exists:users,id'],
        ]);
        $dingtalkUserIds = array_unique(array_map('intval', $this->dingtalkUserIds));
        $boundDingtalkUserCount = User::query()
            ->whereIn('id', $dingtalkUserIds)
            ->whereIn('dingtalk_mention_type', ['user_id', 'mobile'])
            ->whereNotNull('dingtalk_mention_value')
            ->where('dingtalk_mention_value', '<>', '')
            ->count();
        if ($boundDingtalkUserCount !== count($dingtalkUserIds)) {
            throw ValidationException::withMessages([
                'dingtalkUserIds' => __('config.notification_recipients.errors.dingtalk_unbound'),
            ]);
        }
        DB::transaction(function (): void {
            foreach (['internal' => $this->internalUserIds, 'dingtalk' => $this->dingtalkUserIds] as $channel => $ids) {
                NotificationRecipientConfig::query()
                    ->where('event_type', 'agent_grade_adjustment')
                    ->where('channel', $channel)
                    ->delete();
                foreach (array_unique(array_map('intval', $ids)) as $userId) {
                    NotificationRecipientConfig::query()->create([
                        'event_type' => 'agent_grade_adjustment',
                        'user_id' => $userId,
                        'channel' => $channel,
                        'enabled' => true,
                    ]);
                }
            }
        });
        Flux::toast(variant: 'success', text: __('config.notification_recipients.toast.saved'));
    }

    public function render(): View
    {
        abort_unless(auth()->user()?->hasPermission('config.notification_recipients.manage'), 403);

        return view('livewire.configuration.notification-recipient-configuration', [
            'users' => User::query()->where('is_active', true)->orderBy('name')->get(),
        ])->title(__('config.notification_recipients.title'));
    }

    private function loadSelections(): void
    {
        $records = NotificationRecipientConfig::query()->where('event_type', 'agent_grade_adjustment')->get();
        $this->internalUserIds = $records->where('channel', 'internal')->pluck('user_id')->map(fn ($id): int => (int) $id)->values()->all();
        $configuredDingtalkUserIds = $records->where('channel', 'dingtalk')->pluck('user_id')->map(fn ($id): int => (int) $id)->values()->all();
        $this->dingtalkUserIds = User::query()
            ->whereIn('id', $configuredDingtalkUserIds)
            ->whereIn('dingtalk_mention_type', ['user_id', 'mobile'])
            ->whereNotNull('dingtalk_mention_value')
            ->where('dingtalk_mention_value', '<>', '')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }
}
