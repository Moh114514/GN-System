<?php

namespace App\Modules\Reminder\Application\Services;

use App\Infrastructure\Time\BusinessClock;
use App\Modules\Config\Application\Contracts\NotificationRecipientGateway;
use App\Modules\Order\Application\Contracts\ReminderSourceReader;
use App\Modules\Reminder\Application\Contracts\TreatmentReminderGateway;
use App\Modules\Reminder\Application\Data\CompletedTreatmentData;
use App\Modules\Reminder\Application\Data\CustomerTreatmentCompletedData;
use App\Modules\Reminder\Infrastructure\Models\Reminder;
use App\Modules\Reminder\Infrastructure\Models\ReminderEvent;
use App\Modules\Reminder\Infrastructure\Models\ReminderRule;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Log;

final class DatabaseTreatmentReminderGateway implements TreatmentReminderGateway
{
    private const SCHEDULE = [7, 30];

    public function __construct(
        private readonly BusinessClock $clock,
        private readonly NotificationRecipientGateway $notifications,
        private readonly ReminderSourceReader $sources,
    ) {}

    public function schedule(CompletedTreatmentData $data): void
    {
        if ($data->sourceType !== 'direct') {
            return;
        }

        $this->scheduleAt(
            customerId: $data->customerId,
            orderId: $data->orderId,
            projectName: $data->projectName,
            completedAt: $data->completedOn,
            ownerId: $data->ownerId,
            actorId: $data->actorId,
            source: 'order_completed',
            visitId: $data->visitId,
        );
    }

    public function scheduleForCustomer(CustomerTreatmentCompletedData $data): void
    {
        if ($data->sourceType !== 'direct') {
            return;
        }

        $this->scheduleAt(
            customerId: $data->customerId,
            orderId: null,
            projectName: $data->projectName,
            completedAt: $data->completedAt,
            ownerId: $data->ownerId,
            actorId: $data->actorId,
            source: 'customer_status_changed',
        );
    }

    private function scheduleAt(
        int $customerId,
        ?int $orderId,
        string $projectName,
        CarbonImmutable $completedAt,
        ?int $ownerId,
        ?int $actorId,
        string $source,
        ?int $visitId = null,
    ): void {
        $now = $this->clock->now();
        $linkOrderId = $orderId;
        $visitOrderIds = [];

        if ($visitId !== null) {
            if ($this->sources->visitHasDateConflict($visitId)) {
                Log::warning('treatment_reminder_visit_date_conflict', [
                    'visit_id' => $visitId,
                    'customer_id' => $customerId,
                    'order_id' => $orderId,
                ]);

                return;
            }
            $visitOrderIds = $this->sources->validTreatmentOrderIdsForVisit($visitId);
            if ($visitOrderIds !== []) {
                // The caller may pass the remaining/restored order explicitly (for
                // example while the rolled-back row is still transiently completed
                // inside its transaction), so keep an explicit valid link order and
                // only fall back to the earliest valid direct order.
                $linkOrderId = $orderId !== null && in_array($orderId, $visitOrderIds, true)
                    ? $orderId
                    : $visitOrderIds[0];
            }
        }

        /** @var array<int, string> $dedupeKeys */
        $dedupeKeys = [];
        /** @var list<string> $desiredDedupeKeys */
        $desiredDedupeKeys = [];
        /** @var array<int, array{reminder: Reminder|null, blocked: bool}> $resolved */
        $resolved = [];

        // Resolve every schedule slot before writing anything, so a legacy-key
        // conflict cannot leave one slot updated while the other is skipped.
        foreach (self::SCHEDULE as $days) {
            $type = $this->typeForDays($days);
            $dedupeKey = $this->dedupeKey($customerId, $linkOrderId, $visitId, $completedAt, $type);
            $dedupeKeys[$days] = $dedupeKey;
            $desiredDedupeKeys[] = $dedupeKey;

            $reminder = Reminder::query()->where('dedupe_key', $dedupeKey)->first();
            $blocked = false;
            if ($reminder === null && $linkOrderId !== null) {
                $legacyOrderIds = $visitOrderIds !== [] ? $visitOrderIds : [$linkOrderId];
                $candidates = Reminder::query()
                    ->whereIn('order_id', $legacyOrderIds)
                    ->where('source_type', 'system')
                    ->where('reminder_type', 'post_treatment')
                    ->where('priority', $this->priorityForDays($days))
                    ->orderBy('id')
                    ->get();
                $selection = $this->selectLegacyCandidate($candidates);
                if ($selection['conflict']) {
                    Log::warning('treatment_reminder_legacy_dedupe_conflict', [
                        'customer_id' => $customerId,
                        'order_id' => $orderId,
                        'visit_id' => $visitId,
                        'legacy_order_ids' => $legacyOrderIds,
                        'days' => $days,
                        'candidate_ids' => $candidates->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all(),
                    ]);

                    return;
                }
                $reminder = $selection['reminder'];
                $blocked = $selection['blocked'];
            }

            $resolved[$days] = ['reminder' => $reminder, 'blocked' => $blocked];
        }

        foreach (self::SCHEDULE as $days) {
            $this->applyPlan(
                days: $days,
                dueAt: $completedAt->addDays($days)->setTime(9, 0),
                dedupeKey: $dedupeKeys[$days],
                reminder: $resolved[$days]['reminder'],
                blocked: $resolved[$days]['blocked'],
                customerId: $customerId,
                targetOrderId: $linkOrderId,
                projectName: $projectName,
                ownerId: $ownerId,
                actorId: $actorId,
                source: $source,
                now: $now,
            );
        }

        $this->cancelStaleReminders(
            customerId: $customerId,
            orderId: $orderId,
            linkOrderId: $linkOrderId,
            visitId: $visitId,
            desiredDedupeKeys: $desiredDedupeKeys,
            actorId: $actorId,
            source: $source,
        );
    }

