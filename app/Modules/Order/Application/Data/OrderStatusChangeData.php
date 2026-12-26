<?php

namespace App\Modules\Order\Application\Data;

use Carbon\CarbonImmutable;

/**
 * Input for the unified unsettled-order status transition entry point.
 *
 * The transition service maps the target status to the existing lifecycle
 * action and validates the strict unsettled guard; the client only supplies
 * the target, reason and the completion/appointment facts collected by the
 * panel.
 */
final readonly class OrderStatusChangeData
{
    /**
     * @param  list<OrderEvidenceUploadData>  $evidence
     */
    public function __construct(
        public int $orderId,
        public string $targetStatus,
        public string $expectedVersion,
        public string $requestId,
        public ?string $reasonCode,
        public string $reason,
        public int $actorId,
        public ?string $ipAddress,
        public ?string $occurredOn = null,
        public array $evidence = [],
        public ?int $appointmentId = null,
        public ?CarbonImmutable $appointmentArrivedAt = null,
    ) {}
}
