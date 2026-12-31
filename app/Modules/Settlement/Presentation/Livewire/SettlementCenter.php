<?php

namespace App\Modules\Settlement\Presentation\Livewire;

use App\Infrastructure\Time\BusinessClock;
use App\Modules\Settlement\Application\Data\SettlementRunStartResult;
use App\Modules\Settlement\Application\Exceptions\StructuredSettlementFailure;
use App\Modules\Settlement\Application\Services\SettlementCalculationService;
use App\Modules\Settlement\Application\Services\SettlementDisplayReader;
use App\Modules\Settlement\Application\Services\SettlementNotificationDispatcher;
use App\Modules\Settlement\Application\Services\SettlementPeriodCalculator;
use App\Modules\Settlement\Application\Services\SettlementPermissionAccess;
use App\Modules\Settlement\Application\Services\SettlementReadScope;
use App\Modules\Settlement\Application\Services\SettlementReconciliationService;
use App\Modules\Settlement\Application\Services\SettlementRunManager;
use App\Modules\Settlement\Application\Services\SettlementRunReconciler;
use App\Modules\Settlement\Application\Services\SettlementUpdateOperationService;
use App\Modules\Settlement\Application\Services\SettlementUpdatePreviewService;
use App\Modules\Settlement\Application\Services\SettlementWorkflow;
use App\Modules\Settlement\Infrastructure\Models\Settlement;
use App\Modules\Settlement\Infrastructure\Models\SettlementDocument;
use App\Modules\Settlement\Infrastructure\Models\SettlementRun;
use DomainException;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

#[Layout('layouts.app')]
class SettlementCenter extends Component
{
    /** @var array<int, string> */
    public array $collapsedRunIds = [];

    public string $triggerTime = '09:00';

    public bool $confirmConfigurationChange = false;

    public string $selectedPeriodEnd = '';

    public string $historicalPeriodEnd = '';

    /** @var array<int, array<string, mixed>> */
    public array $previewResults = [];

    /** @var array<string, mixed> */
    public array $inspection = [];

    public string $inspectionActionFilter = 'all';

    public string $inspectionAgentFilter = '';

    /** @var array<int, int|string> */
    public array $selectedAgents = [];

    public ?string $pendingAction = null;

    /** @var array<string, mixed>|null */
    public ?array $pendingPreview = null;

    public string $pendingRequestId = '';

    public string $operationReason = '';

    public bool $operationConfirmed = false;

    public ?int $operationId = null;

    /** @var array<string, mixed> */
    public array $operationResult = [];

    public ?int $operationRetryOfItemId = null;

    public ?int $operationRetryOriginalOperationId = null;

    /** @var array<int, int> */
    public array $operationRetryItemIds = [];

    public ?int $detailAgentId = null;

    public bool $selectionChangedNotice = false;

    public bool $periodUnavailableNotice = false;

    /** @var array<string, array<string, string>> */
    protected array $queryString = [
        'selectedPeriodEnd' => ['except' => ''],
    ];

    public function toggleRun(string $runId): void
    {
        if (in_array($runId, $this->collapsedRunIds, true)) {
            $this->collapsedRunIds = array_values(array_diff($this->collapsedRunIds, [$runId]));

            return;
        }

        $this->collapsedRunIds[] = $runId;
    }

    public function mount(SettlementPeriodCalculator $periods, BusinessClock $clock, SettlementReadScope $scope): void
    {
        $configuration = $periods->activeConfiguration($clock->now());
        $this->triggerTime = substr((string) $configuration->trigger_time, 0, 5);
        if ($this->selectedPeriodEnd === '') {
            $latestRun = SettlementRun::query()
                ->when(! $scope->canReadOrganizationWide(), fn ($query) => $query->whereHas(
                    'settlements', fn ($settlements) => $settlements->whereIn('agent_id', $scope->agentIds()),
                ))
                ->latest('period_end')
                ->first();
            $this->selectedPeriodEnd = $latestRun?->period_end?->toDateString() ?? '';
        } else {
            $isValidDate = $this->isValidPeriodEnd($this->selectedPeriodEnd);
            $exists = $isValidDate && SettlementRun::query()
                ->whereDate('period_end', $this->selectedPeriodEnd)
                ->when(! $scope->canReadOrganizationWide(), fn ($query) => $query->whereHas(
                    'settlements', fn ($settlements) => $settlements->whereIn('agent_id', $scope->agentIds()),
                ))
                ->exists();
            if (! $exists) {
                $this->periodUnavailableNotice = true;
            }
        }
    }

