<?php

namespace App\Modules\DataImport\Application\Services;

use App\Infrastructure\Concurrency\SettlementPeriodLock;
use App\Infrastructure\Reporting\ReportDataVersion;
use App\Modules\Agent\Application\Contracts\AgentImportGateway;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Config\Application\Contracts\CatalogImportGateway;
use App\Modules\Customer\Application\Contracts\CustomerImportGateway;
use App\Modules\DataImport\Domain\ImportBatchStatus;
use App\Modules\DataImport\Domain\ImportProfile;
use App\Modules\DataImport\Domain\ImportRowStatus;
use App\Modules\DataImport\Infrastructure\Models\ImportBatch;
use App\Modules\DataImport\Infrastructure\Models\ImportRow;
use App\Modules\Order\Application\Contracts\OrderImportGateway;
use App\Modules\Reminder\Application\Contracts\FollowupImportGateway;
use App\Modules\Settlement\Application\Contracts\SettlementImportGateway;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class ImportBatchRollback
{
    public function __construct(
        private SettlementImportGateway $settlements,
        private FollowupImportGateway $followups,
        private OrderImportGateway $orders,
        private CustomerImportGateway $customers,
        private AgentImportGateway $agents,
        private CatalogImportGateway $catalog,
        private AuditRecorder $audit,
    ) {}

    public function rollback(ImportBatch $batch, int $userId): void
    {
        app(AccessContextResolver::class)->forUserId($userId)->authorize('imports.historical.rollback');
        if (($batch->kind ?? 'historical') !== 'historical' || ! $batch->canRollback()) {
            throw new RuntimeException('该批次不在允许回滚的 24 小时窗口内。');
        }

        DB::transaction(function () use ($batch, $userId): void {
            // Serialize rollbacks on the batch row first, then re-read the
            // committed state. A concurrent rollback that waited on this row
            // observes RolledBack and fails instead of deleting a second time.
            $lockedBatch = ImportBatch::query()->lockForUpdate()->findOrFail($batch->id);
            if (($lockedBatch->kind ?? 'historical') !== 'historical' || ! $lockedBatch->canRollback() || $lockedBatch->completed_at === null) {
                throw new RuntimeException('该批次已过回滚窗口或状态已改变。');
            }

            // Acquire all agent + consumption-month locks for the imported
            // facts in sorted order before reading blockers or deleting. The
            // batch row lock is always held before period keys; import commit
            // and settlement writers use the same period keys.
            SettlementPeriodLock::lockScopes($this->periodScopes($lockedBatch));

            $blockers = [
                ...$this->settlements->rollbackBlockers($lockedBatch->id, $lockedBatch->completed_at),
                ...$this->followups->rollbackBlockers($lockedBatch->id, $lockedBatch->completed_at),
                ...$this->orders->rollbackBlockers($lockedBatch->id, $lockedBatch->completed_at),
                ...$this->customers->rollbackBlockers($lockedBatch->id, $lockedBatch->completed_at),
                ...$this->agents->rollbackBlockers($lockedBatch->id, $lockedBatch->completed_at),
                ...$this->catalog->rollbackBlockers($lockedBatch->id, $lockedBatch->completed_at),
            ];

            if ($blockers !== []) {
                throw new RuntimeException(__('data_import.rollback_blocked', [
                    'blockers' => implode('、', array_slice($blockers, 0, 50)),
                ]));
            }

            $this->settlements->deleteImportedByBatch($lockedBatch->id);
            $this->followups->deleteImportedByBatch($lockedBatch->id);
            $this->orders->deleteImportedByBatch($lockedBatch->id);
            $this->customers->deleteImportedByBatch($lockedBatch->id);
            $this->agents->deleteImportedByBatch($lockedBatch->id);
            $this->catalog->deleteImportedByBatch($lockedBatch->id);

            $lockedBatch->update([
                'status' => ImportBatchStatus::RolledBack,
                'rolled_back_at' => now(),
                'rolled_back_by' => $userId,
            ]);

            $this->audit->record('回滚历史数据导入', [
                'import_batch_id' => $lockedBatch->id,
            ], $userId);
        }, 3);

        ReportDataVersion::bumpAfterCommit();
    }

    /**
     * Resolve the agent + consumption-month scopes referenced by the batch
     * rows. Rows are the durable import input; the owning gateways re-derive
     * and lock their own table facts before deleting.
     *
     * @return list<string>
     */
    private function periodScopes(ImportBatch $batch): array
    {
        $scopes = [];

        foreach ($this->rows($batch, ImportProfile::CustomerFollowup) as $row) {
            $data = $row->normalized_data ?? [];
            $amount = (int) ($data['amount_krw'] ?? 0);
            if ($amount <= 0
                || $this->nullableString($data['project_name'] ?? null) === null
                || $this->nullableString($data['institution'] ?? null) === null) {
                continue;
            }
            $agentId = $this->agentIdFromCustomerCode($this->nullableString($data['code'] ?? null));
            $scope = $this->orderScope($agentId, $data['occurred_on'] ?? null);
            if ($scope !== null) {
                $scopes[] = $scope;
            }
        }

        foreach ($this->rows($batch, ImportProfile::MonthlyDetail) as $row) {
            $data = $row->normalized_data ?? [];
            $agentId = $this->resolveAgentId($this->nullableString($data['agent_code'] ?? null));
            $scope = $this->orderScope($agentId, $data['occurred_on'] ?? null);
            if ($scope !== null) {
                $scopes[] = $scope;
            }
        }

        foreach ($this->rows($batch, ImportProfile::SettlementSummary) as $row) {
            $data = $row->normalized_data ?? [];
            $agentId = $this->resolveAgentId($this->nullableString($data['agent_code'] ?? null));
            if ($agentId === null) {
                continue;
            }
            array_push(
                $scopes,
                ...$this->periodScopesForRange($agentId, $data['period_start'] ?? null, $data['period_end'] ?? null),
            );
        }

        return $scopes;
    }

    /** @return iterable<int, ImportRow> */
    private function rows(ImportBatch $batch, ImportProfile $profile): iterable
    {
        return $batch->rows()
            ->where('profile', $profile)
            ->where('status', ImportRowStatus::Valid)
            ->orderBy('id')
            ->cursor();
    }

    private function resolveAgentId(?string $code): ?int
    {
        if ($code === null || $code === '') {
            return null;
        }
        try {
            return $this->agents->resolveAgentId($code);
        } catch (\Throwable) {
            return null;
        }
    }

    private function agentIdFromCustomerCode(?string $code): ?int
    {
        if ($code === null || preg_match('/^(.+)-\d{4}$/', $code, $matches) !== 1) {
            return null;
        }

        return $this->resolveAgentId($matches[1]);
    }

    private function orderScope(?int $agentId, mixed $date): ?string
    {
        if ($agentId === null || $agentId < 1 || ! is_string($date) || trim($date) === '') {
            return null;
        }
        try {
            return SettlementPeriodLock::forDate($agentId, $date);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return list<string> */
    private function periodScopesForRange(int $agentId, mixed $start, mixed $end): array
    {
        if (! is_string($start) || ! is_string($end) || trim($start) === '' || trim($end) === '') {
            return [];
        }
        try {
            $from = CarbonImmutable::parse($start, 'Asia/Shanghai')->startOfMonth();
            $to = CarbonImmutable::parse($end, 'Asia/Shanghai')->startOfMonth();
        } catch (\Throwable) {
            return [];
        }
        if ($from->gt($to)) {
            return [];
        }

        $scopes = [];
        for ($month = $from; $month->lte($to); $month = $month->addMonthNoOverflow()) {
            $scopes[] = SettlementPeriodLock::agentMonth($agentId, $month->format('Y-m'));
        }

        return $scopes;
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        return trim((string) $value);
    }
}
