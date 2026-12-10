<?php

namespace App\Modules\Order\Application\Contracts;

interface BusinessGroupOrderHistoryReader
{
    public function hasAttributedOrders(int $businessGroupId, string $from, string $until): bool;
}
