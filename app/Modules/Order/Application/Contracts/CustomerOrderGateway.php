<?php

namespace App\Modules\Order\Application\Contracts;

use App\Modules\Order\Application\Data\CustomerAppointmentData;
use Carbon\CarbonImmutable;

interface CustomerOrderGateway
{
    public function createInitialAppointment(CustomerAppointmentData $data): int;

    /** @return array{id: int, institution_id: int, scheduled_at: string|null, owner_id: int|null, status: string, arrived_at: string|null}|null */
    public function latestAppointmentForCustomer(int $customerId): ?array;

    /** @return array{id: int, institution_id: int, scheduled_at: string|null, owner_id: int|null, status: string, arrived_at: string|null, has_order: bool}|null */
    public function currentAppointmentForRegistration(int $customerId): ?array;

    /** @return array{id: int, institution_id: int, status: string, arrived_at: string, has_order: bool}|null */
    public function registrationVisit(int $customerId, int $appointmentId, int $institutionId): ?array;

    /** @return array{previous: array{id: int, institution_id: int, scheduled_at: string|null, owner_id: int|null, status: string, arrived_at: string|null}, current: array{id: int, institution_id: int, scheduled_at: string|null, owner_id: int|null, status: string, arrived_at: string|null}}|null */
    public function rescheduleAppointment(int $customerId, int $appointmentId, CarbonImmutable $scheduledAt): ?array;

    public function markAppointmentArrived(int $customerId, ?CarbonImmutable $arrivedAt = null): ?int;

    /** @return array{id: int, institution_id: int, scheduled_at: string|null, owner_id: int|null, status: string, arrived_at: string|null}|null */
    public function markAppointmentScheduled(int $customerId): ?array;

    public function completeAppointmentForCustomer(int $customerId, int $institutionId, ?int $appointmentId = null): ?int;

    /** @return array<int, int> */
    public function customerIdsForInstitution(int $institutionId): array;

    /** @return array<int, array<string, mixed>> */
    public function timelineForCustomer(int $customerId): array;

    public function hasAnyOrder(int $customerId): bool;

    public function transferFutureAppointments(int $customerId, int $ownerId, CarbonImmutable $from): int;

    /**
     * Valid completed orders for one appointment/visit, used to decide whether
     * customer/appointment completion effects still have an effective order.
     *
     * @return list<array{id: int, source_type: string, project_name: string, occurred_on: string|null, owner_id: int|null, appointment_id: int|null}>
     */
    public function validCompletedOrdersForAppointment(int $appointmentId, ?int $excludeOrderId = null): array;

    /**
     * Locked appointment facts used by completion/restoration validation.
     *
     * @return array{id: int, status: string, arrived_at: string|null, customer_id: int, institution_id: int}|null
     */
    public function lockedAppointmentForOrder(int $appointmentId): ?array;
}
