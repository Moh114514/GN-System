<?php

namespace App\Modules\Order\Application\Services;

use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Order\Application\Contracts\SettlementOrderReader;
use App\Modules\Order\Application\Data\SettlementOrderData;
use App\Modules\Order\Application\Data\SettlementPeriodOrderFactData;
use App\Modules\Order\Infrastructure\Models\Order;
use Carbon\CarbonImmutable;

final class DatabaseSettlementOrderReader implements SettlementOrderReader
{
    public function __construct(private readonly AccessContextResolver $access) {}

    public function completedForAgent(int $agentId, CarbonImmutable $periodStart, CarbonImmutable $periodEnd): array
    {
        abort_unless($this->access->current()->canViewAgent($agentId), 404);

        return Order::query()
            ->where('agent_id', $agentId)
            ->where('status', 'completed')
            ->where('record_status', 'active')
            ->where('settlement_excluded', false)
            ->whereNotNull('occurred_on')
            ->whereBetween('occurred_on', [$periodStart, $periodEnd])
            ->orderBy('occurred_on')
            ->orderBy('id')
            ->get()
            ->map(fn (Order $order): SettlementOrderData => new SettlementOrderData(
                orderId: (int) $order->id,
                customerId: (int) $order->customer_id,
                institutionId: (int) $order->institution_id,
                agentId: (int) $order->agent_id,
                projectName: (string) $order->project_name,
                amountKrw: (int) $order->amount_krw,
                completedOn: CarbonImmutable::parse($order->occurred_on),
            ))
            ->all();
    }

    /** @param array<int, int> $orderIds @return array<int, int> */
    public function existingOrderIds(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $query = Order::query()
            ->whereIn('id', $orderIds)
            ->when(! $this->access->current()->isSuperAdmin(), fn ($query) => $query->whereIn('agent_id', $this->access->current()->agentIds));

        return $query->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    /** @param list<int>|null $restrictAgentIds @return array<int, SettlementPeriodOrderFactData> */
    public function periodOrderFacts(CarbonImmutable $periodStart, CarbonImmutable $periodEnd, ?array $restrictAgentIds = null): array
    {
        if ($restrictAgentIds === []) {
            return [];
        }

        return Order::query()
            ->withTrashed()
            ->where('source_type', 'agent')
            ->whereNotNull('agent_id')
            ->when($restrictAgentIds !== null, fn ($query) => $query->whereIn('agent_id', $restrictAgentIds))
            ->whereNotNull('occurred_on')
            ->whereBetween('occurred_on', [$periodStart, $periodEnd])
            ->orderBy('occurred_on')
            ->orderBy('id')
            ->get()
            ->map(fn (Order $order): SettlementPeriodOrderFactData => $this->fact($order))
            ->all();
    }

    /** @param list<int> $orderIds @param list<int>|null $restrictAgentIds @return array<int, SettlementPeriodOrderFactData> */
    public function orderFactsByIds(array $orderIds, ?array $restrictAgentIds = null): array
    {
        if ($orderIds === [] || $restrictAgentIds === []) {
            return [];
        }

        return Order::query()
            ->withTrashed()
            ->whereIn('id', $orderIds)
            ->where('source_type', 'agent')
            ->whereNotNull('agent_id')
            ->when($restrictAgentIds !== null, fn ($query) => $query->whereIn('agent_id', $restrictAgentIds))
            ->orderBy('id')
            ->get()
            ->mapWithKeys(function (Order $order): array {
                $fact = $this->fact($order);

                return [$fact->orderId => $fact];
            })
            ->all();
    }

    private function fact(Order $order): SettlementPeriodOrderFactData
    {
        return new SettlementPeriodOrderFactData(
            orderId: (int) $order->id,
            customerId: (int) $order->customer_id,
            institutionId: (int) $order->institution_id,
            agentId: $order->agent_id === null ? null : (int) $order->agent_id,
            sourceType: (string) $order->source_type,
            projectName: (string) $order->project_name,
            amountKrw: (int) $order->amount_krw,
            occurredOn: $order->occurred_on === null ? null : CarbonImmutable::parse($order->occurred_on),
            completedOn: $order->completed_on === null ? null : CarbonImmutable::parse($order->completed_on),
            registeredAt: $order->created_at === null ? null : CarbonImmutable::parse($order->created_at),
            status: (string) $order->status,
            recordStatus: (string) $order->record_status,
            settlementExcluded: (bool) $order->settlement_excluded,
            deletedAt: $order->deleted_at === null ? null : CarbonImmutable::parse($order->deleted_at),
        );
    }
}
