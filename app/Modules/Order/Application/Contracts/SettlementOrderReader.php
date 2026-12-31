<?php

namespace App\Modules\Order\Application\Contracts;

use App\Modules\Order\Application\Data\SettlementOrderData;
use App\Modules\Order\Application\Data\SettlementPeriodOrderFactData;
use Carbon\CarbonImmutable;

interface SettlementOrderReader
{
    /** @return array<int, SettlementOrderData> */
    public function completedForAgent(int $agentId, CarbonImmutable $periodStart, CarbonImmutable $periodEnd): array;

    /**
     * @param  array<int, int>  $orderIds
     * @return array<int, int>
     */
    public function existingOrderIds(array $orderIds): array;

    /**
     * Read-only period facts including non-qualifying orders for anomaly
     * inspection. The caller is responsible for restricting visible agents;
     * pass null only for organization-wide callers.
     *
     * @param  list<int>|null  $restrictAgentIds
     * @return array<int, SettlementPeriodOrderFactData>
     */
    public function periodOrderFacts(CarbonImmutable $periodStart, CarbonImmutable $periodEnd, ?array $restrictAgentIds = null): array;

    /**
     * @param  list<int>  $orderIds
     * @param  list<int>|null  $restrictAgentIds
     * @return array<int, SettlementPeriodOrderFactData>
     */
    public function orderFactsByIds(array $orderIds, ?array $restrictAgentIds = null): array;
}