    /**
     * @param  EloquentCollection<int, Reminder>  $candidates
     * @return array{reminder: Reminder|null, blocked: bool, conflict: bool}
     */
    private function selectLegacyCandidate(EloquentCollection $candidates): array
    {
        $open = $candidates->filter(
            static fn (Reminder $reminder): bool => in_array($reminder->status, ['pending', 'transferred', 'snoozed'], true),
        );
        if ($open->count() > 1) {
            return ['reminder' => null, 'blocked' => false, 'conflict' => true];
        }
        if ($open->count() === 1) {
            return ['reminder' => $open->first(), 'blocked' => false, 'conflict' => false];
        }
        if ($candidates->count() === 1) {
            return ['reminder' => $candidates->first(), 'blocked' => false, 'conflict' => false];
        }
        if ($candidates->contains(static fn (Reminder $reminder): bool => $reminder->status === 'completed')) {
            return ['reminder' => null, 'blocked' => true, 'conflict' => false];
        }
        if ($candidates->count() > 1) {
            return ['reminder' => null, 'blocked' => false, 'conflict' => true];
        }

        return ['reminder' => null, 'blocked' => false, 'conflict' => false];
    }

    private function applyPlan(
        int $days,
        CarbonImmutable $dueAt,
        string $dedupeKey,
        ?Reminder $reminder,
        bool $blocked,
        int $customerId,
        ?int $targetOrderId,
        string $projectName,
        ?int $ownerId,
        ?int $actorId,
        string $source,
        CarbonImmutable $now,
    ): void {
        // A legacy date-key row adopted for this order is re-keyed before any
        // state transition, so retries find it under the stable key.
        if ($reminder !== null && (string) $reminder->dedupe_key !== $dedupeKey) {
            $reminder->update(['dedupe_key' => $dedupeKey]);
        }

        $attributes = $this->contentAttributes($days, $projectName);

        if ($reminder === null) {
            if ($blocked || $dueAt->isBefore($now)) {
                return;
            }
            $reminder = Reminder::query()->create([
                'dedupe_key' => $dedupeKey,
                'customer_id' => $customerId,
                'order_id' => $targetOrderId,
                'assigned_to' => $ownerId,
                'created_by' => $actorId,
                'source_type' => 'system',
                'reminder_type' => 'post_treatment',
                ...$attributes,
                'due_at' => $dueAt,
                'status' => 'pending',
                'notification_status' => 'pending',
                'completed_at' => null,
                'completed_by' => null,
            ]);
            $this->recordEvent($reminder, 'generated', $actorId, [
                'source' => $source,
                'due_at' => $dueAt->toIso8601String(),
                'order_id' => $targetOrderId,
            ]);

            return;
        }

        $status = (string) $reminder->status;
        if ($status === 'completed') {
            return;
        }

        $sent = $this->wasSent($reminder);

        if ($status === 'snoozed') {
            // Snoozing is an explicit operator decision: keep status and due
            // moment untouched, but follow the still-valid order for display.
            if ($targetOrderId !== null && ($reminder->order_id === null || (int) $reminder->order_id !== $targetOrderId)) {
                $reminder->update(['order_id' => $targetOrderId]);
            }

            return;
        }

        if ($status === 'cancelled') {
            $cancelEvent = ReminderEvent::query()
                ->where('reminder_id', $reminder->id)
                ->where('event', 'cancelled')
                ->orderByDesc('id')
                ->first();
            $cancelSource = data_get($cancelEvent?->properties, 'source');
            if ($cancelSource !== 'order_status_rollback') {
                // Manual cancels, date-correction expirations and unknown
                // legacy cancellations must never be resurrected by a scan.
                return;
            }
            if ($dueAt->isBefore($now)) {
                return;
            }

            $reminder->update([
                'order_id' => $targetOrderId ?? $reminder->order_id,
                'assigned_to' => $reminder->assigned_to ?? $ownerId,
                ...$attributes,
                'due_at' => $dueAt,
                'status' => 'pending',
                'notification_status' => $sent ? 'sent' : 'pending',
                'completed_at' => null,
                'completed_by' => null,
            ]);
            $this->recordEvent($reminder, 'reactivated', $actorId, [
                'source' => $source,
                'before' => 'cancelled',
                'after' => 'pending',
                'due_at' => $dueAt->toIso8601String(),
                'order_id' => $reminder->order_id === null ? null : (int) $reminder->order_id,
                'cancelled_source' => $cancelSource,
                'notification_status' => $sent ? 'sent' : 'pending',
            ]);

            return;
        }

        if (! in_array($status, ['pending', 'transferred'], true)) {
            return;
        }

        $orderChanged = $targetOrderId !== null
            && ($reminder->order_id === null || (int) $reminder->order_id !== $targetOrderId);
        if ($reminder->due_at->equalTo($dueAt)) {
            $updates = [];
            if ($orderChanged) {
                $updates['order_id'] = $targetOrderId;
            }
            if ($reminder->assigned_to === null && $ownerId !== null) {
                $updates['assigned_to'] = $ownerId;
            }
            if ($updates !== []) {
                $reminder->update($updates);
            }

            return;
        }

        $before = $reminder->due_at->toIso8601String();
        $beforeNotification = (string) $reminder->notification_status;

        if ($dueAt->isBefore($now)) {
            $reminder->update([
                'status' => 'cancelled',
                'notification_status' => $sent ? 'sent' : 'cancelled',
            ]);
            $this->recordEvent($reminder, 'cancelled', $actorId, [
                'source' => $source,
                'reason' => 'consumption_date_corrected',
                'before' => $before,
                'after' => $dueAt->toIso8601String(),
                'before_status' => $status,
                'notification_status_before' => $beforeNotification,
                'order_id' => $reminder->order_id === null ? null : (int) $reminder->order_id,
            ]);

            return;
        }

        $reminder->update([
            'order_id' => $targetOrderId ?? $reminder->order_id,
            'assigned_to' => $reminder->assigned_to ?? $ownerId,
            ...$attributes,
            'due_at' => $dueAt,
            'status' => $status,
            'notification_status' => $sent ? 'sent' : 'pending',
        ]);
        $this->recordEvent($reminder, 'rescheduled', $actorId, [
            'source' => $source,
            'before' => $before,
            'after' => $dueAt->toIso8601String(),
            'before_status' => $status,
            'after_status' => $status,
            'notification_status_before' => $beforeNotification,
            'order_id' => $reminder->order_id === null ? null : (int) $reminder->order_id,
        ]);
    }

