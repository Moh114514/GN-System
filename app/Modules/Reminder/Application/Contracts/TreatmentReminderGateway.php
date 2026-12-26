<?php

namespace App\Modules\Reminder\Application\Contracts;

use App\Modules\Reminder\Application\Data\CompletedTreatmentData;
use App\Modules\Reminder\Application\Data\CustomerTreatmentCompletedData;

interface TreatmentReminderGateway
{
    public function schedule(CompletedTreatmentData $data): void;

    public function scheduleForCustomer(CustomerTreatmentCompletedData $data): void;

    /**
     * Cancel unfinished post-treatment reminders for a rolled-back/voided/deleted
     * order. When the caller also supplies the visit and customer identity, visit-keyed
     * reminders are matched as well, covering reminders linked to another order of the
     * same visit. Existing signatures with three arguments remain supported.
     */
    public function cancelForOrder(int $orderId, int $actorId, string $reason, ?int $visitId = null, ?int $customerId = null): void;

    public function transferForCustomer(int $customerId, int $ownerId, int $actorId): int;

    public function cancelPendingBirthdayReminders(int $customerId, int $actorId): int;
}
