<?php

namespace App\Modules\Settlement\Application\Contracts;

/**
 * Read-only financial data for an order detail page.
 */
interface OrderFinancialReader
{
    /** @return array{commission_visible: bool, commission: array<string, mixed>|null, settlement: array<string, mixed>|null, correction: array<string, mixed>|null, corrections: array<int, array<string, mixed>>} */
    public function forOrder(int $orderId, int $customerId, ?int $currentOrderAmountKrw = null): array;

    /**
     * @param  array<int, array{occurred_on: string|null, source_type: string}>  $orders  Completed orders keyed by ID.
     * @return array<int, array{date: string|null, state: 'confirmed'|'expected'|'unverified'}>
     */
    public function settlementDates(array $orders): array;
}