    /**
     * @param  list<string>  $desiredDedupeKeys
     */
    private function cancelStaleReminders(
        int $customerId,
        ?int $orderId,
        ?int $linkOrderId,
        ?int $visitId,
        array $desiredDedupeKeys,
        ?int $actorId,
        string $source,
    ): void {
        $orderIds = array_values(array_unique(array_filter(
            [$orderId, $linkOrderId],
            static fn (?int $id): bool => $id !== null,
        )));
        if ($orderIds === [] && $visitId === null) {
            return;
        }

        $query = Reminder::query()
            ->where('source_type', 'system')
            ->where('reminder_type', 'post_treatment')
            // Completed history and explicitly snoozed reminders are never
            // auto-cancelled; the latter stays visible for manual handling.
            ->whereIn('status', ['pending', 'transferred'])
            ->whereNotIn('dedupe_key', $desiredDedupeKeys);
        $query->where(function ($inner) use ($orderIds, $visitId, $customerId): void {
            if ($orderIds === []) {
                $inner->whereIn('dedupe_key', $this->visitDedupeKeys($customerId, (int) $visitId));

                return;
            }
            $inner->whereIn('order_id', $orderIds);
            if ($visitId !== null) {
                $inner->orWhereIn('dedupe_key', $this->visitDedupeKeys($customerId, $visitId));
            }
        });

        foreach ($query->orderBy('id')->get() as $reminder) {
            $beforeStatus = (string) $reminder->status;
            $beforeNotification = (string) $reminder->notification_status;
            $sent = $this->wasSent($reminder);
            $reminder->update([
                'status' => 'cancelled',
                'notification_status' => $sent ? 'sent' : 'cancelled',
            ]);
            $this->recordEvent($reminder, 'cancelled', $actorId, [
                'source' => $source,
                'reason' => 'stale_dedupe_key',
                'before_status' => $beforeStatus,
                'notification_status_before' => $beforeNotification,
                'order_id' => $reminder->order_id === null ? null : (int) $reminder->order_id,
            ]);
        }
    }

