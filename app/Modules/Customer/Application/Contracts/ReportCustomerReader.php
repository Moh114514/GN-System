<?php

namespace App\Modules\Customer\Application\Contracts;

use Carbon\CarbonImmutable;

interface ReportCustomerReader
{
    /** @param list<int>|null $ids @return list<int> */
    /**
     * @param  list<int>|null  $ids
     * @return list<int>
     */
    public function visibleCustomerIds(?array $ids = null): array;

    /**
     * @return array{
     *   total: int,
     *   items: array<int, array{id: int, code: string, name: string, status: string}>
     * }
     */
    public function globalSearch(string $query, int $limit): array;

    public function customerIdForPassport(string $passport): ?int;

    public function hasScopedCustomers(): bool;

    /**
     * @param  array<int, int>  $ids
     * @return array<int, string>
     */
    public function namesByIds(array $ids): array;

    /** @return array<int, int> */
    public function idsOrderedByName(): array;

    /** @return array<int, array{id: int, name: string}> */
    public function customerOptions(): array;

    /**
     * period_total counts customers created inside the range and drives the source mix;
     * total_customers and total_customer_source_counts count all customers created up
     * to the range end and stay display-only.
     *
     * @return array{
     *   period_total: int,
     *   active_customers: int,
     *   total_customers: int,
     *   customer_source_counts: array<string, int>,
     *   total_customer_source_counts: array<string, int>,
     *   source_distribution: array<int, array{source_type: string, source_id: int, key: string, value: int}>
     * }
     */
    public function dashboard(CarbonImmutable $from, CarbonImmutable $to): array;

    /**
     * @return array{
     *   total_customers: int,
     *   status_counts: array<string, int>,
     *   recent_customers: array<int, array{
     *     id: int,
     *     code: string,
     *     name: string,
     *     source_type: string,
     *     source_id: int,
     *     source_name: string,
     *     status_key: string,
     *     status_name: string,
     *     status_translation_key: string|null,
     *     owner_id: int,
     *     created_on: string
     *   }>
     * }
     */
    public function overview(CarbonImmutable $asOf): array;

    /**
     * @param  list<int>  $ownerIds
     * @return array{
     *   total_customers: int,
     *   new_customers: int,
     *   unassigned_customers: int,
     *   pending_transfer_requests: int,
     *   owner_exception_customers: int,
     *   owners: array<int, array{customers: int, new_customers: int, unset: int, booked: int, arrived: int, treatment_completed: int}>
     * }
     */
    public function teamOverview(array $ownerIds, CarbonImmutable $from, CarbonImmutable $to): array;

    /**
     * @param  list<int>  $agentIds
     * @return array<int, int> agent ID => total customer pool size
     */
    public function agentCustomerPortfolio(array $agentIds): array;
}
