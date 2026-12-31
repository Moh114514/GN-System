<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\DataImport\Application\Services\ImportBatchCommitter;
use App\Modules\DataImport\Application\Services\ImportBatchRollback;
use App\Modules\DataImport\Application\Services\SpreadsheetImportParser;
use App\Modules\DataImport\Domain\ImportBatchStatus;
use App\Modules\DataImport\Domain\ImportProfile;
use App\Modules\DataImport\Domain\ImportRowStatus;
use App\Modules\DataImport\Infrastructure\EncryptedImportStorage;
use App\Modules\DataImport\Infrastructure\Models\ImportBatch;
use App\Modules\DataImport\Infrastructure\Models\ImportFile;
use App\Modules\DataImport\Infrastructure\Models\ImportRow;
use App\Modules\DataImport\Presentation\Livewire\ImportManager;
use App\Modules\Order\Infrastructure\Models\Appointment;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Settlement\Application\Contracts\SettlementImportGateway;
use App\Modules\Settlement\Application\Data\SettlementImportData;
use App\Modules\Settlement\Infrastructure\Models\OrderCommission;
use App\Modules\Settlement\Infrastructure\Models\Settlement;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class DataImportCommitTest extends TestCase
{
    use RefreshDatabase;

    public function test_valid_batch_commits_atomically_and_can_be_rolled_back(): void
    {
        [$user, $batch, $file] = $this->batch();
        $this->agentRow($batch, $file);
        $this->detailRow($batch, $file, 'SZ-JG');

        $committer = app(ImportBatchCommitter::class);
        $committer->dryRun($batch);

        $this->assertSame(ImportBatchStatus::Validated, $batch->fresh()->status);
        $this->assertSame(2, $batch->fresh()->summary['dry_run_rows']);
        $this->assertDatabaseCount('agents', 0);
        $this->assertDatabaseCount('orders', 0);

        $this->actingAs($user);
        $statusChanges = [];
        ImportBatch::updated(function (ImportBatch $updatedBatch) use ($batch, &$statusChanges): void {
            if ($updatedBatch->id === $batch->id && $updatedBatch->wasChanged('status')) {
                $statusChanges[] = $updatedBatch->status;
            }
        });

        Livewire::test(ImportManager::class)
            ->set('selectedBatchId', $batch->id)
            ->assertSee('wire:click="commitBatch"', false)
            ->assertDontSee('wire:click="commit"', false)
            ->call('commitBatch')
            ->assertHasNoErrors();

        $this->assertSame(
            [ImportBatchStatus::Committing, ImportBatchStatus::Completed],
            $statusChanges,
        );
        $this->assertSame(ImportBatchStatus::Completed, $batch->fresh()->status);
        $this->assertNotNull($batch->fresh()->completed_at);
        $this->assertDatabaseHas('agents', ['code' => 'SZ-JG']);
        $this->assertDatabaseHas('customers', ['code' => 'SZ-JG-0001']);
        $this->assertDatabaseHas('orders', [
            'amount_krw' => 12000000,
            'agent_id' => Agent::query()->where('code', 'SZ-JG')->value('id'),
        ]);
        $this->assertDatabaseHas('order_commissions', ['amount_krw' => 1350000, 'rate_bps' => 1125]);

        app(ImportBatchRollback::class)->rollback($batch->fresh(), $user->id);

        $this->assertSame(ImportBatchStatus::RolledBack, $batch->fresh()->status);
        $this->assertDatabaseMissing('agents', ['code' => 'SZ-JG']);
        $this->assertDatabaseMissing('customers', ['code' => 'SZ-JG-0001']);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_commissions', 0);
    }

    public function test_customer_followup_import_preserves_original_commission_and_distinct_consumption_date(): void
    {
        [, $batch, $file] = $this->batch();
        $this->agentRow($batch, $file);
        $this->customerOrderRow($batch, $file);

        $committer = app(ImportBatchCommitter::class);
        $committer->dryRun($batch);
        $committer->commit($batch);

        $order = Order::query()->sole();
        $this->assertSame('2026-07-01', $order->occurred_on->toDateString());
        $this->assertSame('2026-07-01', $order->completed_on->toDateString());
        $this->assertSame('2026-06-30', Appointment::query()->findOrFail($order->appointment_id)->scheduled_at->toDateString());
        $commission = OrderCommission::query()->sole();
        $this->assertSame($order->id, $commission->order_id);
        $this->assertSame(1125, $commission->rate_bps);
        $this->assertSame(1350000, $commission->amount_krw);
        $this->assertSame('historical_import', $commission->rule_snapshot['source']);
        $this->assertSame(1350000, $commission->rule_snapshot['commission_amount_krw']);
    }

    public function test_commit_revalidates_customer_followup_even_if_previous_dry_run_passed(): void
    {
        [, $batch, $file] = $this->batch();
        $this->agentRow($batch, $file);
        $this->customerOrderRow($batch, $file, ['occurred_on' => null, 'commission_krw' => null]);
        $batch->update(['summary' => ['parser_version' => SpreadsheetImportParser::PARSER_VERSION, 'stages' => ['dry_run' => ['status' => 'passed']]]]);

        try {
            app(ImportBatchCommitter::class)->commit($batch);
            $this->fail('Expected the old normalized row to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString(__('data_import.actual_consumption_required'), $exception->getMessage());
            $this->assertStringContainsString(__('data_import.historical_commission_required'), $exception->getMessage());
        }
        $this->assertSame(ImportBatchStatus::Failed, $batch->fresh()->status);
        $this->assertDatabaseCount('customers', 0);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_commissions', 0);
    }

    private function customerOrderRow(ImportBatch $batch, ImportFile $file, array $overrides = []): void
    {
        ImportRow::query()->create([
            'import_batch_id' => $batch->id,
            'import_file_id' => $file->id,
            'source_row' => 3,
            'profile' => ImportProfile::CustomerFollowup,
            'status' => ImportRowStatus::Valid,
            'normalized_data' => array_replace([
                'code' => 'SZ-JG-0001',
                'name' => '历史消费客户',
                'institution' => 'DOD',
                'project_name' => '历史项目',
                'scheduled_on' => '2026-06-30',
                'occurred_on' => '2026-07-01',
                'amount_krw' => 12000000,
                'rate_bps' => 1125,
                'commission_krw' => 1350000,
            ], $overrides),
        ]);
    }

    public function test_failure_in_later_row_leaves_no_partial_business_data(): void
    {
        [, $batch, $file] = $this->batch();
        $this->agentRow($batch, $file);
        $this->detailRow($batch, $file, 'SZ-JG');
        $this->detailRow($batch, $file, 'UNKNOWN-JG', 'UNKNOWN-JG-0001', 4);
        $batch->update(['summary' => ['parser_version' => SpreadsheetImportParser::PARSER_VERSION, 'stages' => ['dry_run' => ['status' => 'passed']]]]);

        try {
            app(ImportBatchCommitter::class)->commit($batch);
            $this->fail('Expected the invalid second detail row to abort the batch.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('UNKNOWN-JG', $exception->getMessage());
        }

        $this->assertSame(ImportBatchStatus::Failed, $batch->fresh()->status);
        $this->assertDatabaseCount('agents', 0);
        $this->assertDatabaseCount('customers', 0);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_commissions', 0);
    }

    public function test_formal_commit_materializes_historical_settlement_items(): void
    {
        [, $batch, $file] = $this->batch();
        $batch->update(['total_rows' => 3, 'valid_rows' => 3]);
        $this->agentRow($batch, $file);
        $this->detailRow($batch, $file, 'SZ-JG', scheduledOn: '2026-07-15');
        $this->summaryRow($batch, $file);

        $committer = app(ImportBatchCommitter::class);
        $committer->dryRun($batch);
        $committer->commit($batch);

        $settlement = Settlement::query()->where('import_batch_id', $batch->id)->firstOrFail();
        $this->assertDatabaseHas('settlement_items', [
            'settlement_id' => $settlement->id,
            'import_batch_id' => $batch->id,
            'commission_krw' => 1350000,
        ]);
        $this->assertSame(1, $settlement->fresh()->item_count);
    }

    public function test_rollback_is_blocked_after_commit_when_historical_settlement_is_imported_as_paid(): void
    {
        $this->assertCommittedHistoricalSettlementBlocksRollback('paid');
    }

    public function test_rollback_is_blocked_after_commit_when_historical_settlement_is_imported_as_reconciled(): void
    {
        $this->assertCommittedHistoricalSettlementBlocksRollback('reconciled');
    }

    public function test_rollback_removes_unmodified_historical_draft_settlement(): void
    {
        [$user, $batch] = $this->committedHistoricalSummary('draft');

        $settlement = Settlement::query()->where('import_batch_id', $batch->id)->firstOrFail();
        $this->assertSame('draft', $settlement->status);
        $this->assertDatabaseCount('settlement_items', 1);

        app(ImportBatchRollback::class)->rollback($batch->fresh(), $user->id);

        $this->assertSame(ImportBatchStatus::RolledBack, $batch->fresh()->status);
        $this->assertDatabaseCount('settlements', 0);
        $this->assertDatabaseCount('settlement_items', 0);
        $this->assertDatabaseCount('order_commissions', 0);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('agents', 0);
        $this->assertDatabaseCount('customers', 0);
        $this->assertDatabaseHas('activity_log', ['description' => '回滚历史数据导入']);
    }

    private function assertCommittedHistoricalSettlementBlocksRollback(string $status): void
    {
        [$user, $batch] = $this->committedHistoricalSummary($status);

        $settlement = Settlement::query()->where('import_batch_id', $batch->id)->firstOrFail();
        $this->assertSame($status, $settlement->status);
        $this->assertSame('not_applicable', $settlement->generation_status);
        $this->assertDatabaseCount('settlement_items', 1);

        try {
            app(ImportBatchRollback::class)->rollback($batch->fresh(), $user->id);
            $this->fail('An imported '.$status.' settlement must block rollback.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('禁止回滚', $exception->getMessage());
            $this->assertStringContainsString('settlements:'.$settlement->id.':status:'.$status, $exception->getMessage());
        }

        $this->assertSame(ImportBatchStatus::Completed, $batch->fresh()->status);
        $this->assertSame($status, $settlement->fresh()->status);
        $this->assertDatabaseHas('settlements', ['id' => $settlement->id]);
        $this->assertDatabaseHas('settlement_items', ['settlement_id' => $settlement->id]);
        $this->assertDatabaseHas('order_commissions', ['import_batch_id' => $batch->id]);
        $this->assertDatabaseHas('orders', ['import_batch_id' => $batch->id]);
        $this->assertDatabaseHas('agents', ['code' => 'SZ-JG']);
        $this->assertDatabaseHas('customers', ['code' => 'SZ-JG-0001']);
    }

    /** @return array{User, ImportBatch} */
    private function committedHistoricalSummary(string $status): array
    {
        [$user, $batch, $file] = $this->batch();
        $batch->update(['total_rows' => 3, 'valid_rows' => 3]);
        $this->agentRow($batch, $file);
        $this->detailRow($batch, $file, 'SZ-JG');
        $this->summaryRow($batch, $file, $status);

        $committer = app(ImportBatchCommitter::class);
        $committer->dryRun($batch);
        $committer->commit($batch);

        return [$user, $batch->fresh()];
    }

    public function test_commit_rejects_a_validated_batch_without_a_passed_dry_run(): void
    {
        [, $batch] = $this->batch();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('事务预演');

        app(ImportBatchCommitter::class)->commit($batch);
    }

    public function test_historical_settlement_import_is_not_applicable_to_generation(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $type = AgentTypeCode::query()->where('code', 'JG')->firstOrFail();
        $agent = Agent::query()->create([
            'agent_type_code_id' => $type->id,
            'code' => 'SZ-JG',
            'name' => '神州国际旅行社',
        ]);

        $importBatchId = (string) Str::uuid();
        $settlementId = app(SettlementImportGateway::class)->upsertSettlement(new SettlementImportData(
            agentId: $agent->id,
            periodStart: CarbonImmutable::parse('2026-07-01'),
            periodEnd: CarbonImmutable::parse('2026-07-31'),
            settledOn: CarbonImmutable::parse('2026-08-05'),
            exchangeRateKrwPerCny: '224',
            totalConsumptionKrw: 0,
            totalCommissionKrw: 0,
            payoutAmountCnyFen: 0,
            status: 'reconciled',
            importBatchId: $importBatchId,
        ));

        $this->assertDatabaseHas('settlements', [
            'id' => $settlementId,
            'generation_status' => 'not_applicable',
            'generated_at' => null,
            'item_count' => 0,
            'import_batch_id' => $importBatchId,
        ]);
        $this->assertNull(Settlement::query()->findOrFail($settlementId)->payment_due_on);
    }

    public function test_gn_14_legacy_pre_upgrade_validated_batch_is_blocked_until_reparsed(): void
    {
        Storage::fake('local');
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $user = User::factory()->superAdmin()->withTwoFactor()->create();
        $batch = ImportBatch::query()->create([
            'created_by' => $user->id,
            'status' => ImportBatchStatus::Validated,
            'total_rows' => 6,
            'valid_rows' => 6,
            'summary' => ['stages' => ['dry_run' => ['status' => 'passed']]],
        ]);

        $storage = app(EncryptedImportStorage::class);
        $attachCsv = function (string $name, string $content) use ($batch, $storage): ImportFile {
            $upload = UploadedFile::fake()->createWithContent($name, $content);
            $stored = $storage->store($batch->id, $upload);

            return ImportFile::query()->create([
                'import_batch_id' => $batch->id,
                'original_name' => $name,
                'extension' => 'csv',
                'mime_type' => 'text/csv',
                'size_bytes' => $stored['size'],
                'sha256' => $stored['sha256'],
                'encrypted_path' => $stored['path'],
                'status' => 'parsed',
            ]);
        };

        $attachCsv(
            '代理商档案.csv',
            "代理商编号,代理商名称,代理类型\n"
            ."OLD-JG,旧批次代理A,旅行社\n"
            ."OKP-JG,对照已结清代理,旅行社\n"
            ."OKD-JG,对照空白代理,旅行社\n",
        );
        $summaryFile = $attachCsv(
            '代理商月结汇总.csv',
            "代理商编号,代理商名称,代理商等级,月客户总数,消费总额（KRW),推广费总额（KRW),结算日期,结算汇率,推广费总额（RMB 元）,结算状态,备注\n"
            ."OLD-JG,旧批次代理A,黄金代理商,0,0,0,2026/8/5,224,0,未结清,\n"
            ."OKP-JG,对照已结清代理,黄金代理商,0,0,0,2026/8/5,224,0,已结清,\n"
            ."OKD-JG,对照空白代理,黄金代理商,0,0,0,2026/8/5,224,0,,\n",
        );

        ImportRow::query()->create([
            'import_batch_id' => $batch->id,
            'import_file_id' => $summaryFile->id,
            'source_row' => 2,
            'profile' => ImportProfile::SettlementSummary,
            'status' => ImportRowStatus::Valid,
            'raw_payload_encrypted' => ['values' => ['代理商编号' => 'OLD-JG', '结算状态' => '未结清']],
            'normalized_data' => [
                'agent_code' => 'OLD-JG',
                'period_start' => '2026-07-01',
                'period_end' => '2026-07-31',
                'settled_on' => '2026-08-05',
                'exchange_rate_krw_per_cny' => '224',
                'consumption_krw' => 0,
                'commission_krw' => 0,
                'payout_cny_fen' => 0,
                'status' => 'paid',
            ],
        ]);

        Livewire::actingAs($user)
            ->test(ImportManager::class)
            ->set('selectedBatchId', $batch->id)
            ->assertSee('data-test="import-batch-reparse-required"', false)
            ->assertSee(__('imports.historical.record.reparse'))
            ->assertDontSee('wire:click="commitBatch"', false);

        try {
            app(ImportBatchCommitter::class)->dryRun($batch);
            $this->fail('Legacy batch without parser_version must fail dryRun.');
        } catch (RuntimeException $exception) {
            $this->assertSame(__('imports.errors.parser_version_outdated'), $exception->getMessage());
        }

        try {
            app(ImportBatchCommitter::class)->commit($batch);
            $this->fail('Legacy batch without parser_version must fail commit.');
        } catch (RuntimeException $exception) {
            $this->assertSame(__('imports.errors.parser_version_outdated'), $exception->getMessage());
        }

        $this->assertDatabaseCount('settlements', 0);

        // Reparsing updates parser_version, rejects "未结清", and accepts valid "已结清" and blank.
        app(SpreadsheetImportParser::class)->parse($batch->fresh('files'));
        $reparsed = $batch->fresh();
        $this->assertSame(SpreadsheetImportParser::PARSER_VERSION, $reparsed->summary['parser_version']);
        $this->assertSame(ImportBatchStatus::NeedsReview, $reparsed->status);
        $this->assertSame(1, $reparsed->error_rows);

        $rows = $reparsed->rows()
            ->where('profile', ImportProfile::SettlementSummary)
            ->orderBy('source_row')
            ->get()
            ->keyBy(fn (ImportRow $row): string => (string) ($row->normalized_data['agent_code'] ?? $row->raw_payload_encrypted['values']['代理商编号'] ?? ''));

        $this->assertSame(ImportRowStatus::Error, $rows['OLD-JG']->status);
        $this->assertStringContainsString('未结清', implode(' ', $rows['OLD-JG']->errors ?? []));
        $this->assertSame(ImportRowStatus::Valid, $rows['OKP-JG']->status);
        $this->assertSame('paid', $rows['OKP-JG']->normalized_data['status']);
        $this->assertSame(ImportRowStatus::Valid, $rows['OKD-JG']->status);
        $this->assertSame('draft', $rows['OKD-JG']->normalized_data['status']);
        $this->assertDatabaseCount('settlements', 0);
    }

    public function test_gn_15_historical_import_cannot_overwrite_existing_settled_settlement(): void
    {
        [$user, $existingBatch] = $this->committedHistoricalSummary('settled');
        $existing = Settlement::query()->where('import_batch_id', $existingBatch->id)->firstOrFail();
        $originalItemIds = DB::table('settlement_items')->where('settlement_id', $existing->id)->pluck('id')->all();
        $originalSnapshot = $existing->snapshot;

        $newBatch = ImportBatch::query()->create([
            'created_by' => $user->id,
            'status' => ImportBatchStatus::Validated,
            'total_rows' => 1,
            'valid_rows' => 1,
            'summary' => ['parser_version' => SpreadsheetImportParser::PARSER_VERSION],
        ]);
        $newFile = ImportFile::query()->create([
            'import_batch_id' => $newBatch->id,
            'original_name' => 'zero-overwrite.csv',
            'extension' => 'csv',
            'mime_type' => 'text/csv',
            'size_bytes' => 10,
            'sha256' => str_repeat('c', 64),
            'encrypted_path' => 'imports/zero-overwrite.enc',
            'status' => 'parsed',
        ]);
        ImportRow::query()->create([
            'import_batch_id' => $newBatch->id,
            'import_file_id' => $newFile->id,
            'source_row' => 2,
            'profile' => ImportProfile::SettlementSummary,
            'status' => ImportRowStatus::Valid,
            'normalized_data' => [
                'agent_code' => 'SZ-JG',
                'period_start' => '2026-07-01',
                'period_end' => '2026-07-31',
                'settled_on' => '2026-08-05',
                'exchange_rate_krw_per_cny' => '224',
                'consumption_krw' => 0,
                'commission_krw' => 0,
                'payout_cny_fen' => 0,
                'status' => 'draft',
            ],
        ]);

        try {
            app(ImportBatchCommitter::class)->dryRun($newBatch);
            $this->fail('Importing a zero draft over an existing settled bill must fail.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('禁止覆盖', $exception->getMessage());
        }

        $after = $existing->fresh();
        $this->assertSame('settled', $after->status);
        $this->assertSame(12000000, $after->total_consumption_krw);
        $this->assertSame(1350000, $after->total_commission_krw);
        $this->assertSame(7105263, $after->payout_amount_cny_fen);
        $this->assertSame($existingBatch->id, $after->import_batch_id);
        $this->assertSame($originalSnapshot, $after->snapshot);
        $this->assertSame(
            $originalItemIds,
            DB::table('settlement_items')->where('settlement_id', $existing->id)->pluck('id')->all(),
        );
    }

    public function test_same_batch_duplicate_settlement_summary_beyond_dry_run_limit_is_blocked(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $user = User::factory()->superAdmin()->withTwoFactor()->create();
        $agentType = AgentTypeCode::query()->where('code', 'JG')->firstOrFail();
        $agent = Agent::query()->create([
            'agent_type_code_id' => $agentType->id,
            'code' => 'DUP-JG',
            'name' => '超限重复代理',
            'cooperation_status' => 'active',
        ]);

        $batch = ImportBatch::query()->create([
            'created_by' => $user->id,
            'status' => ImportBatchStatus::Validated,
            'total_rows' => 101,
            'valid_rows' => 101,
            'summary' => ['parser_version' => SpreadsheetImportParser::PARSER_VERSION],
        ]);
        $file = ImportFile::query()->create([
            'import_batch_id' => $batch->id,
            'original_name' => 'over-100-dup.csv',
            'extension' => 'csv',
            'mime_type' => 'text/csv',
            'size_bytes' => 10,
            'sha256' => str_repeat('d', 64),
            'encrypted_path' => 'imports/over-100-dup.enc',
            'status' => 'parsed',
        ]);

        $baseMonth = CarbonImmutable::parse('2020-01-01');
        for ($i = 0; $i < 100; $i++) {
            $monthStart = $baseMonth->addMonths($i);
            ImportRow::query()->create([
                'import_batch_id' => $batch->id,
                'import_file_id' => $file->id,
                'sheet_name' => '月结汇总',
                'source_row' => $i + 2,
                'profile' => ImportProfile::SettlementSummary,
                'status' => ImportRowStatus::Valid,
                'normalized_data' => [
                    'agent_code' => $agent->code,
                    'settlement_period' => $monthStart->format('Y-m'),
                    'period_start' => $monthStart->toDateString(),
                    'period_end' => $monthStart->endOfMonth()->toDateString(),
                    'settled_on' => $monthStart->endOfMonth()->addDays(5)->toDateString(),
                    'exchange_rate_krw_per_cny' => '224',
                    'consumption_krw' => 0,
                    'commission_krw' => 0,
                    'payout_cny_fen' => 0,
                    'status' => 'paid',
                ],
            ]);
        }

        // Row 101 collides with Row 1 (2020-01) with conflicting draft status.
        ImportRow::query()->create([
            'import_batch_id' => $batch->id,
            'import_file_id' => $file->id,
            'sheet_name' => '月结汇总',
            'source_row' => 102,
            'profile' => ImportProfile::SettlementSummary,
            'status' => ImportRowStatus::Valid,
            'normalized_data' => [
                'agent_code' => $agent->code,
                'settlement_period' => '2020-01',
                'period_start' => '2020-01-01',
                'period_end' => '2020-01-31',
                'settled_on' => '2020-02-05',
                'exchange_rate_krw_per_cny' => '224',
                'consumption_krw' => 0,
                'commission_krw' => 0,
                'payout_cny_fen' => 0,
                'status' => 'draft',
            ],
        ]);

        try {
            app(ImportBatchCommitter::class)->dryRun($batch, 100);
            $this->fail('Duplicate summary at row 101 must fail dryRun even with limit=100.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('#2', $exception->getMessage());
            $this->assertStringContainsString('#102', $exception->getMessage());
        }

        // Even if summary claims dry_run passed, commit() also rejects the duplicate.
        $batch->update([
            'status' => ImportBatchStatus::Validated,
            'summary' => [
                'parser_version' => SpreadsheetImportParser::PARSER_VERSION,
                'dry_run_completed_at' => now()->toIso8601String(),
                'stages' => ['dry_run' => ['status' => 'passed', 'passed_rows' => 100]],
            ],
        ]);

        try {
            app(ImportBatchCommitter::class)->commit($batch->fresh());
            $this->fail('Duplicate summary at row 101 must fail commit.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('#2', $exception->getMessage());
            $this->assertStringContainsString('#102', $exception->getMessage());
        }

        $this->assertDatabaseCount('settlements', 0);
    }

    public function test_gn_15_cross_batch_import_blocks_empty_draft_and_reserved_or_late_case_references(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $user = User::factory()->superAdmin()->withTwoFactor()->create();
        $agentType = AgentTypeCode::query()->where('code', 'JG')->firstOrFail();
        $gateway = app(SettlementImportGateway::class);
        $committer = app(ImportBatchCommitter::class);

        $cases = [
            'empty_draft',
            'reserved_target_only',
            'late_case_reference',
            'settlement_items_reference',
        ];

        foreach ($cases as $index => $case) {
            $agentCode = 'CB'.$index.'-JG';
            $agent = Agent::query()->create([
                'agent_type_code_id' => $agentType->id,
                'code' => $agentCode,
                'name' => '跨批草稿'.$case,
                'cooperation_status' => 'active',
            ]);

            $originBatch = ImportBatch::query()->create([
                'created_by' => $user->id,
                'status' => ImportBatchStatus::Completed,
                'summary' => ['parser_version' => SpreadsheetImportParser::PARSER_VERSION],
            ]);
            $existingId = $gateway->upsertSettlement(new SettlementImportData(
                agentId: $agent->id,
                periodStart: CarbonImmutable::parse('2026-06-01'),
                periodEnd: CarbonImmutable::parse('2026-06-30'),
                settledOn: CarbonImmutable::parse('2026-07-05'),
                exchangeRateKrwPerCny: '220',
                totalConsumptionKrw: 0,
                totalCommissionKrw: 0,
                payoutAmountCnyFen: 0,
                status: 'draft',
                importBatchId: $originBatch->id,
            ));

            if ($case === 'reserved_target_only') {
                DB::table('settlement_adjustments')->insert([
                    'agent_id' => $agent->id,
                    'reserved_target_settlement_id' => $existingId,
                    'adjustment_key' => 'reserved-only-'.$index,
                    'kind' => 'late_order',
                    'eligible_period_start' => '2026-06-01',
                    'consumption_delta_krw' => 10000,
                    'commission_delta_krw' => 1000,
                    'reason' => '预留目标测试',
                    'created_by' => $user->id,
                    'snapshot' => '{}',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } elseif ($case === 'late_case_reference') {
                $customerId = DB::table('customers')->insertGetId([
                    'code' => $agentCode.'-0001',
                    'name' => '漏单测试客户'.$index,
                    'source_type' => 'agent',
                    'source_agent_id' => $agent->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $institutionId = (int) DB::table('institutions')->value('id');
                $orderId = DB::table('orders')->insertGetId([
                    'customer_id' => $customerId,
                    'institution_id' => $institutionId,
                    'agent_id' => $agent->id,
                    'project_name' => '漏单项目',
                    'amount_krw' => 10000,
                    'occurred_on' => '2026-06-15',
                    'completed_on' => '2026-06-15',
                    'completed_at' => '2026-06-15 00:00:00',
                    'completion_precision' => 'date',
                    'status' => 'completed',
                    'record_status' => 'active',
                    'owner_id' => $user->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::table('settlement_late_cases')->insert([
                    'source_order_id' => $orderId,
                    'agent_id' => $agent->id,
                    'source_period_start' => '2026-06-01',
                    'source_period_end' => '2026-06-30',
                    'source_settlement_id' => $existingId,
                    'source_fingerprint' => str_repeat((string) $index, 64),
                    'source_facts' => '{}',
                    'source_consumption_krw' => 10000,
                    'source_commission_krw' => 1000,
                    'confirmed_consumption_krw' => 10000,
                    'confirmed_commission_krw' => 1000,
                    'status' => 'pending_review',
                    'revision' => 1,
                    'submitted_by' => $user->id,
                    'submitted_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } elseif ($case === 'settlement_items_reference') {
                $customerId = DB::table('customers')->insertGetId([
                    'code' => $agentCode.'-0001',
                    'name' => '明细测试客户'.$index,
                    'source_type' => 'agent',
                    'source_agent_id' => $agent->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $institutionId = (int) DB::table('institutions')->value('id');
                $orderId = DB::table('orders')->insertGetId([
                    'customer_id' => $customerId,
                    'institution_id' => $institutionId,
                    'agent_id' => $agent->id,
                    'project_name' => '明细项目',
                    'amount_krw' => 10000,
                    'occurred_on' => '2026-06-15',
                    'completed_on' => '2026-06-15',
                    'completed_at' => '2026-06-15 00:00:00',
                    'completion_precision' => 'date',
                    'status' => 'completed',
                    'record_status' => 'active',
                    'owner_id' => $user->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $commissionId = DB::table('order_commissions')->insertGetId([
                    'order_id' => $orderId,
                    'agent_id' => $agent->id,
                    'rate_bps' => 1000,
                    'amount_krw' => 1000,
                    'rule_snapshot' => '{}',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::table('settlement_items')->insert([
                    'settlement_id' => $existingId,
                    'order_commission_id' => $commissionId,
                    'consumption_krw' => 10000,
                    'commission_krw' => 1000,
                    'rule_snapshot' => '{}',
                    'import_batch_id' => $originBatch->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $newBatch = ImportBatch::query()->create([
                'created_by' => $user->id,
                'status' => ImportBatchStatus::Validated,
                'total_rows' => 1,
                'valid_rows' => 1,
                'summary' => ['parser_version' => SpreadsheetImportParser::PARSER_VERSION],
            ]);
            $newFile = ImportFile::query()->create([
                'import_batch_id' => $newBatch->id,
                'original_name' => "cross-batch-{$case}.csv",
                'extension' => 'csv',
                'mime_type' => 'text/csv',
                'size_bytes' => 10,
                'sha256' => str_repeat((string) ($index + 5), 64),
                'encrypted_path' => "imports/cross-batch-{$case}.enc",
                'status' => 'parsed',
            ]);
            ImportRow::query()->create([
                'import_batch_id' => $newBatch->id,
                'import_file_id' => $newFile->id,
                'source_row' => 2,
                'profile' => ImportProfile::SettlementSummary,
                'status' => ImportRowStatus::Valid,
                'normalized_data' => [
                    'agent_code' => $agentCode,
                    'period_start' => '2026-06-01',
                    'period_end' => '2026-06-30',
                    'settled_on' => '2026-07-05',
                    'exchange_rate_krw_per_cny' => '220',
                    'consumption_krw' => 0,
                    'commission_krw' => 0,
                    'payout_cny_fen' => 0,
                    'status' => 'paid',
                ],
            ]);

            try {
                $committer->dryRun($newBatch);
                $this->fail("dryRun must block cross-batch overwrite for {$case}.");
            } catch (DomainException $exception) {
                $this->assertStringContainsString('禁止覆盖', $exception->getMessage(), "case={$case}");
            }

            $newBatch->update([
                'status' => ImportBatchStatus::Validated,
                'summary' => [
                    'parser_version' => SpreadsheetImportParser::PARSER_VERSION,
                    'dry_run_completed_at' => now()->toIso8601String(),
                    'stages' => ['dry_run' => ['status' => 'passed', 'passed_rows' => 1]],
                ],
            ]);
            try {
                $committer->commit($newBatch->fresh());
                $this->fail("commit must block cross-batch overwrite for {$case}.");
            } catch (DomainException $exception) {
                $this->assertStringContainsString('禁止覆盖', $exception->getMessage(), "case={$case}");
            }

            $after = Settlement::query()->findOrFail($existingId);
            $this->assertSame('draft', $after->status, "case={$case}");
            $this->assertSame($originBatch->id, $after->import_batch_id, "case={$case}");
        }
    }

    /** @return array{User, ImportBatch, ImportFile} */
    private function batch(): array
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $user = User::factory()->superAdmin()->withTwoFactor()->create();
        $batch = ImportBatch::query()->create([
            'created_by' => $user->id,
            'status' => ImportBatchStatus::Validated,
            'total_rows' => 2,
            'valid_rows' => 2,
            'summary' => ['parser_version' => SpreadsheetImportParser::PARSER_VERSION],
        ]);
        $file = ImportFile::query()->create([
            'import_batch_id' => $batch->id,
            'original_name' => 'fixture.csv',
            'extension' => 'csv',
            'mime_type' => 'text/csv',
            'size_bytes' => 10,
            'sha256' => str_repeat('b', 64),
            'encrypted_path' => 'imports/fixture.enc',
            'status' => 'parsed',
        ]);

        return [$user, $batch, $file];
    }

    private function agentRow(ImportBatch $batch, ImportFile $file): void
    {
        ImportRow::query()->create([
            'import_batch_id' => $batch->id,
            'import_file_id' => $file->id,
            'source_row' => 2,
            'profile' => ImportProfile::AgentArchive,
            'status' => ImportRowStatus::Valid,
            'normalized_data' => [
                'source_code' => 'SZ-JG',
                'name' => '神州国际旅行社',
                'business_role' => '旅行社',
                'cooperation_status' => 'active',
            ],
        ]);
    }

    private function detailRow(
        ImportBatch $batch,
        ImportFile $file,
        string $agentCode,
        string $customerCode = 'SZ-JG-0001',
        int $sourceRow = 3,
        ?string $scheduledOn = '2026-07-15',
    ): void {
        ImportRow::query()->create([
            'import_batch_id' => $batch->id,
            'import_file_id' => $file->id,
            'source_row' => $sourceRow,
            'profile' => ImportProfile::MonthlyDetail,
            'status' => ImportRowStatus::Valid,
            'normalized_data' => [
                'agent_code' => $agentCode,
                'customer_code' => $customerCode,
                'customer_name' => '测试客户',
                'institution' => 'DOD',
                'project_name' => '历史项目',
                'amount_krw' => 12000000,
                'rate_bps' => 1125,
                'commission_krw' => 1350000,
                'scheduled_on' => $scheduledOn,
                'occurred_on' => '2026-07-16',
            ],
        ]);
    }

    private function summaryRow(ImportBatch $batch, ImportFile $file, string $status = 'reconciled'): void
    {
        ImportRow::query()->create([
            'import_batch_id' => $batch->id,
            'import_file_id' => $file->id,
            'source_row' => 4,
            'profile' => ImportProfile::SettlementSummary,
            'status' => ImportRowStatus::Valid,
            'normalized_data' => [
                'agent_code' => 'SZ-JG',
                'period_start' => '2026-07-01',
                'period_end' => '2026-07-31',
                'settled_on' => '2026-08-01',
                'exchange_rate_krw_per_cny' => '190',
                'consumption_krw' => 12000000,
                'commission_krw' => 1350000,
                'payout_cny_fen' => 7105263,
                'status' => $status,
            ],
        ]);
    }
}