    /**
     * @return array{title: string, suggestion: string, notes: string, localized_content: array<string, mixed>, priority: int}
     */
    private function contentAttributes(int $days, string $projectName): array
    {
        return [
            'title' => (string) __('reminders.system_reminders.post_treatment.title', ['days' => $days]),
            'suggestion' => (string) __("reminders.system_reminders.post_treatment.suggestions.{$days}"),
            'notes' => (string) __('reminders.system_reminders.post_treatment.project', ['project' => $projectName]),
            'localized_content' => [
                'title' => ['key' => 'reminders.system_reminders.post_treatment.title', 'parameters' => ['days' => $days]],
                'suggestion' => ['key' => "reminders.system_reminders.post_treatment.suggestions.{$days}", 'parameters' => []],
                'notes' => [['key' => 'reminders.system_reminders.post_treatment.project', 'parameters' => ['project' => $projectName]]],
            ],
            'priority' => $this->priorityForDays($days),
        ];
    }

    private function dedupeKey(
        int $customerId,
        ?int $orderId,
        ?int $visitId,
        CarbonImmutable $completedAt,
        string $type,
    ): string {
        if ($visitId !== null) {
            return $this->visitKey($customerId, $visitId, $type);
        }
        if ($orderId !== null) {
            return $this->orderKey($customerId, $orderId, $type);
        }

        // Legacy fallback for the currently unreachable customer-status path.
        return hash('sha256', "customer:{$customerId}:treatment:{$completedAt->toIso8601String()}:{$type}");
    }

    private function visitKey(int $customerId, int $visitId, string $type): string
    {
        return hash('sha256', "customer:{$customerId}:treatment:visit:{$visitId}:{$type}");
    }

    private function orderKey(int $customerId, int $orderId, string $type): string
    {
        return hash('sha256', "customer:{$customerId}:treatment:order:{$orderId}:{$type}");
    }

    /** @return list<string> */
    private function visitDedupeKeys(int $customerId, int $visitId): array
    {
        return [
            $this->visitKey($customerId, $visitId, 'postop_7d'),
            $this->visitKey($customerId, $visitId, 'postop_30d'),
        ];
    }

    private function typeForDays(int $days): string
    {
        return $days === 7 ? 'postop_7d' : 'postop_30d';
    }

    private function priorityForDays(int $days): int
    {
        return $days === 7 ? 1 : 2;
    }

    /**
     * Legacy rollback/cancellation paths could overwrite notification_status.
     * `notified_at` still proves a notification already went out, so restoring
     * the reminder must not push it a second time.
     */
    private function wasSent(Reminder $reminder): bool
    {
        return (string) $reminder->notification_status === 'sent' || $reminder->notified_at !== null;
    }

    /** @param array<string, mixed> $properties */
    private function recordEvent(Reminder $reminder, string $event, ?int $actorId, array $properties): void
    {
        ReminderEvent::query()->create([
            'reminder_id' => $reminder->id,
            'event' => $event,
            'actor_id' => $actorId,
            'properties' => $properties,
            'occurred_at' => $this->clock->now(),
        ]);
    }

