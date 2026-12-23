<?php

namespace App\Modules\Order\Application\Services;

use App\Modules\Order\Infrastructure\Models\Appointment;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Order\Infrastructure\Models\OrderItem;
use App\Modules\Order\Infrastructure\Models\OrderLifecycleSnapshot;

/**
 * Builds, reads and compares immutable order lifecycle snapshots.
 *
 * A snapshot row is both an operation-ledger entry (request key, version,
 * payload hash, actor, reason) and, for rollback/void/delete actions, the
 * captured pre-state needed to restore an order completion later.
 */
final class OrderLifecycleSnapshotter
{
    /** Actions that capture a restorable completed-order snapshot. */
    public const SNAPSHOT_ACTIONS = ['rollback_completed', 'void_completed', 'delete_with_effects'];

    /**
     * Business fields compared between the post-rollback/post-void/post-delete
     * expected state and the current order row.
     *
     * @var list<string>
     */
    public const BUSINESS_FIELDS = [
        'occurred_on', 'amount_krw', 'project_name', 'treatment_project_id',
        'treatment_project_snapshot', 'translator_name', 'translator_language_id',
        'translator_language_snapshot', 'notes', 'owner_id', 'agent_id',
        'institution_id', 'appointment_id', 'business_attribution_snapshot', 'items',
    ];

    /** @var list<string> */
    public const FINANCIAL_FIELDS = ['occurred_on', 'amount_krw', 'items'];

