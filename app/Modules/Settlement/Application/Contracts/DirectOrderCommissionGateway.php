<?php

namespace App\Modules\Settlement\Application\Contracts;

use App\Modules\Settlement\Application\Data\DirectOrderCommissionData;
use App\Modules\Settlement\Application\Data\RestoreDirectOrderCommissionData;
use Carbon\CarbonImmutable;

interface DirectOrderCommissionGateway
{
    public function recordForCompletedOrder(DirectOrderCommissionData $data): int;

    /**
     * Restore a new active commission row from the verified historical
     * snapshot of an order that was completed earlier. Voided rows remain.
     */
    public function restoreForCompletedOrder(RestoreDirectOrderCommissionData $data): int;

    public function voidForOrder(int $orderId, int $actorId, string $reason): void;

    /** @return list<array<string, mixed>> */
    public function recordsForViewer(?CarbonImmutable $from = null, ?CarbonImmutable $to = null, ?int $ownerId = null): array;
}