    public function updatedSelectedPeriodEnd(): void
    {
        $this->periodUnavailableNotice = false;
        $this->collapsedRunIds = [];
        $this->previewResults = [];
        $this->resetInspectionState();
    }

    public function updatedSelectedAgents(): void
    {
        $this->invalidateNormalPreview();
    }

    public function inspect(SettlementReconciliationService $reconciliation): void
    {
        try {
            $run = $this->selectedPeriodEnd === '' || ! $this->isValidPeriodEnd($this->selectedPeriodEnd)
                ? null
                : SettlementRun::query()->whereDate('period_end', $this->selectedPeriodEnd)->first();
            $this->inspection = $reconciliation->inspectPeriod($this->selectedPeriodEnd, $run?->id);
            $this->selectedAgents = [];
            $this->pendingAction = null;
            $this->pendingPreview = null;
            $this->operationResult = [];
            $this->operationId = null;
            $this->detailAgentId = null;
            $this->selectionChangedNotice = false;
        } catch (DomainException|AuthorizationException $exception) {
            $this->flashOperationFailure($exception);
        }
    }

    public function selectAction(string $category): void
    {
        $actions = match ($category) {
            'refresh' => ['refresh', 'historical_refresh'],
            'supplement' => ['supplement'],
            'link' => ['link'],
            default => [],
        };
        $ids = [];
        foreach ($this->filteredInspectionRows() as $row) {
            if (in_array($row['action'], $actions, true) && ($row['can_execute'] ?? false) === true) {
                $ids[] = (int) $row['agent_id'];
            }
        }
        $this->selectedAgents = $ids;
        $this->invalidateNormalPreview();
    }

    public function clearSelection(): void
    {
        $this->selectedAgents = [];
        $this->invalidateNormalPreview();
    }

    public function toggleDetail(int $agentId): void
    {
        $this->detailAgentId = $this->detailAgentId === $agentId ? null : $agentId;
    }

    public function openPreview(string $action, SettlementUpdatePreviewService $previews): void
    {
        $agentIds = array_values(array_unique(array_map('intval', array_filter($this->selectedAgents, static fn ($id): bool => is_numeric($id)))));
        try {
            $preview = $previews->previewSelection($this->selectedPeriodEnd, $this->inspection['run_id'] ?? null, $agentIds, $action);
            $this->pendingAction = $action;
            $this->pendingPreview = $preview;
            $this->pendingRequestId = (string) Str::uuid();
            $this->operationReason = '';
            $this->operationConfirmed = false;
            $this->operationRetryOfItemId = null;
            $this->operationRetryOriginalOperationId = null;
            $this->operationRetryItemIds = [];
            $this->detailAgentId = null;
            $this->selectionChangedNotice = false;
        } catch (DomainException|AuthorizationException $exception) {
            $this->flashOperationFailure($exception);
        }
    }

    public function cancelPreview(): void
    {
        $this->pendingAction = null;
        $this->pendingPreview = null;
        $this->pendingRequestId = '';
        $this->operationReason = '';
        $this->operationConfirmed = false;
        $this->operationRetryOfItemId = null;
        $this->operationRetryOriginalOperationId = null;
        $this->operationRetryItemIds = [];
    }

