<?php

namespace App\Modules\Report\Application\Data;

use Carbon\CarbonImmutable;

final readonly class ReportQueryData
{
    /** @var list<string> */
    public const DATE_FIELDS = ['occurred_on', 'created_at', 'completed_at'];

    /** @var list<string> */
    public const SORT_FIELDS = ['occurred_on', 'created_at', 'completed_at', 'customer', 'agent', 'project', 'institution', 'amount'];

    public ?string $dateFrom;

    public ?string $dateTo;

    public function __construct(
        public string $dateField = 'occurred_on',
        ?string $dateFrom = null,
        ?string $dateTo = null,
        public ?string $timeFrom = null,
        public ?string $timeTo = null,
        public ?int $customerId = null,
        public ?int $agentId = null,
        public ?int $institutionId = null,
        public ?string $projectName = null,
        public ?string $translatorName = null,
        public ?int $amountMin = null,
        public ?int $amountMax = null,
        public string $sortField = 'occurred_on',
        public string $sortDirection = 'desc',
        /** @var array<int, int> */
        public array $sortReferenceIds = [],
        public bool $legacyDateMode = false,
    ) {
        $this->dateFrom = self::normalizeDate($dateFrom);
        $this->dateTo = self::normalizeDate($dateTo);
    }

    /** @return array<string, int|string|null> */
    public function toArray(): array
    {
        return [
            'date_field' => $this->dateField,
            'date_from' => $this->dateFrom,
            'date_to' => $this->dateTo,
            'time_from' => $this->timeFrom,
            'time_to' => $this->timeTo,
            'customer_id' => $this->customerId,
            'agent_id' => $this->agentId,
            'institution_id' => $this->institutionId,
            'project_name' => $this->projectName,
            'translator_name' => $this->translatorName,
            'amount_min' => $this->amountMin,
            'amount_max' => $this->amountMax,
            'sort_field' => $this->sortField,
            'sort_direction' => $this->sortDirection,
            '_date_contract_version' => 2,
            '_timezone' => 'Asia/Shanghai',
        ];
    }

    public static function isValidDateField(string $field): bool
    {
        return in_array($field, self::DATE_FIELDS, true);
    }

    public static function isValidSortField(string $field): bool
    {
        return in_array($field, self::SORT_FIELDS, true);
    }

    /**
     * Normalize an explicit date or ISO-8601 timestamp to a Shanghai calendar day.
     *
     * @throws \InvalidArgumentException
     */
    public static function normalizeDate(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value, 'Asia/Shanghai')->setTimezone('Asia/Shanghai')->toDateString();
        } catch (\Throwable $exception) {
            throw new \InvalidArgumentException('Invalid report date: '.$value, 0, $exception);
        }
    }
}
