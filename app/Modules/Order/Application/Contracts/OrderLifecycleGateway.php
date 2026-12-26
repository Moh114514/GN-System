<?php

namespace App\Modules\Order\Application\Contracts;

use App\Modules\Order\Application\Data\OrderActionData;
use App\Modules\Order\Application\Data\OrderUpdateData;
use Carbon\CarbonImmutable;

interface OrderLifecycleGateway
{
    public function updatePending(OrderUpdateData $data, int $actorId, ?string $ipAddress): int;

    public function cancel(int $orderId, int $actorId, string $reason, ?string $ipAddress, ?string $expectedVersion = null, ?string $requestId = null, ?string $reasonCode = null): int;

    public function reopen(int $orderId, int $actorId, string $reason, ?string $ipAddress, ?string $expectedVersion = null, ?string $requestId = null, ?string $reasonCode = null): int;

    /**
     * Roll one completed order back to pending with a restorable completion
     * snapshot. $appointmentId / $appointmentArrivedAt let a legacy order
     * (missing or invalid visit link) associate an existing arrived record or
     * backfill its real arrival time inside the same transaction, before the
     * snapshot is captured. The order version still advances from its original
     * updated_at, never from the association itself.
     */
    public function rollbackCompleted(int $orderId, int $actorId, string $reason, ?string $ipAddress, ?string $expectedVersion = null, ?string $requestId = null, ?string $reasonCode = null, ?int $appointmentId = null, ?CarbonImmutable $appointmentArrivedAt = null): int;

    public function softDelete(int $orderId, int $actorId, string $reason, ?string $ipAddress, ?string $expectedVersion = null, ?string $requestId = null, ?string $reasonCode = null): int;

    public function restore(int $orderId, int $actorId, ?string $ipAddress, ?string $expectedVersion = null, ?string $requestId = null): int;

    /**
     * Read-only preview of one lifecycle action for the current access context.
     *
     * @return array{
     *     action: string,
     *     order_id: int,
     *     allowed: bool,
     *     reason_code: string|null,
     *     blockers: list<array{code: string, message_key: string, parameters: array<string, int|string>}>,
     *     summary: array<string, mixed>,
     *     snapshot: array{available: bool, operation_id: string|null, original_status: string|null, captured_at: string|null, diff: array<string, mixed>}
     * }
     */
    public function previewAction(int $orderId, string $action): array;

    /**
     * Read-only preview for every lifecycle action in one pass (used by detail()).
     *
     * @return array<string, array{allowed: bool, reason_code: string|null, blockers: list<array{code: string, message_key: string, parameters: array<string, int|string>}>, summary: array<string, mixed>}>
     */
    public function describeActions(int $orderId): array;

    /**
     * Complete a pending or active-cancelled order. With an unconsumed
     * completion snapshot it reconfirms (preserving the original first
     * registration time and original rate); without one it is a first
     * completion, unless the completion history classifier reports a legacy
     * rollback (legacy_completion_manual_review blocks both preview and write).
     * A cancelled source additionally requires the reopen permission.
     */
    public function completeExisting(OrderActionData $data): int;

    /**
     * Restore an unconsumed completion snapshot on a pending or active-cancelled
     * order (reopen permission required when the source is cancelled), or
     * restore the original completion of a trashed cancelled order
     * (restore + reopen + restore_completion). Historical visit repair may
     * associate a valid appointment first without bumping the order version.
     */
    public function restoreCompletion(OrderActionData $data): int;

    /**
     * Roll back completion and cancel in one action; only a restorable completed
     * order (valid arrived visit, first registration time, consistent items and
     * commission snapshot, no unsettled financial references) may be voided.
     */
    public function voidCompleted(OrderActionData $data): int;

    public function deleteWithEffects(OrderActionData $data): int;
}
