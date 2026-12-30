<?php

namespace App\Modules\Reminder\Application\Services;

use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Customer\Application\Contracts\ReminderCustomerReader;
use App\Modules\Reminder\Application\Contracts\ReportReminderReader;
use App\Modules\Reminder\Infrastructure\Models\Reminder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final class DatabaseReportReminderReader implements ReportReminderReader
{
    public function canReceiveNotification(int $reminderId, int $userId): bool
    {
        $context = $this->access->forUserId($userId);
        if (! $context->allows('reminders.view')) {
            return false;
        }

        return $this->access->using($context, fn (): bool => $this->scopedReminders()->whereIn('customer_id', $this->customerIds())->whereKey($reminderId)->exists());
    }

    public function __construct(private readonly AccessContextResolver $access) {}

    public function dashboard(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $due = $this->scopedReminders()->whereBetween('due_at', [$from, $to]);
        $dueCount = (clone $due)->count();
        $completedCount = (clone $due)->where('status', 'completed')->count();

        return [
            'overdue_customers' => $this->scopedReminders()
                ->whereIn('status', ['pending', 'snoozed', 'transferred'])
                ->where('due_at', '<=', $to)
                ->distinct('customer_id')
                ->count('customer_id'),
            'followup_completion_rate' => $dueCount === 0
                ? 0.0
                : round($completedCount / $dueCount * 100, 2),
        ];
    }

    public function overview(CarbonImmutable $now): array
    {
        return [
            'pending_reminders' => $this->scopedReminders()
                ->whereIn('status', ['pending', 'snoozed', 'transferred'])
                ->where('due_at', '<=', $now)
                ->count(),
            'today_tasks' => $this->scopedReminders()
                ->whereIn('status', ['pending', 'snoozed', 'transferred'])
                ->whereBetween('due_at', [$now->startOfDay(), $now->endOfDay()])
                ->orderBy('due_at')
                ->orderByDesc('priority')
                ->limit(5)
                ->get(['customer_id', 'due_at', 'title', 'reminder_type', 'priority', 'localized_content'])
                ->map(function (Reminder $reminder): array {
                    $title = is_array($reminder->localized_content)
                        ? ($reminder->localized_content['title'] ?? null)
                        : null;

                    return [
                        'customer_id' => (int) $reminder->customer_id,
                        'time' => $reminder->due_at->setTimezone('Asia/Shanghai')->format('H:i'),
                        'title' => (string) $reminder->title,
                        'title_key' => is_array($title) && is_string($title['key'] ?? null) ? $title['key'] : null,
                        'title_parameters' => is_array($title) && is_array($title['parameters'] ?? null) ? $title['parameters'] : [],
                        'tag' => (string) $reminder->reminder_type,
                        'priority' => (int) $reminder->priority,
                    ];
                })
                ->all(),
        ];
    }

    public function teamOverview(array $ownerIds, CarbonImmutable $now): array
    {
        $ownerIds = array_values(array_unique(array_filter(array_map('intval', $ownerIds), fn (int $id): bool => $id > 0)));
        $groupPending = $this->scopedReminders()
            ->whereIn('status', ['pending', 'snoozed', 'transferred']);

        $owners = [];
        foreach ($ownerIds as $ownerId) {
            $owners[$ownerId] = ['pending' => 0, 'overdue' => 0];
        }
        if ($ownerIds !== []) {
            $rows = (clone $groupPending)
                ->whereIn('assigned_to', $ownerIds)
                ->selectRaw('assigned_to::int as owner_id, COUNT(*)::int as pending, COUNT(*) FILTER (WHERE due_at < ?)::int as overdue', [$now])
                ->groupBy('assigned_to')
                ->get();
            foreach ($rows as $row) {
                $ownerId = (int) $row->getAttribute('owner_id');
                if (isset($owners[$ownerId])) {
                    $owners[$ownerId] = [
                        'pending' => (int) $row->getAttribute('pending'),
                        'overdue' => (int) $row->getAttribute('overdue'),
                    ];
                }
            }
        }

        return [
            'pending' => (clone $groupPending)->count(),
            'overdue' => (clone $groupPending)->where('due_at', '<', $now)->count(),
            'owners' => $owners,
        ];
    }

    /** @return Builder<Reminder> */
    private function scopedReminders(): Builder
    {
        $query = Reminder::query();
        $context = $this->access->current();
        if (! $context->allows('reminders.view')) {
            return $query->whereRaw('1 = 0');
        }
        if ($context->isSuperAdmin() || $context->hasScope('reminders.view', 'organization_read')) {
            return $query;
        }

        return $query->where(function ($scope) use ($context): void {
            $scope->whereRaw('1 = 0');
            if ($context->hasScope('reminders.view', 'own') && $context->userId !== null) {
                $scope->orWhere('assigned_to', $context->userId)->orWhere('created_by', $context->userId);
            }
            if ($context->hasScope('reminders.view', 'group')) {
                $scope->orWhereIn('customer_id', $this->customerIds());
            }
        });
    }

    /** @return list<int> */
    private function customerIds(): array
    {
        return app(ReminderCustomerReader::class)->candidateIds();
    }
}
