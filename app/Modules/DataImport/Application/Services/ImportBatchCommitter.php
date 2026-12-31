<?php

namespace App\Modules\DataImport\Application\Services;

use App\Infrastructure\Concurrency\SettlementPeriodLock;
use App\Infrastructure\Reporting\ReportDataVersion;
use App\Modules\Agent\Application\Contracts\AgentImportGateway;
use App\Modules\Agent\Application\Data\AgentImportData;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Config\Application\Contracts\CatalogImportGateway;
use App\Modules\Customer\Application\Contracts\CustomerImportGateway;
use App\Modules\Customer\Application\Data\CustomerImportData;
use App\Modules\DataImport\Application\Exceptions\DryRunRollback;
use App\Modules\DataImport\Domain\ImportBatchStatus;
use App\Modules\DataImport\Domain\ImportProfile;
use App\Modules\DataImport\Domain\ImportRowStatus;
use App\Modules\DataImport\Infrastructure\Models\ImportBatch;
use App\Modules\DataImport\Infrastructure\Models\ImportRow;
use App\Modules\Order\Application\Contracts\OrderImportGateway;
use App\Modules\Order\Application\Data\OrderImportData;
use App\Modules\Reminder\Application\Contracts\FollowupImportGateway;
use App\Modules\Reminder\Application\Data\FollowupImportData;
use App\Modules\Settlement\Application\Contracts\SettlementImportGateway;
use App\Modules\Settlement\Application\Data\CommissionImportData;
use App\Modules\Settlement\Application\Data\SettlementImportData;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class ImportBatchCommitter
{
    public function __construct(
        private CatalogImportGateway $catalog,
        private AgentImportGateway $agents,
        private CustomerImportGateway $customers,
        private OrderImportGateway $orders,
        private FollowupImportGateway $followups,
        private SettlementImportGateway $settlements,
        private AuditRecorder $audit,
        private ImportIssueRecorder $issues,
        private ImportStageTracker $stages,
    ) {}

    public function dryRun(ImportBatch $batch, int $limit = 100): void
    {
        $this->stages->update($batch, 'dry_run', 'running');
        try {
            if (($batch->kind ?? 'historical') !== 'historical' || $batch->status !== ImportBatchStatus::Validated) {
                throw new RuntimeException('只有已验证批次可以执行事务预演。');
            }
            $this->assertCurrentParserVersion($batch);
            $this->assertNoDuplicateSettlementSummaries($batch);

            DB::transaction(function () use ($batch, $limit): void {
                $includedIds = $batch->rows()
                    ->where('status', ImportRowStatus::Valid)
                    ->orderBy('id')
                    ->limit($limit)
                    ->pluck('id');

                $batch->rows()
                    ->where('status', ImportRowStatus::Valid)
                    ->whereNotIn('id', $includedIds)
                    ->update(['status' => ImportRowStatus::Ignored]);

                $lockedScopes = SettlementPeriodLock::lockScopes($this->periodScopes($batch));
                $this->commitAgents($batch);
                $lockedScopes = SettlementPeriodLock::lockScopes([...$lockedScopes, ...$this->periodScopes($batch)]);
                $this->commitCustomers($batch);
                $this->commitMonthlyDetails($batch);
                $this->commitSettlements($batch);
                $this->settlements->materializeHistoricalItems($batch->id);

                throw new DryRunRollback;
            });
        } catch (DryRunRollback) {
            $summary = $batch->summary ?? [];
            $summary['dry_run_rows'] = min($batch->valid_rows, $limit);
            $summary['dry_run_completed_at'] = now()->toIso8601String();
            $summary['stages']['dry_run'] = [
                'status' => 'passed',
                'passed_rows' => min($batch->valid_rows, $limit),
            ];
            $batch->update(['summary' => $summary]);
        } catch (\Throwable $exception) {
            $this->issues->record($batch, 'dry_run', 'error', 'dry_run_failed', $exception->getMessage(), null, null, null, [
                'exception' => $exception::class,
            ]);
            $this->issues->markBatchFailure($batch, 'dry_run_failed', $exception->getMessage());
            $this->stages->update($batch, 'dry_run', 'failed', ['issue_count' => 1]);
            throw $exception;
        }
    }

    public function commit(ImportBatch $batch): void
    {
        app(AccessContextResolver::class)->forUserId($batch->created_by)->authorize('imports.historical.commit');
        try {
            if (($batch->kind ?? 'historical') !== 'historical' || $batch->status !== ImportBatchStatus::Validated) {
                throw new RuntimeException('只有零错误、零待处理项的已验证批次可以正式导入。');
            }
            $this->assertCurrentParserVersion($batch);
            $this->assertNoDuplicateSettlementSummaries($batch);

            $this->assertDryRunPassed($batch);
            $batch->update(['status' => ImportBatchStatus::Committing]);
            $this->stages->update($batch, 'commit', 'running');
            DB::transaction(function () use ($batch): void {
                $lockedBatch = ImportBatch::query()->lockForUpdate()->findOrFail($batch->id);
                if ($lockedBatch->status !== ImportBatchStatus::Committing) {
                    throw new RuntimeException('只有零错误、零待处理项的已验证批次可以正式导入。');
                }

                // Lock order: batch row -> agent + consumption-month keys ->
                // business rows. Existing agents are resolved before they are
                // touched; newly created agents are resolved and locked right
                // after commitAgents. Import rollback uses the same order.
                $lockedScopes = SettlementPeriodLock::lockScopes($this->periodScopes($batch));
                $this->commitAgents($batch);
                $lockedScopes = SettlementPeriodLock::lockScopes([...$lockedScopes, ...$this->periodScopes($batch)]);

                $this->commitCustomers($batch);
                $this->commitMonthlyDetails($batch);
                $this->commitSettlements($batch);
                $this->settlements->materializeHistoricalItems($batch->id);

                $completedAt = now();
                $batch->update([
                    'status' => ImportBatchStatus::Completed,
                    'completed_at' => $completedAt,
                    'rollback_expires_at' => $completedAt->copy()->addHours((int) config('data-import.rollback_hours', 24)),
                ]);

                $this->audit->record('完成历史数据导入', [
                    'import_batch_id' => $batch->id,
                    'valid_rows' => $batch->valid_rows,
                ], $batch->created_by);
            }, 3);
            ReportDataVersion::bumpAfterCommit();
            $this->stages->update($batch, 'commit', 'passed', ['passed_rows' => $batch->valid_rows]);
        } catch (\Throwable $exception) {
            $code = $exception instanceof QueryException ? 'database_constraint_exception' : 'commit_failed';
            $this->issues->record($batch, 'commit', 'error', $code, $exception->getMessage(), null, null, null, [
                'exception' => $exception::class,
            ]);
            $this->issues->markBatchFailure($batch, $code, $exception->getMessage());
            $this->stages->update($batch, 'commit', 'failed', ['issue_count' => 1]);
            $batch->update([
                'status' => ImportBatchStatus::Failed,
            ]);

            throw $exception;
        }
    }

    private function assertCurrentParserVersion(ImportBatch $batch): void
    {
        if ($batch->requiresReparseForCurrentParser()) {
            throw new RuntimeException(__('imports.errors.parser_version_outdated'));
        }
    }

    private function assertNoDuplicateSettlementSummaries(ImportBatch $batch): void
    {
        $groups = [];
        $rows = $batch->rows()
            ->with('file')
            ->where('profile', ImportProfile::SettlementSummary)
            ->where('status', ImportRowStatus::Valid)
            ->orderBy('id')
            ->get();

        foreach ($rows as $row) {
            $data = $row->normalized_data ?? [];
            $agentCode = $this->nullableString($data['agent_code'] ?? null);
            $periodStart = $this->carbon($data['period_start'] ?? null);
            $periodEnd = $this->carbon($data['period_end'] ?? null);
            if ($agentCode === null || $periodStart === null || $periodEnd === null) {
                continue;
            }
            $agentId = $this->agents->resolveAgentId($agentCode);
            $canonicalAgentKey = $agentId !== null ? 'id:'.$agentId : 'code:'.$agentCode;
            $periodLabel = (string) ($data['settlement_period'] ?? $periodStart->format('Y-m'));
            $key = "{$canonicalAgentKey}|{$periodStart->toDateString()}|{$periodEnd->toDateString()}";
            $groups[$key][] = [
                'agent_code' => $agentCode,
                'period' => $periodLabel,
                'location' => $this->formatRowLocation($row),
            ];
        }

        foreach ($groups as $entries) {
            if (count($entries) < 2) {
                continue;
            }

            throw new RuntimeException(__('imports.errors.duplicate_settlement_summary', [
                'agent_code' => $entries[0]['agent_code'],
                'period' => $entries[0]['period'],
                'locations' => implode('、', array_column($entries, 'location')),
            ]));
        }
    }

    private function formatRowLocation(ImportRow $row): string
    {
        $fileName = $row->file->original_name ?? 'unknown';
        $sheetName = $row->sheet_name ?: __('imports.historical.tables.default_sheet');

        return "{$fileName} / {$sheetName} #{$row->source_row}";
    }

    private function assertDryRunPassed(ImportBatch $batch): void
    {
        $status = $batch->summary['stages']['dry_run']['status'] ?? null;
        if ($status !== 'passed') {
            throw new RuntimeException('正式导入前必须完成并通过事务预演。');
        }
    }

    private function commitAgents(ImportBatch $batch): void
    {
        foreach ($this->rows($batch, ImportProfile::AgentArchive) as $row) {
            $data = $row->normalized_data ?? [];
            $this->agents->upsertAgent(new AgentImportData(
                code: (string) $data['source_code'],
                name: (string) $data['name'],
                businessRole: (string) ($data['business_role'] ?? ''),
                contactName: $this->nullableString($data['contact_name'] ?? null),
                contactValue: $this->nullableString($data['contact_value'] ?? null),
                policySystem: $this->nullableString($data['policy_system'] ?? null),
                policyGrade: $this->nullableString($data['policy_grade'] ?? null),
                gradeEffectiveMonth: $this->carbon($data['grade_effective_month'] ?? null),
                cooperationStartedOn: $this->carbon($data['cooperation_started_on'] ?? null),
                cooperationStatus: (string) ($data['cooperation_status'] ?? 'active'),
                notes: $this->nullableString($data['notes'] ?? null),
                contractNumber: $this->nullableString($data['contract_number'] ?? null),
                contractValidFrom: $this->carbon($data['contract_valid_from'] ?? null),
                contractValidUntil: $this->carbon($data['contract_valid_until'] ?? null),
                importBatchId: $batch->id,
            ));
        }
    }

    private function commitCustomers(ImportBatch $batch): void
    {
        foreach ($this->rows($batch, ImportProfile::CustomerFollowup) as $row) {
            $data = $row->normalized_data ?? [];
            $code = $this->requiredString($data, 'code');
            $agentId = $this->agentIdFromCustomerCode($code);

            if ($this->customers->resolveCustomerId($code) === null) {
                $candidates = $this->customers->duplicateCandidateIds(
                    $this->nullableString($data['contact'] ?? null),
                    $this->nullableString($data['identity_document'] ?? null),
                );

                if ($candidates !== []) {
                    throw new RuntimeException("客户 {$code} 存在疑似重复记录，必须先人工确认。");
                }
            }

            $customerId = $this->customers->upsertCustomer(new CustomerImportData(
                code: $code,
                legacyCode: $this->nullableString($data['legacy_code'] ?? null),
                name: $this->requiredString($data, 'name'),
                gender: $this->nullableString($data['gender'] ?? null),
                birthDate: $this->carbon($data['birth_date'] ?? null),
                sourceAgentId: $agentId,
                statusName: $this->nullableString($data['status'] ?? null),
                wechatAddedOn: $this->carbon($data['wechat_added_on'] ?? null),
                contactValue: $this->nullableString($data['contact'] ?? null),
                identityDocument: $this->nullableString($data['identity_document'] ?? null),
                projectIntention: $this->nullableString($data['project_intention'] ?? null),
                notes: $this->nullableString($data['notes'] ?? null),
                importBatchId: $batch->id,
            ));

            $orderId = null;
            $amountKrw = (int) ($data['amount_krw'] ?? 0);
            $projectName = $this->nullableString($data['project_name'] ?? null);
            $institutionName = $this->nullableString($data['institution'] ?? null);
            if ($amountKrw > 0 && $projectName !== null && $institutionName !== null) {
                $orderId = $this->importCompletedOrder($batch, $row, $data, $customerId, $agentId);
            }

            foreach ([
                'day_1' => $data['followup_day_1'] ?? null,
                'day_7' => $data['followup_day_7'] ?? null,
                'day_30' => $data['followup_day_30'] ?? null,
            ] as $type => $content) {
                if ($this->nullableString($content) !== null) {
                    $this->followups->record(new FollowupImportData(
                        customerId: $customerId,
                        orderId: $orderId,
                        type: $type,
                        followedUpOn: $this->carbon($data['followup_on'] ?? null),
                        content: (string) $content,
                        importBatchId: $batch->id,
                    ));
                }
            }
        }
    }

    private function commitMonthlyDetails(ImportBatch $batch): void
    {
        foreach ($this->rows($batch, ImportProfile::MonthlyDetail) as $row) {
            $data = $row->normalized_data ?? [];
            $agentCode = $this->requiredString($data, 'agent_code');
            $agentId = $this->agents->resolveAgentId($agentCode);
            if ($agentId === null) {
                throw new RuntimeException("找不到代理商：{$agentCode}");
            }

            $customerCode = $this->requiredString($data, 'customer_code');
            $customerId = $this->customers->resolveCustomerId($customerCode);
            if ($customerId === null) {
                $customerId = $this->customers->upsertCustomer(new CustomerImportData(
                    code: $customerCode,
                    legacyCode: null,
                    name: $this->requiredString($data, 'customer_name'),
                    gender: null,
                    birthDate: null,
                    sourceAgentId: $agentId,
                    statusName: null,
                    wechatAddedOn: null,
                    contactValue: $this->nullableString($data['contact'] ?? null),
                    identityDocument: null,
                    projectIntention: $this->nullableString($data['project_name'] ?? null),
                    notes: '由历史月明细补建',
                    importBatchId: $batch->id,
                ));
            }

            $this->importCompletedOrder($batch, $row, $data, $customerId, $agentId);
        }
    }

    /** @param array<string, mixed> $data */
    private function importCompletedOrder(ImportBatch $batch, ImportRow $row, array $data, int $customerId, int $agentId): int
    {
        $errors = HistoricalOrderFacts::errors($data);
        if ($errors !== []) {
            throw new RuntimeException(__('data_import.historical_order_error', ['row' => $row->source_row, 'errors' => implode(' ', $errors)]));
        }

        $institution = $this->requiredString($data, 'institution');
        $orderAmount = (int) $data['amount_krw'];
        $rateBps = (int) $data['rate_bps'];
        $commissionAmount = (int) $data['commission_krw'];
        $orderId = $this->orders->upsertOrder(new OrderImportData(
            customerId: $customerId,
            institutionId: $this->institutionId($institution),
            agentId: $agentId,
            projectName: $this->requiredString($data, 'project_name'),
            amountKrw: $orderAmount,
            scheduledAt: $this->carbon($data['scheduled_on'] ?? null),
            completedOn: CarbonImmutable::parse($this->requiredString($data, 'occurred_on')),
            translatorName: $this->nullableString($data['translator_name'] ?? null),
            notes: $this->nullableString($data['notes'] ?? null),
            importBatchId: $batch->id,
        ));

        $this->settlements->recordCommission(new CommissionImportData(
            orderId: $orderId,
            agentId: $agentId,
            rateBps: $rateBps,
            amountKrw: $commissionAmount,
            ruleSnapshot: [
                'source' => 'historical_import',
                'profile' => $row->profile->value,
                'source_row' => $row->source_row,
                'institution' => $institution,
                'rate_bps' => $rateBps,
                'order_amount_krw' => $orderAmount,
                'commission_amount_krw' => $commissionAmount,
            ],
            overrideReason: '历史导入保留原比例及金额',
            importBatchId: $batch->id,
        ));

        return $orderId;
    }

    private function commitSettlements(ImportBatch $batch): void
    {
        $seenSettlementKeys = [];
        foreach ($this->rows($batch, ImportProfile::SettlementSummary) as $row) {
            $data = $row->normalized_data ?? [];
            $agentId = $this->agents->resolveAgentId($this->requiredString($data, 'agent_code'));
            if ($agentId === null) {
                throw new RuntimeException("月结汇总找不到代理商：{$data['agent_code']}");
            }

            $periodStart = $this->carbon($data['period_start'] ?? null);
            $periodEnd = $this->carbon($data['period_end'] ?? null);
            if ($periodStart === null || $periodEnd === null) {
                throw new RuntimeException('月结汇总缺少可推导结算周期的结算日期。');
            }

            $settlementKey = "{$agentId}|{$periodStart->toDateString()}|{$periodEnd->toDateString()}";
            if (isset($seenSettlementKeys[$settlementKey])) {
                $row->loadMissing('file');
                $firstLocation = $seenSettlementKeys[$settlementKey];
                throw new RuntimeException(__('imports.errors.duplicate_settlement_summary', [
                    'agent_code' => (string) $data['agent_code'],
                    'period' => (string) ($data['settlement_period'] ?? $periodStart->format('Y-m')),
                    'locations' => implode('、', [$firstLocation, $this->formatRowLocation($row)]),
                ]));
            }
            $row->loadMissing('file');
            $seenSettlementKeys[$settlementKey] = $this->formatRowLocation($row);

            $rawValues = is_array($row->raw_payload_encrypted) ? ($row->raw_payload_encrypted['values'] ?? null) : null;
            if (is_array($rawValues) && array_key_exists('结算状态', $rawValues)) {
                try {
                    $reparsedStatus = SpreadsheetImportParser::parseSettlementStatus(
                        $rawValues['结算状态'] === null ? null : (string) $rawValues['结算状态'],
                    );
                } catch (\InvalidArgumentException $exception) {
                    throw new RuntimeException($exception->getMessage(), previous: $exception);
                }
                if ($reparsedStatus !== (string) ($data['status'] ?? '')) {
                    throw new RuntimeException(__('imports.errors.parser_version_outdated'));
                }
            }

            $agent = $this->agents->resolveAgentReference($this->requiredString($data, 'agent_code'));
            $this->settlements->upsertSettlement(new SettlementImportData(
                agentId: $agentId,
                periodStart: $periodStart,
                periodEnd: $periodEnd,
                settledOn: $this->carbon($data['settled_on'] ?? null),
                exchangeRateKrwPerCny: $this->nullableString($data['exchange_rate_krw_per_cny'] ?? null),
                totalConsumptionKrw: (int) $data['consumption_krw'],
                totalCommissionKrw: (int) $data['commission_krw'],
                payoutAmountCnyFen: (int) $data['payout_cny_fen'],
                status: (string) $data['status'],
                importBatchId: $batch->id,
                agentSnapshot: $agent === null ? null : ['id' => $agent->id, 'code' => $agent->code, 'name' => $agent->name],
            ));
        }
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

    /**
     * Resolve every agent + consumption-month key the commit will write.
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
            $agentId = $this->resolveCustomerCodeAgentId($this->nullableString($data['code'] ?? null));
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

    private function resolveCustomerCodeAgentId(?string $code): ?int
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

    private function agentIdFromCustomerCode(string $code): int
    {
        if (preg_match('/^(.+)-\d{4}$/', $code, $matches) !== 1) {
            throw new RuntimeException("无法从客户编号识别来源：{$code}");
        }

        $agentId = $this->agents->resolveAgentId($matches[1]);
        if ($agentId === null) {
            throw new RuntimeException("找不到客户来源代理商：{$matches[1]}");
        }

        return $agentId;
    }

    private function institutionId(string $name): int
    {
        $id = $this->catalog->resolveInstitutionId($name);
        if ($id === null) {
            throw new RuntimeException("找不到机构：{$name}");
        }

        return $id;
    }

    /** @param array<string, mixed> $data */
    private function requiredString(array $data, string $key): string
    {
        $value = $this->nullableString($data[$key] ?? null);
        if ($value === null) {
            throw new RuntimeException("导入数据缺少 {$key}。");
        }

        return $value;
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        return trim((string) $value);
    }

    private function carbon(mixed $value): ?CarbonImmutable
    {
        return $this->nullableString($value) === null ? null : CarbonImmutable::parse((string) $value);
    }
}
