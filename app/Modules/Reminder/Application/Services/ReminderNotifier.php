<?php

namespace App\Modules\Reminder\Application\Services;

use App\Models\User;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Config\Application\Contracts\NotificationRecipientGateway;
use App\Modules\Customer\Application\Contracts\ReminderCustomerReader;
use App\Modules\Reminder\Application\Contracts\ReportReminderReader;
use App\Modules\Reminder\Application\Contracts\StaffNotificationSender;
use App\Modules\Reminder\Infrastructure\Models\Reminder;
use App\Modules\Reminder\Infrastructure\Models\ReminderEvent;

final readonly class ReminderNotifier
{
    public function __construct(
        private StaffNotificationSender $sender,
        private NotificationRecipientGateway $notifications,
        private ReminderCustomerReader $customers,
        private ReminderContentPresenter $content,
    ) {}

    public function send(int $reminderId): void
    {
        $reminder = Reminder::query()->findOrFail($reminderId);
        $userId = $reminder->assigned_to === null ? null : (int) $reminder->assigned_to;
        if ($userId === null || ! app(ReportReminderReader::class)->canReceiveNotification($reminderId, $userId)) {
            $reminder->update(['notification_status' => 'disabled']);
            $this->event($reminder, 'notification_disabled', ['reason' => 'authorization_revoked']);

            return;
        }
        $resolver = app(AccessContextResolver::class);
        $resolver->using($resolver->forUserId($userId), fn () => $this->sendAuthorized($reminderId));
    }

    private function sendAuthorized(int $reminderId): void
    {
        $reminder = Reminder::query()->findOrFail($reminderId);
        if ($reminder->notification_status === 'sent' || ! in_array($reminder->status, ['pending', 'snoozed', 'transferred'], true)) {
            return;
        }
        $customer = $this->customers->byId((int) $reminder->customer_id);
        $content = $this->content->reminder($reminder);
        $owner = $reminder->assigned_to === null ? null : User::query()->find($reminder->assigned_to);
        $ownerName = $owner === null ? __('reminders.notifications.unassigned') : $owner->name;
        $body = __('reminders.notifications.body', [
            'customer' => $customer->name,
            'owner' => $ownerName,
            'due_at' => $reminder->due_at->format('Y-m-d H:i'),
            'suggestion' => $content['suggestion'] ?: __('reminders.notifications.no_script'),
        ]);
        if ($owner !== null) {
            $this->notifications->notifyInternalUsers(
                'reminder',
                'reminder:'.$reminder->id,
                $content['title'],
                $body,
                [$owner->id],
                route('customers.show', ['customer' => $reminder->customer_id, 'reminder' => $reminder->id]),
            );
        }
        if (! $this->sender->enabled()) {
            $reminder->update(['notification_status' => 'disabled']);
            $this->event($reminder, 'notification_disabled', ['reason' => 'dingtalk_disabled', 'internal_notified' => $owner !== null]);

            return;
        }
        $recipients = [];
        if ($owner !== null
            && trim((string) $owner->dingtalk_mention_type) !== ''
            && trim((string) $owner->dingtalk_mention_value) !== '') {
            $recipients[] = [
                'type' => (string) $owner->dingtalk_mention_type,
                'value' => (string) $owner->dingtalk_mention_value,
            ];
        }
        $this->sender->send(
            $content['title'],
            $body,
            route('customers.show', ['customer' => $reminder->customer_id, 'reminder' => $reminder->id]),
            $recipients,
        );
        $reminder->update(['notification_status' => 'sent', 'notified_at' => now()]);
        $this->event($reminder, 'notified', []);
    }

    /** @param array<string, mixed> $properties */
    public function event(Reminder $reminder, string $event, array $properties): void
    {
        ReminderEvent::query()->create([
            'reminder_id' => $reminder->id,
            'event' => $event,
            'properties' => $properties,
            'occurred_at' => now(),
        ]);
    }
}
