<?php

namespace App\Modules\Settlement\Application\Services;

use App\Infrastructure\Concurrency\SettlementPeriodLock;
use App\Modules\Agent\Application\Contracts\SettlementAgentGateway;
use App\Modules\Agent\Application\Data\SettlementAgentData;
use App\Modules\Order\Application\Contracts\SettlementOrderReader;
use App\Modules\Order\Application\Data\SettlementOrderData;
use App\Modules\Settlement\Application\Exceptions\StructuredSettlementFailure;
use App\Modules\Settlement\Infrastructure\Models\OrderCommission;
use App\Modules\Settlement\Infrastructure\Models\Settlement;
use App\Modules\Settlement\Infrastructure\Models\SettlementAdjustment;
use App\Modules\Settlement\Infrastructure\Models\SettlementLateCase;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

final readonly class SettlementCalculationService
{
    public function __construct(
        private SettlementOrderReader $orders,
        private SettlementAgentGateway $agents,
    ) {}

    /** @return array<int, int> */
    public function eligibleAgentIds(CarbonImmutable $periodStart, CarbonImmutable $periodEnd): array
    {
        $pendingLateAgentIds = SettlementLateCase::query()
            ->where('status', 'awaiting_target')
            ->whereDate('source_period_end', '<', $periodStart)
            ->pluck('agent_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
        $ids = array_values(array_unique([
            ...$this->agents->eligibleForPeriod($periodStart, $periodEnd),
            ...SettlementAdjustment::query()
                ->whereDate('eligible_period_start', '<=', $periodStart)
                ->where(function ($query) use ($periodStart, $periodEnd): void {
                    $periodSettlementIds = Settlement::query()->select('id')
                        ->whereDate('period_start', $periodStart)->whereDate('period_end', $periodEnd);
                    $query->where(function ($unclaimed): void {
                        $unclaimed->whereNull('target_settlement_id')->whereNull('reserved_target_settlement_id');
                    })->orWhereIn('target_settlement_id', $periodSettlementIds)
                        ->orWhere(function ($reserved) use ($periodSettlementIds): void {
                            $reserved->whereNull('target_settlement_id')
                                ->whereIn('reserved_target_settlement_id', $periodSettlementIds);
                        });
                })
                ->pluck('agent_id')->map(static fn ($id): int => (int) $id)->all(),
            ...$pendingLateAgentIds,
        ]));
        sort($ids);

        return $ids;
    }

    /**
     * Advisory lock keys protecting one settlement period for an agent.
     *
     * Every consumption month overlapped by the period is included, plus the
     * following month: a negative balance creates or updates a carry-forward
     * adjustment that belongs to the next period and is read there. Callers
     * must acquire these keys through SettlementPeriodLock::lockScopes() so
     * multi-month scopes are always sorted before taking row locks.
     *
     * @return list<string>
     */
    public function lockScopesForPeriod(int $agentId, CarbonImmutable $periodStart, CarbonImmutable $periodEnd): array
    {
        $cursor = $periodStart->setTimezone('Asia/Shanghai')->startOfMonth();
        $last = $periodEnd->setTimezone('Asia/Shanghai')->startOfMonth();
        $scopes = [];
        while ($cursor->lessThanOrEqualTo($last)) {
            $scopes[] = SettlementPeriodLock::agentMonth($agentId, $cursor->format('Y-m'));
            $cursor = $cursor->addMonthNoOverflow();
        }
        $scopes[] = SettlementPeriodLock::agentMonth($agentId, $last->addMonthNoOverflow()->format('Y-m'));

        return array_values(array_unique($scopes));
    }

    /**
     * Acquire the agent + settlement-period advisory locks in sorted order
     * inside the current transaction. Re-acquiring a key already held by the
     * same transaction is a no-op in PostgreSQL.
     *
     * @return list<string> the normalized lock keys acquired
     */
    public function lockPeriod(int $agentId, CarbonImmutable $periodStart, CarbonImmutable $periodEnd): array
    {
        return SettlementPeriodLock::lockScopes($this->lockScopesForPeriod($agentId, $periodStart, $periodEnd));
    }

    /**
     * Defensive re-check used after a row lock revealed a period different from
     * the non-locking pre-read that selected the initial lock keys. Missing
     * keys are acquired in sorted order; callers must have already locked the
     * superset discovered before taking row locks so this never runs in the
     * normal path.
     *
     * @param  list<string>  $locked
     * @return list<string>
     */
    public function ensurePeriodLocked(int $agentId, CarbonImmutable $periodStart, CarbonImmutable $periodEnd, array $locked): array
    {
        $missing = array_values(array_diff($this->lockScopesForPeriod($agentId, $periodStart, $periodEnd), $locked));
        if ($missing === []) {
            return $locked;
        }

        return SettlementPeriodLock::lockScopes([...$locked, ...$missing]);
    }

    /** @return array{agent: SettlementAgentData, orders: array<int, SettlementOrderData>, commissions: array<int, OrderCommission>, adjustments: Collection<int, SettlementAdjustment>, total_consumption_krw: int, total_commission_krw: int, item_count: int} */
    public function calculate(int $agentId, CarbonImmutable $periodStart, CarbonImmutable $periodEnd, bool $lockAdjustments = false): array
    {
        if ($lockAdjustments) {
            // Write-side calculations must at least hold the agent + period
            // mutex shared with order and import writers. Re-acquiring it here
            // is re-entrant when the caller already locked the period before
            // taking run/member/settlement row locks, and keeps the invariant
            // for any new write caller. Read-only previews never lock.
            $this->lockPeriod($agentId, $periodStart, $periodEnd);
        }
        $agent = $this->agents->forMonth($agentId, $periodEnd);
        $orders = $this->orders->completedForAgent($agentId, $periodStart, $periodEnd);
        $orderIds = array_map(static fn ($order): int => $order->orderId, $orders);
        $commissions = OrderCommission::query()
            ->whereIn('order_id', $orderIds)
            ->get()
            ->keyBy('order_id')
            ->all();
        foreach ($orders as $order) {
            if (! array_key_exists($order->orderId, $commissions)) {
                throw new StructuredSettlementFailure(
                    'settlements.failure_reasons.missing_commission_snapshot',
                    ['order_id' => $order->orderId],
                );
            }
        }

        $settlementId = Settlement::query()->where('agent_id', $agentId)
            ->whereDate('period_start', $periodStart)->whereDate('period_end', $periodEnd)->value('id');
        $adjustments = SettlementAdjustmentEligibility::claimable(
            SettlementAdjustment::query(),
            $agentId,
            $periodStart,
            $settlementId === null ? null : (int) $settlementId,
        )
            ->orderBy('id')
            ->when($lockAdjustments, fn ($query) => $query->lockForUpdate())
            ->get();

        return [
            'agent' => $agent,
            'orders' => $orders,
            'commissions' => $commissions,
            'adjustments' => $adjustments,
            'total_consumption_krw' => array_sum(array_map(static fn ($order): int => $order->amountKrw, $orders)) + (int) $adjustments->sum('consumption_delta_krw'),
            'total_commission_krw' => (int) array_sum(array_map(static fn (OrderCommission $commission): int => (int) $commission->amount_krw, $commissions)) + (int) $adjustments->sum('commission_delta_krw'),
            'item_count' => count($orders) + $adjustments->count(),
        ];
    }
}
