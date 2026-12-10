<?php

namespace App\Modules\Order\Application\Services;

use App\Modules\Order\Application\Contracts\BusinessGroupOrderHistoryReader;
use App\Modules\Order\Infrastructure\Models\Order;

final class DatabaseBusinessGroupOrderHistoryReader implements BusinessGroupOrderHistoryReader
{
    public function hasAttributedOrders(int $businessGroupId, string $from, string $until): bool
    {
        // Include retained snapshots from voided or deleted orders: they can still be audit evidence.
        return Order::withTrashed()
            ->whereBetween('occurred_on', [$from, $until])
            ->where('business_attribution_snapshot->business_group->business_group_id', (string) $businessGroupId)
            ->exists();
    }
}
