<?php

namespace App\Modules\Settlement\Application\Data;

use Carbon\CarbonImmutable;

final readonly class PaidOrderCorrectionData
{
    public function __construct(
        public int $orderId,
        public string $sourceType,
        public ?int $customerOwnerId,
        public int $agentId,
        public int $orderCommissionId,
        public int $originalSettlementId,
        public int $oldAmountKrw,
        public int $oldCommissionKrw,
        public int $oldRateBps,
        public CarbonImmutable $oldOccurredOn,
        public int $newAmountKrw,
        public int $newCommissionKrw,
        public int $newRateBps,
        public CarbonImmutable $newOccurredOn,
        public string $reason,
        public int $actorId,
        public string $correctionKey,
        public ?string $newRuleSource = null,
        public ?int $newRuleId = null,
        public ?string $newEffectiveMonth = null,
        public ?string $oldRuleSource = null,
        public ?int $oldRuleId = null,
        public ?string $oldEffectiveMonth = null,
    ) {}
}