    public function cancelForOrder(int $orderId, int $actorId, string $reason, ?int $visitId = null, ?int $customerId = null): void
    {
        $trimmedReason = trim($reason);
        $query = Reminder::query()
            ->where('source_type', 'system')
            ->where('reminder_type', 'post_treatment')
            ->whereNotIn('status', ['completed', 'cancelled']);
        $query->where(function ($inner) use ($orderId, $visitId, $customerId): void {
            $inner->where('order_id', $orderId);
            if ($visitId !== null && $customerId !== null) {
                $inner->orWhereIn('dedupe_key', $this->visitDedupeKeys($customerId, $visitId));
            }
        });

        foreach ($query->orderBy('id')->get() as $reminder) {
            $beforeStatus = (string) $reminder->status;
            $beforeNotification = (string) $reminder->notification_status;
            $sent = $this->wasSent($reminder);
            $rollback = ['key' => 'reminders.system_reminders.rollback_note', 'parameters' => ['reason' => $trimmedReason]];
            $localizedContent = is_array($reminder->localized_content) ? $reminder->localized_content : [];
            $notes = $localizedContent['notes'] ?? [];
            $notes = array_is_list($notes) ? $notes : [$notes];
            if ($notes === [] && trim((string) $reminder->notes) !== '') {
                $notes[] = trim((string) $reminder->notes);
            }
            $notes[] = $rollback;
            $reminder->update([
                'status' => 'cancelled',
                // Preserve the fact that a notification already went out; a
                // restored order must not push the same reminder twice.
                'notification_status' => $sent ? 'sent' : 'cancelled',
                'notes' => trim((string) $reminder->notes)."\n".__('reminders.system_reminders.rollback_note', ['reason' => $trimmedReason]),
                'localized_content' => [...$localizedContent, 'notes' => $notes],
            ]);
            $this->recordEvent($reminder, 'cancelled', $actorId, [
                'reason' => $trimmedReason,
                'source' => 'order_status_rollback',
                'before_status' => $beforeStatus,
                'notification_status_before' => $beforeNotification,
                'order_id' => $reminder->order_id === null ? null : (int) $reminder->order_id,
            ]);
        }
    }

    public function cancelPendingBirthdayReminders(int $customerId, int $actorId): int
    {
        $reminders = Reminder::query()
            ->where('customer_id', $customerId)
            ->where('source_type', 'rule')
            ->where('reminder_type', 'date_offset')
            ->whereIn('rule_id', ReminderRule::query()->where('trigger_type', 'date_offset')->where('trigger_config->field', 'birth_date')->select('id'))
            ->whereIn('status', ['pending', 'snoozed', 'transferred'])
            ->lockForUpdate()
            ->get();
        foreach ($reminders as $reminder) {
            $beforeStatus = (string) $reminder->status;
            $beforeNotification = (string) $reminder->notification_status;
            $reminder->update([
                'status' => 'cancelled',
                'notification_status' => $this->wasSent($reminder) ? 'sent' : 'cancelled',
            ]);
            $this->recordEvent($reminder, 'cancelled', $actorId, [
                'source' => 'customer_birth_date_changed',
                'before_status' => $beforeStatus,
                'notification_status_before' => $beforeNotification,
            ]);
        }

        return $reminders->count();
    }

    public function transferForCustomer(int $customerId, int $ownerId, int $actorId): int
    {
        $reminders = Reminder::query()
            ->where('customer_id', $customerId)
            ->whereIn('status', ['pending', 'snoozed', 'transferred'])
            ->lockForUpdate()
            ->get();
        foreach ($reminders as $reminder) {
            $before = $reminder->assigned_to;
            $beforeStatus = (string) $reminder->status;
            $beforeNotification = (string) $reminder->notification_status;
            $sent = $this->wasSent($reminder);
            if ($before !== null) {
                $this->notifications->markReminderNotificationReadForUser((int) $reminder->id, (int) $before);
            }
            // A snoozed reminder keeps its explicit snooze state; only the
            // owner moves. Already-sent reminders keep their sent fact so a
            // transfer cannot trigger a duplicate push.
            $isSnoozed = $beforeStatus === 'snoozed';
            $afterStatus = $isSnoozed ? 'snoozed' : 'transferred';
            $afterNotification = $isSnoozed ? $beforeNotification : ($sent ? 'sent' : 'pending');
            $reminder->update([
                'assigned_to' => $ownerId,
                'status' => $afterStatus,
                'notification_status' => $afterNotification,
            ]);
            $this->recordEvent($reminder, 'owner_transferred', $actorId, [
                'before' => $before,
                'after' => $ownerId,
                'before_status' => $beforeStatus,
                'after_status' => $afterStatus,
                'notification_status_before' => $beforeNotification,
            ]);
        }

        return $reminders->count();
    }
}
