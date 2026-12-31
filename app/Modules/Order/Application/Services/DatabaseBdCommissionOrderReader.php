<?php

namespace App\Modules\Order\Application\Services;

use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Order\Application\Contracts\BdCommissionOrderReader;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Settlement\Application\Data\BdCommissionOrderData;
use Carbon\CarbonImmutable;

final readonly class DatabaseBdCommissionOrderReader implements BdCommissionOrderReader
{
    public function __construct(private AccessContextResolver $access) {}

    public function completedBetween(CarbonImmutable $periodStart, CarbonImmutable $periodEnd): array
    {
        $context = $this->access->current();
        $context->authorize('bd_commissions.view');
        $organizationRead = $context->isSuperAdmin() || $context->hasScope('bd_commissions.view', 'organization_read');
        $groupIds = $context->hasScope('bd_commissions.view', 'group') ? $context->businessGroupIds : [];

        return Order::query()
            ->where('source_type', 'agent')
            ->where('status', 'completed')
            ->where('record_status', 'active')
            ->whereNotNull('occurred_on')
            ->whereBetween('occurred_on', [$periodStart->toDateString(), $periodEnd->toDateString()])
            ->when(! $organizationRead, function ($query) use ($groupIds): void {
                $query->where(function ($scope) use ($groupIds): void {
                    if ($groupIds === []) {
                        $scope->whereRaw('1 = 0');

                        return;
                    }
                    foreach ($groupIds as $groupId) {
                        $scope->orWhereJsonContains('business_attribution_snapshot->business_group->business_group_id', $groupId);
                    }
                });
            })
            ->orderBy('occurred_on')
            ->orderBy('id')
            ->get()
            ->map(fn (Order $order): BdCommissionOrderData => new BdCommissionOrderData(
                orderId: (int) $order->id,
                amountKrw: (int) $order->amount_krw,
                occurredOn: CarbonImmutable::parse($order->occurred_on),
                attributionSnapshot: is_array($order->business_attribution_snapshot)
                    ? $order->business_attribution_snapshot
                    : null,
            ))
            ->all();
    }
}
