<?php

namespace App\Modules\Settlement\Application\Contracts;

/**
 * Read-only financial data for an order detail page.
 */
interface OrderFinancialReader
{
    /** @return array{commission_visible: bool, commission: array<string, mixed>|null, settlement: array<string, mixed>|null, correction: array<string, mixed>|null, corrections: array<int, array<string, mixed>>, late_locked: bool, late_cases: list<array<string, mixed>>} Order detail late_cases include posting_progress computed by SettlementLateProgressService. */
    public function forOrder(int $orderId, int $customerId, ?int $currentOrderAmountKrw = null): array;

    /**
     * @param  array<int, array{occurred_on: string|null, source_type: string}>  $orders  Completed orders keyed by ID.
     * @return array<int, array{date: string|null, state: 'confirmed'|'expected'|'unverified'}>
     */
    public function settlementDates(array $orders): array;

    /**
     * Read-only financial facts used by order lifecycle snapshots, previews,
     * destructive-action guards and the read-only recovery inspector.
     *
     * The caller is responsible for checking order visibility; this method
     * intentionally does not re-run the order-page visibility query so that
     * the console inspector can read historical facts under an explicit
     * system context.
     *
     * @return array{
     *   settlement_refs: list<array{settlement_id: int, item_id: int, status: string, period_start: string, period_end: string}>,
     *   settlement_adjustments: list<array{id: int, adjustment_key: string, target_settlement_id: int|null, eligible_period_start: string, commission_delta_krw: int}>,
     *   late_cases: list<array{id: int, status: string, revision: int, target_settlement_id: int|null, confirmed_consumption_krw: int, confirmed_commission_krw: int, posting_progress: array<string, mixed>|null}>,
     *   late_locked: bool,
     *   bd_locked: bool,
     *   bd_items: list<array{id: int, quarterly_commission_id: int, quarter_start: string, status: string, commission_krw: int, bd_user_id: int|null}>,
     *   bd_adjustments: list<array{id: int, quarterly_commission_id: int, source_order_id: int|null, amount_krw: int}>,
     *   direct_commission: array{active: list<array{id: int, owner_id: int, rate_bps: int, order_amount_krw: int, commission_amount_krw: int, completed_at: string, rule_snapshot: array<string, mixed>|null}>, voided: list<array{id: int, owner_id: int, rate_bps: int, order_amount_krw: int, commission_amount_krw: int, completed_at: string, rule_snapshot: array<string, mixed>|null, void_reason: string|null}>},
     *   order_commission: array{id: int, agent_id: int, rate_bps: int, amount_krw: int, rule_snapshot: array<string, mixed>|null, override_reason: string|null}|null
     * }
     */
    public function lifecycleLockFacts(int $orderId): array;
}
