<?php

namespace App\Modules\Settlement\Application\Services;

use App\Infrastructure\Time\BusinessClock;
use App\Modules\Agent\Application\Contracts\AgentReferenceReader;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Order\Application\Contracts\SettlementOrderReader;
use App\Modules\Order\Application\Data\SettlementPeriodOrderFactData;
use App\Modules\Settlement\Application\Data\SettlementPeriodData;
use App\Modules\Settlement\Infrastructure\Models\Settlement;
use App\Modules\Settlement\Infrastructure\Models\SettlementRun;
use App\Modules\Settlement\Infrastructure\Models\SettlementRunMember;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Period reconciliation entry point. Inspection is strictly read-only: it does
 * not create runs, members, bills, adjustments, documents, notifications or
 * report version changes.
 */
final readonly class SettlementReconciliationService
{
    public function __construct(
        private SettlementOrderReader $orders,
        private SettlementInspectionDataLoader $loader,
        private SettlementRowInspector $inspector,
        private SettlementCalculationService $calculation,
        private SettlementPeriodCalculator $periods,
        private SettlementReadScope $scope,
        private AccessContextResolver $access,
        private AgentReferenceReader $agentReferences,
        private BusinessClock $clock,
    ) {}

    /**
     * @return array{start: CarbonImmutable, end: CarbonImmutable, run: SettlementRun|null, period: SettlementPeriodData|null}
     */
    public function resolvePeriod(string $periodEnd = '', ?string $runId = null): array
    {
        $this->access->current()->authorize('settlements.view');
        if ($runId !== null && trim($runId) !== '') {
            $run = SettlementRun::query()->findOrFail(trim($runId));

            return [
                'start' => CarbonImmutable::parse($run->period_start),
                'end' => CarbonImmutable::parse($run->period_end),
                'run' => $run,
                'period' => null,
            ];
        }
        $now = $this->clock->now();
        $periods = $this->periods->recentClosedPeriods($now, 25);
        $selected = null;
        if (trim($periodEnd) !== '') {
            $selected = collect($periods)->first(
                static fn (SettlementPeriodData $period): bool => $period->end->toDateString() === trim($periodEnd),
            );
        } else {
            $selected = $periods[0] ?? $this->periods->latestClosedPeriod($now);
        }
        if (! $selected instanceof SettlementPeriodData) {
            throw new DomainException(__('settlements.reconciliation.errors.period_unavailable'));
        }
        $run = SettlementRun::query()
            ->whereDate('period_start', $selected->start)
            ->whereDate('period_end', $selected->end)
            ->first();

        return [
            'start' => $selected->start,
            'end' => $selected->end,
            'run' => $run,
            'period' => $selected,
        ];
    }

    /**
     * @return array{
     *   period_start: string, period_end: string, run_id: string|null, checked_at: string,
     *   rows: list<array<string, mixed>>, anomalies: list<array<string, mixed>>, summary: array<string, int>
     * }
     */
    public function inspectPeriod(string $periodEnd = '', ?string $runId = null): array
    {
        $context = $this->access->current();
        $context->authorize('settlements.view');
        $resolved = $this->resolvePeriod($periodEnd, $runId);
        $start = $resolved['start'];
        $end = $resolved['end'];
        $run = $resolved['run'];
        $organizationWide = $this->scope->canReadOrganizationWide();
        $visibleAgentIds = $organizationWide ? null : $this->scope->agentIds();
        $orderRestrict = $organizationWide ? null : $visibleAgentIds;

        if ($visibleAgentIds === []) {
            return $this->emptyInspection($start, $end, $run);
        }

        $periodOrders = $this->orders->periodOrderFacts($start, $end, $orderRestrict);
        $candidates = [];
        foreach ($this->calculation->eligibleAgentIds($start, $end) as $id) {
            $candidates[$id] = true;
        }
        foreach ($periodOrders as $order) {
            if ($order->agentId !== null) {
                $candidates[$order->agentId] = true;
            }
        }
        if ($run !== null) {
            foreach (SettlementRunMember::query()->where('settlement_run_id', $run->id)->pluck('agent_id') as $id) {
                $candidates[(int) $id] = true;
            }
        }
        foreach (Settlement::query()
            ->whereDate('period_start', $start)
            ->whereDate('period_end', $end)
            ->pluck('agent_id') as $id) {
            $candidates[(int) $id] = true;
        }
        if (! $organizationWide) {
            $allowed = array_flip($visibleAgentIds);
            $candidates = array_filter($candidates, static fn (bool $v, int $id): bool => isset($allowed[$id]), ARRAY_FILTER_USE_BOTH);
        }
        $candidateIds = array_keys($candidates);
        sort($candidateIds);

        $data = $this->loader->load($start, $end, $run, $candidateIds, $orderRestrict, $periodOrders);
        $rows = [];
        foreach ($candidateIds as $agentId) {
            $rows[] = $this->inspector->buildRow($agentId, $start, $end, $run, $data);
        }
        usort($rows, static fn (array $a, array $b): int => strcmp($a['agent']['code'].' '.$a['agent']['name'], $b['agent']['code'].' '.$b['agent']['name']));
        $anomalies = $this->anomalies($periodOrders, $organizationWide, $visibleAgentIds);

        return [
            'period_start' => $start->toDateString(),
            'period_end' => $end->toDateString(),
            'run_id' => $run?->id,
            'checked_at' => now()->toIso8601String(),
            'rows' => $rows,
            'anomalies' => $anomalies,
            'summary' => $this->summarize($rows),
        ];
    }

    /** @return array<string, mixed> */
    public function inspectAgent(CarbonImmutable|string $periodStart, CarbonImmutable|string $periodEnd, int $agentId, ?SettlementRun $run = null): array
    {
        $context = $this->access->current();
        $context->authorize('settlements.view');
        $start = $periodStart instanceof CarbonImmutable ? $periodStart : CarbonImmutable::parse($periodStart);
        $end = $periodEnd instanceof CarbonImmutable ? $periodEnd : CarbonImmutable::parse($periodEnd);
        if (! $this->scope->canReadOrganizationWide() && ! in_array($agentId, $this->scope->agentIds(), true)) {
            throw new AuthorizationException('Agent is outside the visible settlement scope.');
        }
        if ($run === null) {
            $run = $this->runForPeriod($start, $end);
        }
        $periodOrders = $this->orders->periodOrderFacts($start, $end, [$agentId]);
        $data = $this->loader->load($start, $end, $run, [$agentId], [$agentId], $periodOrders);

        return $this->inspector->buildRow($agentId, $start, $end, $run, $data);
    }

    public function runForPeriod(CarbonImmutable $start, CarbonImmutable $end): ?SettlementRun
    {
        return SettlementRun::query()
            ->whereDate('period_start', $start)
            ->whereDate('period_end', $end)
            ->first();
    }

    /** @return array<string, mixed> */
    private function emptyInspection(CarbonImmutable $start, CarbonImmutable $end, ?SettlementRun $run): array
    {
        return [
            'period_start' => $start->toDateString(),
            'period_end' => $end->toDateString(),
            'run_id' => $run?->id,
            'checked_at' => now()->toIso8601String(),
            'rows' => [],
            'anomalies' => [],
            'summary' => $this->summarize([]),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, int>
     */
    private function summarize(array $rows): array
    {
        $summary = [
            'total_count' => count($rows),
            'refresh_count' => 0,
            'supplement_count' => 0,
            'review_count' => 0,
            'locked_count' => 0,
            'correct_count' => 0,
            'settled_review_count' => 0,
            'unchanged_count' => 0,
            'waiting_count' => 0,
            'generate_count' => 0,
            'zero_order_supplement_count' => 0,
        ];
        foreach ($rows as $row) {
            $action = (string) $row['action'];
            if (in_array($action, ['refresh', 'historical_refresh'], true)) {
                $summary['refresh_count']++;
            } elseif (in_array($action, ['supplement', 'link'], true)) {
                $summary['supplement_count']++;
                if ($action === 'supplement' && (int) $row['after']['order_count'] === 0 && (int) $row['after']['adjustment_count'] === 0) {
                    $summary['zero_order_supplement_count']++;
                }
            } elseif (in_array($action, ['review', 'verify'], true)) {
                $summary['review_count']++;
            } elseif ($action === 'correct') {
                $summary['correct_count']++;
            } elseif ($action === 'settled_review') {
                $summary['settled_review_count']++;
            } elseif ($action === 'none') {
                $summary['unchanged_count']++;
            } elseif ($action === 'generate') {
                $summary['generate_count']++;
            } else {
                $summary['waiting_count']++;
            }
            if (($row['locked'] ?? false) === true) {
                $summary['locked_count']++;
            }
        }

        return $summary;
    }

    /**
     * @param  array<int, SettlementPeriodOrderFactData>  $periodOrders
     * @param  list<int>|null  $visibleAgentIds
     * @return list<array<string, mixed>>
     */
    private function anomalies(array $periodOrders, bool $organizationWide, ?array $visibleAgentIds): array
    {
        $anomalies = [];
        $agentNames = [];
        foreach ($periodOrders as $order) {
            if ($order->qualifiesForAgentSettlement()) {
                continue;
            }
            if (! $organizationWide && ($order->agentId === null || ! in_array($order->agentId, $visibleAgentIds ?? [], true))) {
                continue;
            }
            $reason = match (true) {
                $order->deletedAt !== null => 'order_soft_deleted',
                $order->status !== 'completed' => 'order_status_'.$order->status,
                $order->recordStatus !== 'active' => 'order_record_status_'.$order->recordStatus,
                $order->settlementExcluded => 'order_excluded',
                $order->agentId === null || $order->agentId <= 0 => 'missing_agent',
                $order->occurredOn === null => 'occurred_on_missing',
                default => 'not_qualifying',
            };
            $agentId = $order->agentId;
            if ($agentId !== null && ! isset($agentNames[$agentId])) {
                $reference = $this->agentReferences->agentsByIds([$agentId])[$agentId] ?? null;
                $agentNames[$agentId] = ['code' => (string) ($reference['code'] ?? ''), 'name' => (string) ($reference['name'] ?? '#'.$agentId)];
            }
            $anomalies[] = [
                'order_id' => $order->orderId,
                'agent_id' => $agentId,
                'agent' => $agentId === null ? null : $agentNames[$agentId],
                'reason' => $reason,
                'occurred_on' => $order->occurredOn?->toDateString(),
                'registered_at' => $order->registeredAt?->toDateTimeString(),
                'amount_krw' => $order->amountKrw,
                'source_type' => $order->sourceType,
            ];
        }

        return $anomalies;
    }
}
