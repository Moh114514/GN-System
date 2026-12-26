<?php

namespace App\Modules\Order\Application\Services;

use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Audit\Application\Data\AuditEntryData;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Order\Infrastructure\Models\OrderLifecycleSnapshot;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Distinguishes the three historical states of an order that is currently
 * pending/cancelled:
 *
 * - snapshot: an unconsumed completion snapshot exists (rollback/void/delete
 *   captured the completed facts); reconfirm/restore is safe.
 * - legacy_audit_no_snapshot: the order was completed before snapshots existed
 *   and only audit history proves it; automatic first completion must not run,
 *   the recovery inspector is returned for manual review.
 * - never_completed: no completion history; ordinary first completion applies.
 */
final readonly class OrderCompletionHistoryClassifier
{
    /** Audit events that only happen after an order was formally completed. */
    private const COMPLETION_EVENTS = [
        'completed',
        'completed_existing',
        'reconfirmed',
        'restored_completion',
        'restored_original',
        'voided',
        'completion_rolled_back',
        'corrected',
    ];

    public function __construct(
        private OrderLifecycleSnapshotter $snapshots,
        private AuditRecorder $audit,
        private OrderRecoveryInspector $inspector,
    ) {}

    /**
     * @return array{
     *     order_id: int,
     *     kind: 'snapshot'|'legacy_audit_no_snapshot'|'never_completed',
     *     snapshot: OrderLifecycleSnapshot|null,
     *     snapshot_operation_id: string|null,
     *     has_completion_history: bool,
     *     completion_events: list<string>,
     *     inspector: array<string, mixed>|null
     * }
     */
    public function classify(int $orderId): array
    {
        $order = Order::withTrashed()->find($orderId);
        if ($order === null) {
            throw (new ModelNotFoundException)->setModel(Order::class, [$orderId]);
        }

        $snapshot = $this->snapshots->latestUnconsumedCompletedSnapshot($orderId);
        if ($snapshot !== null) {
            return [
                'order_id' => $orderId,
                'kind' => 'snapshot',
                'snapshot' => $snapshot,
                'snapshot_operation_id' => $snapshot->operation_id,
                'has_completion_history' => true,
                'completion_events' => [],
                'inspector' => null,
            ];
        }

        $events = [];
        foreach ($this->audit->trail($order, 'order') as $entry) {
            if ($this->isCompletionEvent($entry)) {
                $events[] = (string) $entry->event;
            }
        }
        $hasHistory = $events !== [];

        return [
            'order_id' => $orderId,
            'kind' => $hasHistory ? 'legacy_audit_no_snapshot' : 'never_completed',
            'snapshot' => null,
            'snapshot_operation_id' => null,
            'has_completion_history' => $hasHistory,
            'completion_events' => $events,
            'inspector' => $hasHistory ? $this->inspector->inspect($orderId) : null,
        ];
    }

    private function isCompletionEvent(AuditEntryData $entry): bool
    {
        $event = (string) $entry->event;
        $properties = $entry->properties;
        $before = is_array($properties['before'] ?? null) ? $properties['before'] : [];
        $after = is_array($properties['after'] ?? null) ? $properties['after'] : [];

        if (in_array($event, self::COMPLETION_EVENTS, true)) {
            return true;
        }
        if ($event === 'created') {
            if (array_key_exists('after', $properties) || array_key_exists('before', $properties)) {
                return ($after['status'] ?? null) === 'completed' || ($before['status'] ?? null) === 'completed';
            }

            // CompletedOrderRegistrar logs "created" without an after payload and
            // only ever creates formally completed orders.
            return true;
        }
        if ($event === 'updated') {
            // Before the dedicated "corrected" event existed, completed-order
            // edits were logged as "updated".
            return ($before['status'] ?? null) === 'completed' || ($after['status'] ?? null) === 'completed';
        }
        if ($event === 'deleted') {
            return ($properties['previous_status'] ?? null) === 'completed'
                || ($properties['rolled_back'] ?? false) === true
                || ($before['status'] ?? null) === 'completed'
                || ($after['status'] ?? null) === 'completed';
        }

        return false;
    }
}