    public function confirmSubmit(SettlementUpdateOperationService $operations): void
    {
        if ($this->pendingPreview === null || $this->pendingRequestId === '') {
            return;
        }
        if ($this->operationRetryOriginalOperationId === null) {
            $previewAgentIds = array_values(array_unique(array_map(
                static fn (array $row): int => (int) ($row['agent_id'] ?? $row['row']['agent_id'] ?? 0),
                array_filter($this->pendingPreview['rows'] ?? [], 'is_array'),
            )));
            sort($previewAgentIds);
            $currentAgentIds = array_values(array_unique(array_map(
                'intval',
                array_filter($this->selectedAgents, static fn ($id): bool => is_numeric($id) && (int) $id > 0),
            )));
            sort($currentAgentIds);
            if ($previewAgentIds !== $currentAgentIds) {
                $this->invalidateNormalPreview();
                Flux::toast(variant: 'warning', text: __('settlements.reconciliation.selection_changed'));

                return;
            }
        }
        $tokens = [];
        foreach ($this->pendingPreview['rows'] ?? [] as $row) {
            if (is_array($row) && isset($row['token'])) {
                $tokens[] = (string) $row['token'];
            }
        }
        try {
            if ($this->operationRetryOriginalOperationId !== null && $this->operationRetryItemIds !== []) {
                $result = $operations->retryFailedItems(
                    $this->pendingRequestId,
                    $this->operationRetryOriginalOperationId,
                    $this->operationRetryItemIds,
                    $tokens,
                    $this->operationReason,
                    $this->operationConfirmed,
                );
            } else {
                $result = $operations->submit(
                    $this->pendingRequestId,
                    $tokens,
                    $this->operationReason,
                    $this->operationConfirmed,
                    $this->operationRetryOfItemId,
                );
            }
            $this->operationId = (int) $result['operation']['id'];
            $this->operationResult = $result;
            $this->pendingAction = null;
            $this->pendingPreview = null;
            $this->pendingRequestId = '';
            $this->operationReason = '';
            $this->operationConfirmed = false;
            $this->operationRetryOfItemId = null;
            $this->operationRetryOriginalOperationId = null;
            $this->operationRetryItemIds = [];
            $this->selectedAgents = [];
            Flux::toast(variant: 'success', text: __('settlements.reconciliation.execute.submitted', [
                'count' => (int) $result['operation']['counts']['total'],
                'id' => $result['operation']['id'],
            ]));
        } catch (DomainException|AuthorizationException $exception) {
            $this->flashOperationFailure($exception);
        }
    }

    public function refreshOperationResult(SettlementUpdateOperationService $operations): void
    {
        if ($this->operationId === null) {
            return;
        }
        try {
            $this->operationResult = $operations->results($this->operationId);
        } catch (DomainException|AuthorizationException $exception) {
            $this->flashOperationFailure($exception);
        }
    }

    public function closeOperationResult(): void
    {
        $this->operationId = null;
        $this->operationResult = [];
        $this->operationRetryOfItemId = null;
        $this->operationRetryOriginalOperationId = null;
        $this->operationRetryItemIds = [];
    }

    public function retryFailedItems(
        SettlementUpdateOperationService $operations,
        SettlementUpdatePreviewService $previews,
        SettlementReconciliationService $reconciliation,
    ): void {
        if ($this->operationId === null) {
            return;
        }
        try {
            $result = $operations->results($this->operationId);
            $failed = array_values(array_filter(
                $result['items'],
                static fn (array $item): bool => in_array($item['status'], ['failed', 'stale'], true),
            ));
            if ($failed === []) {
                Flux::toast(variant: 'warning', text: __('settlements.reconciliation.errors.selection_empty'));

                return;
            }
            $periodEnd = (string) $result['operation']['period_end'];
            $runId = $result['operation']['settlement_run_id'];
            $this->selectedPeriodEnd = $periodEnd;
            $this->inspection = $reconciliation->inspectPeriod($periodEnd, is_string($runId) ? $runId : null);
            $rowsByAgent = [];
            foreach ($this->inspection['rows'] as $inspectionRow) {
                $rowsByAgent[(int) $inspectionRow['agent_id']] = $inspectionRow;
            }
            $action = (string) $result['operation']['action'];
            $expectedActions = match ($action) {
                'refresh' => ['refresh', 'historical_refresh'],
                'supplement' => ['supplement'],
                'link' => ['link'],
                default => [],
            };
            $failed = array_values(array_filter($failed, static function (array $item) use ($rowsByAgent, $expectedActions): bool {
                $row = $rowsByAgent[(int) $item['agent_id']] ?? null;

                return $row !== null
                    && in_array($row['action'] ?? null, $expectedActions, true)
                    && ($row['can_execute'] ?? false) === true;
            }));
            if ($failed === []) {
                Flux::toast(variant: 'warning', text: __('settlements.reconciliation.errors.selection_empty'));

                return;
            }
            $agentIds = array_values(array_unique(array_map(static fn (array $item): int => (int) $item['agent_id'], $failed)));
            $preview = $previews->previewSelection($periodEnd, is_string($runId) ? $runId : null, $agentIds, (string) $result['operation']['action']);
            $this->pendingAction = (string) $result['operation']['action'];
            $this->pendingPreview = $preview;
            $this->pendingRequestId = (string) Str::uuid();
            $this->operationReason = '';
            $this->operationConfirmed = false;
            $this->operationRetryOfItemId = null;
            $this->operationRetryOriginalOperationId = (int) $result['operation']['id'];
            $this->operationRetryItemIds = array_map(static fn (array $item): int => (int) $item['id'], $failed);
            $this->operationId = null;
            $this->operationResult = [];
            $this->selectedAgents = [];
        } catch (DomainException|AuthorizationException $exception) {
            $this->flashOperationFailure($exception);
        }
    }

