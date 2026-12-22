<?php

namespace App\Modules\Order\Application\Contracts;

use App\Modules\Order\Application\Data\ReminderAppointmentData;
use App\Modules\Order\Application\Data\ReminderOrderSourceData;

interface ReminderSourceReader
{
    /** @return array<int, ReminderAppointmentData> */
    public function appointments(): array;

    /**
     * Valid completed orders (status=completed, record_status=active, not soft-deleted).
     * `completedOn` is the effective consumption date: occurred_on, with completed_on as legacy fallback.
     *
     * @return array<int, ReminderOrderSourceData>
     */
    public function completedOrders(): array;

    /**
     * Whether one appointment has multiple valid completed orders whose effective
     * consumption dates disagree. Conflicting visits must not have reminders auto-managed.
     */
    public function visitHasDateConflict(int $appointmentId): bool;

    /**
     * Earliest-first valid direct completed order IDs bound to one appointment.
     *
     * @return list<int>
     */
    public function validTreatmentOrderIdsForVisit(int $appointmentId): array;
}
