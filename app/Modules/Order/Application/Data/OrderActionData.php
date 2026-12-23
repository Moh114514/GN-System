<?php

namespace App\Modules\Order\Application\Data;

use Carbon\CarbonImmutable;

/**
 * Input for one-shot order lifecycle actions.
 *
 * The actor, version and request key are always resolved or validated on the
 * server; the client only supplies the business payload and the expected
 * version it rendered.
 *
 * appointmentId / appointmentArrivedAt let a historical order (missing or
 * invalid visit link) associate an existing arrived record or backfill its real
 * arrival time in the same transaction; they are part of the idempotency hash.
 */
final readonly class OrderActionData
{
    /**
     * @param  list<OrderEvidenceUploadData>  $evidence
     */
    public function __construct(
        public int $orderId,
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
