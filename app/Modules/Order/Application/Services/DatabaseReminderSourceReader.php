<?php

namespace App\Modules\Order\Application\Services;

use App\Modules\Order\Application\Contracts\ReminderSourceReader;
use App\Modules\Order\Application\Data\ReminderAppointmentData;
use App\Modules\Order\Application\Data\ReminderOrderSourceData;
use App\Modules\Order\Infrastructure\Models\Appointment;
use App\Modules\Order\Infrastructure\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

final class DatabaseReminderSourceReader implements ReminderSourceReader
{
    public function appointments(): array
    {
        return Appointment::query()
            ->whereNotNull('scheduled_at')
            ->orderBy('id')
            ->get()
            ->map(fn (Appointment $appointment): ReminderAppointmentData => new ReminderAppointmentData(
                id: (int) $appointment->id,
                customerId: (int) $appointment->customer_id,
                scheduledAt: CarbonImmutable::parse($appointment->scheduled_at),
                ownerId: $appointment->owner_id === null ? null : (int) $appointment->owner_id,
                status: (string) $appointment->status,
            ))
            ->all();
    }

    public function completedOrders(): array
    {
        $orders = Order::query()
            ->where('status', 'completed')
            ->where('record_status', 'active')
            ->where(fn ($query) => $query->whereNotNull('occurred_on')->orWhereNotNull('completed_on'))
            ->orderBy('id')
            ->get();

        /** @var list<array{order: Order, effective_on: string, visit_id: int|null}> $rows */
        $rows = [];
        $visitDates = [];
        foreach ($orders as $order) {
            $effectiveOn = $this->effectiveDate($order);
            if ($effectiveOn === null) {
                continue;
            }
            $visitId = $order->appointment_id === null ? null : (int) $order->appointment_id;
            $rows[] = ['order' => $order, 'effective_on' => $effectiveOn, 'visit_id' => $visitId];
            if ($visitId !== null) {
                $visitDates[$visitId][$effectiveOn] = true;
            }
        }

        $conflictingVisits = [];
        foreach ($visitDates as $visitId => $dates) {
            if (count($dates) > 1) {
                $conflictingVisits[(int) $visitId] = true;
            }
        }

        return array_map(function (array $row) use ($conflictingVisits): ReminderOrderSourceData {
            /** @var Order $order */
            $order = $row['order'];
            $visitId = $row['visit_id'] === null ? null : (int) $row['visit_id'];
            $occurredOn = $order->occurred_on?->toDateString();
            $completedOn = $order->completed_on?->toDateString();

            return new ReminderOrderSourceData(
                id: (int) $order->id,
                customerId: (int) $order->customer_id,
                projectName: (string) $order->project_name,
                completedOn: CarbonImmutable::parse((string) $row['effective_on']),
                ownerId: $order->owner_id === null ? null : (int) $order->owner_id,
                sourceType: (string) $order->source_type,
                visitId: $visitId,
                visitConflict: $visitId !== null && isset($conflictingVisits[$visitId]),
                legacyDateFallback: $occurredOn === null,
                dateMismatch: $occurredOn !== null && $completedOn !== null && $occurredOn !== $completedOn,
            );
        }, $rows);
    }

    public function visitHasDateConflict(int $appointmentId): bool
    {
        $dates = $this->validVisitOrders($appointmentId)
            ->map(fn (Order $order): ?string => $this->effectiveDate($order))
            ->filter(static fn (?string $date): bool => $date !== null)
            ->unique();

        return $dates->count() > 1;
    }

    public function validTreatmentOrderIdsForVisit(int $appointmentId): array
    {
        return $this->validVisitOrders($appointmentId)
            ->filter(static fn (Order $order): bool => (string) $order->source_type === 'direct')
            ->map(static fn (Order $order): int => (int) $order->id)
            ->values()
            ->all();
    }

    /**
     * @return Collection<int, Order>
     */
    private function validVisitOrders(int $appointmentId): Collection
    {
        return Order::query()
            ->where('appointment_id', $appointmentId)
            ->where('status', 'completed')
            ->where('record_status', 'active')
            ->where(fn ($query) => $query->whereNotNull('occurred_on')->orWhereNotNull('completed_on'))
            ->orderBy('id')
            ->get();
    }

    private function effectiveDate(Order $order): ?string
    {
        return ($order->occurred_on ?? $order->completed_on)?->toDateString();
    }
}