    /** @return list<array<string, mixed>> */
    private function filteredInspectionRows(): array
    {
        $rows = is_array($this->inspection['rows'] ?? null) ? $this->inspection['rows'] : [];
        $filter = trim($this->inspectionActionFilter);
        $agentNeedle = mb_strtolower(trim($this->inspectionAgentFilter));
        $group = match ($filter) {
            'refresh' => ['refresh', 'historical_refresh'],
            'supplement' => ['supplement', 'link', 'generate'],
            'review' => ['review', 'verify'],
            'correct' => ['correct'],
            'settled_review' => ['settled_review'],
            'unchanged' => ['none'],
            'waiting' => ['wait', 'regenerate', 'retry_failed', 'redispatch'],
            default => null,
        };

        return array_values(array_filter($rows, static function (array $row) use ($group, $agentNeedle): bool {
            if ($group !== null && ! in_array($row['action'], $group, true)) {
                return false;
            }
            if ($agentNeedle !== '') {
                $haystack = mb_strtolower(($row['agent']['code'] ?? '').' '.($row['agent']['name'] ?? ''));
                if (! str_contains($haystack, $agentNeedle)) {
                    return false;
                }
            }

            return true;
        }));
    }

    private function invalidateNormalPreview(): void
    {
        if ($this->operationRetryOriginalOperationId !== null || $this->pendingPreview === null) {
            return;
        }
        $this->pendingAction = null;
        $this->pendingPreview = null;
        $this->pendingRequestId = '';
        $this->operationReason = '';
        $this->operationConfirmed = false;
        $this->selectionChangedNotice = true;
    }

