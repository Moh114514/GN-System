<?php

namespace App\Modules\Report\Application\Services;

use App\Modules\Agent\Application\Contracts\ReportAgentReader;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Data\AccessContext;
use App\Modules\Config\Application\Contracts\ReportConfigReader;
use App\Modules\Customer\Application\Contracts\ReportCustomerReader;
use App\Modules\Order\Application\Contracts\ReportOrderReader;
use App\Modules\Report\Application\Data\ReportOrderData;
use App\Modules\Report\Application\Data\ReportPageData;
use App\Modules\Report\Application\Data\ReportQueryData;
use Illuminate\Validation\ValidationException;

final readonly class ReportSearch
{
    public function __construct(
        private ReportOrderReader $orders,
        private ReportCustomerReader $customers,
        private ReportAgentReader $agents,
        private ReportConfigReader $config,
        private AccessContextResolver $access,
    ) {}

    /** @return array<string, array<int, array{id: int, name: string}>> */
    public function options(): array
    {
        app(AccessContextResolver::class)->current()->authorize('reports.query');
        $context = $this->access->current();
        $institutions = $this->config->activeInstitutions();
        $visibleIds = array_fill_keys($this->orders->visibleInstitutionIds(), true);
        $institutions = array_values(array_filter(
            $institutions,
            static fn (array $institution): bool => isset($visibleIds[(int) $institution['id']]),
        ));
        $agents = $this->agents->activeAgents();

        return [
            'customers' => $this->customers->customerOptions(),
            'agents' => $agents,
            'institutions' => $institutions,
        ];
    }

    public function defaultPerPage(): int
    {
        return $this->config->integerParameter('report_default_per_page', 50);
    }

    /**
     * @param  array<string, int|string|null>  $criteria
     * @return array{page: ReportPageData, rows: array<int, array<string, int|string|null>>}
     */
    public function paginate(array $criteria, int $perPage, int $page): array
    {
        app(AccessContextResolver::class)->current()->authorize('reports.query');
        $result = $this->orders->paginate($this->queryData($criteria), $perPage, $page);

        return ['page' => $result, 'rows' => $this->decorate($result->items)];
    }

    /** @return array{total: int, items: array<int, array<string, int|string|null>>} */
    public function globalSearch(string $query, int $limit): array
    {
        $this->access->current()->authorize('search.global.use');
        $result = $this->orders->paginate(
            new ReportQueryData(projectName: $query, dateField: 'occurred_on'),
            max(1, $limit),
            1,
        );

        return ['total' => $result->total, 'items' => $this->decorate($result->items)];
    }

    /** @param array<string, int|string|null> $criteria */
    public function count(array $criteria): int
    {
        app(AccessContextResolver::class)->current()->authorize('reports.query');

        return $this->orders->count($this->queryData($criteria));
    }

    /**
     * @param  array<string, int|string|null>  $criteria
     * @return array<int, array<string, int|string|null>>
     */
    public function rows(array $criteria): array
    {
        app(AccessContextResolver::class)->current()->authorize('reports.query');

        return $this->decorate($this->orders->rows($this->queryData($criteria)));
    }

    public function countFor(ReportQueryData $query): int
    {
        $this->access->current()->authorize('reports.query');

        return $this->orders->count($query);
    }

    /** @return array<int, array<string, int|string|null>> */
    public function rowsFor(ReportQueryData $query): array
    {
        $this->access->current()->authorize('reports.query');

        return $this->decorate($this->orders->rows($query));
    }

    /** @return array{date_field: string, date_contract_version: int, timezone: string} */
    public function contractFor(ReportQueryData $query): array
    {
        return [
            'date_field' => $query->dateField,
            'date_contract_version' => $query->legacyDateMode ? 1 : 2,
            'timezone' => 'Asia/Shanghai',
        ];
    }

    /** @param array<string, int|string|null> $criteria */
    public function queryData(array $criteria): ReportQueryData
    {
        app(AccessContextResolver::class)->current()->authorize('reports.query');
        $passport = trim((string) ($criteria['passport'] ?? ''));
        $customerId = $this->nullableInt($criteria['customer_id'] ?? null);
        if ($passport !== '') {
            $passportCustomerId = $this->customers->customerIdForPassport($passport);
            $customerId = $passportCustomerId === null
                ? 0
                : ($customerId === null || $customerId === $passportCustomerId ? $passportCustomerId : 0);
        }
        [$dateField, $legacyDateMode] = $this->resolveDateField($criteria);
        try {
            $dateFrom = ReportQueryData::normalizeDate($this->firstDateValue($criteria, 'date_from', 'completed_from'));
            $dateTo = ReportQueryData::normalizeDate($this->firstDateValue($criteria, 'date_to', 'completed_to'));
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages([
                'dateFrom' => __('search.errors.invalid_date'),
            ]);
        }
        $timeFrom = $this->nullableTime($criteria['time_from'] ?? null, 'timeFrom');
        $timeTo = $this->nullableTime($criteria['time_to'] ?? null, 'timeTo');
        $rawSortField = $criteria['sort_field'] ?? null;
        $sortField = is_string($rawSortField) && ReportQueryData::isValidSortField($rawSortField)
            ? $rawSortField
            : ($legacyDateMode ? 'completed_at' : 'occurred_on');
        $sortIds = match ($sortField) {
            'customer' => $this->customers->idsOrderedByName(),
            'agent' => $this->agents->idsOrderedByName(),
            'institution' => $this->config->institutionIdsOrderedByName(),
            default => [],
        };

        return new ReportQueryData(
            dateField: $dateField,
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            timeFrom: $timeFrom,
            timeTo: $timeTo,
            customerId: $customerId,
            agentId: $this->nullableInt($criteria['agent_id'] ?? null),
            institutionId: $this->nullableInt($criteria['institution_id'] ?? null),
            projectName: $this->nullableString($criteria['project_name'] ?? null),
            translatorName: $this->nullableString($criteria['translator_name'] ?? null),
            amountMin: $this->nullableInt($criteria['amount_min'] ?? null),
            amountMax: $this->nullableInt($criteria['amount_max'] ?? null),
            sortField: $sortField,
            sortDirection: ($criteria['sort_direction'] ?? null) === 'asc' ? 'asc' : 'desc',
            sortReferenceIds: $sortIds,
            legacyDateMode: $legacyDateMode,
        );
    }

    /**
     * @param  array<int, ReportOrderData>  $orders
     * @return array<int, array<string, int|string|null>>
     */
    private function decorate(array $orders): array
    {
        $customerNames = $this->customers->namesByIds(array_map(fn ($row): int => $row->customerId, $orders));
        $agentIds = array_values(array_unique(array_filter(
            array_map(fn ($row): ?int => $row->agentId, $orders),
            fn (?int $id): bool => $id !== null,
        )));
        $agentNames = $agentIds === [] ? [] : $this->agents->namesByIds($agentIds);
        $institutionNames = $this->config->institutionNamesByIds(array_map(fn ($row): int => $row->institutionId, $orders));
        $context = $this->access->current();

        return array_map(fn (ReportOrderData $order): array => [
            'id' => $order->id,
            'customer_id' => $order->customerId,
            'occurred_on' => $order->occurredOn,
            'created_at' => $order->createdAt,
            'completed_at' => $order->completedAt,
            'completion_precision' => $order->completionPrecision,
            'source_type' => $order->sourceType,
            'customer' => $customerNames[$order->customerId] ?? __('search.page.fallbacks.missing_customer'),
            'agent' => $this->agentLabel($order, $agentNames, $context),
            'project' => $order->projectName,
            'institution' => $institutionNames[$order->institutionId] ?? __('search.page.fallbacks.missing_institution'),
            'translator' => $order->translatorName,
            'amount_krw' => $order->amountKrw,
        ], $orders);
    }

    /** @param array<int, string> $agentNames */
    private function agentLabel(ReportOrderData $order, array $agentNames, AccessContext $context): string
    {
        if ($order->sourceType === 'direct') {
            return __('search.page.sources.direct');
        }
        if ($order->agentId !== null && isset($agentNames[$order->agentId])) {
            return $agentNames[$order->agentId];
        }
        if ($order->agentId !== null && ! $context->canAccess('offline.agents.view', agentId: $order->agentId)) {
            return __('search.page.fallbacks.restricted_agent');
        }

        return __('search.page.fallbacks.missing_agent');
    }

    /**
     * @param  array<string, int|string|null>  $criteria
     * @return array{0: string, 1: bool}
     */
    private function resolveDateField(array $criteria): array
    {
        $explicit = $criteria['date_field'] ?? null;
        if (is_string($explicit) && $explicit !== '') {
            if (! ReportQueryData::isValidDateField($explicit)) {
                throw ValidationException::withMessages([
                    'dateField' => __('search.errors.invalid_date_field'),
                ]);
            }

            return [$explicit, false];
        }
        $version = (int) ($criteria['_date_contract_version'] ?? 0);
        $hasLegacyDateKeys = array_key_exists('completed_from', $criteria) || array_key_exists('completed_to', $criteria);
        if ($version < 2 && $hasLegacyDateKeys) {
            return ['completed_at', true];
        }

        return ['occurred_on', false];
    }

    /**
     * @param  array<string, int|string|null>  $criteria
     */
    private function firstDateValue(array $criteria, string $newKey, string $legacyKey): ?string
    {
        foreach ([$newKey, $legacyKey] as $key) {
            $value = $criteria[$key] ?? null;
            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return null;
    }

    private function nullableTime(mixed $value, string $property): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        if (preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $value) !== 1) {
            throw ValidationException::withMessages([
                $property => __('search.errors.invalid_time'),
            ]);
        }

        return $value;
    }

    private function nullableInt(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }

    private function nullableString(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
