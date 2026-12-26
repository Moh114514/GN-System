<?php

namespace App\Modules\Settlement\Application\Data;

use Carbon\CarbonImmutable;

/**
 * Restores the direct-customer commission for an order that was completed
 * earlier, rolled back or voided, and is now restored/reconfirmed.
 *
 * The original first-registration time, owner, rate and verified rule snapshot
 * are preserved; only the order amount may differ after an edited reconfirm.
 */
final readonly class RestoreDirectOrderCommissionData
{
    /**
     * @param  array<string, mixed>|null  $ruleSnapshot
     */
    public function __construct(
        public int $orderId,
        public int $ownerId,
        public int $orderAmountKrw,
        public CarbonImmutable $completedAt,
        public int $originalRateBps,
        public int $originalOrderAmountKrw,
        public int $originalCommissionAmountKrw,
        public ?array $ruleSnapshot,
        public int $actorId,
        public ?string $ipAddress,
        public string $reason,
        public ?int $restoredFromCommissionId = null,
    ) {}
}
