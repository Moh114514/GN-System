<?php

namespace App\Modules\Order\Application\Contracts;

use App\Modules\Report\Application\Data\InstitutionMonthlySalesAgentData;
use App\Modules\Report\Application\Data\InstitutionMonthlySalesAggregateData;
use App\Modules\Report\Application\Data\InstitutionMonthlySalesOrderData;
use App\Modules\Report\Application\Data\InstitutionMonthlySalesOrderPageData;
use App\Modules\Report\Application\Data\ReportOrderData;
use App\Modules\Report\Application\Data\ReportPageData;
use App\Modules\Report\Application\Data\ReportQueryData;
use Carbon\CarbonImmutable;

interface ReportOrderReader
{
    /** @param list<int>|null $ids @return list<int> */
    /**
     * @param  list<int>|null  $ids
     * @return list<int>
     */
    public function visibleOrderIds(?array $ids = null): array;

    public function paginate(ReportQueryData $query, int $perPage, int $page): ReportPageData;

    public function count(ReportQueryData $query): int;

    /** @return array<int, ReportOrderData> */
    public function rows(ReportQueryData $query): array;

    /** @return array<int, string> order id => YYYY-MM */
    public function completedOrderMonths(CarbonImmutable $from, CarbonImmutable $to): array;

    /**
     * @return array{
     *   completed_amount: int,
     *   direct_amount: int,
     *   agent_amount: int,
     *   completed_orders: int,
     *   completed_customers: int,
     *   repurchase_rate: float,
     *   interval_repeat_customers: int,
     *   monthly_consumption: array<int, array{key: string, value: int}>,
     *   monthly_orders: array<int, array{key: string, value: int}>,
     *   institution_revenue: array<int, array{institution_id: int, value: int}>,
     *   lifecycle: array{appointed_customers: int, repeat_customers: int}
     * }
     */
    public function dashboard(CarbonImmutable $from, CarbonImmutable $to): array;

    /**
     * Completed, active, non-deleted orders visible to the current user that have
     * no occurred_on business date.
     *
     * @return array{orders: int, amount_krw: int, order_ids: list<int>}
     */
    public function missingOccurredOnSummary(): array;

    /** @return list<array{agent_id: int, value: int}> */
    public function agentSalesRanking(CarbonImmutable $from, CarbonImmutable $to): array;

    /** @return list<array{institution_id: int, value: int}> */
    public function institutionRevenue(CarbonImmutable $from, CarbonImmutable $to): array;

    /**
     * @param  list<int>  $ownerIds
     * @return array{orders: int, amount_krw: int, owners: array<int, array{orders: int, amount_krw: int}>}
     */
    public function teamOverview(array $ownerIds, int $businessGroupId, CarbonImmutable $from, CarbonImmutable $to): array;

    /**
     * @param  list<int>  $agentIds
     * @return list<array{agent_id: int, code: string, name: string, orders: int, amount_krw: int, customers: int}>
     */
    public function teamAgentPerformance(array $agentIds, int $businessGroupId, CarbonImmutable $from, CarbonImmutable $to): array;

    /**
     * @param  list<int>  $ownerIds
     * @return array{orders: int, amount_krw: int, customers: int, owners: array<int, array{orders: int, amount_krw: int, customers: int}>}
     */
    public function directTeamOverview(array $ownerIds, CarbonImmutable $from, CarbonImmutable $to): array;

    /** @return list<InstitutionMonthlySalesAggregateData> */
    public function institutionMonthlySales(CarbonImmutable $from, CarbonImmutable $to, ?int $institutionId = null): array;

    /** @return list<InstitutionMonthlySalesAgentData> */
    public function institutionMonthlySalesAgents(CarbonImmutable $from, CarbonImmutable $to, int $institutionId): array;

    public function institutionMonthlySalesOrders(
        CarbonImmutable $from,
        CarbonImmutable $to,
        int $institutionId,
        ?int $agentId,
        string $sourceType,
        string $search,
        string $sort,
        string $direction,
        int $perPage,
        int $page,
    ): InstitutionMonthlySalesOrderPageData;

    /** @return list<InstitutionMonthlySalesOrderData> */
    public function institutionMonthlySalesExportOrders(
        CarbonImmutable $from,
        CarbonImmutable $to,
        ?int $institutionId = null,
    ): array;

    /** @return list<int> */
    public function visibleInstitutionIds(): array;
}
