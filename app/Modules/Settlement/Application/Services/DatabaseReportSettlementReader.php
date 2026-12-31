<?php

namespace App\Modules\Settlement\Application\Services;

use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Settlement\Application\Contracts\ReportSettlementReader;
use App\Modules\Settlement\Infrastructure\Models\DirectOrderCommission;
use App\Modules\Settlement\Infrastructure\Models\OrderCommission;
use App\Modules\Settlement\Infrastructure\Models\Settlement;
use App\Modules\Settlement\Infrastructure\Models\SettlementRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class DatabaseReportSettlementReader implements ReportSettlementReader
{
    public function __construct(private readonly AccessContextResolver $access) {}

    public function directCommissionDashboard(int $ownerId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $context = $this->access->current();
        if (! $context->allows('direct.commissions.view') || (! $context->isSuperAdmin() && ! $context->hasScope('direct.commissions.view', 'organization_read') && ($context->userId !== $ownerId || ! $context->hasScope('direct.commissions.view', 'own')))) {
            return ['commission_amount' => 0, 'order_count' => 0];
        }
        $commissions = DirectOrderCommission::query()
            ->where('owner_id', $ownerId)
            ->where('status', 'active')
            ->whereBetween('completed_at', [$from, $to]);

        return [
            'commission_amount' => (int) (clone $commissions)->sum('commission_amount_krw'),
            'order_count' => (int) (clone $commissions)->count(),
        ];
    }

    public function dashboard(array $orderMonths, CarbonImmutable $asOf): array
    {
        $orderIds = array_map('intval', array_keys($orderMonths));
        $commissions = $orderIds === []
            ? collect()
            : OrderCommission::query()->whereIn('order_id', $orderIds)->get();
        $context = $this->access->current();
        if (! $context->isSuperAdmin() && ! $context->hasScope('settlements.view', 'organization_read')) {
            $commissions = $commissions->whereIn('agent_id', ($context->hasScope('settlements.view', 'group') ? $context->agentIds : []))->values();
        }
        $monthly = [];
        foreach ($commissions as $commission) {
            $month = $orderMonths[(int) $commission->order_id] ?? null;
            if ($month !== null && $month !== '') {
                $monthly[$month] = ($monthly[$month] ?? 0) + (int) $commission->amount_krw;
            }
        }
        ksort($monthly);

        $settledCommissionIds = DB::table('settlement_items as item')
            ->join('settlements as settlement', 'settlement.id', '=', 'item.settlement_id')
            ->whereIn('settlement.status', ['settled', 'paid'])
            ->where(function ($query) use ($asOf): void {
                $query->where('settlement.confirmed_at', '<=', $asOf)
                    ->orWhere('settlement.settled_on', '<=', $asOf->toDateString());
            })
            ->when(! ($context->isSuperAdmin() || $context->hasScope('settlements.view', 'organization_read')), fn ($query) => $query->whereIn('settlement.agent_id', ($context->hasScope('settlements.view', 'group') ? $context->agentIds : [])))
            ->pluck('item.order_commission_id');

        return [
            'promotion_fee' => (int) $commissions->sum('amount_krw'),
            'pending_settlement' => (int) OrderCommission::query()
                ->where('created_at', '<=', $asOf)
                ->when(! ($context->isSuperAdmin() || $context->hasScope('settlements.view', 'organization_read')), fn ($query) => $query->whereIn('agent_id', ($context->hasScope('settlements.view', 'group') ? $context->agentIds : [])))
                ->whereNotIn('id', $settledCommissionIds)
                ->sum('amount_krw'),
            'agent_ranking' => $commissions->groupBy('agent_id')
                ->map(fn ($items, $agentId): array => [
                    'agent_id' => (int) $agentId,
                    'value' => (int) $items->sum('amount_krw'),
                ])->sortByDesc('value')->values()->take(10)->all(),
            'monthly_promotion' => collect($monthly)
                ->map(fn ($value, $key): array => ['key' => (string) $key, 'value' => (int) $value])
                ->values()->all(),
            'progress' => $this->progress($asOf),
        ];
    }

    /**
     * @return array{
     *   percentage: float,
     *   settled_amount: int,
     *   review_amount: int,
     *   pending_amount: int,
     *   expected_amount: int,
     *   positive_expected_amount: int,
     *   negative_carry_amount: int,
     *   period_start: string,
     *   period_end: string
     * }
     */
    private function progress(CarbonImmutable $asOf): array
    {
        $context = $this->access->current();
        $run = SettlementRun::query()
            ->whereDate('period_end', '<=', $asOf->toDateString())
            ->latest('period_end')
            ->first();
        if ($run === null) {
            return [
                'percentage' => 0.0,
                'settled_amount' => 0,
                'review_amount' => 0,
                'pending_amount' => 0,
                'expected_amount' => 0,
                'positive_expected_amount' => 0,
                'negative_carry_amount' => 0,
                'period_start' => $asOf->startOfMonth()->toDateString(),
                'period_end' => $asOf->endOfMonth()->toDateString(),
            ];
        }

        $settlements = Settlement::query()->where('settlement_run_id', $run->id)
            ->when(! ($context->isSuperAdmin() || $context->hasScope('settlements.view', 'organization_read')), fn ($query) => $query->whereIn('agent_id', ($context->hasScope('settlements.view', 'group') ? $context->agentIds : [])))
            ->get();
        $settledAmount = (int) $settlements
            ->whereIn('status', ['settled', 'paid'])
            ->sum('total_commission_krw');
        $positiveSettledAmount = (int) $settlements
            ->whereIn('status', ['settled', 'paid'])
            ->sum(fn ($s): int => max(0, (int) $s->total_commission_krw));
        $reviewAmount = (int) $settlements
            ->whereIn('status', ['pending_review', 'rejected'])
            ->sum('total_commission_krw');
        $pendingAmount = (int) $settlements
            ->where('status', 'approved')
            ->sum('total_commission_krw');
        $expectedAmount = (int) $settlements->sum('total_commission_krw');
        $positiveExpectedAmount = (int) $settlements->sum(fn ($s): int => max(0, (int) $s->total_commission_krw));
        $negativeCarryAmount = (int) $settlements->sum(fn ($s): int => min(0, (int) $s->total_commission_krw));
        $percentage = $positiveExpectedAmount <= 0
            ? 0.0
            : min(100.0, max(0.0, round($positiveSettledAmount / $positiveExpectedAmount * 100, 1)));

        return [
            'percentage' => $percentage,
            'settled_amount' => $settledAmount,
            'review_amount' => $reviewAmount,
            'pending_amount' => $pendingAmount,
            'expected_amount' => $expectedAmount,
            'positive_expected_amount' => $positiveExpectedAmount,
            'negative_carry_amount' => $negativeCarryAmount,
            'period_start' => $run->period_start->toDateString(),
            'period_end' => $run->period_end->toDateString(),
        ];
    }
}
