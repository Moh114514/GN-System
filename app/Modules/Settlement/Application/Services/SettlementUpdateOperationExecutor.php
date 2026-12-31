<?php

namespace App\Modules\Settlement\Application\Services;

use App\Infrastructure\Reporting\ReportDataVersion;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Data\AccessContext;
use App\Modules\Settlement\Application\Exceptions\StructuredSettlementFailure;
use App\Modules\Settlement\Infrastructure\Models\Settlement;
use App\Modules\Settlement\Infrastructure\Models\SettlementRun;
use App\Modules\Settlement\Infrastructure\Models\SettlementUpdateItem;
use App\Modules\Settlement\Infrastructure\Models\SettlementUpdateOperation;
use App\Modules\Settlement\Infrastructure\Models\SettlementUpdatePreview;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Executes one persisted operation item in its own transaction. Every write
 * re-checks the current employee context, period lock, preview fingerprints
 * and business state before touching financial records.
 */
final readonly class SettlementUpdateOperationExecutor
{
    private const FINAL_STATUSES = ['succeeded', 'unchanged', 'stale', 'failed', 'manual'];

    public function __construct(
        private SettlementReconciliationService $reconciliation,
        private SettlementRefreshService $refresh,
        private SettlementSupplementService $supplement,
        private SettlementCalculationService $calculation,
        private AccessContextResolver $access,
    ) {}

    public function execute(int $itemId): void
    {
        $item = SettlementUpdateItem::query()->find($itemId);
        if ($item === null || $this->isFinal($item->status)) {
            return;
        }
        $bumpVersion = false;
        try {
            $result = DB::transaction(function () use ($itemId) {
                $item = SettlementUpdateItem::query()->lockForUpdate()->findOrFail($itemId);
                if ($this->isFinal($item->status)) {
                    return ['status' => $item->status, 'bump' => false];
                }
                $operation = SettlementUpdateOperation::query()->lockForUpdate()->findOrFail($item->operation_id);
                $item->update([
                    'status' => 'processing',
                    'attempts' => (int) $item->attempts + 1,
                    'started_at' => now(),
                    'executed_by' => $operation->actor_id,
                ]);
                if ($operation->status === 'pending') {
                    $operation->update(['status' => 'running', 'started_at' => now()]);
                }
                $preview = $item->preview_token === null
                    ? null
                    : SettlementUpdatePreview::query()->find($item->preview_token);
                if ($preview === null || $preview->expires_at->isPast()) {
                    $status = $this->finishItem($operation, $item, 'stale', 'preview_expired');

                    return ['status' => $status, 'bump' => false];
                }
                if (($preview->payload['fingerprint_version'] ?? null) !== SettlementRowInspector::FINGERPRINT_VERSION) {
                    $status = $this->finishItem($operation, $item, 'stale', 'preview_version_outdated');

                    return ['status' => $status, 'bump' => false];
                }
                $actorId = $operation->actor_id;
                if ($actorId === null) {
                    $status = $this->finishItem($operation, $item, 'failed', 'permission_revoked', 'permissions.task_revoked');

                    return ['status' => $status, 'bump' => false];
                }
                $context = $this->access->forUserId($actorId);
                if (! $context->authenticated) {
                    $status = $this->finishItem($operation, $item, 'failed', 'permission_revoked', 'permissions.task_revoked');

                    return ['status' => $status, 'bump' => false];
                }
                $outcome = $this->access->using($context, fn (): array => $this->executeLocked($operation, $item, $preview, $context));

                return ['status' => $outcome['status'], 'bump' => $outcome['status'] === 'succeeded'];
            }, 3);
            $bumpVersion = (bool) $result['bump'];
        } catch (Throwable $exception) {
            $this->recordFailure($itemId, $exception);
        }
        if ($bumpVersion) {
            ReportDataVersion::bumpAfterCommit();
        }
    }

    public function recordQueueFailure(int $itemId, Throwable $exception): void
    {
        $this->recordFailure($itemId, $exception);
    }

    /** @return array{status: string} */
    private function executeLocked(
        SettlementUpdateOperation $operation,
        SettlementUpdateItem $item,
        SettlementUpdatePreview $preview,
        AccessContext $context,
    ): array {
        $agentId = (int) $item->agent_id;
        $start = CarbonImmutable::parse($preview->period_start);
        $end = CarbonImmutable::parse($preview->period_end);
        $this->calculation->lockPeriod($agentId, $start, $end);

        $run = $preview->settlement_run_id === null
            ? null
            : SettlementRun::query()->lockForUpdate()->find($preview->settlement_run_id);
        if ($preview->settlement_run_id !== null && $run === null) {
            return ['status' => $this->finishItem($operation, $item, 'stale', 'run_missing')];
        }
        if ($run !== null) {
            $run->members()->where('agent_id', $agentId)->lockForUpdate()->first();
        }
        if ($preview->settlement_id !== null) {
            Settlement::query()->lockForUpdate()->find($preview->settlement_id);
        }

        try {
            $row = $this->reconciliation->inspectAgent($start, $end, $agentId, $run);
        } catch (AuthorizationException) {
            return ['status' => $this->finishItem($operation, $item, 'failed', 'permission_revoked', 'permissions.task_revoked')];
        }

        $action = (string) $operation->action;
        $permitted = match ($action) {
            'refresh' => ($row['can']['refresh'] ?? false) === true
                && ($operation->total_items <= 1 || ($row['can']['refresh_batch'] ?? false) === true),
            'supplement' => ($row['can']['supplement'] ?? false) === true,
            'link' => ($row['can']['link'] ?? false) === true,
            default => false,
        };
        if (! $permitted) {
            return ['status' => $this->finishItem($operation, $item, 'failed', 'permission_revoked', 'permissions.task_revoked')];
        }

        $outcomeMatches = $row['outcome_hash'] === $item->after_hash;
        $doneAction = $row['action'] === 'none'
            || ($action === 'link' && ($row['member_canonical']['linked_self'] ?? false) === true);
        if ($outcomeMatches && $doneAction) {
            return ['status' => $this->finishItem($operation, $item, 'unchanged', 'already_applied')];
        }

        $expectedActions = match ($action) {
            'refresh' => ['refresh', 'historical_refresh'],
            'supplement' => ['supplement'],
            'link' => ['link'],
            default => [],
        };
        if (! in_array($row['action'], $expectedActions, true) || $row['input_hash'] !== $item->before_hash) {
            return ['status' => $this->finishItem($operation, $item, 'stale', 'preview_stale')];
        }

        $actorId = (int) $context->userId;
        $auditContext = [
            'operation_id' => (int) $operation->id,
            'operation_item_id' => (int) $item->id,
            'request_id' => (string) $operation->request_id,
            'authorization_source' => 'employee_queue',
        ];
        if ($action === 'refresh') {
            $settlementId = $row['settlement']['id'] ?? null;
            if ($settlementId === null) {
                return ['status' => $this->finishItem($operation, $item, 'stale', 'preview_stale')];
            }
            $settlement = Settlement::query()->lockForUpdate()->findOrFail($settlementId);
            $result = $this->refresh->refreshLocked($settlement, (string) $operation->reason, $actorId, null, $auditContext);
            $this->finishItem($operation, $item, 'succeeded', 'refreshed', null, [], [
                'settlement_id' => (int) $result['settlement']->id,
                'after' => $result['after'],
            ]);

            return ['status' => 'succeeded'];
        }
        if ($run === null) {
            return ['status' => $this->finishItem($operation, $item, 'stale', 'run_missing')];
        }
        if ($action === 'supplement') {
            $result = $this->supplement->supplementLocked($run, $agentId, (string) $operation->reason, $actorId, null, $auditContext);
            $this->finishItem($operation, $item, 'succeeded', 'supplemented', null, [], [
                'settlement_id' => (int) $result['settlement']->id,
                'after' => $result['after'],
            ]);

            return ['status' => 'succeeded'];
        }
        if ($action === 'link') {
            $result = $this->supplement->linkLocked($run, $agentId, (string) $operation->reason, $actorId, null, $auditContext);
            $this->finishItem($operation, $item, 'succeeded', 'linked', null, [], [
                'settlement_id' => (int) $result['settlement']->id,
                'after' => $result['after'],
            ]);

            return ['status' => 'succeeded'];
        }

        return ['status' => $this->finishItem($operation, $item, 'failed', 'invalid_action')];
    }

    /**
     * @param  array<string, scalar>  $errorParameters
     * @param  array<string, mixed>  $resultPayload
     */
    private function finishItem(
        SettlementUpdateOperation $operation,
        SettlementUpdateItem $item,
        string $status,
        string $outcomeCode,
        ?string $errorKey = null,
        array $errorParameters = [],
        array $resultPayload = [],
    ): string {
        $attributes = [
            'status' => $status,
            'outcome_code' => $outcomeCode,
            'error_message_key' => $errorKey,
            'error_parameters' => $errorParameters === [] ? null : $errorParameters,
            'processed_at' => now(),
        ];
        if ($resultPayload !== []) {
            $attributes['after_facts'] = [...((array) ($item->after_facts ?? [])), 'execution_result' => $resultPayload];
        }
        $item->update($attributes);
        $this->refreshOperationStatus($operation);

        return $status;
    }

    private function refreshOperationStatus(SettlementUpdateOperation $operation): void
    {
        $operation = SettlementUpdateOperation::query()->lockForUpdate()->findOrFail($operation->id);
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

    private function recordFailure(int $itemId, Throwable $exception): void
    {
        try {
            DB::transaction(function () use ($itemId, $exception): void {
                $item = SettlementUpdateItem::query()->lockForUpdate()->find($itemId);
                if ($item === null || $this->isFinal($item->status)) {
                    return;
                }
                $operation = SettlementUpdateOperation::query()->lockForUpdate()->findOrFail($item->operation_id);
                if ($exception instanceof AuthorizationException) {
                    $this->finishItem($operation, $item, 'failed', 'permission_revoked', 'permissions.task_revoked');

                    return;
                }
                if ($exception instanceof StructuredSettlementFailure) {
                    $this->finishItem($operation, $item, 'failed', 'business_rule', $exception->messageKey, $exception->parameters);

                    return;
                }
                if ($exception instanceof DomainException) {
                    $conflictKeys = [];
                    foreach (['zh_CN', 'ko_KR'] as $locale) {
                        foreach ([
                            'settlements.errors.supplement_member_exists',
                            'settlements.errors.supplement_settlement_exists',
                            'settlements.errors.link_member_exists',
                        ] as $key) {
                            $conflictKeys[] = __($key, [], $locale);
                        }
                    }
                    if (in_array($exception->getMessage(), $conflictKeys, true)) {
                        $this->classifyConflict($operation, $item);

                        return;
                    }
                    $this->finishItem($operation, $item, 'failed', 'business_rule', 'settlements.reconciliation.errors.item_failed', [
                        'message' => $exception->getMessage(),
                    ]);

                    return;
                }
                $isUnique = $exception instanceof QueryException && ((string) $exception->getCode() === '23505'
                    || str_contains($exception->getMessage(), 'SQLSTATE[23505]'));
                if ($isUnique) {
                    $this->classifyConflict($operation, $item);

                    return;
                }
                $reference = (string) Str::uuid();
                Log::error('Settlement update operation item failed.', [
                    'reference' => $reference,
                    'item_id' => $item->id,
                    'operation_id' => $operation->id,
                    'exception' => $exception,
                ]);
                $this->finishItem($operation, $item, 'failed', 'unexpected', 'settlements.reconciliation.errors.unexpected', [
                    'reference' => $reference,
                ]);
            }, 3);
        } catch (Throwable $loggingFailure) {
            Log::error('Unable to record settlement update item failure.', [
                'item_id' => $itemId,
                'exception' => $loggingFailure,
            ]);
        }
    }

    private function classifyConflict(SettlementUpdateOperation $operation, SettlementUpdateItem $item): void
    {
        $preview = $item->preview_token === null
            ? null
            : SettlementUpdatePreview::query()->find($item->preview_token);
        if ($preview === null || $operation->actor_id === null) {
            $this->finishItem($operation, $item, 'stale', 'conflict_reclassified');

            return;
        }
        $context = $this->access->forUserId($operation->actor_id);
        if (! $context->authenticated) {
            $this->finishItem($operation, $item, 'failed', 'permission_revoked', 'permissions.task_revoked');

            return;
        }
        try {
            $row = $this->access->using($context, fn (): array => $this->reconciliation->inspectAgent(
                CarbonImmutable::parse($preview->period_start),
                CarbonImmutable::parse($preview->period_end),
                (int) $item->agent_id,
                $preview->settlement_run_id === null ? null : SettlementRun::query()->find($preview->settlement_run_id),
            ));
            if ($row['outcome_hash'] === $item->after_hash) {
                $this->finishItem($operation, $item, 'unchanged', 'already_applied_by_other');

                return;
            }
        } catch (Throwable) {
            // Fall through to stale: a conflicting state must be re-previewed.
        }
        $this->finishItem($operation, $item, 'stale', 'conflict_reclassified');
    }

    private function isFinal(string $status): bool
    {
        return in_array($status, self::FINAL_STATUSES, true);
    }
}