    private function isValidPeriodEnd(string $periodEnd): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $periodEnd) === 1
            && checkdate((int) substr($periodEnd, 5, 2), (int) substr($periodEnd, 8, 2), (int) substr($periodEnd, 0, 4));
    }

    private function resetInspectionState(): void
    {
        $this->inspection = [];
        $this->selectedAgents = [];
        $this->pendingAction = null;
        $this->pendingPreview = null;
        $this->pendingRequestId = '';
        $this->operationReason = '';
        $this->operationConfirmed = false;
        $this->operationId = null;
        $this->operationResult = [];
        $this->operationRetryOfItemId = null;
        $this->operationRetryOriginalOperationId = null;
        $this->operationRetryItemIds = [];
        $this->detailAgentId = null;
        $this->selectionChangedNotice = false;
    }

    private function isPermissionFailure(Throwable $exception): bool
    {
        return $exception instanceof AuthorizationException
            || ($exception instanceof DomainException
                && $exception->getMessage() === __('settlements.reconciliation.errors.scope_changed'));
    }

    private function flashOperationFailure(Throwable $exception): void
    {
        if ($this->isPermissionFailure($exception)) {
            $this->clearPermissionSensitiveState();
            Flux::toast(variant: 'danger', text: __('settlements.reconciliation.errors.scope_changed'));

            return;
        }
        if ($exception instanceof DomainException) {
            Flux::toast(variant: 'danger', text: $exception->getMessage());
        }
    }

    private function clearPermissionSensitiveState(): void
    {
        $this->inspection = [];
        $this->previewResults = [];
        $this->selectedAgents = [];
        $this->pendingAction = null;
        $this->pendingPreview = null;
        $this->pendingRequestId = '';
        $this->operationReason = '';
        $this->operationConfirmed = false;
        $this->operationId = null;
        $this->operationResult = [];
        $this->operationRetryOfItemId = null;
        $this->operationRetryOriginalOperationId = null;
        $this->operationRetryItemIds = [];
        $this->detailAgentId = null;
        $this->selectionChangedNotice = false;
    }

    public function preview(SettlementCalculationService $calculation, SettlementReadScope $scope, BusinessClock $clock, SettlementPermissionAccess $access): void
    {
        $access->authorize('settlements.preview');
        $periodEnd = $this->selectedPeriodEnd;
        if ($periodEnd === '') {
            $periodEnd = app(SettlementPeriodCalculator::class)->latestClosedPeriod($clock->now())->end->toDateString();
        }
        $period = app(SettlementPeriodCalculator::class)->recentClosedPeriods($clock->now(), 25);
        $selected = collect($period)->first(fn ($candidate): bool => $candidate->end->toDateString() === $periodEnd);
        abort_unless($selected !== null, 422);

        $agentIds = collect($calculation->eligibleAgentIds($selected->start, $selected->end))
            ->map(static fn (int $id): int => $id)
            ->when(! $scope->canReadOrganizationWide(), fn ($ids) => $ids->filter(
                fn (int $id): bool => in_array($id, $scope->agentIds(), true),
            ))
            ->filter(fn (int $id): bool => $access->canAccess('settlements.preview', agentId: $id))
            ->unique()
            ->values();
        $this->previewResults = [];
        foreach ($agentIds as $agentId) {
            try {
                $result = $calculation->calculate($agentId, $selected->start, $selected->end);
                $this->previewResults[] = [
                    'agent_id' => $agentId,
                    'agent' => $result['agent']->code.' '.$result['agent']->name,
                    'order_count' => count($result['orders']),
                    'consumption_krw' => $result['total_consumption_krw'],
                    'commission_krw' => $result['total_commission_krw'],
                    'error' => null,
                ];
            } catch (StructuredSettlementFailure $exception) {
                $this->previewResults[] = [
                    'agent_id' => $agentId,
                    'agent' => '#'.$agentId,
                    'order_count' => null,
                    'consumption_krw' => null,
                    'commission_krw' => null,
                    'error' => __($exception->messageKey, $exception->parameters),
                ];
            } catch (Throwable $exception) {
                report($exception);
                $this->previewResults[] = [
                    'agent_id' => $agentId,
                    'agent' => '#'.$agentId,
                    'order_count' => null,
                    'consumption_krw' => null,
                    'commission_krw' => null,
                    'error' => __('settlements.center.preview_error'),
                ];
            }
        }
    }

    public function generate(SettlementRunManager $manager): void
    {
        $this->assertAdmin();
        $this->flashStartResult($manager->startWithResult('manual', (int) Auth::id()), __('settlements.labels.current'));
    }

    public function generateHistorical(SettlementRunManager $manager): void
    {
        $this->assertAdmin();
        $this->validate([
            'historicalPeriodEnd' => ['required', 'date_format:Y-m-d'],
        ]);
        try {
            $this->flashStartResult($manager->startHistoricalWithResult($this->historicalPeriodEnd, (int) Auth::id()), __('settlements.labels.historical'));
        } catch (DomainException $exception) {
            $this->addError('historicalPeriodEnd', $exception->getMessage());
        }
    }

    public function retry(string $runId, SettlementRunManager $manager): void
    {
        $this->assertAdmin();
        $manager->retryFailed($runId);
        Flux::toast(variant: 'success', text: __('settlements.toasts.retry_failed'));
    }

    public function redispatchPending(string $runId, SettlementRunManager $manager, SettlementRunReconciler $reconciler): void
    {
        $this->assertAdmin();
        $run = SettlementRun::query()->findOrFail($runId);
        if (! $reconciler->isAnomalous($run)) {
            Flux::toast(variant: 'warning', text: __('settlements.queue_recovery.not_needed'));

            return;
        }

        $manager->redispatchPending($runId);
        Flux::toast(variant: 'success', text: __('settlements.queue_recovery.submitted'));
    }

    public function retryNotification(string $runId, SettlementNotificationDispatcher $dispatcher): void
    {
        $this->assertAdmin();
        try {
            $dispatcher->retry($runId);
            Flux::toast(variant: 'success', text: __('settlements.toasts.retry_notification'));
        } catch (DomainException $exception) {
            Flux::toast(variant: 'danger', text: $exception->getMessage());
        }
    }

    public function regenerateDocuments(int $settlementId, SettlementWorkflow $workflow): void
    {
        try {
            $workflow->regenerateDocuments($settlementId);
            Flux::toast(variant: 'success', text: __('settlements.toasts.documents_regenerated'));
        } catch (AuthorizationException|HttpExceptionInterface $exception) {
            throw $exception;
        } catch (DomainException $exception) {
            Flux::toast(variant: 'danger', text: $exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);
            Flux::toast(variant: 'danger', text: __('settlements.toasts.operation_failed'));
        }
    }

    public function saveConfiguration(SettlementPeriodCalculator $periods, BusinessClock $clock): void
    {
        $this->assertAdmin();
        $this->validate([
            'triggerTime' => ['required', 'date_format:H:i'],
        ]);
        $hasUnfinished = SettlementRun::query()->whereIn('status', ['queued', 'running', 'stalled', 'partial_failed'])->exists();
        if ($hasUnfinished && ! $this->confirmConfigurationChange) {
            Flux::toast(variant: 'danger', text: __('settlements.toasts.configuration_confirmation_required'));

            return;
        }
        try {
            $configuration = $periods->saveConfiguration(
                $this->triggerTime,
                (int) Auth::id(),
                $clock->now(),
            );
            Flux::toast(variant: 'success', text: __('settlements.toasts.configuration_saved', ['date' => $configuration->effective_from->format('Y-m-d')]));
            $this->confirmConfigurationChange = false;
        } catch (DomainException $exception) {
            Flux::toast(variant: 'danger', text: $exception->getMessage());
        }
    }

    public function render(
        SettlementDisplayReader $display,
        SettlementRunReconciler $reconciler,
        BusinessClock $clock,
        SettlementReadScope $scope,
        SettlementPermissionAccess $access,
    ): View {
        $periods = app(SettlementPeriodCalculator::class)->recentClosedPeriods($clock->now(), 25);
        $inspectionPeriods = app(SettlementPeriodCalculator::class)->recentClosedPeriods($clock->now(), 25);
        $runsQuery = SettlementRun::query();
        if (! $scope->canReadOrganizationWide()) {
            $runsQuery->whereHas('settlements', fn ($query) => $query->whereIn('agent_id', $scope->agentIds()));
        }
        $availablePeriods = (clone $runsQuery)
            ->select(['period_start', 'period_end'])
            ->orderByDesc('period_end')
            ->get()
            ->unique(static fn (SettlementRun $run): string => $run->period_end->toDateString())
            ->values();
        $recentPeriodOptions = collect($inspectionPeriods)->map(static fn ($period): object => (object) [
            'period_start' => $period->start,
            'period_end' => $period->end,
        ]);
        $availablePeriods = $availablePeriods->concat($recentPeriodOptions)
            ->unique(static fn (object $period): string => $period->period_end->toDateString())
            ->sortByDesc(static fn (object $period): string => $period->period_end->toDateString())
            ->values();
        $availablePeriodEnds = $availablePeriods->map(static fn (object $period): string => $period->period_end->toDateString());
        if (! $this->periodUnavailableNotice && ! $availablePeriodEnds->contains($this->selectedPeriodEnd)) {
            $this->selectedPeriodEnd = $availablePeriodEnds->first() ?? '';
        }
        $runs = $runsQuery
            ->with(['settlements', 'members.settlement'])
            ->when($this->selectedPeriodEnd !== '', function ($query): void {
                if ($this->isValidPeriodEnd($this->selectedPeriodEnd)) {
                    $query->whereDate('period_end', $this->selectedPeriodEnd);
                } else {
                    $query->whereRaw('1 = 0');
                }
            })
            ->latest('period_end')
            ->limit(24)
            ->get();
        $runSummaries = [];
        if (! $scope->canReadOrganizationWide()) {
            $agentIds = $scope->agentIds();
            $runs->each(function (SettlementRun $run) use ($agentIds): void {
                $run->setRelation('settlements', $run->settlements->whereIn('agent_id', $agentIds)->values());
                $run->setRelation('members', $run->members->filter(
                    fn ($member): bool => in_array((int) $member->agent_id, $agentIds, true),
                )->values());
                $run->total_agents = $run->members->count() ?: $run->settlements->count();
                $run->processed_agents = $run->members->where('outcome', 'generated')->count();
                $run->existing_agents = $run->members->where('outcome', 'existing')->count();
                $run->failed_agents = $run->members->where('outcome', 'failed')->count();
                $run->total_consumption_krw = $run->settlements->sum('total_consumption_krw');
                $run->total_commission_krw = $run->settlements->sum('total_commission_krw');
                $run->notification_status = 'disabled';
            });
        }
        foreach ($runs as $run) {
            $runSummaries[(string) $run->id] = [
                'agents' => $run->settlements->count(),
                'consumption_krw' => (int) $run->settlements->sum('total_consumption_krw'),
                'commission_krw' => (int) $run->settlements->sum('total_commission_krw'),
            ];
        }
        $memberDisplays = [];
        $legacyDisplays = [];
        $queueStates = [];
        $canRegenerateDocuments = [];
        foreach ($runs as $run) {
            foreach ($run->settlements as $settlement) {
                if ($access->canAccess('settlements.documents.regenerate', agentId: (int) $settlement->agent_id)) {
                    $canRegenerateDocuments[] = (int) $settlement->id;
                }
            }
            foreach ($run->members as $member) {
                if ($member->settlement !== null && $access->canAccess('settlements.documents.regenerate', agentId: (int) $member->agent_id)) {
                    $canRegenerateDocuments[] = (int) $member->settlement_id;
                }
            }
            $memberDisplays[(string) $run->id] = $display->forMembers($run->members);
            $queueStates[(string) $run->id] = $scope->isAdmin()
                ? $reconciler->state($run)
                : ['anomalous' => false, 'pending_members' => 0, 'failed_jobs' => 0, 'pending_jobs' => 0];
            foreach ($display->forSettlements($run->settlements) as $settlementId => $agentDisplay) {
                $legacyDisplays[$settlementId] = $agentDisplay;
            }
        }
        $settlementIds = $runs->flatMap(static fn (SettlementRun $run): array => [
            ...$run->settlements->modelKeys(),
            ...$run->members->pluck('settlement_id')->filter()->all(),
        ])->filter()->unique()->values();
        $documentsBySettlement = $settlementIds->isEmpty()
            ? []
            : SettlementDocument::query()
                ->whereIn('settlement_id', $settlementIds)
                ->orderBy('format')
                ->get()
                ->groupBy(static fn (SettlementDocument $document): string => (string) $document->settlement_id)
                ->all();
        $historicalSettlementCount = Settlement::query()
            ->whereNull('settlement_run_id')
            ->whereNotExists(fn ($query) => $query
                ->selectRaw('1')
                ->from('settlement_run_members')
                ->whereColumn('settlement_run_members.settlement_id', 'settlements.id'))
            ->when(! $scope->canReadOrganizationWide(), fn ($query) => $query->whereIn('agent_id', $scope->agentIds()))
            ->count();
        $documentCounts = SettlementDocument::query()
            ->join('settlement_run_members', 'settlement_run_members.settlement_id', '=', 'settlement_documents.settlement_id')
            ->whereIn('settlement_run_members.settlement_run_id', $runs->pluck('id'))
            ->selectRaw('settlement_run_members.settlement_run_id as run_id, COUNT(DISTINCT settlement_documents.id) as document_count')
            ->groupBy('settlement_run_members.settlement_run_id')
            ->pluck('document_count', 'run_id')
            ->mapWithKeys(static fn ($count, $runId): array => [(string) $runId => (int) $count])
            ->all();

        $inspectionRows = $this->filteredInspectionRows();
        $inspectionSummary = is_array($this->inspection['summary'] ?? null) ? $this->inspection['summary'] : [];
        $canSelectAnyInspection = false;
        foreach ((is_array($this->inspection['rows'] ?? null) ? $this->inspection['rows'] : []) as $inspectionRow) {
            if (($inspectionRow['can_execute'] ?? false) === true
                && in_array($inspectionRow['action'] ?? null, ['refresh', 'historical_refresh', 'supplement', 'link'], true)) {
                $canSelectAnyInspection = true;
                break;
            }
        }
        $inspectionActionGroups = [
            'all' => __('settlements.reconciliation.all'),
            'refresh' => __('settlements.reconciliation.summary.refresh'),
            'supplement' => __('settlements.reconciliation.summary.supplement'),
            'review' => __('settlements.reconciliation.summary.review'),
            'correct' => __('settlements.reconciliation.summary.correct'),
            'settled_review' => __('settlements.reconciliation.summary.settled_review'),
            'unchanged' => __('settlements.reconciliation.summary.unchanged'),
            'waiting' => __('settlements.reconciliation.summary.waiting'),
        ];

        return view('livewire.settlements.settlement-center', [
            'runs' => $runs,
            'inspection' => $this->inspection,
            'inspectionRows' => $inspectionRows,
            'canSelectAnyInspection' => $canSelectAnyInspection,
            'inspectionSummary' => $inspectionSummary,
            'inspectionActionGroups' => $inspectionActionGroups,
            'selectedAgents' => array_map('intval', array_filter($this->selectedAgents, static fn ($id): bool => is_numeric($id))),
            'pendingPreview' => $this->pendingPreview,
            'pendingAction' => $this->pendingAction,
            'operationResult' => $this->operationResult,
            'detailAgentId' => $this->detailAgentId,
            'memberDisplays' => $memberDisplays,
            'legacyDisplays' => $legacyDisplays,
            'documentCounts' => $documentCounts,
            'documentsBySettlement' => $documentsBySettlement,
            'historicalSettlementCount' => $historicalSettlementCount,
            'historicalPeriods' => array_slice($periods, 1),
            'availablePeriods' => $availablePeriods,
            'selectedPeriodEnd' => $this->selectedPeriodEnd,
            'queueStates' => $queueStates,
            'runSummaries' => $runSummaries,
            'canRegenerateDocuments' => array_values(array_unique($canRegenerateDocuments)),
            'canViewSettlementFailures' => $access->allows('settlements.exceptions.view'),
            'canArchiveSettlementDocuments' => $access->allows('settlements.archive.download'),
            'previewResults' => $this->previewResults,
        ])->title(__('settlements.titles.center'));
    }

    private function flashStartResult(SettlementRunStartResult $result, string $label): void
    {
        $messageKey = match ($result->outcome) {
            'created_and_dispatched', 'created_and_completed', 'created_partial_failed',
            'existing_running', 'existing_completed', 'existing_partial_failed' => $result->outcome,
            default => 'existing_other',
        };
        $key = str_starts_with($result->outcome, 'existing_') || $result->outcome === 'created_partial_failed'
            ? 'warning'
            : 'status';
        Flux::toast(
            variant: $key === 'warning' ? 'warning' : 'success',
            text: __('settlements.toasts.'.$messageKey, ['label' => $label, 'id' => $result->run->id]),
        );
    }

    private function assertAdmin(): void
    {
        abort_unless(Auth::user()?->isSuperAdmin(), 403);
    }
}
