<?php

namespace App\Modules\Order\Application\Services;

use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Settlement\Application\Contracts\OrderFinancialReader;
use DomainException;

/**
 * Unified financial guard for unsettled-order status transitions.
 *
 * Every lifecycle action that changes order status (cancel, reopen, first
 * completion, rollback, void, snapshot restore, direct completion) must pass
 * the same strict check: any settlement item, settlement adjustment, reviewed
 * or confirmed BD item, or effective BD adjustment locks the order. Draft
 * settlement items are included because they already reference the order's
 * commission.
 */
final readonly class OrderStatusGuard
{
    public function __construct(private OrderFinancialReader $financials) {}

    /**
     * @param  array<string, mixed>  $facts
     * @return list<array{code: string, message_key: string, parameters: array<string, int|string>}>
     */
    public static function blockersForFacts(array $facts): array
    {
        $blockers = [];
        $refs = is_array($facts['settlement_refs'] ?? null) ? $facts['settlement_refs'] : [];
        $adjustments = is_array($facts['settlement_adjustments'] ?? null) ? $facts['settlement_adjustments'] : [];
        if ($refs !== [] || $adjustments !== []) {
            $blockers[] = [
                'code' => 'order_in_settlement',
                'message_key' => 'settlements.errors.order_in_settlement',
                'parameters' => [],
            ];
        }
        if (($facts['late_locked'] ?? false) === true) {
            $blockers[] = [
                'code' => 'late_settlement_locked',
                'message_key' => 'settlements.late.errors.order_locked',
                'parameters' => [],
            ];
        }
        if (($facts['bd_locked'] ?? false) === true) {
            $blockers[] = [
                'code' => 'bd_locked',
                'message_key' => 'order_lifecycle.errors.bd_locked',
                'parameters' => [],
            ];
        }

        return $blockers;
    }

    /**
     * @return list<array{code: string, message_key: string, parameters: array<string, int|string>}>
     */
    public function blockers(Order $order): array
    {
        return self::blockersForFacts($this->facts($order));
    }

    /**
     * @return array<string, mixed>
     */
    public function facts(Order $order): array
    {
        return $this->financials->lifecycleLockFacts((int) $order->id);
    }

    public function assertUnsettled(Order $order): void
    {
        $blockers = $this->blockers($order);
        if ($blockers !== []) {
            throw new DomainException(__($blockers[0]['message_key'], $blockers[0]['parameters']));
        }
    }
}
