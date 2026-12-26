<?php

namespace App\Modules\Settlement\Application\Data;

use Carbon\CarbonImmutable;

/**
 * Restores the agent promotion-fee snapshot for an order that was completed
 * earlier, rolled back or voided, and is now restored/reconfirmed.
 *
 * When the consumption date changed, the effective policy for the new date is
 * matched. When the date is unchanged, the verified original rate snapshot is
 * preserved even if the order amount was edited.
 */
final readonly class RestoreAgentOrderCommissionData
{
    /**
     * @param  array<string, mixed>|null  $ruleSnapshot
     */
    public function __construct(
        public int $orderId,
        public int $agentId,
        public int $institutionId,
        public int $orderAmountKrw,
        public CarbonImmutable $occurredOn,
        public bool $occurredOnChanged,
        public int $originalRateBps,
        public int $originalOrderAmountKrw,
        public int $originalCommissionAmountKrw,
        public ?array $ruleSnapshot,
        public ?string $overrideReason,
        public int $actorId,
        public ?string $ipAddress,
        public string $reason,
    ) {}
}
