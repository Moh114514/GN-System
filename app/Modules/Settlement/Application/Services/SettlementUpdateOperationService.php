<?php

namespace App\Modules\Settlement\Application\Services;

use App\Modules\Agent\Application\Contracts\AgentReferenceReader;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Data\AccessContext;
use App\Modules\Settlement\Infrastructure\Models\SettlementUpdateItem;
use App\Modules\Settlement\Infrastructure\Models\SettlementUpdateOperation;
use App\Modules\Settlement\Infrastructure\Models\SettlementUpdatePreview;
use App\Modules\Settlement\Jobs\ExecuteSettlementUpdateItem;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Persistent, idempotent batch settlement update operations.
 */
final readonly class SettlementUpdateOperationService
{
    public function __construct(
        private AccessContextResolver $access,
        private AgentReferenceReader $agentReferences,
    ) {}

    /**
     * @param  array<int, string>  $tokens
     * @return array<string, mixed>
     */
    public function submit(
        string $requestId,
        array $tokens,
        string $reason,
        bool $confirmed = false,
        ?int $retryOfItemId = null,
    ): array {
        $context = $this->access->current();
        if (! $context->allows('settlements.view')) {
            throw new DomainException(__('settlements.reconciliation.errors.scope_changed'));
        }
        $userId = $context->userId;
        if ($userId === null) {
            throw new AuthorizationException('A manual settlement operation requires an employee.');
        }
        $requestId = trim($requestId);
        if ($requestId === '' || strlen($requestId) > 64) {
            throw new DomainException(__('settlements.reconciliation.errors.request_id_required'));
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw new DomainException(__('settlements.refresh.errors.reason_required'));
        }
        if (mb_strlen($reason) > 2000) {
            throw new DomainException(__('settlements.refresh.errors.reason_too_long'));
        }
        $normalizedTokens = [];
        $seenTokens = [];
        foreach ($tokens as $token) {
            $trimmed = trim($token);
            if ($trimmed === '') {
                continue;
            }
            if (isset($seenTokens[$trimmed])) {
                throw new DomainException(__('settlements.reconciliation.errors.duplicate_preview'));
            }
            $seenTokens[$trimmed] = true;
            $normalizedTokens[] = $trimmed;
        }
        sort($normalizedTokens);
        $tokens = $normalizedTokens;
        if ($tokens === []) {
            throw new DomainException(__('settlements.reconciliation.errors.selection_empty'));
        }
        $requestHash = SettlementFactHasher::hash([
            'actor_id' => $userId,
            'tokens' => $tokens,
            'reason' => $reason,
            'confirmed' => $confirmed,
            'retry_of_item_id' => $retryOfItemId,
        ]);
        $existing = SettlementUpdateOperation::query()->where('request_id', $requestId)->first();
        if ($existing !== null) {
            return $this->replay($existing, $userId, $requestHash, $context);
        }

        $previews = SettlementUpdatePreview::query()->whereIn('token', $tokens)->get()->keyBy('token');
        if ($previews->count() !== count($tokens)) {
            throw new DomainException(__('settlements.reconciliation.errors.preview_invalid'));
        }
        $first = null;
        $agents = [];
        $requiresConfirmation = false;
        foreach ($previews as $preview) {
            if ((int) $preview->actor_id !== $userId) {
                throw new AuthorizationException('Preview credentials belong to another actor.');
            }
            $this->assertPreviewVersion($preview);
            if ($preview->consumed_at !== null || $preview->consumed_by_operation_id !== null) {
                throw new DomainException(__('settlements.reconciliation.errors.preview_used'));
            }
            if ($preview->expires_at->isPast()) {
                throw new DomainException(__('settlements.reconciliation.errors.preview_expired'));
            }
            if ($first === null) {
                $first = $preview;
            } elseif ($preview->action !== $first->action
                || $preview->period_start->toDateString() !== $first->period_start->toDateString()
                || $preview->period_end->toDateString() !== $first->period_end->toDateString()
                || $preview->settlement_run_id !== $first->settlement_run_id) {
                throw new DomainException(__('settlements.reconciliation.errors.preview_mismatch'));
            }
            if (isset($agents[(int) $preview->agent_id])) {
                throw new DomainException(__('settlements.reconciliation.errors.preview_mismatch'));
            }
            $agents[(int) $preview->agent_id] = true;
            if (($preview->payload['requires_confirmation'] ?? false) === true) {
                $requiresConfirmation = true;
            }
        }
        if ($first === null) {
            throw new DomainException(__('settlements.reconciliation.errors.selection_empty'));
        }
        foreach ($previews as $preview) {
            $this->assertActionScope($context, (string) $preview->action, count($tokens), (int) $preview->agent_id);
        }
        if ($requiresConfirmation && ! $confirmed) {
            throw new DomainException(__('settlements.reconciliation.errors.confirmation_required'));
        }
        $retryOfByAgent = [];
        if ($retryOfItemId !== null) {
            $original = SettlementUpdateItem::query()->find($retryOfItemId);
            if ($original === null || ! in_array($original->status, ['failed', 'stale'], true)
                || $original->action !== $first->action || count($tokens) !== 1
                || (int) $original->agent_id !== (int) $first->agent_id) {
                throw new DomainException(__('settlements.reconciliation.errors.retry_link_invalid'));
            }
            $originalOperation = SettlementUpdateOperation::query()->find($original->operation_id);
            if ($originalOperation === null) {
                throw new DomainException(__('settlements.reconciliation.errors.retry_link_invalid'));
            }
            $originalItems = SettlementUpdateItem::query()
                ->where('operation_id', $originalOperation->id)
                ->orderBy('agent_id')
                ->get();
            $this->assertOperationReadable($context, $originalOperation, $originalItems);
            if ((string) $originalOperation->action !== (string) $first->action
                || $originalOperation->period_start->toDateString() !== $first->period_start->toDateString()
                || $originalOperation->period_end->toDateString() !== $first->period_end->toDateString()
                || ($originalOperation->settlement_run_id === null ? '' : (string) $originalOperation->settlement_run_id)
                    !== ($first->settlement_run_id === null ? '' : (string) $first->settlement_run_id)) {
                throw new DomainException(__('settlements.reconciliation.errors.retry_link_invalid'));
            }
            $retryOfByAgent[(int) $first->agent_id] = (int) $original->id;
        }

        return $this->createAndDispatchOperation(
            $requestId,
            $requestHash,
            $reason,
            $userId,
            $previews,
            $retryOfByAgent,
            $context,
        );
    }

    /**
     * Retry a selected subset of failed/stale items from an existing operation.
     * Each new item keeps its own retry_of_item_id; original items are immutable.
     *
     * @param  array<int, mixed>  $itemIds
     * @param  array<int, mixed>  $tokens
     * @return array<string, mixed>
     */
    public function retryFailedItems(
        string $requestId,
        int $originalOperationId,
        array $itemIds,
        array $tokens,
        string $reason,
        bool $confirmed = false,
    ): array {
        $context = $this->access->current();
        if (! $context->allows('settlements.view')) {
            throw new DomainException(__('settlements.reconciliation.errors.scope_changed'));
        }
        $userId = $context->userId;
        if ($userId === null) {
            throw new AuthorizationException('A manual settlement operation requires an employee.');
        }
        $requestId = trim($requestId);
        if ($requestId === '' || strlen($requestId) > 64) {
            throw new DomainException(__('settlements.reconciliation.errors.request_id_required'));
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw new DomainException(__('settlements.refresh.errors.reason_required'));
        }
        if (mb_strlen($reason) > 2000) {
            throw new DomainException(__('settlements.refresh.errors.reason_too_long'));
        }
        if ($itemIds === [] || $tokens === []) {
            throw new DomainException(__('settlements.reconciliation.errors.selection_empty'));
        }
        $tokenList = [];
        $seenTokens = [];
        foreach ($tokens as $token) {
            if (! is_string($token)) {
                throw new DomainException(__('settlements.reconciliation.errors.retry_link_invalid'));
            }
            $trimmed = trim($token);
            if ($trimmed === '') {
                continue;
            }
            if (isset($seenTokens[$trimmed])) {
                throw new DomainException(__('settlements.reconciliation.errors.duplicate_preview'));
            }
            $seenTokens[$trimmed] = true;
            $tokenList[] = $trimmed;
        }
        sort($tokenList);
        if ($tokenList === []) {
            throw new DomainException(__('settlements.reconciliation.errors.retry_link_invalid'));
        }
        $normalizedIds = [];
        foreach ($itemIds as $rawId) {
            if (is_int($rawId)) {
                $id = $rawId;
            } elseif (is_string($rawId) && ctype_digit($rawId)) {
                $id = (int) $rawId;
            } else {
                throw new DomainException(__('settlements.reconciliation.errors.retry_link_invalid'));
            }
            if ($id <= 0) {
                throw new DomainException(__('settlements.reconciliation.errors.retry_link_invalid'));
            }
            $normalizedIds[] = $id;
        }
        if (count($normalizedIds) !== count(array_unique($normalizedIds))
            || count($normalizedIds) !== count($tokenList)) {
            throw new DomainException(__('settlements.reconciliation.errors.retry_link_invalid'));
        }

        $originalOperation = SettlementUpdateOperation::query()->find($originalOperationId);
        if ($originalOperation === null) {
            throw new DomainException(__('settlements.reconciliation.errors.retry_link_invalid'));
        }
        $allOriginalItems = SettlementUpdateItem::query()
            ->where('operation_id', $originalOperation->id)
            ->orderBy('agent_id')
            ->get();
        $this->assertOperationReadable($context, $originalOperation, $allOriginalItems);

        $requestedItemsById = SettlementUpdateItem::query()->whereIn('id', $normalizedIds)->get()
            ->keyBy(static fn (SettlementUpdateItem $item): int => (int) $item->id);
        $retryMap = [];
        foreach ($normalizedIds as $id) {
            $item = $requestedItemsById->get($id);
            if (! $item instanceof SettlementUpdateItem) {
                throw new DomainException(__('settlements.reconciliation.errors.retry_link_invalid'));
            }
            $retryMap[(int) $item->agent_id] = $id;
        }
        if (count($retryMap) !== count($normalizedIds)) {
            throw new DomainException(__('settlements.reconciliation.errors.retry_link_invalid'));
        }
        ksort($retryMap);
        $requestHash = SettlementFactHasher::hash([
            'actor_id' => $userId,
            'original_operation_id' => (int) $originalOperation->id,
            'tokens' => $tokenList,
            'reason' => $reason,
            'confirmed' => $confirmed,
            'retry_of_item_id' => null,
            'retry_map' => $retryMap,
        ]);
        $existing = SettlementUpdateOperation::query()->where('request_id', $requestId)->first();
        if ($existing !== null) {
            return $this->replay($existing, $userId, $requestHash, $context);
        }

        $previews = SettlementUpdatePreview::query()->whereIn('token', $tokenList)->get()->keyBy('token');
        if ($previews->count() !== count($tokenList)) {
            throw new DomainException(__('settlements.reconciliation.errors.preview_invalid'));
        }
        $previewByAgent = [];
        $requiresConfirmation = false;
        foreach ($previews as $preview) {
            if ((int) $preview->actor_id !== $userId) {
                throw new AuthorizationException('Preview credentials belong to another actor.');
            }
            $this->assertPreviewVersion($preview);
            if ($preview->consumed_at !== null || $preview->consumed_by_operation_id !== null) {
                throw new DomainException(__('settlements.reconciliation.errors.preview_used'));
            }
            if ($preview->expires_at->isPast()) {
                throw new DomainException(__('settlements.reconciliation.errors.preview_expired'));
            }
            if ((string) $preview->action !== (string) $originalOperation->action
                || $preview->period_start->toDateString() !== $originalOperation->period_start->toDateString()
                || $preview->period_end->toDateString() !== $originalOperation->period_end->toDateString()
                || ($preview->settlement_run_id === null ? '' : (string) $preview->settlement_run_id)
                    !== ($originalOperation->settlement_run_id === null ? '' : (string) $originalOperation->settlement_run_id)) {
                throw new DomainException(__('settlements.reconciliation.errors.retry_link_invalid'));
            }
            if (isset($previewByAgent[(int) $preview->agent_id])) {
                throw new DomainException(__('settlements.reconciliation.errors.retry_link_invalid'));
            }
            $previewByAgent[(int) $preview->agent_id] = $preview;
            if (($preview->payload['requires_confirmation'] ?? false) === true) {
                $requiresConfirmation = true;
            }
        }
        $selectedOriginalItems = [];
        foreach ($requestedItemsById as $id => $item) {
            if ((int) $item->operation_id !== (int) $originalOperation->id
                || (string) $item->action !== (string) $originalOperation->action
                || ! in_array((string) $item->status, ['failed', 'stale'], true)) {
                throw new DomainException(__('settlements.reconciliation.errors.retry_link_invalid'));
            }
            $selectedOriginalItems[(int) $item->agent_id] = $item;
        }
        if (count($selectedOriginalItems) !== count($normalizedIds)) {
            throw new DomainException(__('settlements.reconciliation.errors.retry_link_invalid'));
        }
        $previewAgents = array_keys($previewByAgent);
        $selectedAgents = array_keys($selectedOriginalItems);
        sort($previewAgents);
        sort($selectedAgents);
        if ($previewAgents !== $selectedAgents) {
            throw new DomainException(__('settlements.reconciliation.errors.retry_link_invalid'));
        }
        foreach ($previewByAgent as $agentId => $preview) {
            $item = $selectedOriginalItems[$agentId] ?? null;
            if ($item === null
                || (int) $preview->agent_id !== $agentId
                || (string) $preview->action !== (string) $item->action) {
                throw new DomainException(__('settlements.reconciliation.errors.retry_link_invalid'));
            }
            $this->assertActionScope($context, (string) $preview->action, count($normalizedIds), $agentId);
        }
        if ($requiresConfirmation && ! $confirmed) {
            throw new DomainException(__('settlements.reconciliation.errors.confirmation_required'));
        }

        return $this->createAndDispatchOperation(
            $requestId,
            $requestHash,
            $reason,
            $userId,
            $previews,
            $retryMap,
            $context,
        );
    }

    /** @return array<string, mixed> */
    public function results(int $operationId): array
    {
        $context = $this->access->current();
        if (! $context->allows('settlements.view')) {
            throw new DomainException(__('settlements.reconciliation.errors.scope_changed'));
        }
        $operation = SettlementUpdateOperation::query()->find($operationId);
        if ($operation === null) {
            throw new DomainException(__('settlements.reconciliation.errors.scope_changed'));
        }

        return $this->resultsForOperation($operation, $context);
    }

    /** @return array<string, int> */
    public function reconcileAbandoned(): array
    {
        $result = ['redispatched' => 0, 'timed_out' => 0];
        $pendingBefore = CarbonImmutable::now()->subMinutes(2);
        $stalePending = SettlementUpdateItem::query()
            ->where('status', 'pending')
            ->where('created_at', '<=', $pendingBefore)
            ->orderBy('id')
            ->limit(100)
            ->pluck('id');
        foreach ($stalePending as $itemId) {
            ExecuteSettlementUpdateItem::dispatch((int) $itemId);
            $result['redispatched']++;
        }
        $timeoutMinutes = max(1, (int) config('settlements.operation_item_timeout_minutes', 15));
        $processingBefore = CarbonImmutable::now()->subMinutes($timeoutMinutes);
        $staleProcessing = SettlementUpdateItem::query()
            ->where('status', 'processing')
            ->where(function ($query) use ($processingBefore): void {
                $query->where('started_at', '<=', $processingBefore)->orWhereNull('started_at');
            })
            ->orderBy('id')
            ->limit(100)
            ->pluck('id');
        foreach ($staleProcessing as $itemId) {
            DB::transaction(function () use ($itemId, &$result): void {
                $item = SettlementUpdateItem::query()->lockForUpdate()->find($itemId);
                if ($item === null || $item->status !== 'processing') {
                    return;
                }
                $item->update([
                    'status' => 'failed',
                    'outcome_code' => 'interrupted_timeout',
                    'error_message_key' => 'settlements.reconciliation.errors.interrupted_timeout',
                    'error_parameters' => null,
                    'processed_at' => now(),
                ]);
                $operation = SettlementUpdateOperation::query()->lockForUpdate()->find($item->operation_id);
                if ($operation !== null) {
                    $this->refreshOperationStatus($operation);
                }
                $result['timed_out']++;
            }, 3);
        }

        return $result;
    }

    /**
     * @param  Collection<string, SettlementUpdatePreview>  $previews
     * @param  array<int, int>  $retryOfByAgent
     * @return array<string, mixed>
     */
    private function createAndDispatchOperation(
        string $requestId,
        string $requestHash,
        string $reason,
        int $userId,
        Collection $previews,
        array $retryOfByAgent,
        AccessContext $context,
    ): array {
        $first = $previews->first();
        if (! $first instanceof SettlementUpdatePreview) {
            throw new DomainException(__('settlements.reconciliation.errors.selection_empty'));
        }
        $created = false;
        $operation = null;
        $itemIds = [];
        try {
            DB::transaction(function () use (&$operation, &$itemIds, &$created, $requestId, $requestHash, $reason, $userId, $previews, $retryOfByAgent, $first): void {
                $operation = SettlementUpdateOperation::query()->create([
                    'period_start' => $first->period_start,
                    'period_end' => $first->period_end,
                    'settlement_run_id' => $first->settlement_run_id,
                    'action' => $first->action,
                    'actor_id' => $userId,
                    'request_id' => $requestId,
                    'request_hash' => $requestHash,
                    'reason' => $reason,
                    'status' => 'pending',
                    'total_items' => $previews->count(),
                    'queued_at' => now(),
                ]);
                foreach ($previews->sortBy(static fn (SettlementUpdatePreview $p): int => (int) $p->agent_id) as $preview) {
                    $row = is_array($preview->payload['row'] ?? null) ? $preview->payload['row'] : [];
                    $item = SettlementUpdateItem::query()->create([
                        'operation_id' => $operation->id,
                        'agent_id' => (int) $preview->agent_id,
                        'action' => $preview->action,
                        'target_settlement_id' => $preview->settlement_id,
                        'preview_token' => $preview->token,
                        'before_hash' => $preview->before_hash,
                        'after_hash' => $preview->after_hash,
                        'before_facts' => is_array($row['before'] ?? null) ? $row['before'] : null,
                        'after_facts' => is_array($row['after'] ?? null) ? $row['after'] : null,
                        'diff' => is_array($row['changes'] ?? null) ? [
                            'changes' => $row['changes'],
                            'delta' => $row['delta'] ?? null,
                            'issues' => $row['issues'] ?? [],
                        ] : null,
                        'status' => 'pending',
                        'created_by' => $userId,
                        'retry_of_item_id' => $retryOfByAgent[(int) $preview->agent_id] ?? null,
                    ]);
                    $itemIds[] = (int) $item->id;
                    $preview->update([
                        'consumed_at' => now(),
                        'consumed_by_operation_id' => $operation->id,
                    ]);
                }
                $created = true;
            }, 3);
        } catch (QueryException $exception) {
            if ($this->isUniqueViolation($exception)) {
                $existing = SettlementUpdateOperation::query()->where('request_id', $requestId)->first();
                if ($existing !== null) {
                    return $this->replay($existing, $userId, $requestHash, $context);
                }
            }
            throw $exception;
        }
        if ($created && $operation !== null) {
            foreach ($itemIds as $itemId) {
                ExecuteSettlementUpdateItem::dispatch($itemId);
            }

            return $this->resultsForOperation($operation->refresh(), $context);
        }

        throw new DomainException(__('settlements.reconciliation.errors.submit_failed'));
    }

    /** @return array<string, mixed> */
    private function replay(
        SettlementUpdateOperation $existing,
        int $userId,
        string $requestHash,
        ?AccessContext $context = null,
    ): array {
        if ((int) $existing->actor_id !== $userId || ! hash_equals((string) $existing->request_hash, $requestHash)) {
            throw new DomainException(__('settlements.reconciliation.errors.idempotency_conflict'));
        }

        return [...$this->resultsForOperation($existing, $context), 'replayed' => true];
    }

    /** @return array<string, mixed> */
    private function resultsForOperation(SettlementUpdateOperation $operation, ?AccessContext $context = null): array
    {
        $context ??= $this->access->current();
        $items = SettlementUpdateItem::query()->where('operation_id', $operation->id)->orderBy('agent_id')->get();
        $this->assertOperationReadable($context, $operation, $items);
        $agentIds = $items->pluck('agent_id')->map(static fn ($id): int => (int) $id)->unique()->values()->all();
        $agents = $agentIds === [] ? [] : $this->agentReferences->agentsByIds($agentIds);

        return [
            'replayed' => false,
            'operation' => [
                'id' => (int) $operation->id,
                'action' => (string) $operation->action,
                'period_start' => $operation->period_start->toDateString(),
                'period_end' => $operation->period_end->toDateString(),
                'settlement_run_id' => $operation->settlement_run_id,
                'actor_id' => $operation->actor_id === null ? null : (int) $operation->actor_id,
                'request_id' => (string) $operation->request_id,
                'reason' => (string) $operation->reason,
                'status' => (string) $operation->status,
                'counts' => [
                    'total' => (int) $operation->total_items,
                    'succeeded' => (int) $operation->succeeded_items,
                    'unchanged' => (int) $operation->unchanged_items,
                    'stale' => (int) $operation->stale_items,
                    'failed' => (int) $operation->failed_items,
                    'manual' => (int) $operation->manual_items,
                ],
                'queued_at' => $operation->queued_at?->toIso8601String(),
                'started_at' => $operation->started_at?->toIso8601String(),
                'completed_at' => $operation->completed_at?->toIso8601String(),
            ],
            'items' => $items->map(static fn (SettlementUpdateItem $item): array => [
                'id' => (int) $item->id,
                'agent_id' => (int) $item->agent_id,
                'agent_code' => (string) ($agents[(int) $item->agent_id]['code'] ?? ''),
                'agent_name' => (string) ($agents[(int) $item->agent_id]['name'] ?? __('settlements.labels.unknown_agent').' #'.$item->agent_id),
                'action' => (string) $item->action,
                'target_settlement_id' => $item->target_settlement_id === null ? null : (int) $item->target_settlement_id,
                'status' => (string) $item->status,
                'outcome_code' => $item->outcome_code,
                'error_message_key' => $item->error_message_key,
                'error_parameters' => $item->error_parameters ?? [],
                'before_facts' => $item->before_facts,
                'after_facts' => $item->after_facts,
                'diff' => $item->diff,
                'attempts' => (int) $item->attempts,
                'processed_at' => $item->processed_at?->toIso8601String(),
            ])->all(),
        ];
    }

    /**
     * @param  Collection<int, SettlementUpdateItem>  $items
     */
    private function assertOperationReadable(AccessContext $context, SettlementUpdateOperation $operation, Collection $items): void
    {
        if (! $context->isSuperAdmin()
            && ($context->userId === null || (int) $context->userId !== (int) $operation->actor_id)) {
            throw new AuthorizationException('Operation results belong to another actor.');
        }
        if (! $context->allows('settlements.view')) {
            throw new DomainException(__('settlements.reconciliation.errors.scope_changed'));
        }
        $action = (string) $operation->action;
        $itemCount = max(1, (int) $operation->total_items, $items->count());
        foreach ($items as $item) {
            $this->assertActionScope($context, $action, $itemCount, (int) $item->agent_id);
        }
    }

    private function assertActionScope(AccessContext $context, string $action, int $itemCount, int $agentId): void
    {
        if (! $context->canAccess('settlements.view', agentId: $agentId)) {
            throw new DomainException(__('settlements.reconciliation.errors.scope_changed'));
        }
        $permissions = match ($action) {
            'refresh' => $itemCount > 1
                ? ['settlements.refresh', 'settlements.refresh.batch']
                : ['settlements.refresh'],
            'supplement', 'link' => ['settlements.runs.supplement'],
            default => [],
        };
        foreach ($permissions as $permission) {
            if (! $context->canAccess($permission, agentId: $agentId)) {
                throw new DomainException(__('settlements.reconciliation.errors.scope_changed'));
            }
        }
    }

    private function assertPreviewVersion(SettlementUpdatePreview $preview): void
    {
        $version = $preview->payload['fingerprint_version'] ?? null;
        if ($version !== SettlementRowInspector::FINGERPRINT_VERSION) {
            throw new DomainException(__('settlements.reconciliation.errors.preview_version_outdated'));
        }
    }

    private function refreshOperationStatus(SettlementUpdateOperation $operation): void
    {
        $items = SettlementUpdateItem::query()->where('operation_id', $operation->id)->get(['status']);
        $counts = [];
        foreach (['pending', 'processing', 'succeeded', 'unchanged', 'stale', 'failed', 'manual'] as $status) {
            $counts[$status] = $items->where('status', $status)->count();
        }
        $inProgress = $counts['pending'] + $counts['processing'];
        $successful = $counts['succeeded'] + $counts['unchanged'];
        $unsuccessful = $counts['failed'] + $counts['stale'] + $counts['manual'];
        $status = match (true) {
            $inProgress > 0 && $counts['processing'] > 0 => 'running',
            $inProgress > 0 => 'pending',
            $unsuccessful === 0 => 'completed',
            $successful > 0 => 'partial_success',
            default => 'failed',
        };
        $operation->update([
            'status' => $status,
            'total_items' => $items->count(),
            'succeeded_items' => $counts['succeeded'],
            'unchanged_items' => $counts['unchanged'],
            'stale_items' => $counts['stale'],
            'failed_items' => $counts['failed'],
            'manual_items' => $counts['manual'],
            'completed_at' => $inProgress > 0 ? null : now(),
        ]);
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return (string) $exception->getCode() === '23505'
            || str_contains($exception->getMessage(), 'SQLSTATE[23505]');
    }
}
