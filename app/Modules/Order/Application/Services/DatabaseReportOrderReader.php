<?php

namespace App\Modules\Order\Application\Services;

use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Customer\Application\Contracts\ReportCustomerReader;
use App\Modules\Order\Application\Contracts\ReportOrderReader;
use App\Modules\Order\Infrastructure\Models\Appointment;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Report\Application\Data\InstitutionMonthlySalesAgentData;
use App\Modules\Report\Application\Data\InstitutionMonthlySalesAggregateData;
use App\Modules\Report\Application\Data\InstitutionMonthlySalesOrderData;
use App\Modules\Report\Application\Data\InstitutionMonthlySalesOrderItemData;
use App\Modules\Report\Application\Data\InstitutionMonthlySalesOrderPageData;
use App\Modules\Report\Application\Data\ReportOrderData;
use App\Modules\Report\Application\Data\ReportPageData;
use App\Modules\Report\Application\Data\ReportQueryData;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class DatabaseReportOrderReader implements ReportOrderReader
{
    /**
     * @param  list<int>|null  $ids
     * @return list<int>
     */
    public function visibleOrderIds(?array $ids = null): array
    {
        $query = Order::query()->when($ids !== null, fn ($q) => $q->whereKey($ids));
        app(OrderAccessScope::class)->apply($query);

        return $query->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    public function __construct(
        private readonly AccessContextResolver $access,
        private readonly ReportCustomerReader $customers,
    ) {}

    public function paginate(ReportQueryData $query, int $perPage, int $page): ReportPageData
    {
        $started = hrtime(true);
        $paginator = $this->query($query)->paginate($perPage, ['*'], 'page', max(1, $page));
        $items = $paginator->getCollection()
            ->map(fn (Order $order): ReportOrderData => $this->data($order))
            ->all();

        return new ReportPageData(
            items: $items,
            total: $paginator->total(),
            perPage: $paginator->perPage(),
            currentPage: $paginator->currentPage(),
            lastPage: $paginator->lastPage(),
            queryMilliseconds: round((hrtime(true) - $started) / 1_000_000, 2),
        );
    }

    public function count(ReportQueryData $query): int
    {
        return $this->query($query)->count();
    }

    public function rows(ReportQueryData $query): array
    {
        return $this->query($query)->get()
            ->map(fn (Order $order): ReportOrderData => $this->data($order))
            ->all();
    }

    public function completedOrderMonths(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $query = Order::query()
            ->where('status', 'completed')
            ->where('record_status', 'active')
            ->whereNotNull('occurred_on')
            ->where('occurred_on', '>=', $from->toDateString())
            ->where('occurred_on', '<=', $to->toDateString());
        $this->applyScope($query);

        return $query
            ->orderBy('id')
            ->get(['id', 'occurred_on'])
            ->mapWithKeys(fn (Order $order): array => [
                (int) $order->id => $order->occurred_on?->format('Y-m') ?? '',
            ])->all();
    }

    public function dashboard(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();
        $base = Order::query()
            ->where('status', 'completed')
            ->where('record_status', 'active')
            ->whereNotNull('occurred_on')
            ->where('occurred_on', '>=', $fromDate)
            ->where('occurred_on', '<=', $toDate);
        $this->applyScope($base);
        $channelAmounts = (clone $base)
            ->select('source_type')
            ->selectRaw('SUM(amount_krw)::bigint AS amount')
            ->groupBy('source_type')
            ->pluck('amount', 'source_type');
        $amount = (int) $channelAmounts->sum();
        $customerCounts = (clone $base)
            ->select('customer_id', DB::raw('COUNT(*)::int AS order_count'))
            ->groupBy('customer_id')
            ->pluck('order_count');
        $purchasers = $customerCounts->count();
        $repeaters = $customerCounts->filter(fn ($count): bool => (int) $count >= 2)->count();
        $monthly = (clone $base)
            ->selectRaw("TO_CHAR(occurred_on, 'YYYY-MM') AS key")
            ->selectRaw('SUM(amount_krw)::bigint AS value')
            ->groupByRaw("TO_CHAR(occurred_on, 'YYYY-MM')")
            ->orderByRaw("TO_CHAR(occurred_on, 'YYYY-MM')")
            ->get()
            ->map(fn (Order $row): array => [
                'key' => (string) $row->getAttribute('key'),
                'value' => (int) $row->getAttribute('value'),
            ])->all();
        $monthlyOrders = (clone $base)
            ->selectRaw("TO_CHAR(occurred_on, 'YYYY-MM') AS key")
            ->selectRaw('COUNT(*)::int AS value')
            ->groupByRaw("TO_CHAR(occurred_on, 'YYYY-MM')")
            ->orderByRaw("TO_CHAR(occurred_on, 'YYYY-MM')")
            ->get()
            ->map(fn (Order $row): array => [
                'key' => (string) $row->getAttribute('key'),
                'value' => (int) $row->getAttribute('value'),
            ])->all();
        $lifecycle = $this->lifecycle($from, $to);

        return [
            'completed_amount' => $amount,
            'direct_amount' => (int) ($channelAmounts['direct'] ?? 0),
            'agent_amount' => (int) ($channelAmounts['agent'] ?? 0),
            'completed_orders' => (clone $base)->count(),
            'completed_customers' => $purchasers,
            'repurchase_rate' => $purchasers === 0 ? 0.0 : round($repeaters / $purchasers * 100, 2),
            'interval_repeat_customers' => $lifecycle['interval_repeat_customers'],
            'monthly_consumption' => $monthly,
            'monthly_orders' => $monthlyOrders,
            'institution_revenue' => $this->institutionRevenue($from, $to),
            'lifecycle' => [
                'appointed_customers' => $lifecycle['appointed_customers'],
                'repeat_customers' => $lifecycle['repeat_customers'],
            ],
        ];
    }

    /**
     * @return array{orders: int, amount_krw: int, order_ids: list<int>}
     */
    public function missingOccurredOnSummary(): array
    {
        $query = Order::query()
            ->where('status', 'completed')
            ->where('record_status', 'active')
            ->whereNull('occurred_on');
        $this->applyScope($query);

        $orders = $query->orderBy('id')->get(['id', 'amount_krw']);

        return [
            'orders' => $orders->count(),
            'amount_krw' => (int) $orders->sum('amount_krw'),
            'order_ids' => $orders->map(fn (Order $order): int => (int) $order->id)->values()->all(),
        ];
    }

    public function agentSalesRanking(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $query = Order::query()
            ->where('source_type', 'agent')
            ->where('status', 'completed')
            ->where('record_status', 'active')
            ->whereNotNull('occurred_on')
            ->where('occurred_on', '>=', $from->toDateString())
            ->where('occurred_on', '<=', $to->toDateString())
            ->whereNotNull('agent_id');
        $this->applyScope($query);

        return $query->select('agent_id')
            ->selectRaw('SUM(amount_krw)::bigint AS value')
            ->groupBy('agent_id')
            ->orderByDesc('value')
            ->limit(10)
            ->get()
            ->map(static fn (Order $row): array => [
                'agent_id' => (int) $row->agent_id,
                'value' => (int) $row->getAttribute('value'),
            ])->values()->all();
    }

    /** @return list<array{institution_id: int, value: int}> */
    public function institutionRevenue(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->institutionSalesQuery($from, $to)
            ->select('institution_id')
            ->selectRaw('SUM(amount_krw)::bigint AS value')
            ->groupBy('institution_id')
            ->orderByDesc('value')
            ->get()
            ->map(static fn (Order $row): array => [
                'institution_id' => (int) $row->institution_id,
                'value' => (int) $row->getAttribute('value'),
            ])->values()->all();
    }

    public function teamOverview(array $ownerIds, int $businessGroupId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $context = $this->access->current();
        abort_unless(
            $context->allows('offline.team.view') && ($context->isSuperAdmin() || $context->hasScope('offline.team.view', 'organization_read') || in_array($businessGroupId, $context->businessGroupIds, true)),
            403,
        );
        $ownerIds = array_values(array_unique(array_filter(array_map('intval', $ownerIds), fn (int $id): bool => $id > 0)));

        $base = Order::query()
            ->where('status', 'completed')
            ->where('record_status', 'active')
            ->whereNotNull('occurred_on')
            ->whereBetween('occurred_on', [$from->toDateString(), $to->toDateString()])
            ->whereJsonContains('business_attribution_snapshot->business_group->business_group_id', $businessGroupId);
        $ownerRows = $ownerIds === []
            ? collect()
            : (clone $base)->whereIn('owner_id', $ownerIds)
                ->selectRaw('owner_id::int as owner_id, COUNT(*)::int as orders, SUM(amount_krw)::bigint as amount_krw')
                ->groupBy('owner_id')
                ->get();
        $owners = [];
        foreach ($ownerIds as $ownerId) {
            $owners[$ownerId] = ['orders' => 0, 'amount_krw' => 0];
        }
        foreach ($ownerRows as $row) {
            $ownerId = (int) $row->owner_id;
            if (isset($owners[$ownerId])) {
                $owners[$ownerId] = [
                    'orders' => (int) $row->getAttribute('orders'),
                    'amount_krw' => (int) $row->amount_krw,
                ];
            }
        }

        return [
            'orders' => (clone $base)->count(),
            'amount_krw' => (int) (clone $base)->sum('amount_krw'),
            'owners' => $owners,
        ];
    }

    /**
     * @param  list<int>  $agentIds
     * @return list<array{agent_id: int, code: string, name: string, orders: int, amount_krw: int, customers: int}>
     */
    public function teamAgentPerformance(array $agentIds, int $businessGroupId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $context = $this->access->current();
        abort_unless(
            $context->allows('offline.team.view') && ($context->isSuperAdmin() || $context->hasScope('offline.team.view', 'organization_read') || in_array($businessGroupId, $context->businessGroupIds, true)),
            403,
        );
        $agentIds = array_values(array_unique(array_filter(array_map('intval', $agentIds), static fn (int $id): bool => $id > 0)));

        $query = Order::query()
            ->where('source_type', 'agent')
            ->where('status', 'completed')
            ->where('record_status', 'active')
            ->whereNotNull('occurred_on')
            ->whereNotNull('agent_id')
            ->whereBetween('occurred_on', [$from->toDateString(), $to->toDateString()])
            ->whereJsonContains('business_attribution_snapshot->business_group->business_group_id', $businessGroupId);
        // Group authorization is checked above and the historical attribution snapshot
        // is the source of truth for this period. Current agent assignments must not
        // erase sales by agents who have since moved to another group.
        $rows = $query->selectRaw("agent_id::int as agent_id, MAX(business_attribution_snapshot->'agent'->>'code') as agent_code, MAX(business_attribution_snapshot->'agent'->>'name') as agent_name, COUNT(*)::int as orders, SUM(amount_krw)::bigint as amount_krw, COUNT(DISTINCT customer_id)::int as customers")
            ->groupBy('agent_id')->get()->keyBy(fn (Order $row): int => (int) $row->getAttribute('agent_id'));
        $performance = [];
        $allAgentIds = array_values(array_unique([
            ...$agentIds,
            ...$rows->keys()->map(static fn (mixed $id): int => (int) $id)->all(),
        ]));
        foreach ($allAgentIds as $agentId) {
            $row = $rows->get($agentId);
            $performance[] = [
                'agent_id' => $agentId,
                'code' => (string) ($row?->getAttribute('agent_code') ?? ''),
                'name' => (string) ($row?->getAttribute('agent_name') ?? ''),
                'orders' => (int) ($row?->getAttribute('orders') ?? 0),
                'amount_krw' => (int) ($row?->getAttribute('amount_krw') ?? 0),
                'customers' => (int) ($row?->getAttribute('customers') ?? 0),
            ];
        }
        usort($performance, static fn (array $left, array $right): int => $right['amount_krw'] <=> $left['amount_krw'] ?: $left['agent_id'] <=> $right['agent_id']);

        return $performance;
    }

    public function directTeamOverview(array $ownerIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $context = $this->access->current();
        $context->authorize('direct.team.view');
        $ownerIds = array_values(array_unique(array_filter(array_map('intval', $ownerIds), fn (int $id): bool => $id > 0)));
        if (! $context->isSuperAdmin() && ! $context->hasScope('direct.team.view', 'organization_read')) {
            $ownerIds = $context->userId === null ? [] : array_values(array_intersect($ownerIds, [$context->userId]));
        }

        $base = Order::query()
            ->where('source_type', 'direct')
            ->where('status', 'completed')
            ->where('record_status', 'active')
            ->whereNotNull('occurred_on')
            ->whereNotNull('owner_id')
            ->whereBetween('occurred_on', [$from->toDateString(), $to->toDateString()]);
        $this->applyScope($base);
        if ($ownerIds === []) {
            $base->whereRaw('1 = 0');
        } else {
            $base->whereIn('owner_id', $ownerIds);
        }

        $ownerRows = (clone $base)
            ->selectRaw('owner_id::int as owner_id, COUNT(*)::int as orders, SUM(amount_krw)::bigint as amount_krw, COUNT(DISTINCT customer_id)::int as customers')
            ->groupBy('owner_id')
            ->get();
        $owners = [];
        foreach ($ownerIds as $ownerId) {
            $owners[$ownerId] = ['orders' => 0, 'amount_krw' => 0, 'customers' => 0];
        }
        foreach ($ownerRows as $row) {
            $ownerId = (int) $row->owner_id;
            if (isset($owners[$ownerId])) {
                $owners[$ownerId] = [
                    'orders' => (int) $row->getAttribute('orders'),
                    'amount_krw' => (int) $row->amount_krw,
                    'customers' => (int) $row->getAttribute('customers'),
                ];
            }
        }

        return [
            'orders' => (int) (clone $base)->count(),
            'amount_krw' => (int) (clone $base)->sum('amount_krw'),
            'customers' => (int) (clone $base)->distinct('customer_id')->count('customer_id'),
            'owners' => $owners,
        ];
    }

    /** @return list<InstitutionMonthlySalesAggregateData> */
    public function institutionMonthlySales(CarbonImmutable $from, CarbonImmutable $to, ?int $institutionId = null): array
    {
        $query = $this->institutionSalesQuery($from, $to);
        if ($institutionId !== null) {
            $query->where('institution_id', $institutionId);
        }

        return $query
            ->select('institution_id')
            ->selectRaw('COUNT(DISTINCT customer_id)::int AS customer_count')
            ->selectRaw('COUNT(*)::int AS order_count')
            ->selectRaw('COALESCE(SUM(amount_krw), 0)::bigint AS amount_krw')
            ->groupBy('institution_id')
            ->get()
            ->map(static fn (Order $row): InstitutionMonthlySalesAggregateData => new InstitutionMonthlySalesAggregateData(
                institutionId: (int) $row->institution_id,
                customerCount: (int) $row->getAttribute('customer_count'),
                orderCount: (int) $row->getAttribute('order_count'),
                amountKrw: (int) $row->getAttribute('amount_krw'),
            ))
            ->values()
            ->all();
    }

    /** @return list<InstitutionMonthlySalesAgentData> */
    public function institutionMonthlySalesAgents(CarbonImmutable $from, CarbonImmutable $to, int $institutionId): array
    {
        return $this->institutionSalesQuery($from, $to, $institutionId)
            ->where('source_type', 'agent')
            ->select('agent_id')
            ->selectRaw('COUNT(DISTINCT customer_id)::int AS customer_count')
            ->selectRaw('COUNT(*)::int AS order_count')
            ->selectRaw('COALESCE(SUM(amount_krw), 0)::bigint AS amount_krw')
            ->groupBy('agent_id')
            ->get()
            ->map(static fn (Order $row): InstitutionMonthlySalesAgentData => new InstitutionMonthlySalesAgentData(
                agentId: $row->agent_id === null ? null : (int) $row->agent_id,
                customerCount: (int) $row->getAttribute('customer_count'),
                orderCount: (int) $row->getAttribute('order_count'),
                amountKrw: (int) $row->getAttribute('amount_krw'),
            ))
            ->values()
            ->all();
    }

    public function institutionMonthlySalesOrders(
        CarbonImmutable $from,
        CarbonImmutable $to,
        int $institutionId,
        ?int $agentId,
        string $sourceType,
        string $search,
        string $sort,
        string $direction,
        int $perPage,
        int $page,
    ): InstitutionMonthlySalesOrderPageData {
        $query = $this->institutionSalesQuery($from, $to, $institutionId);
        if ($agentId !== null) {
            $query->where('agent_id', $agentId);
        }
        if ($sourceType !== '') {
            if (! in_array($sourceType, ['direct', 'agent'], true)) {
                throw new \DomainException(__('institution_sales.errors.invalid_source_type'));
            }
            $query->where('source_type', $sourceType);
        }
        $search = trim($search);
        if ($search !== '') {
            $query->where(function ($project) use ($search): void {
                $project->where('project_name', 'ilike', '%'.$search.'%')
                    ->orWhere('treatment_project_snapshot', 'ilike', '%'.$search.'%')
                    ->orWhereHas('items', function ($items) use ($search): void {
                        $items->where('project_snapshot', 'ilike', '%'.$search.'%');
                    });
            });
        }

        $sortColumns = [
            'occurred_on' => 'occurred_on',
            'amount' => 'amount_krw',
            'project' => 'project_name',
        ];
        $sort = array_key_exists($sort, $sortColumns) ? $sort : 'occurred_on';
        $direction = $direction === 'asc' ? 'asc' : 'desc';
        $totalAmountKrw = (int) (clone $query)->sum('amount_krw');
        $paginator = $query
            ->orderBy($sortColumns[$sort], $direction)
            ->orderBy('id', $direction)
            ->paginate(max(1, $perPage), ['id', 'occurred_on', 'customer_id', 'agent_id', 'source_type', 'project_name', 'treatment_project_snapshot', 'amount_krw'], 'page', max(1, $page));

        return new InstitutionMonthlySalesOrderPageData(
            items: $paginator->getCollection()
                ->map(static fn (Order $order): InstitutionMonthlySalesOrderData => new InstitutionMonthlySalesOrderData(
                    id: (int) $order->id,
                    institutionId: (int) $order->institution_id,
                    occurredOn: $order->occurred_on?->toDateString() ?? '',
                    customerId: (int) $order->customer_id,
                    agentId: $order->agent_id === null ? null : (int) $order->agent_id,
                    sourceType: (string) $order->source_type,
                    projectName: (string) ($order->treatment_project_snapshot ?: $order->project_name),
                    amountKrw: (int) $order->amount_krw,
                ))
                ->values()
                ->all(),
            total: $paginator->total(),
            perPage: $paginator->perPage(),
            currentPage: $paginator->currentPage(),
            lastPage: $paginator->lastPage(),
            totalAmountKrw: $totalAmountKrw,
        );
    }

    /** @return list<InstitutionMonthlySalesOrderData> */
    public function institutionMonthlySalesExportOrders(
        CarbonImmutable $from,
        CarbonImmutable $to,
        ?int $institutionId = null,
    ): array {
        $query = $this->institutionSalesQuery($from, $to, $institutionId)
            ->with(['items' => static fn ($items) => $items
                ->select(['id', 'order_id', 'project_snapshot', 'quantity', 'amount_krw', 'notes'])
                ->orderBy('id')])
            ->orderBy('institution_id')
            ->orderBy('occurred_on')
            ->orderBy('id');

        return $query->get([
            'id',
            'institution_id',
            'occurred_on',
            'customer_id',
            'agent_id',
            'source_type',
            'project_name',
            'treatment_project_snapshot',
            'amount_krw',
        ])->map(static fn (Order $order): InstitutionMonthlySalesOrderData => new InstitutionMonthlySalesOrderData(
            id: (int) $order->id,
            institutionId: (int) $order->institution_id,
            occurredOn: $order->occurred_on?->toDateString() ?? '',
            customerId: (int) $order->customer_id,
            agentId: $order->agent_id === null ? null : (int) $order->agent_id,
            sourceType: (string) $order->source_type,
            projectName: (string) ($order->treatment_project_snapshot ?: $order->project_name),
            amountKrw: (int) $order->amount_krw,
            items: $order->items->map(static fn ($item): InstitutionMonthlySalesOrderItemData => new InstitutionMonthlySalesOrderItemData(
                projectName: (string) $item->project_snapshot,
                quantity: (string) $item->quantity,
                amountKrw: (int) $item->amount_krw,
                notes: $item->notes === null ? null : (string) $item->notes,
            ))->values()->all(),
        ))->values()->all();
    }

    /** @return list<int> */
    public function visibleInstitutionIds(): array
    {
        $query = Order::query()
            ->where('status', 'completed')
            ->where('record_status', 'active')
            ->whereNotNull('occurred_on');
        $this->applyScope($query);

        return $query->distinct()
            ->pluck('institution_id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /** @return Builder<Order> */
    private function institutionSalesQuery(CarbonImmutable $from, CarbonImmutable $to, ?int $institutionId = null): Builder
    {
        $query = Order::query()
            ->where('status', 'completed')
            ->where('record_status', 'active')
            ->whereNotNull('occurred_on')
            ->whereBetween('occurred_on', [$from->toDateString(), $to->toDateString()]);
        $this->applyScope($query);
        if ($institutionId !== null) {
            $query->where('institution_id', $institutionId);
        }

        return $query;
    }

    // Registration-time expressions intentionally use the stored UTC wall clock
    // (`completed_at AT TIME ZONE 'UTC'`), which is independent of the
    // PostgreSQL session TimeZone. Do not compare the timestamptz column with
    // naive strings or cast it with `::time`, because PostgreSQL resolves both
    // through the session timezone and would drift between UTC and Asia/Shanghai.
    private const REGISTERED_DATE_SQL = "COALESCE(completed_on, occurred_on, (completed_at AT TIME ZONE 'UTC')::date)";

    private const REGISTERED_SORT_SQL = "CASE WHEN completion_precision = 'date' THEN (COALESCE(completed_on, occurred_on, (completed_at AT TIME ZONE 'UTC')::date))::timestamp ELSE (completed_at AT TIME ZONE 'UTC') END";

    private const REGISTERED_DISPLAY_SQL = "CASE WHEN completion_precision = 'date' THEN COALESCE(to_char(completed_on, 'YYYY-MM-DD'), to_char(occurred_on, 'YYYY-MM-DD'), to_char((completed_at AT TIME ZONE 'UTC')::date, 'YYYY-MM-DD')) ELSE to_char(completed_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI') END";

    /**
     * @return array{appointed_customers: int, repeat_customers: int, interval_repeat_customers: int}
     */
    private function lifecycle(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $toDate = $to->toDateString();

        return [
            'appointed_customers' => $this->scopedAppointments()
                ->whereNotNull('scheduled_at')
                ->where('scheduled_at', '<=', $to)
                ->distinct('customer_id')
                ->count('customer_id'),
            'repeat_customers' => $this->repeatCustomerCount(null, $toDate),
            'interval_repeat_customers' => $this->repeatCustomerCount($from->toDateString(), $toDate),
        ];
    }

    private function repeatCustomerCount(?string $fromDate, string $toDate): int
    {
        $repeatCustomerQuery = Order::query()
            ->where('status', 'completed')
            ->where('record_status', 'active')
            ->whereNotNull('occurred_on')
            ->where('occurred_on', '<=', $toDate)
            ->when($fromDate !== null, fn (Builder $query): Builder => $query->where('occurred_on', '>=', $fromDate))
            ->select('customer_id')
            ->groupBy('customer_id')
            ->havingRaw('COUNT(*) >= 2');
        $this->applyScope($repeatCustomerQuery);

        return (int) DB::query()->fromSub($repeatCustomerQuery->toBase(), 'repeat_customers')->count();
    }

    /** @return Builder<Order> */
    private function query(ReportQueryData $filters): Builder
    {
        if (! ReportQueryData::isValidDateField($filters->dateField)) {
            throw new \DomainException('Unsupported report date field.');
        }
        if (! ReportQueryData::isValidSortField($filters->sortField)) {
            throw new \DomainException('Unsupported report sort field.');
        }

        $query = Order::query()
            ->select('orders.*')
            ->selectRaw(self::REGISTERED_DISPLAY_SQL.' AS completed_at_display')
            ->where('status', 'completed')
            ->where('record_status', 'active');
        $this->applyScope($query);
        $this->applyDateFilter($query, $filters);
        foreach ([
            'customer_id' => $filters->customerId,
            'agent_id' => $filters->agentId,
            'institution_id' => $filters->institutionId,
        ] as $column => $value) {
            if ($value !== null) {
                $query->where($column, $value);
            }
        }
        if ($filters->projectName !== null && $filters->projectName !== '') {
            $query->where(function ($project) use ($filters): void {
                $project->where('project_name', 'ilike', '%'.$filters->projectName.'%')
                    ->orWhere('treatment_project_snapshot', 'ilike', '%'.$filters->projectName.'%')
                    ->orWhereHas('items', function ($items) use ($filters): void {
                        $items->where('project_snapshot', 'ilike', '%'.$filters->projectName.'%');
                    });
            });
        }
        if ($filters->translatorName !== null && $filters->translatorName !== '') {
            $query->where('translator_name', 'ilike', '%'.$filters->translatorName.'%');
        }
        if ($filters->amountMin !== null) {
            $query->where('amount_krw', '>=', $filters->amountMin);
        }
        if ($filters->amountMax !== null) {
            $query->where('amount_krw', '<=', $filters->amountMax);
        }

        return $this->applySort($query, $filters);
    }

    /** @param Builder<Order> $query */
    private function applyDateFilter(Builder $query, ReportQueryData $filters): void
    {
        $from = $filters->dateFrom;
        $to = $filters->dateTo;
        $timeFrom = $filters->timeFrom;
        $timeTo = $filters->timeTo;
        $hasTime = $timeFrom !== null || $timeTo !== null;

        if ($filters->dateField === 'occurred_on') {
            if ($hasTime) {
                throw ValidationException::withMessages([
                    'timeFrom' => __('search.errors.time_not_supported'),
                ]);
            }
            $query->whereNotNull('occurred_on');
            if ($from !== null) {
                $query->where('occurred_on', '>=', $from);
            }
            if ($to !== null) {
                $query->where('occurred_on', '<=', $to);
            }

            return;
        }

        if ($filters->dateField === 'created_at') {
            if ($from !== null) {
                $query->where('created_at', '>=', $from.' 00:00:00');
            }
            if ($to !== null) {
                $query->where('created_at', '<', $this->nextDayStart($to));
            }
            $this->applyTimeFilter($query, 'created_at', $timeFrom, $timeTo);

            return;
        }

        // completed_at keeps two historical storage conventions:
        // - date precision: registration day is the business date (or UTC date fallback)
        // - datetime precision: the stored wall clock equals the expected Shanghai local time
        $query->where(function (Builder $dateGroup) use ($from, $to, $hasTime, $timeFrom, $timeTo): void {
            if (! $hasTime) {
                $dateGroup->where(function (Builder $datePrecision) use ($from, $to): void {
                    $datePrecision->where('completion_precision', '=', 'date');
                    $datePrecision->whereRaw(self::REGISTERED_DATE_SQL.' IS NOT NULL');
                    if ($from !== null) {
                        $datePrecision->whereRaw(self::REGISTERED_DATE_SQL.' >= ?', [$from]);
                    }
                    if ($to !== null) {
                        $datePrecision->whereRaw(self::REGISTERED_DATE_SQL.' <= ?', [$to]);
                    }
                })->orWhere(function (Builder $dateTimePrecision) use ($from, $to): void {
                    $dateTimePrecision->where('completion_precision', '!=', 'date');
                    $dateTimePrecision->whereNotNull('completed_at');
                    $this->applyWallClockDateBounds($dateTimePrecision, $from, $to);
                });

                return;
            }

            $dateGroup->where('completion_precision', '!=', 'date');
            $dateGroup->whereNotNull('completed_at');
            $this->applyWallClockDateBounds($dateGroup, $from, $to);
            $this->applyTimeFilter($dateGroup, 'completed_at', $timeFrom, $timeTo);
        });
    }

    /** @param Builder<Order> $query */
    private function applyWallClockDateBounds(Builder $query, ?string $from, ?string $to): void
    {
        if ($from !== null) {
            $query->whereRaw("(completed_at AT TIME ZONE 'UTC') >= ?", [$from.' 00:00:00']);
        }
        if ($to !== null) {
            $query->whereRaw("(completed_at AT TIME ZONE 'UTC') < ?", [$this->nextDayStart($to)]);
        }
    }

    /** @param Builder<Order> $query */
    private function applyTimeFilter(Builder $query, string $column, ?string $timeFrom, ?string $timeTo): void
    {
        $time = match ($column) {
            'created_at' => 'created_at::time',
            'completed_at' => "(completed_at AT TIME ZONE 'UTC')::time",
            default => throw new \LogicException('Unsupported report time column.'),
        };
        if ($timeFrom !== null && $timeTo !== null && $timeFrom > $timeTo) {
            $query->where(function (Builder $timeRange) use ($time, $timeFrom, $timeTo): void {
                $timeRange->whereRaw($time.' >= ?', [$timeFrom])
                    ->orWhereRaw($time.' <= ?', [$timeTo]);
            });

            return;
        }
        if ($timeFrom !== null) {
            $query->whereRaw($time.' >= ?', [$timeFrom]);
        }
        if ($timeTo !== null) {
            $query->whereRaw($time.' <= ?', [$timeTo]);
        }
    }

    private function nextDayStart(string $date): string
    {
        return CarbonImmutable::parse($date, 'Asia/Shanghai')->addDay()->toDateString().' 00:00:00';
    }

    /**
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    private function applySort(Builder $query, ReportQueryData $filters): Builder
    {
        $direction = $filters->sortDirection === 'asc' ? 'asc' : 'desc';
        if ($filters->sortField === 'occurred_on') {
            return $query->orderBy('occurred_on', $direction)
                ->orderBy('created_at', 'desc')
                ->orderBy('id', 'desc');
        }
        if ($filters->sortField === 'created_at') {
            return $query->orderBy('created_at', $direction)
                ->orderBy('id', 'desc');
        }
        if ($filters->sortField === 'completed_at') {
            return $query->orderByRaw(self::REGISTERED_SORT_SQL.' '.$direction)
                ->orderBy('created_at', 'desc')
                ->orderBy('id', 'desc');
        }

        $sortColumns = [
            'customer' => 'customer_id',
            'agent' => 'agent_id',
            'project' => 'project_name',
            'institution' => 'institution_id',
            'amount' => 'amount_krw',
        ];
        $column = $sortColumns[$filters->sortField];
        if (in_array($filters->sortField, ['customer', 'agent', 'institution'], true)
            && $filters->sortReferenceIds !== []) {
            $query->orderByRaw($this->referenceSortSql($column, $filters->sortReferenceIds, $direction));
        } else {
            $query->orderBy($column, $direction);
        }

        return $query->orderBy('id', 'desc');
    }

    /** @param array<int, int> $ids */
    private function referenceSortSql(string $column, array $ids, string $direction): string
    {
        $cases = [];
        foreach (array_values(array_unique(array_map('intval', $ids))) as $rank => $id) {
            $cases[] = "WHEN {$id} THEN {$rank}";
        }

        return 'CASE '.$column.' '.implode(' ', $cases).' ELSE '.count($cases).' END '.$direction;
    }

    private function data(Order $order): ReportOrderData
    {
        $precision = (string) $order->completion_precision;
        $registered = (string) ($order->getAttribute('completed_at_display') ?? '');
        if ($registered === '') {
            $registered = $precision === 'date'
                ? ($order->completed_on?->format('Y-m-d') ?? $order->occurred_on?->format('Y-m-d') ?? $order->completed_at?->format('Y-m-d') ?? '')
                : ($order->completed_at?->format('Y-m-d H:i') ?? '');
        }

        return new ReportOrderData(
            id: (int) $order->id,
            customerId: (int) $order->customer_id,
            agentId: $order->agent_id === null ? null : (int) $order->agent_id,
            institutionId: (int) $order->institution_id,
            projectName: (string) ($order->treatment_project_snapshot ?: $order->project_name),
            translatorName: $order->translator_name === null ? null : (string) $order->translator_name,
            amountKrw: (int) $order->amount_krw,
            completedAt: $registered,
            completionPrecision: $precision,
            occurredOn: $order->occurred_on?->format('Y-m-d') ?? '',
            createdAt: $order->created_at?->format('Y-m-d H:i') ?? '',
            sourceType: (string) $order->source_type,
        );
    }

    /** @param Builder<Order>|QueryBuilder $query */
    private function applyScope(Builder|QueryBuilder $query): void
    {
        app(OrderAccessScope::class)->apply($query);
    }

    /** @return Builder<Appointment> */
    private function scopedAppointments(): Builder
    {
        $customerIds = $this->customers->visibleCustomerIds();
        $query = Appointment::query();
        if ($customerIds === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('customer_id', $customerIds);
    }
}
