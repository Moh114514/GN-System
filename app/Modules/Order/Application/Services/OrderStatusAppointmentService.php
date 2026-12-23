<?php

namespace App\Modules\Order\Application\Services;

use App\Infrastructure\Time\BusinessClock;
use App\Models\User;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Order\Infrastructure\Models\Appointment;
use App\Modules\Order\Infrastructure\Models\Order;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Visit/appointment linkage for unsettled-order status corrections.
 *
 * Historical orders may have been registered before the arrival rule existed:
 * their appointment_id can be empty, or point to a record that no longer
 * matches. This service lists candidate arrived records for the same customer
 * and institution, validates the effective visit, and links or backfills it
 * inside the caller's transaction without touching orders.updated_at (the
 * order version must only move through the lifecycle action's own update).
 *
 * Backfill requires an explicit real arrival time (never guessed from the
 * customer profile's latest arrived_at) and never overwrites an existing one.
 */
final readonly class OrderStatusAppointmentService
{
    private const SHANGHAI = 'Asia/Shanghai';

    public function __construct(
        private AuditRecorder $audit,
        private BusinessClock $clock,
    ) {}

    /**
     * Candidate arrived records for the order's customer + institution.
     *
     * When $occurredOn is given, only appointments whose arrival date in
     * Asia/Shanghai equals that business date are returned.
     *
     * @return list<array{
     *     id: int,
     *     customer_id: int,
     *     institution_id: int,
     *     status: string,
     *     arrived_at: string,
     *     arrived_on: string,
     *     scheduled_at: string|null,
     *     has_order: bool,
     *     linked_order_id: int|null,
     *     is_current: bool
     * }>
     */
    public function candidates(Order $order, ?string $occurredOn = null): array
    {
        $expectedDate = $this->normalizeOccurredOn($occurredOn);
        $appointments = Appointment::query()
            ->where('customer_id', (int) $order->customer_id)
            ->where('institution_id', (int) $order->institution_id)
            ->whereIn('status', ['arrived', 'completed'])
            ->whereNotNull('arrived_at')
            ->orderBy('arrived_at')
            ->orderBy('id')
            ->get();

        $candidates = [];
        foreach ($appointments as $appointment) {
            $arrivedOn = $this->arrivedOn($appointment->arrived_at);
            if ($expectedDate !== null && $arrivedOn !== $expectedDate) {
                continue;
            }
            $linkedOrderId = Order::query()
                ->where('appointment_id', (int) $appointment->id)
                ->where('id', '!=', (int) $order->id)
                ->orderBy('id')
                ->value('id');
            $candidates[] = [
                'id' => (int) $appointment->id,
                'customer_id' => (int) $appointment->customer_id,
                'institution_id' => (int) $appointment->institution_id,
                'status' => (string) $appointment->status,
                'arrived_at' => $appointment->arrived_at->toIso8601String(),
                'arrived_on' => $arrivedOn,
                'scheduled_at' => $appointment->scheduled_at?->toIso8601String(),
                'has_order' => $linkedOrderId !== null,
                'linked_order_id' => $linkedOrderId === null ? null : (int) $linkedOrderId,
                'is_current' => $order->appointment_id !== null && (int) $order->appointment_id === (int) $appointment->id,
            ];
        }

        return $candidates;
    }

    /**
     * Effective valid appointment for the order: explicit id when given,
     * otherwise the order's current appointment_id. Returns null when the
     * record is missing, belongs to another customer/institution, is not
     * arrived/completed, or has no real arrival time.
     *
     * @return array{id: int, customer_id: int, institution_id: int, status: string, arrived_at: string, arrived_on: string, scheduled_at: string|null}|null
     */
    public function validAppointmentForOrder(Order $order, ?int $appointmentId = null): ?array
    {
        $resolvedId = $appointmentId ?? ($order->appointment_id === null ? null : (int) $order->appointment_id);
        if ($resolvedId === null) {
            return null;
        }
        $appointment = Appointment::query()->find($resolvedId);
        if ($appointment === null) {
            return null;
        }

        return $this->validatedRecord($order, $appointment);
    }

    /**
     * Validate and (when needed) link the order to an appointment, or backfill
     * its real arrival time. Runs inside the caller's transaction; all writes
     * are nested under it so a later action failure rolls the link back too.
     *
     * Behavior:
     * - $appointmentId === null: keep the current link only when it is already
     *   valid; returns that id or null. Never writes.
     * - $appointmentId given: locks the appointment row, validates customer,
     *   institution and status, backfills arrived_at only when it is empty and
     *   $arrivedAt is supplied (real time, not after business now, and matching
     *   $occurredOn when given), then links orders.appointment_id without
     *   touching orders.updated_at. An existing arrived_at is never overwritten.
     * - Linking a previously missing/invalid visit, or backfilling, requires a
     *   non-empty reason and writes one order audit event.
     *
     * @return int|null the effective valid appointment id after the call
     */
    public function associate(
        Order $order,
        ?int $appointmentId,
        ?CarbonImmutable $arrivedAt,
        ?string $occurredOn,
        int $actorId,
        ?string $ipAddress,
        string $reason,
    ): ?int {
        $expectedDate = $this->normalizeOccurredOn($occurredOn);
        $reason = trim($reason);

        return DB::transaction(function () use ($order, $appointmentId, $arrivedAt, $expectedDate, $actorId, $ipAddress, $reason): ?int {
            $wasLinkedValid = $this->validAppointmentForOrder($order) !== null;
            $previousAppointmentId = $order->appointment_id === null ? null : (int) $order->appointment_id;

            $targetId = $appointmentId;
            $created = false;
            if ($targetId === null) {
                if ($arrivedAt !== null) {
                    // Backfill without an explicit selection: prefer the order's
                    // current arrived/completed visit (its arrival time may be
                    // empty), otherwise the only matching record that lacks a
                    // real time, otherwise create a real backfilled record.
                    $targetId = $this->missingArrivalTargetId($order, $previousAppointmentId);
                    if ($targetId === null) {
                        [$appointment, $targetId] = $this->createBackfilledAppointment(
                            $order,
                            $arrivedAt,
                            $expectedDate,
                            $actorId,
                            $reason,
                        );
                        $created = true;
                    }
                } elseif ($wasLinkedValid) {
                    // Keep and lock the existing valid link; no write.
                    Appointment::query()->lockForUpdate()->find($previousAppointmentId);

                    return $previousAppointmentId;
                } else {
                    return null;
                }
            }

            if (! $created) {
                $appointment = Appointment::query()->lockForUpdate()->find($targetId);
                if ($appointment === null
                    || (int) $appointment->customer_id !== (int) $order->customer_id
                    || (int) $appointment->institution_id !== (int) $order->institution_id
                    || ! in_array((string) $appointment->status, ['arrived', 'completed'], true)) {
                    throw new DomainException(__('orders.errors.appointment_not_found'));
                }
            }

            $previousArrivedAt = $created ? null : $appointment->arrived_at?->toIso8601String();
            $backfilled = false;
            $linking = $previousAppointmentId !== (int) $appointment->id || ! $wasLinkedValid;

            if (! $created && $appointment->arrived_at === null) {
                // Backfill: an explicit real arrival time is mandatory; the
                // customer profile's arrived_at is never used as a guess.
                if ($arrivedAt === null || $arrivedAt->gt($this->clock->now())) {
                    throw new DomainException(__('orders.errors.legacy_arrival_invalid'));
                }
                $shanghaiArrival = $arrivedAt->setTimezone(self::SHANGHAI);
                if ($expectedDate !== null && $shanghaiArrival->toDateString() !== $expectedDate) {
                    throw new DomainException(__('orders.errors.occurred_on_arrival_mismatch'));
                }
                if ($reason === '') {
                    throw new DomainException(__('orders.errors.legacy_arrival_invalid'));
                }
                $appointment->update(['arrived_at' => $shanghaiArrival]);
                $backfilled = true;
            } elseif (! $created && $arrivedAt !== null && $this->arrivedOn($arrivedAt) !== $this->arrivedOn($appointment->arrived_at)) {
                // An existing real arrival time is never overwritten; a supplied
                // time for a different day is a contradictory fact.
                throw new DomainException(__('orders.errors.legacy_arrival_locked'));
            }

            $effectiveArrivedOn = $this->arrivedOn($appointment->arrived_at);
            if ($expectedDate !== null && $effectiveArrivedOn !== $expectedDate && $linking) {
                throw new DomainException(__('orders.errors.occurred_on_arrival_mismatch'));
            }

            $linkChanged = $previousAppointmentId !== (int) $appointment->id;
            if ($linkChanged && $reason === '') {
                throw new DomainException(__('order_lifecycle.errors.reason_required'));
            }
            if ($backfilled || $linkChanged) {
                if ($created) {
                    $this->audit->record(
                        description: __('orders.audit.appointment_backfilled'),
                        properties: [
                            'appointment_id' => (int) $appointment->id,
                            'previous_appointment_id' => $previousAppointmentId,
                            'created' => true,
                            'before' => [
                                'appointment_id' => $previousAppointmentId,
                                'arrived_at' => null,
                            ],
                            'after' => [
                                'appointment_id' => (int) $appointment->id,
                                'arrived_at' => $appointment->arrived_at?->toIso8601String(),
                            ],
                            'arrived_at' => $appointment->arrived_at?->toIso8601String(),
                            'occurred_on' => $expectedDate,
                            'backfilled' => true,
                            'reason' => $reason,
                        ],
                        causerId: $actorId,
                        subject: $order,
                        logName: 'order',
                        event: 'appointment_backfilled',
                        ipAddress: $ipAddress,
                        messageKey: 'orders.audit.appointment_backfilled',
                    );
                } else {
                    $this->audit->record(
                        description: __('orders.audit.appointment_associated'),
                        properties: [
                            'appointment_id' => (int) $appointment->id,
                            'previous_appointment_id' => $previousAppointmentId,
                            'created' => false,
                            'before' => [
                                'appointment_id' => $previousAppointmentId,
                                'arrived_at' => $previousArrivedAt,
                            ],
                            'after' => [
                                'appointment_id' => (int) $appointment->id,
                                'arrived_at' => $appointment->arrived_at?->toIso8601String(),
                            ],
                            'arrived_at' => $appointment->arrived_at?->toIso8601String(),
                            'occurred_on' => $expectedDate,
                            'backfilled' => $backfilled,
                            'reason' => $reason,
                        ],
                        causerId: $actorId,
                        subject: $order,
                        logName: 'order',
                        event: 'appointment_associated',
                        ipAddress: $ipAddress,
                        messageKey: 'orders.audit.appointment_associated',
                    );
                }
            }
            if ($linkChanged) {
                // Link without touching orders.updated_at: the lifecycle action
                // keeps its optimistic version computed from the original row.
                DB::table('orders')->where('id', (int) $order->id)->update(['appointment_id' => (int) $appointment->id]);
                $order->setAttribute('appointment_id', (int) $appointment->id);
                $order->syncOriginalAttribute('appointment_id');
            }

            return (int) $appointment->id;
        });
    }

    private function missingArrivalTargetId(Order $order, ?int $currentAppointmentId): ?int
    {
        if ($currentAppointmentId !== null) {
            $current = Appointment::query()->find($currentAppointmentId);
            if ($current !== null
                && (int) $current->customer_id === (int) $order->customer_id
                && (int) $current->institution_id === (int) $order->institution_id
                && in_array((string) $current->status, ['arrived', 'completed'], true)) {
                return (int) $current->id;
            }
        }
        $missing = Appointment::query()
            ->where('customer_id', (int) $order->customer_id)
            ->where('institution_id', (int) $order->institution_id)
            ->whereIn('status', ['arrived', 'completed'])
            ->whereNull('arrived_at')
            ->orderBy('id')
            ->limit(2)
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
        if (count($missing) !== 1) {
            return null;
        }

        return $missing[0];
    }

    /**
     * Create a new arrived appointment carrying the explicitly supplied real
     * arrival time when the order has no usable arrival record at all.
     *
     * @return array{0: Appointment, 1: int}
     */
    private function createBackfilledAppointment(
        Order $order,
        CarbonImmutable $arrivedAt,
        ?string $expectedDate,
        int $actorId,
        string $reason,
    ): array {
        if ($arrivedAt->gt($this->clock->now())) {
            throw new DomainException(__('orders.errors.legacy_arrival_invalid'));
        }
        $shanghaiArrival = $arrivedAt->setTimezone(self::SHANGHAI);
        if ($expectedDate !== null && $shanghaiArrival->toDateString() !== $expectedDate) {
            throw new DomainException(__('orders.errors.occurred_on_arrival_mismatch'));
        }
        if ($reason === '') {
            throw new DomainException(__('orders.errors.legacy_arrival_invalid'));
        }
        $ownerId = $order->owner_id === null ? null : (int) $order->owner_id;
        if ($ownerId === null || ! User::query()->whereKey($ownerId)->exists()) {
            $ownerId = $actorId;
        }
        if ($ownerId < 1 || ! User::query()->whereKey($ownerId)->exists()) {
            throw new DomainException(__('orders.errors.legacy_arrival_invalid'));
        }
        $appointment = Appointment::query()->create([
            'customer_id' => (int) $order->customer_id,
            'institution_id' => (int) $order->institution_id,
            'scheduled_at' => $shanghaiArrival,
            'owner_id' => $ownerId,
            'status' => 'arrived',
            'arrived_at' => $shanghaiArrival,
            'notes' => $reason,
        ]);

        return [$appointment, (int) $appointment->id];
    }

    /**
     * @return array{id: int, customer_id: int, institution_id: int, status: string, arrived_at: string, arrived_on: string, scheduled_at: string|null}|null
     */
    private function validatedRecord(Order $order, Appointment $appointment): ?array
    {
        if ((int) $appointment->customer_id !== (int) $order->customer_id
            || (int) $appointment->institution_id !== (int) $order->institution_id
            || ! in_array((string) $appointment->status, ['arrived', 'completed'], true)
            || $appointment->arrived_at === null) {
            return null;
        }

        return [
            'id' => (int) $appointment->id,
            'customer_id' => (int) $appointment->customer_id,
            'institution_id' => (int) $appointment->institution_id,
            'status' => (string) $appointment->status,
            'arrived_at' => $appointment->arrived_at->toIso8601String(),
            'arrived_on' => $this->arrivedOn($appointment->arrived_at),
            'scheduled_at' => $appointment->scheduled_at?->toIso8601String(),
        ];
    }

    private function arrivedOn(\DateTimeInterface|string|null $arrivedAt): string
    {
        if ($arrivedAt === null || $arrivedAt === '') {
            return '';
        }
        $value = $arrivedAt instanceof \DateTimeInterface
            ? CarbonImmutable::instance($arrivedAt)
            : CarbonImmutable::parse($arrivedAt);

        return $value->setTimezone(self::SHANGHAI)->toDateString();
    }

    private function normalizeOccurredOn(?string $occurredOn): ?string
    {
        $trimmed = $occurredOn === null ? '' : trim($occurredOn);
        if ($trimmed === '') {
            return null;
        }
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $trimmed);
        } catch (Throwable) {
            $date = false;
        }
        if (! $date instanceof CarbonImmutable || $date->format('Y-m-d') !== $trimmed) {
            throw new DomainException(__('orders.errors.invalid_date'));
        }

        return $trimmed;
    }
}
