<?php

namespace App\Modules\Order\Application\Data;

use Carbon\CarbonImmutable;

final readonly class SettlementPeriodOrderFactData
{
    public function __construct(
        public int $orderId,
        public int $customerId,
        public int $institutionId,
        public ?int $agentId,
        public string $sourceType,
        public string $projectName,
        public int $amountKrw,
        public ?CarbonImmutable $occurredOn,
        public ?CarbonImmutable $completedOn,
        public ?CarbonImmutable $registeredAt,
        public string $status,
        public string $recordStatus,
        public bool $settlementExcluded,
        public ?CarbonImmutable $deletedAt,
    ) {}

    public function qualifiesForAgentSettlement(): bool
    {
        return $this->sourceType === 'agent'
            && $this->agentId !== null
            && $this->agentId > 0
            && $this->status === 'completed'
            && $this->recordStatus === 'active'
            && ! $this->settlementExcluded
            && $this->deletedAt === null
            && $this->occurredOn !== null;
    }

    /** @return array<string, scalar|null> */
    public function toArray(): array
    {
        return [
            'order_id' => $this->orderId,
            'customer_id' => $this->customerId,
            'institution_id' => $this->institutionId,
            'agent_id' => $this->agentId,
            'source_type' => $this->sourceType,
            'project_name' => $this->projectName,
            'amount_krw' => $this->amountKrw,
            'occurred_on' => $this->occurredOn?->toDateString(),
            'completed_on' => $this->completedOn?->toDateString(),
            'registered_at' => $this->registeredAt?->toDateTimeString(),
            'status' => $this->status,
            'record_status' => $this->recordStatus,
            'settlement_excluded' => $this->settlementExcluded,
            'deleted_at' => $this->deletedAt?->toDateTimeString(),
        ];
    }
}