    public function latestUnconsumedCompletedSnapshot(int $orderId): ?OrderLifecycleSnapshot
    {
        $consumed = OrderLifecycleSnapshot::query()
            ->where('order_id', $orderId)
            ->whereNotNull('restored_from_snapshot_id')
            ->pluck('restored_from_snapshot_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $candidates = OrderLifecycleSnapshot::query()
            ->where('order_id', $orderId)
            ->whereIn('action', self::SNAPSHOT_ACTIONS)
            ->whereNotNull('snapshot')
            ->orderByDesc('id')
            ->get();

        foreach ($candidates as $candidate) {
            if (in_array((int) $candidate->id, $consumed, true)) {
                continue;
            }
            if (($candidate->snapshot['original_status'] ?? null) !== 'completed') {
                continue;
            }

            return $candidate;
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function orderFacts(Order $order): array
    {
        return [
            'id' => (int) $order->id,
            'customer_id' => (int) $order->customer_id,
            'institution_id' => (int) $order->institution_id,
            'appointment_id' => $order->appointment_id === null ? null : (int) $order->appointment_id,
            'source_type' => (string) $order->source_type,
            'agent_id' => $order->agent_id === null ? null : (int) $order->agent_id,
            'project_name' => (string) $order->project_name,
            'amount_krw' => (int) $order->amount_krw,
            'status' => (string) $order->status,
            'record_status' => (string) $order->record_status,
            'occurred_on' => $order->occurred_on?->format('Y-m-d'),
            'completed_on' => $order->completed_on?->format('Y-m-d'),
            'completed_at' => $order->completed_at?->toIso8601String(),
            'completion_precision' => (string) $order->completion_precision,
            'owner_id' => $order->owner_id === null ? null : (int) $order->owner_id,
            'settlement_excluded' => (bool) $order->settlement_excluded,
            'source_return_file_id' => $order->source_return_file_id,
            'registration_key' => $order->registration_key,
            'registration_fingerprint' => $order->registration_fingerprint,
            'treatment_project_id' => $order->treatment_project_id === null ? null : (int) $order->treatment_project_id,
            'treatment_project_snapshot' => $order->treatment_project_snapshot,
            'translator_name' => $order->translator_name,
            'translator_language_id' => $order->translator_language_id === null ? null : (int) $order->translator_language_id,
            'translator_language_snapshot' => $order->translator_language_snapshot,
            'notes' => $order->notes,
            'business_attribution_snapshot' => is_array($order->business_attribution_snapshot)
                ? $order->business_attribution_snapshot
                : null,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function itemsFromOrder(Order $order): array
    {
        return $order->items()->orderBy('id')->get()
            ->map(fn (OrderItem $item): array => $this->itemRow($item))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function itemRow(OrderItem $item): array
    {
        return [
            'id' => (int) $item->id,
            'treatment_project_id' => $item->treatment_project_id === null ? null : (int) $item->treatment_project_id,
            'project_snapshot' => (string) $item->project_snapshot,
            'specification' => $item->specification,
            'quantity' => (string) $item->quantity,
            'unit_price_krw' => (int) $item->unit_price_krw,
            'amount_krw' => (int) $item->amount_krw,
            'notes' => $item->notes,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    public function itemsAmount(array $items): int
    {
        return (int) array_sum(array_map(static fn (array $item): int => (int) ($item['amount_krw'] ?? 0), $items));
    }

    /**
     * Canonical item rows used for equality checks (item IDs are not stable).
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    public function canonicalItems(array $items): array
    {
        return array_map(static fn (array $item): array => [
            'project_snapshot' => (string) ($item['project_snapshot'] ?? $item['project_name'] ?? ''),
            'treatment_project_id' => isset($item['treatment_project_id']) ? (int) $item['treatment_project_id'] : null,
            'specification' => $item['specification'] ?? null,
            'quantity' => (string) ($item['quantity'] ?? '1'),
            'unit_price_krw' => (int) ($item['unit_price_krw'] ?? $item['amount_krw'] ?? 0),
            'amount_krw' => (int) ($item['amount_krw'] ?? 0),
            'notes' => $item['notes'] ?? null,
        ], $items);
    }

    /**
     * Business state used for post_state and for diffing the current order.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public function businessState(Order $order, array $items, array $overrides = []): array
    {
        $state = [
            'occurred_on' => $order->occurred_on?->format('Y-m-d'),
            'amount_krw' => (int) $order->amount_krw,
            'project_name' => (string) $order->project_name,
            'treatment_project_id' => $order->treatment_project_id === null ? null : (int) $order->treatment_project_id,
            'treatment_project_snapshot' => $order->treatment_project_snapshot,
            'translator_name' => $order->translator_name,
            'translator_language_id' => $order->translator_language_id === null ? null : (int) $order->translator_language_id,
            'translator_language_snapshot' => $order->translator_language_snapshot,
            'notes' => $order->notes,
            'owner_id' => $order->owner_id === null ? null : (int) $order->owner_id,
            'agent_id' => $order->agent_id === null ? null : (int) $order->agent_id,
            'institution_id' => (int) $order->institution_id,
            'appointment_id' => $order->appointment_id === null ? null : (int) $order->appointment_id,
            'business_attribution_snapshot' => is_array($order->business_attribution_snapshot)
                ? $this->canonicalize($order->business_attribution_snapshot)
                : null,
            'items' => $this->canonicalItems($items),
            'status' => (string) $order->status,
        ];

        return array_replace($state, $overrides);
    }

    /**
     * @param  list<array<string, mixed>>  $currentItems
     * @return array<string, mixed>
     */
    public function diff(Order $order, array $currentItems, OrderLifecycleSnapshot $snapshot): array
    {
        $payload = is_array($snapshot->snapshot) ? $snapshot->snapshot : [];
        $post = is_array($payload['post_state'] ?? null) ? $payload['post_state'] : [];
        $original = is_array($payload['order'] ?? null) ? $payload['order'] : [];
        $current = $this->businessState($order, $currentItems);

        $changed = [];
        foreach (self::BUSINESS_FIELDS as $field) {
            $expected = $post[$field] ?? null;
            $actual = $current[$field] ?? null;
            if ($field === 'items') {
                $expected = $this->canonicalItems(is_array($expected) ? $expected : []);
                $actual = $this->canonicalItems(is_array($actual) ? $actual : []);
            } elseif ($field === 'business_attribution_snapshot') {
                $expected = is_array($expected) ? $this->canonicalize($expected) : null;
                $actual = is_array($actual) ? $this->canonicalize($actual) : null;
            } else {
                $expected = $this->comparable($field, $expected);
                $actual = $this->comparable($field, $actual);
            }
            if ($field === 'appointment_id'
                && $expected !== $actual
                && ! $this->appointmentChangeIsMaterial($order, $expected, $actual)) {
                // Historical visit repair: a missing/invalid snapshot visit or
                // a missing/invalid current link is relinked to a valid arrived
                // record without treating the link repair as a business edit.
                continue;
            }
            if ($expected !== $actual) {
                $changed[$field] = ['snapshot' => $expected, 'current' => $actual];
            }
        }

        $changedFields = array_keys($changed);

        return [
            'changed_fields' => $changedFields,
            'changed' => $changed,
            'financial_fields_changed' => array_values(array_intersect($changedFields, self::FINANCIAL_FIELDS)) !== [],
            'occurred_on' => ['original' => $original['occurred_on'] ?? null, 'current' => $current['occurred_on']],
            'amount_krw' => ['original' => (int) ($original['amount_krw'] ?? 0), 'current' => (int) $current['amount_krw']],
            'items_changed' => in_array('items', $changedFields, true),
            'owner_id' => ['original' => $original['owner_id'] ?? null, 'current' => $current['owner_id']],
            'agent_id' => ['original' => $original['agent_id'] ?? null, 'current' => $current['agent_id']],
            'appointment_id' => ['original' => $original['appointment_id'] ?? null, 'current' => $current['appointment_id']],
        ];
    }

    /**
     * Recursively sort associative arrays so JSONB key reordering does not look
     * like a business change.
     */
    public function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $key => $item) {
            $value[$key] = $this->canonicalize($item);
        }

        return $value;
    }

    private function comparable(string $field, mixed $value): mixed
    {
        if (in_array($field, [
            'amount_krw', 'treatment_project_id', 'translator_language_id', 'owner_id',
            'agent_id', 'institution_id', 'appointment_id',
        ], true)) {
            return $value === null ? null : (int) $value;
        }

        return $value;
    }

    /**
     * Only a move between two valid arrived records is a business change; a
     * repair from empty/invalid to valid (historical link completion) is not.
     */
    private function appointmentChangeIsMaterial(Order $order, mixed $expected, mixed $actual): bool
    {
        return $this->isValidAppointmentId($order, $expected)
            && $this->isValidAppointmentId($order, $actual);
    }

    private function isValidAppointmentId(Order $order, mixed $appointmentId): bool
    {
        if ($appointmentId === null || $appointmentId === '' || ! is_numeric($appointmentId)) {
            return false;
        }
        $appointment = Appointment::query()->find((int) $appointmentId);
        if ($appointment === null) {
            return false;
        }

        return (int) $appointment->customer_id === (int) $order->customer_id
            && (int) $appointment->institution_id === (int) $order->institution_id
            && in_array((string) $appointment->status, ['arrived', 'completed'], true)
            && $appointment->arrived_at !== null;
    }
}
