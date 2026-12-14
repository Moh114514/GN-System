<?php

namespace App\Modules\Config\Application\Jobs;

use App\Models\User;
use App\Modules\Config\Application\Services\NotificationVisibility;
use App\Modules\Config\Infrastructure\Models\NotificationDelivery;
use App\Modules\Reminder\Application\Contracts\StaffNotificationSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class SendDingTalkNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 300];

    public function __construct(public int $deliveryId) {}

    public function handle(StaffNotificationSender $sender): void
    {
        $delivery = NotificationDelivery::query()->findOrFail($this->deliveryId);
        if ($delivery->status === 'sent') {
            return;
        }

        $delivery->increment('attempts');
        $delivery->update(['status' => 'sending', 'last_error' => null]);

        try {
            /** @var list<mixed> $storedRecipients */
            $storedRecipients = $delivery->recipients ?? [];
            $recipients = [];
            foreach ($storedRecipients as $recipient) {
                if (! is_array($recipient) || ! isset($recipient['user_id'])) {
                    continue;
                }
                $user = User::query()->find((int) $recipient['user_id']);
                if ($user === null || ! app(NotificationVisibility::class)->allows((int) $user->id, (string) $delivery->event_key, $delivery->link)) {
                    continue;
                }
                if ($user->dingtalk_mention_type !== null && $user->dingtalk_mention_value !== null) {
                    $recipients[] = ['type' => $user->dingtalk_mention_type, 'value' => $user->dingtalk_mention_value];
                }
            }
            if ($recipients === []) {
                $delivery->update(['status' => 'failed', 'last_error' => 'Notification authorization expired.']);

                return;
            }
            $sender->send(
                (string) $delivery->title,
                (string) $delivery->body,
                $delivery->link === null ? null : (string) $delivery->link,
                $recipients,
            );
        } catch (Throwable $exception) {
            $delivery->update([
                'status' => 'failed',
                'last_error' => $exception->getMessage(),
            ]);
            throw $exception;
        }

        $delivery->update([
            'status' => 'sent',
            'last_error' => null,
            'sent_at' => now(),
        ]);
    }

    public function failed(Throwable $exception): void
    {
        NotificationDelivery::query()->whereKey($this->deliveryId)->update([
            'status' => 'failed',
            'last_error' => $exception->getMessage(),
        ]);
    }
}
