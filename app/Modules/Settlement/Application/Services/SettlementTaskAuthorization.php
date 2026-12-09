<?php

namespace App\Modules\Settlement\Application\Services;

use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Data\AccessContext;
use App\Modules\Auth\Application\Data\SystemOperation;
use App\Modules\Settlement\Infrastructure\Models\SettlementRun;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class SettlementTaskAuthorization
{
    public function __construct(private AccessContextResolver $access) {}

    /** @return array{execution_source: string, permission_snapshot: array<string, mixed>, initiated_by: int|null} */
    public function capture(string $permission): array
    {
        $context = $this->access->current();
        $context->authorize($permission);
        if ($context->systemExecution) {
            if ($permission !== 'settlements.generate') {
                throw new AuthorizationException('Scheduled execution cannot request historical generation.');
            }

            return ['execution_source' => 'system', 'permission_snapshot' => ['system_operation' => SystemOperation::SettlementGeneration->value, 'permission' => $permission, 'task_token' => (string) Str::uuid()], 'initiated_by' => null];
        }
        if ($context->userId === null) {
            throw new AuthorizationException('A manual settlement task requires an employee.');
        }

        return ['execution_source' => 'employee', 'permission_snapshot' => [...$context->toSnapshot(), 'permission' => $permission, 'task_token' => (string) Str::uuid()], 'initiated_by' => $context->userId];
    }

    /** @param array<string, mixed>|null $expectedSnapshot */
    public function execute(SettlementRun $run, Closure $action, ?array $expectedSnapshot = null): mixed
    {
        if ($expectedSnapshot !== null && ($run->permission_snapshot === null || ! AccessContext::snapshotsMatch($run->permission_snapshot, $expectedSnapshot))) {
            // A superseded queue delivery must not mark a newer recovery run as failed.
            throw new AuthorizationException('Settlement queue delivery was superseded.');
        }
        $snapshot = $run->permission_snapshot;
        try {
            if (! is_array($snapshot)) {
                throw new AuthorizationException('Settlement task has no authorization provenance.');
            }
            if ($run->execution_source === 'system') {
                if ($run->initiated_by !== null || count($snapshot) !== 3 || ($snapshot['system_operation'] ?? null) !== SystemOperation::SettlementGeneration->value || ($snapshot['permission'] ?? null) !== 'settlements.generate' || ! is_string($snapshot['task_token'] ?? null)) {
                    throw new AuthorizationException('Invalid scheduled settlement provenance.');
                }
                // The resolver enforces unattended console execution and a fixed capability whitelist.
                $runner = fn (): mixed => $this->access->asSystem(SystemOperation::SettlementGeneration, $action);
            } else {
                if ($run->execution_source !== 'employee') {
                    throw new AuthorizationException('Legacy settlement tasks must be explicitly restarted.');
                }
                $context = $this->access->fromSnapshot($snapshot);
                if ($context->userId !== (int) $run->initiated_by || ! in_array($snapshot['permission'] ?? null, ['settlements.generate', 'settlements.historical.generate', 'settlements.runs.retry', 'settlements.runs.redispatch', 'settlements.recovery.batch'], true)) {
                    throw new AuthorizationException('Settlement task initiator is invalid.');
                }
                $context->authorize($snapshot['permission']);
                $runner = fn (): mixed => $this->access->using($context, $action);
            }
        } catch (AuthorizationException|InvalidArgumentException $exception) {
            $run->update(['status' => 'failed', 'errors' => ['authorization' => ['message_key' => 'permissions.task_revoked', 'parameters' => []]]]);
            throw new AuthorizationException('Settlement task authorization expired.', previous: $exception);
        }

        return $runner();
    }
}
