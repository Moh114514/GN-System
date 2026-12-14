<?php

namespace App\Modules\DataImport\Application\Services;

use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Data\AccessContext;
use App\Modules\DataImport\Domain\ImportBatchStatus;
use App\Modules\DataImport\Infrastructure\Models\ImportBatch;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class ImportAuthorization
{
    public function __construct(private AccessContextResolver $access) {}

    /** @return array<string, mixed> */
    public function capture(ImportBatch $batch, string $operation): array
    {
        $context = $this->access->current();
        $prefix = $this->prefix($batch);
        $this->assertOperation($operation);
        $context->authorize($prefix.'.'.$operation);
        $context->authorize($prefix.'.preflight');
        if (! $context->isSuperAdmin() && $context->userId !== (int) $batch->created_by) {
            throw new AuthorizationException('Import batch belongs to another employee.');
        }
        $snapshot = [...$context->toSnapshot(), 'operation' => $operation, 'task_token' => (string) Str::uuid()];
        $batch->update(['permission_snapshot' => $snapshot]);

        return $snapshot;
    }

    /** @param array<string, mixed>|null $snapshot */
    public function execute(ImportBatch $batch, ?array $snapshot, Closure $action): mixed
    {
        if ($snapshot !== null && $batch->permission_snapshot !== null && ! AccessContext::snapshotsMatch($batch->permission_snapshot, $snapshot)) {
            throw new AuthorizationException('Import queue delivery was superseded.');
        }
        try {
            if ($snapshot === null || $batch->permission_snapshot === null) {
                throw new AuthorizationException('Import task has no current authorization provenance.');
            }
            $operation = $snapshot['operation'] ?? null;
            if (! is_string($operation)) {
                throw new AuthorizationException('Import task operation is missing.');
            }
            $this->assertOperation($operation);
            $context = $this->access->fromSnapshot($snapshot);
            $prefix = $this->prefix($batch);
            $context->authorize($prefix.'.'.$operation);
            $context->authorize($prefix.'.preflight');
            if (! $context->isSuperAdmin() && $context->userId !== (int) $batch->created_by) {
                throw new AuthorizationException('Import task actor no longer owns the batch.');
            }

        } catch (AuthorizationException|InvalidArgumentException $exception) {
            $batch->update(['status' => ImportBatchStatus::Failed, 'failure_reason_key' => 'permissions.task_revoked', 'failure_reason_parameters' => [], 'failure_reason' => __('permissions.task_revoked')]);
            throw new AuthorizationException('Import task authorization expired.', previous: $exception);
        }

        return $this->access->using($context, $action);
    }

    private function prefix(ImportBatch $batch): string
    {
        return match ($batch->kind) {
            'historical' => 'imports.historical',
            'reference_configuration' => 'imports.reference',
            default => throw new InvalidArgumentException('Unknown import batch kind.'),
        };
    }

    private function assertOperation(string $operation): void
    {
        if (! in_array($operation, ['upload', 'reparse'], true)) {
            throw new AuthorizationException('Unknown import task operation.');
        }
    }
}
