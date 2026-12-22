<?php

namespace App\Modules\Order\Application\Contracts;

use App\Modules\Order\Application\Data\OrderActionData;
use App\Modules\Order\Application\Data\OrderUpdateData;

interface OrderLifecycleGateway
{
    public function updatePending(OrderUpdateData $data, int $actorId, ?string $ipAddress): int;

    public function cancel(int $orderId, int $actorId, string $reason, ?string $ipAddress, ?string $expectedVersion = null, ?string $requestId = null, ?string $reasonCode = null): int;

    public function reopen(int $orderId, int $actorId, string $reason, ?string $ipAddress, ?string $expectedVersion = null, ?string $requestId = null, ?string $reasonCode = null): int;

    public function rollbackCompleted(int $orderId, int $actorId, string $reason, ?string $ipAddress, ?string $expectedVersion = null, ?string $requestId = null, ?string $reasonCode = null): int;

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

    public function completeExisting(OrderActionData $data): int;

    public function restoreCompletion(OrderActionData $data): int;

    public function voidCompleted(OrderActionData $data): int;

    public function deleteWithEffects(OrderActionData $data): int;
}
