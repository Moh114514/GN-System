<?php

namespace App\Modules\Report\Application\Data;

final readonly class ReportOrderData
{
    public function __construct(
        public int $id,
        public int $customerId,
        public ?int $agentId,
        public int $institutionId,
        public string $projectName,
        public ?string $translatorName,
        public int $amountKrw,
        /** Registered display value: local wall clock for datetime precision, date only for date precision. */
        public string $completedAt,
        public string $completionPrecision,
        public string $occurredOn = '',
        public string $createdAt = '',
        public string $sourceType = 'agent',
    ) {}
}
