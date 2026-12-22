<?php

namespace App\Modules\Report\Application\Services;

use App\Infrastructure\Reporting\ReportDataVersion;
use App\Infrastructure\Time\BusinessClock;
use App\Modules\Agent\Application\Contracts\ReportAgentReader;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Config\Application\Contracts\ReportConfigReader;
use App\Modules\Customer\Application\Contracts\ReportCustomerReader;
use App\Modules\Order\Application\Contracts\ReportOrderReader;
use App\Modules\Reminder\Application\Contracts\ReportReminderReader;
use App\Modules\Report\Application\Data\DashboardRangeData;
use App\Modules\Report\Application\Data\DashboardSnapshotData;
use App\Modules\Settlement\Application\Contracts\ReportSettlementReader;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

final readonly class DashboardService
{
    public function __construct(
        private ReportOrderReader $orders,
        private ReportCustomerReader $customers,
        private ReportAgentReader $agents,
        private ReportConfigReader $config,
        private ReportSettlementReader $settlements,
        private ReportReminderReader $reminders,
        private AccessContextResolver $access,
        private BusinessClock $clock,
        private ReportDataVersion $dataVersion,
    ) {}

    public function refreshSeconds(): int
    {
        return $this->config->integerParameter('dashboard_refresh_seconds', 300);
    }

    public function snapshot(DashboardRangeData $range, bool $force = false): DashboardSnapshotData
    {
        app(AccessContextResolver::class)->current()->authorize('dashboard.view');
        $asOf = $this->clock->now();
        $version = $this->dataVersion->current();
        // Cached snapshots are language-neutral; localization is applied by the presenter
        // and export generators, so the locale is intentionally not part of the cache key.
        $key = 'report:dashboard:v14:'.$version.':'.hash('sha256', $range->from->toIso8601String().'|'.$range->to->toIso8601String().'|'.$asOf->toDateString().'|'.$this->access->current()->fingerprint);
        if ($force) {
            try {
                Cache::forget($key);
            } catch (Throwable $exception) {
                Log::warning('Dashboard cache invalidation failed; continuing with database aggregation.', [
                    'exception' => $exception->getMessage(),
                ]);
            }
        }
        try {
            $cached = Cache::get($key);
            if ($cached instanceof DashboardSnapshotData) {
                return $cached;
            }
        } catch (Throwable $exception) {
            Log::warning('Dashboard cache read failed; using database aggregation.', [
                'exception' => $exception->getMessage(),
            ]);
        }

        $snapshot = $this->aggregate($range, $version);
        try {
            Cache::put($key, $snapshot, now()->addSeconds(max(30, $this->refreshSeconds())));
        } catch (Throwable $exception) {
            Log::warning('Dashboard cache write failed; database aggregation remains valid.', [
                'exception' => $exception->getMessage(),
            ]);
        }

        return $snapshot;
    }

    private function aggregate(DashboardRangeData $range, int $dataVersion): DashboardSnapshotData
    {
        $context = $this->access->current();
        $agentFinance = $context->allows('settlements.view') && $context->allows('offline.orders.view') && $context->allows('offline.agents.view');
        $directOwnerId = $context->allows('direct.commissions.view') && ! $context->isSuperAdmin() && ! $context->hasScope('direct.commissions.view', 'organization_read') && $context->hasScope('direct.commissions.view', 'own') ? $context->userId : null;
        $onlineRevenue = $context->allows('direct.orders.view');
        $offlineRevenue = $context->allows('offline.orders.view');
        $current = $this->period($range->from, $range->to);
        $previous = $this->period($range->previousFrom, $range->previousTo);
        $agentRanking = $agentFinance ? $this->orders->agentSalesRanking($range->from, $range->to) : [];
        $agentNames = $agentFinance ? $this->agents->namesByIds(array_column($agentRanking, 'agent_id')) : [];
        $institutionRevenue = $context->allowsAny(['direct.orders.view', 'offline.orders.view']) ? $this->institutionRevenue($this->orders->institutionRevenue(
            $range->from,
            $range->to,
        )) : [];
        $monthlyOrders = [];
        foreach ($current['order']['monthly_orders'] as $monthlyOrder) {
            $monthlyOrders[(string) $monthlyOrder['key']] = (int) $monthlyOrder['value'];
        }
        $monthlyTrend = array_map(fn (array $row): array => [
            'key' => $row['key'],
            'value' => $row['value'],
            'orders' => $monthlyOrders[$row['key']] ?? 0,
        ], $current['order']['monthly_consumption']);

        $metrics = [
            'new_customers' => $this->metric($current['customer']['period_total'], $previous['customer']['period_total']),
            'completed_customers' => $this->metric($current['customer']['total_customers'], $previous['customer']['total_customers']),
            'completed_orders' => $this->metric($current['order']['completed_orders'], $previous['order']['completed_orders']),
            'completed_amount' => $this->metric($current['order']['completed_amount'], $previous['order']['completed_amount']),
            'revenue' => $this->metric($current['order']['completed_amount'], $previous['order']['completed_amount']),
            'active_customers' => $this->metric($current['customer']['active_customers'], $previous['customer']['active_customers']),
            'overdue_customers' => $this->metric($current['reminder']['overdue_customers'], $previous['reminder']['overdue_customers']),
        ];
        $charts = [
            'monthly_consumption' => $current['order']['monthly_consumption'],
            'repurchase_rate' => [['key' => '__dashboard_repurchase_rate__', 'value' => $current['order']['repurchase_rate']]],
            'followup_completion_rate' => [['key' => '__dashboard_followup_completion_rate__', 'value' => $current['reminder']['followup_completion_rate']]],
            'institution_revenue' => $institutionRevenue,
        ];
        $panels = [
            'monthly_revenue_orders' => $monthlyTrend,
        ];
        if ($onlineRevenue) {
            $metrics['online_revenue'] = $this->metric($current['order']['direct_amount'], $previous['order']['direct_amount']);
        }
        if ($offlineRevenue) {
            $metrics['offline_revenue'] = $this->metric($current['order']['agent_amount'], $previous['order']['agent_amount']);
        }
        $canViewOrganizationDashboard = $context->isSuperAdmin()
            || $context->hasScope('dashboard.organization.view', 'organization_read');
        if ($canViewOrganizationDashboard && $context->allowsAny(['direct.customers.view', 'offline.customers.view'])) {
            $sourceCounts = $current['customer']['customer_source_counts'];
            $sourceTotal = array_sum($sourceCounts);
            $sources = array_map(fn (string $sourceType, int $count): array => [
                'key' => $sourceType,
                'count' => $count,
                'percentage' => $sourceTotal === 0 ? 0.0 : round($count / $sourceTotal * 100, 1),
            ], array_keys($sourceCounts), array_values($sourceCounts));
            $panels['customer_channel_share'] = [
                'direct_count' => $sourceCounts['direct'] ?? 0,
                'agent_count' => $sourceCounts['agent'] ?? 0,
                'total' => $sourceTotal,
                'direct_percentage' => $sourceTotal === 0 ? 0.0 : round(($sourceCounts['direct'] ?? 0) / $sourceTotal * 100, 1),
                'agent_percentage' => $sourceTotal === 0 ? 0.0 : round(($sourceCounts['agent'] ?? 0) / $sourceTotal * 100, 1),
                'sources' => $sources,
            ];
        }
        if ($context->allows('direct.customers.view') && $context->allows('offline.customers.view')) {
            $totalSourceCounts = $current['customer']['total_customer_source_counts'];
            $panels['customer_count_breakdown'] = [
                'direct' => (int) ($totalSourceCounts['direct'] ?? 0),
                'agent' => (int) ($totalSourceCounts['agent'] ?? 0),
            ];
        }
        if ($agentFinance) {
            $metrics['pending_settlement'] = $this->metric($current['settlement']['pending_settlement'], $previous['settlement']['pending_settlement']);
            $charts += [
                'agent_sales_ranking' => array_map(fn (array $row): array => [
                    'id' => $row['agent_id'],
                    'key' => $agentNames[$row['agent_id']] ?? '__dashboard_missing_agent__',
                    'value' => $row['value'],
                ], $agentRanking),
                'monthly_promotion' => $current['settlement']['monthly_promotion'],
                'grade_distribution' => $this->agents->currentGradeDistribution(),
                'source_distribution' => array_map(fn (array $row): array => [
                    'key' => $agentNames[$row['source_id']] ?? '__dashboard_missing_agent__',
                    'value' => $row['value'],
                ], $current['customer']['source_distribution']),
            ];
            $panels += [
                'promotion_fee' => $current['settlement']['promotion_fee'],
                'settlement_progress' => $current['settlement']['progress'],
            ];
        }
        if ($directOwnerId !== null) {
            $currentCommission = $this->settlements->directCommissionDashboard($directOwnerId, $range->from, $range->to);
            $previousCommission = $this->settlements->directCommissionDashboard($directOwnerId, $range->previousFrom, $range->previousTo);
            $metrics['direct_commission'] = $this->metric($currentCommission['commission_amount'], $previousCommission['commission_amount']);
            $metrics['direct_commission_orders'] = $this->metric($currentCommission['order_count'], $previousCommission['order_count']);
        }

        if (! $context->allowsAny(['direct.customers.view', 'offline.customers.view'])) {
            foreach (['new_customers', 'completed_customers', 'active_customers'] as $key) {
                unset($metrics[$key]);
            }
        }
        if (! $context->allowsAny(['direct.orders.view', 'offline.orders.view'])) {
            foreach (['completed_orders', 'completed_amount', 'revenue'] as $key) {
                unset($metrics[$key]);
            }
            unset($charts['monthly_consumption'], $charts['repurchase_rate'], $panels['monthly_revenue_orders']);
        }
        if (! $context->allows('reminders.view')) {
            unset($metrics['overdue_customers'], $charts['followup_completion_rate']);
        }
        if (! $context->allowsAny(['direct.orders.view', 'offline.orders.view'])) {
            unset($charts['institution_revenue']);
        }
        $diagnostics = [];
        if ($context->allowsAny(['direct.orders.view', 'offline.orders.view'])) {
            $diagnostics['missing_occurred_on'] = $this->orders->missingOccurredOnSummary();
            $diagnostics['interval_repeat_customers'] = (int) ($current['order']['interval_repeat_customers'] ?? 0);
        }

        return new DashboardSnapshotData(
            range: $range,
            metrics: $metrics,
            charts: $charts,
            panels: $panels,
            visibility: [
                'agent_finance' => $agentFinance,
                'agent_operations' => $agentFinance,
                'institution_revenue' => $context->allowsAny(['direct.orders.view', 'offline.orders.view']),
                'direct_commission' => $directOwnerId !== null,
                'settlement_progress' => $agentFinance,
                'online_revenue' => $onlineRevenue,
                'offline_revenue' => $offlineRevenue,
                'customer_channel_share' => $canViewOrganizationDashboard,
            ],
            generatedAt: now('Asia/Shanghai')->toIso8601String(),
            diagnostics: $diagnostics,
            dataVersion: $dataVersion,
        );
    }

    /** @return array<string, array<string, mixed>> */
    private function period(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $context = $this->access->current();
        $orders = $context->allowsAny(['direct.orders.view', 'offline.orders.view']);
        $customers = $context->allowsAny(['direct.customers.view', 'offline.customers.view']);
        $finance = $context->allows('settlements.view') && $context->allows('offline.orders.view') && $context->allows('offline.agents.view');

        return [
            'customer' => $customers ? $this->customers->dashboard($from, $to) : ['period_total' => 0, 'active_customers' => 0, 'total_customers' => 0, 'customer_source_counts' => [], 'total_customer_source_counts' => [], 'source_distribution' => []],
            'order' => $orders ? $this->orders->dashboard($from, $to) : ['completed_orders' => 0, 'completed_amount' => 0, 'direct_amount' => 0, 'agent_amount' => 0, 'interval_repeat_customers' => 0, 'monthly_orders' => [], 'monthly_consumption' => [], 'repurchase_rate' => 0.0],
            'settlement' => $finance ? $this->settlements->dashboard($this->orders->completedOrderMonths($from, $to), $to) : [],
            'reminder' => $context->allows('reminders.view') ? $this->reminders->dashboard($from, $to) : ['overdue_customers' => 0, 'followup_completion_rate' => 0.0],
        ];
    }

    /** @return array{value: int|float, previous: int|float, change: float|null} */
    private function metric(int|float $value, int|float $previous): array
    {
        return [
            'value' => $value,
            'previous' => $previous,
            'change' => $previous == 0 ? null : round(($value - $previous) / abs($previous) * 100, 2),
        ];
    }

    /**
     * @param  list<array{institution_id: int, value: int}>  $aggregates
     * @return list<array{id: int, key: string, value: int}>
     */
    private function institutionRevenue(array $aggregates): array
    {
        $context = $this->access->current();
        $visibleIds = $context->isSuperAdmin() || $context->hasScope('dashboard.organization.view', 'organization_read')
            ? null
            : array_fill_keys($this->orders->visibleInstitutionIds(), true);
        $amounts = [];
        foreach ($aggregates as $aggregate) {
            $id = (int) $aggregate['institution_id'];
            if ($visibleIds !== null && ! isset($visibleIds[$id])) {
                continue;
            }
            $amounts[$id] = ($amounts[$id] ?? 0) + (int) $aggregate['value'];
        }

        $names = [];
        foreach ($this->config->activeInstitutions() as $institution) {
            $id = (int) $institution['id'];
            if ($visibleIds !== null && ! isset($visibleIds[$id])) {
                continue;
            }
            $names[$id] = (string) $institution['name'];
            $amounts[$id] ??= 0;
        }
        $missingIds = array_values(array_diff(array_keys($amounts), array_keys($names)));
        if ($missingIds !== []) {
            $names += $this->config->institutionNamesByIds($missingIds);
        }

        $rows = [];
        foreach ($amounts as $id => $value) {
            $rows[] = [
                'id' => (int) $id,
                'key' => $names[$id] ?? '__dashboard_missing_institution__',
                'value' => (int) $value,
            ];
        }
        usort($rows, static fn (array $left, array $right): int => [$right['value'], mb_strtolower($right['key']), $right['id']]
            <=> [$left['value'], mb_strtolower($left['key']), $left['id']]);

        return $rows;
    }
}
