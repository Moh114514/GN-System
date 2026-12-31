<?php

namespace App\Modules\Order\Application\Services;

use App\Infrastructure\Time\BusinessClock;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Audit\Application\Data\AuditEntryData;
use App\Modules\Order\Application\Contracts\CustomerOrderGateway;
use App\Modules\Order\Infrastructure\Models\Appointment;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Order\Infrastructure\Models\OrderLifecycleSnapshot;
use App\Modules\Reminder\Application\Contracts\OrderReminderReader;
use App\Modules\Settlement\Application\Contracts\OrderFinancialReader;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Read-only inspector for historical rollbacks that may be restored.
 *
 * It never writes orders, snapshots, audit rows, caches or files. Candidate
 * facts come from an existing unconsumed snapshot (preferred) or, for legacy
 * rollbacks, from the latest completion_rolled_back audit "before" payload
 * with explicit provenance. No date is guessed from created_at, today or
 * reminder dates.
 */
final readonly class OrderRecoveryInspector
{
    private const RESTORED_EVENTS = ['completed', 'completed_existing', 'reconfirmed', 'restored_completion', 'restored_original'];

    private const EDIT_EVENTS = ['updated', 'corrected'];

    public function __construct(
        private OrderFinancialReader $financials,
        private OrderReminderReader $reminders,
        private AuditRecorder $audit,
        private BusinessClock $clock,
        private OrderLifecycleSnapshotter $snapshots,
        private CustomerOrderGateway $appointments,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function inspect(int $orderId): array
    {
        $order = Order::withTrashed()->find($orderId);
        if ($order === null) {
            throw (new ModelNotFoundException)->setModel(Order::class, [$orderId]);
        }

        $facts = $this->financials->lifecycleLockFacts($orderId);
        $items = $this->snapshots->itemsFromOrder($order);
        $snapshot = $this->snapshots->latestUnconsumedCompletedSnapshot($orderId);
        $diff = $snapshot === null ? [] : $this->snapshots->diff($order, $items, $snapshot);
        $trail = $this->audit->trail($order, 'order');
        $history = $this->history($trail);

        [$latestRollback, $eventsAfterRollback] = $this->rollbackPosition($trail);
        $candidate = $this->candidateFacts($order, $snapshot, $latestRollback);
        $usedSnapshot = $snapshot !== null;

        $financialBlockers = $this->financialBlockers($facts);
        $directActive = $facts['direct_commission']['active'];
        $directVoided = $facts['direct_commission']['voided'];
        $orderCommission = $facts['order_commission'];
        $sourceType = (string) $order->source_type;
        $evidenceCount = (int) $order->evidenceFiles()->count();

        $appointmentId = $this->resolveValidAppointmentId($order, $snapshot);
        $appointmentValid = $appointmentId !== null;
        $others = $appointmentValid
            ? $this->appointments->validCompletedOrdersForAppointment($appointmentId, (int) $order->id)
            : [];
        $customerStatusKey = null;
        try {
            $statusKey = DB::table('customers as c')
                ->leftJoin('customer_statuses as s', 's.id', '=', 'c.current_status_id')
                ->where('c.id', (int) $order->customer_id)
                ->value('s.key');
            $customerStatusKey = is_string($statusKey) ? $statusKey : null;
        } catch (Throwable) {
            $customerStatusKey = null;
        }

        $blocking = [];
        $missing = [];
        $review = [];

        if ($order->record_status !== 'active') {
            $blocking[] = 'record_status_not_active';
        }
        foreach ($financialBlockers as $blocker) {
            $blocking[] = $blocker;
        }
        $recoverableState = $order->trashed()
            ? ($order->status === 'cancelled')
            : ($order->status === 'pending');
        if (! $recoverableState) {
            $blocking[] = 'order_not_recoverable';
        }
        if ($latestRollback === null && $snapshot === null) {
            $blocking[] = 'no_active_rollback';
        }
        if ($sourceType === 'direct') {
            if (count($directActive) > 1) {
                $blocking[] = 'duplicate_active_commission';
            } elseif (count($directActive) === 1) {
                $blocking[] = 'active_commission_exists';
            }
        } elseif ($orderCommission !== null) {
            $blocking[] = 'active_commission_exists';
        }

        if ($candidate['occurred_on'] === null) {
            $missing[] = 'occurred_on';
        }
        if ($candidate['completed_at'] === null) {
            $missing[] = 'completed_at';
        }
        if (! $appointmentValid) {
            $missing[] = 'appointment';
        }
        if ($evidenceCount < 1) {
            $missing[] = 'evidence';
        }
        if ($sourceType === 'direct') {
            $originalDirect = $this->originalDirectCommission($snapshot, $directVoided);
            if ($originalDirect === null) {
                $missing[] = 'original_commission';
            }
        } else {
            $originalAgent = $usedSnapshot ? $orderCommission : null;
            if ($originalAgent === null) {
                $missing[] = 'original_commission';
            }
        }
        if ($appointmentValid && $others === [] && ! in_array($customerStatusKey, [null, 'booked', 'arrived', 'treatment_completed'], true)) {
            $missing[] = 'customer_status_review';
        }

        if ($usedSnapshot) {
            if (($diff['changed_fields'] ?? []) !== []) {
                $missing[] = 'reconfirmation_required';
            }
        } else {
            $missing[] = 'snapshot_unavailable';
            foreach ($eventsAfterRollback as $event) {
                if (in_array((string) $event->event, self::EDIT_EVENTS, true)) {
                    $missing[] = 'reconfirmation_required';
                    break;
                }
            }
        }

        // Re-entry suspicion: another effective completed order for the same visit
        // (or customer/date when no visit exists) with the same amount created after
        // the rollback. This is only a warning/blocker for automatic recovery; the
        // inspector never merges records.
        $rollbackAt = $latestRollback?->occurredAt;
        $relatedOrders = $this->suspectedReentries($order, $candidate['occurred_on'], $rollbackAt, $appointmentId);
        if ($relatedOrders !== []) {
            $blocking[] = 'reentry_suspected';
        }
        if ($eventsAfterRollback !== [] && $usedSnapshot) {
            foreach ($eventsAfterRollback as $event) {
                if (in_array((string) $event->event, self::RESTORED_EVENTS, true)) {
                    $blocking[] = 'already_restored';
                    break;
                }
            }
        }

        $blocking = array_values(array_unique($blocking));
        $missing = array_values(array_unique($missing));
        $classification = $blocking !== []
            ? 'C_BLOCKED'
            : ($missing !== [] ? 'B_NEEDS_REVIEW' : 'A_RESTORABLE');
        $nextStep = match ($classification) {
            'A_RESTORABLE' => 'restore_completion',
            'B_NEEDS_REVIEW' => $usedSnapshot ? 'reconfirm_or_complete_missing' : 'manual_review_and_reconfirm',
            default => 'resolve_blockers',
        };

        return [
            'environment' => $this->environment(),
            'order' => [
                'id' => (int) $order->id,
                'status' => (string) $order->status,
                'record_status' => (string) $order->record_status,
                'deleted_at' => $order->deleted_at?->toIso8601String(),
                'occurred_on' => $order->occurred_on?->format('Y-m-d'),
                'completed_on' => $order->completed_on?->format('Y-m-d'),
                'completed_at' => $order->completed_at?->toIso8601String(),
                'completion_precision' => (string) $order->completion_precision,
                'amount_krw' => (int) $order->amount_krw,
                'customer_id' => (int) $order->customer_id,
                'institution_id' => (int) $order->institution_id,
                'agent_id' => $order->agent_id === null ? null : (int) $order->agent_id,
                'owner_id' => $order->owner_id === null ? null : (int) $order->owner_id,
                'appointment_id' => $order->appointment_id === null ? null : (int) $order->appointment_id,
                'version' => $order->updated_at?->format('Y-m-d H:i:s'),
                'source_type' => $sourceType,
            ],
            'history' => [
                'events' => $history,
                'latest_rollback' => $latestRollback === null ? null : $this->eventSummary($latestRollback),
                'events_after_rollback' => array_map(fn (AuditEntryData $event): array => $this->eventSummary($event), $eventsAfterRollback),
            ],
            'snapshot' => [
                'available' => $usedSnapshot,
                'operation_id' => $snapshot?->operation_id,
                'action' => $snapshot?->action,
                'provenance' => $snapshot?->provenance,
                'original_status' => $snapshot?->snapshot['original_status'] ?? null,
                'captured_at' => $snapshot?->snapshot['captured_at'] ?? null,
                'consumed' => $usedSnapshot ? false : $latestRollback !== null,
                'diff' => $diff,
                'post_state' => $snapshot?->snapshot['post_state'] ?? null,
            ],
            'candidate' => $candidate,
            'customer_status_key' => $customerStatusKey,
            'financial' => [
                'blockers' => $financialBlockers,
                'settlement_refs' => count($facts['settlement_refs']),
                'settlement_adjustments' => count($facts['settlement_adjustments']),
                'late_cases' => count($facts['late_cases']),
                'late_locked' => $facts['late_locked'],
                'bd_locked' => $facts['bd_locked'],
                'direct_active_count' => count($directActive),
                'direct_voided_count' => count($directVoided),
                'order_commission_present' => $orderCommission !== null,
            ],
            'reminders' => array_map(static fn (array $reminder): array => [
                'id' => (int) $reminder['id'],
                'status' => (string) $reminder['status'],
                'due_at' => (string) $reminder['due_at'],
                'assigned_to' => $reminder['assigned_to'] ?? null,
                'has_rollback_note' => str_contains((string) ($reminder['notes'] ?? ''), (string) __('reminders.system_reminders.rollback_note', ['reason' => ''])),
            ], $this->reminders->forOrder($orderId)),
            'related_orders' => $relatedOrders,
            'classification' => $classification,
            'missing_fields' => $missing,
            'blocking_reasons' => $blocking,
            // Short aliases consumed by OrderStatusTransitionService's legacy
            // inspector summary.
            'missing' => $missing,
            'blocking' => $blocking,
            'next_step' => $nextStep,
            'read_only' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function environment(): array
    {
        $dbTimezone = null;
        try {
            $row = DB::selectOne('SHOW TIME ZONE');
            if (is_object($row)) {
                $values = array_values((array) $row);
                $dbTimezone = isset($values[0]) && is_string($values[0]) ? $values[0] : null;
            }
        } catch (Throwable) {
            $dbTimezone = null;
        }

        return [
            'app_env' => app()->environment(),
            'deployment_environment' => config('app.deployment_environment'),
            'db_connection' => config('database.default'),
            'database' => (string) DB::connection()->getDatabaseName(),
            'app_timezone' => (string) config('app.timezone'),
            'db_timezone' => $dbTimezone,
            'business_clock_active' => $this->clock->isActive(),
            'business_now' => $this->clock->now()->toIso8601String(),
            'business_date' => $this->clock->now()->toDateString(),
        ];
    }

    /**
     * @param  list<AuditEntryData>  $trail  newest first
     * @return list<array<string, mixed>>
     */
    private function history(array $trail): array
    {
        return array_map(fn (AuditEntryData $entry): array => $this->eventSummary($entry), $trail);
    }

    /**
     * @return array<string, mixed>
     */
    private function eventSummary(AuditEntryData $entry): array
    {
        $properties = $entry->properties;
        $compact = static function (mixed $value): ?array {
            if (! is_array($value)) {
                return null;
            }
            $out = [];
            foreach (['status', 'record_status', 'occurred_on', 'completed_on', 'completed_at', 'completion_precision', 'amount_krw', 'owner_id', 'agent_id', 'appointment_id', 'arrived_at', 'reason'] as $key) {
                if (array_key_exists($key, $value)) {
                    $out[$key] = $value[$key];
                }
            }

            return $out;
        };

        return [
            'event' => $entry->event,
            'occurred_at' => $entry->occurredAt->toIso8601String(),
            'causer_id' => $entry->causerId,
            'reason' => $properties['reason'] ?? null,
            'reason_code' => $properties['reason_code'] ?? null,
            'snapshot_operation_id' => $properties['snapshot_operation_id'] ?? null,
            'before' => $compact($properties['before'] ?? null),
            'after' => $compact($properties['after'] ?? null),
        ];
    }

    /**
     * @param  list<AuditEntryData>  $trail  newest first
     * @return array{0: AuditEntryData|null, 1: list<AuditEntryData>}
     */
    private function rollbackPosition(array $trail): array
    {
        foreach ($trail as $index => $entry) {
            if ($entry->event === 'completion_rolled_back') {
                return [$entry, array_slice($trail, 0, $index)];
            }
        }

        return [null, []];
    }

    /**
     * @return array{occurred_on: string|null, completed_at: string|null, completion_precision: string|null, provenance: string|null, occurred_on_source: string|null}
     */
    private function candidateFacts(Order $order, ?OrderLifecycleSnapshot $snapshot, ?AuditEntryData $latestRollback): array
    {
        if ($snapshot !== null) {
            $snapOrder = is_array($snapshot->snapshot['order'] ?? null) ? $snapshot->snapshot['order'] : [];

            return [
                'occurred_on' => is_string($snapOrder['occurred_on'] ?? null) ? $snapOrder['occurred_on'] : null,
                'completed_at' => is_string($snapOrder['completed_at'] ?? null) ? $snapOrder['completed_at'] : null,
                'completion_precision' => is_string($snapOrder['completion_precision'] ?? null) ? $snapOrder['completion_precision'] : null,
                'provenance' => 'snapshot',
                'occurred_on_source' => 'snapshot',
            ];
        }

        if ($latestRollback === null) {
            return ['occurred_on' => null, 'completed_at' => null, 'completion_precision' => null, 'provenance' => null, 'occurred_on_source' => null];
        }
        $before = is_array($latestRollback->properties['before'] ?? null) ? $latestRollback->properties['before'] : [];
        $occurred = is_string($before['occurred_on'] ?? null) && $before['occurred_on'] !== '' ? $before['occurred_on'] : null;
        $source = $occurred !== null ? 'audit_before_occurred_on' : null;
        if ($occurred === null && is_string($before['completed_on'] ?? null) && $before['completed_on'] !== '') {
            $occurred = $before['completed_on'];
            $source = 'audit_before_completed_on';
        }

        return [
            'occurred_on' => $occurred,
            'completed_at' => is_string($before['completed_at'] ?? null) && $before['completed_at'] !== '' ? $before['completed_at'] : null,
            'completion_precision' => is_string($before['completion_precision'] ?? null) ? $before['completion_precision'] : null,
            'provenance' => 'audit_reconstruction',
            'occurred_on_source' => $source,
        ];
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return list<string>
     */
    private function financialBlockers(array $facts): array
    {
        $blockers = [];
        $refs = is_array($facts['settlement_refs'] ?? null) ? $facts['settlement_refs'] : [];
        $adjustments = is_array($facts['settlement_adjustments'] ?? null) ? $facts['settlement_adjustments'] : [];
        if ($refs !== [] || $adjustments !== []) {
            $blockers[] = 'order_in_settlement';
        }
        if (($facts['late_locked'] ?? false) === true) {
            $blockers[] = 'late_settlement_locked';
        }
        if (($facts['bd_locked'] ?? false) === true) {
            $blockers[] = 'bd_locked';
        }

        return $blockers;
    }

    /**
     * @param  list<array<string, mixed>>  $voided
     * @return array<string, mixed>|null
     */
    private function originalDirectCommission(?OrderLifecycleSnapshot $snapshot, array $voided): ?array
    {
        if ($snapshot !== null) {
            $active = $snapshot->snapshot['financial']['direct_commission']['active'] ?? [];
            if (is_array($active) && count($active) === 1) {
                return $active[0];
            }

            return null;
        }
        if ($voided === []) {
            return null;
        }

        return $voided[count($voided) - 1];
    }

    /**
     * Current order link first, then the snapshot appointment: a repaired link
     * counts as valid for the legacy candidate and for re-entry suspicion.
     */
    private function resolveValidAppointmentId(Order $order, ?OrderLifecycleSnapshot $snapshot): ?int
    {
        $candidateIds = [];
        if ($order->appointment_id !== null) {
            $candidateIds[] = (int) $order->appointment_id;
        }
        if ($snapshot !== null) {
            $snapOrder = is_array($snapshot->snapshot['order'] ?? null) ? $snapshot->snapshot['order'] : [];
            $snapId = $snapOrder['appointment_id'] ?? ($snapshot->snapshot['appointment']['id'] ?? null);
            if ($snapId !== null && $snapId !== '') {
                $candidateIds[] = (int) $snapId;
            }
        }
        foreach (array_values(array_unique($candidateIds)) as $candidateId) {
            $appointment = Appointment::query()->find($candidateId);
            if ($appointment === null) {
                continue;
            }
            if ((int) $appointment->customer_id === (int) $order->customer_id
                && (int) $appointment->institution_id === (int) $order->institution_id
                && in_array((string) $appointment->status, ['arrived', 'completed'], true)
                && $appointment->arrived_at !== null) {
                return (int) $appointment->id;
            }
        }

        return null;
    }

    /**
     * @return list<int>
     */
    private function suspectedReentries(Order $order, ?string $candidateOccurredOn, ?CarbonImmutable $rollbackAt, ?int $appointmentId = null): array
    {
        $query = Order::query()
            ->where('status', 'completed')
            ->where('record_status', 'active')
            ->whereKeyNot((int) $order->id)
            ->where('customer_id', (int) $order->customer_id)
            ->where('amount_krw', (int) $order->amount_krw);
        if ($appointmentId !== null) {
            $query->where('appointment_id', $appointmentId);
        } elseif ($candidateOccurredOn !== null) {
            $query->whereNull('appointment_id')->whereDate('occurred_on', $candidateOccurredOn);
        } else {
            return [];
        }
        if ($rollbackAt !== null) {
            $query->where('created_at', '>', $rollbackAt->format('Y-m-d H:i:s'));
        } else {
            $query->where('id', '>', (int) $order->id);
        }

        return $query->orderBy('id')->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
    }
}
