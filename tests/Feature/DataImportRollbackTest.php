<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\Config\Infrastructure\Models\Institution;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\DataImport\Application\Services\ImportBatchRollback;
use App\Modules\DataImport\Application\Services\ImportRowAdjudicator;
use App\Modules\DataImport\Application\Services\SpreadsheetImportParser;
use App\Modules\DataImport\Domain\ImportBatchStatus;
use App\Modules\DataImport\Domain\ImportProfile;
use App\Modules\DataImport\Domain\ImportRowStatus;
use App\Modules\DataImport\Infrastructure\Models\ImportBatch;
use App\Modules\DataImport\Infrastructure\Models\ImportFile;
use App\Modules\DataImport\Infrastructure\Models\ImportIssue;
use App\Modules\DataImport\Infrastructure\Models\ImportRow;
use App\Modules\Order\Application\Contracts\OrderImportGateway;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Settlement\Application\Contracts\SettlementImportGateway;
use App\Modules\Settlement\Infrastructure\Models\OrderCommission;
use App\Modules\Settlement\Infrastructure\Models\Settlement;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class DataImportRollbackTest extends TestCase
{
    use RefreshDatabase;

    public function test_rollback_is_blocked_when_imported_data_was_modified_after_completion(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $user = User::factory()->superAdmin()->withTwoFactor()->create();
        $completedAt = now()->subMinutes(10);
        $batch = ImportBatch::query()->create([
            'created_by' => $user->id,
            'status' => ImportBatchStatus::Completed,
            'completed_at' => $completedAt,
            'rollback_expires_at' => now()->addHours(23),
        ]);

        DB::table('institutions')->insert([
            'code' => 'IMPORTED',
            'name' => 'Imported institution',
            'is_active' => true,
            'import_batch_id' => $batch->id,
            'created_at' => $completedAt->subMinute(),
            'updated_at' => now(),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('institutions:');

        app(ImportBatchRollback::class)->rollback($batch, $user->id);
    }

    public function test_expired_batch_cannot_be_rolled_back(): void
    {
        $user = User::factory()->superAdmin()->withTwoFactor()->create();
        $batch = ImportBatch::query()->create([
            'created_by' => $user->id,
            'status' => ImportBatchStatus::Completed,
            'completed_at' => now()->subHours(25),
            'rollback_expires_at' => now()->subHour(),
        ]);

        $this->expectException(RuntimeException::class);

        app(ImportBatchRollback::class)->rollback($batch, $user->id);
    }

    public function test_manual_ignore_resolves_the_last_error_and_is_audited(): void
    {
        $user = User::factory()->superAdmin()->withTwoFactor()->create();
        $batch = ImportBatch::query()->create([
            'created_by' => $user->id,
            'status' => ImportBatchStatus::NeedsReview,
            'total_rows' => 1,
            'error_rows' => 1,
            'summary' => ['parser_version' => SpreadsheetImportParser::PARSER_VERSION],
        ]);
        $file = ImportFile::query()->create([
            'import_batch_id' => $batch->id,
            'original_name' => 'summary.csv',
            'extension' => 'csv',
            'mime_type' => 'text/csv',
            'size_bytes' => 10,
            'sha256' => str_repeat('a', 64),
            'encrypted_path' => 'imports/test.enc',
            'status' => 'parsed',
        ]);
        $row = ImportRow::query()->create([
            'import_batch_id' => $batch->id,
            'import_file_id' => $file->id,
            'source_row' => 2,
            'profile' => ImportProfile::SettlementSummary,
            'status' => ImportRowStatus::Error,
            'errors' => ['汇总差异'],
        ]);
        ImportIssue::query()->create([
            'import_batch_id' => $batch->id,
            'import_file_id' => $file->id,
            'import_row_id' => $row->id,
            'stage' => 'normalization',
            'severity' => 'warning',
            'code' => 'optional_field_warning',
            'profile' => ImportProfile::SettlementSummary,
            'source_row' => $row->source_row,
            'message' => 'optional value is missing',
            'is_ignorable' => true,
        ]);

        app(ImportRowAdjudicator::class)->ignore($row, $user->id, '经业务确认不导入该汇总行');

        $this->assertSame(ImportRowStatus::Ignored, $row->fresh()->status);
        $this->assertSame(ImportBatchStatus::Validated, $batch->fresh()->status);
        $this->assertSame('passed', $batch->fresh()->summary['stages']['dry_run']['status']);
        $this->assertNotNull($batch->fresh()->summary['dry_run_completed_at'] ?? null);
        $this->assertDatabaseHas('activity_log', [
            'description' => '人工裁决导入行',
            'causer_id' => $user->id,
        ]);
    }

    public function test_manual_ignore_rejects_non_ignorable_issues(): void
    {
        $user = User::factory()->superAdmin()->withTwoFactor()->create();
        $batch = ImportBatch::query()->create([
            'created_by' => $user->id,
            'status' => ImportBatchStatus::NeedsReview,
        ]);
        $file = ImportFile::query()->create([
            'import_batch_id' => $batch->id,
            'original_name' => 'summary.csv',
            'extension' => 'csv',
            'size_bytes' => 10,
            'sha256' => str_repeat('b', 64),
            'encrypted_path' => 'imports/test.enc',
            'status' => 'parsed',
        ]);
        $row = ImportRow::query()->create([
            'import_batch_id' => $batch->id,
            'import_file_id' => $file->id,
            'source_row' => 2,
            'profile' => ImportProfile::SettlementSummary,
            'status' => ImportRowStatus::Error,
            'errors' => ['summary mismatch'],
        ]);
        ImportIssue::query()->create([
            'import_batch_id' => $batch->id,
            'import_file_id' => $file->id,
            'import_row_id' => $row->id,
            'stage' => 'summary_validation',
            'severity' => 'error',
            'code' => 'summary_mismatch',
            'profile' => ImportProfile::SettlementSummary,
            'source_row' => $row->source_row,
            'message' => 'summary mismatch',
            'is_ignorable' => false,
        ]);

        $this->expectException(RuntimeException::class);
        app(ImportRowAdjudicator::class)->ignore($row, $user->id, 'not allowed');
    }

    public function test_manual_ignore_is_audited_when_the_following_dry_run_fails(): void
    {
        $user = User::factory()->superAdmin()->withTwoFactor()->create();
        $batch = ImportBatch::query()->create([
            'created_by' => $user->id,
            'status' => ImportBatchStatus::NeedsReview,
            'total_rows' => 2,
            'error_rows' => 1,
            'summary' => ['parser_version' => SpreadsheetImportParser::PARSER_VERSION],
        ]);
        $file = ImportFile::query()->create([
            'import_batch_id' => $batch->id,
            'original_name' => 'summary.csv',
            'extension' => 'csv',
            'mime_type' => 'text/csv',
            'size_bytes' => 10,
            'sha256' => str_repeat('c', 64),
            'encrypted_path' => 'imports/test.enc',
            'status' => 'parsed',
        ]);
        $row = ImportRow::query()->create([
            'import_batch_id' => $batch->id,
            'import_file_id' => $file->id,
            'source_row' => 2,
            'profile' => ImportProfile::SettlementSummary,
            'status' => ImportRowStatus::Error,
            'errors' => ['summary mismatch'],
        ]);
        ImportIssue::query()->create([
            'import_batch_id' => $batch->id,
            'import_file_id' => $file->id,
            'import_row_id' => $row->id,
            'stage' => 'summary_validation',
            'severity' => 'warning',
            'code' => 'summary_mismatch',
            'profile' => ImportProfile::SettlementSummary,
            'source_row' => $row->source_row,
            'message' => 'summary mismatch',
            'is_ignorable' => true,
        ]);
        ImportRow::query()->create([
            'import_batch_id' => $batch->id,
            'import_file_id' => $file->id,
            'source_row' => 3,
            'profile' => ImportProfile::MonthlyDetail,
            'status' => ImportRowStatus::Valid,
            'normalized_data' => [
                'agent_code' => 'UNKNOWN',
                'customer_code' => 'UNKNOWN-0001',
                'customer_name' => 'Test customer',
                'institution' => 'DOD',
                'project_name' => 'Test project',
                'amount_krw' => 100,
                'rate_bps' => 100,
                'commission_krw' => 10,
            ],
        ]);

        try {
            app(ImportRowAdjudicator::class)->ignore($row, $user->id, '业务确认忽略');
            $this->fail('Expected the post-adjudication dry run to fail.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('找不到代理商', $exception->getMessage());
        }

        $this->assertSame(ImportBatchStatus::NeedsReview, $batch->fresh()->status);
        $this->assertDatabaseHas('activity_log', [
            'description' => '人工裁决导入行',
            'causer_id' => $user->id,
        ]);
    }

    #[DataProvider('protectedSettlementStatuses')]
    public function test_rollback_blocks_protected_historical_settlement_statuses(string $status): void
    {
        $user = $this->superAdmin();
        $graph = $this->importedGraph($user, $status);
        $batch = $this->completeAfterFixtures($graph['batch']);

        $this->assertRollbackBlocked($batch, $user, [
            '禁止回滚',
            'settlements:'.$graph['settlement']->id.':status:'.$status,
        ]);

        $this->assertDatabaseHas('settlements', ['id' => $graph['settlement']->id, 'status' => $status]);
        $this->assertDatabaseHas('orders', ['id' => $graph['order']->id]);
        $this->assertDatabaseHas('order_commissions', ['id' => $graph['commission']->id]);
        $this->assertDatabaseHas('agents', ['id' => $graph['agent']->id]);
        $this->assertDatabaseHas('customers', ['id' => $graph['customer']->id]);
    }

    /** @return array<int, array{string}> */
    public static function protectedSettlementStatuses(): array
    {
        return [
            ['approved'],
            ['settled'],
            ['paid'],
            ['reconciled'],
        ];
    }

    public function test_rollback_blocks_when_a_settlement_run_member_references_the_imported_settlement(): void
    {
        $user = $this->superAdmin();
        $graph = $this->importedGraph($user);
        $runId = (string) Str::uuid();
        DB::table('settlement_runs')->insert([
            'id' => $runId,
            'period_start' => '2026-07-01',
            'period_end' => '2026-07-31',
            'trigger_source' => 'manual',
            'status' => 'completed',
            'total_agents' => 1,
            'processed_agents' => 1,
            'started_at' => now()->subMinute(),
            'completed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $memberId = DB::table('settlement_run_members')->insertGetId([
            'settlement_run_id' => $runId,
            'agent_id' => $graph['agent']->id,
            'settlement_id' => $graph['settlement']->id,
            'outcome' => 'generated',
            'attempt_count' => 1,
            'processed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $batch = $this->completeAfterFixtures($graph['batch']);

        $this->assertRollbackBlocked($batch, $user, ['禁止回滚', 'settlement_run_members:'.$memberId]);

        $this->assertDatabaseHas('settlements', ['id' => $graph['settlement']->id]);
        $this->assertDatabaseHas('settlement_run_members', ['id' => $memberId]);
    }

    public function test_rollback_blocks_when_an_external_settlement_item_references_the_imported_commission(): void
    {
        $user = $this->superAdmin();
        $graph = $this->importedGraph($user);
        $external = $this->externalSettlement($graph['agent']);
        $itemId = DB::table('settlement_items')->insertGetId([
            'settlement_id' => $external->id,
            'order_commission_id' => $graph['commission']->id,
            'consumption_krw' => 12000000,
            'commission_krw' => 1350000,
            'rule_snapshot' => json_encode(['source' => 'generated'], JSON_THROW_ON_ERROR),
            'import_batch_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $batch = $this->completeAfterFixtures($graph['batch']);

        $this->assertRollbackBlocked($batch, $user, ['禁止回滚', 'settlement_items:'.$itemId]);

        $this->assertDatabaseHas('settlement_items', ['id' => $itemId, 'settlement_id' => $external->id]);
        $this->assertDatabaseHas('order_commissions', ['id' => $graph['commission']->id]);
        $this->assertDatabaseHas('settlements', ['id' => $graph['settlement']->id]);
    }

    public function test_rollback_blocks_when_a_settlement_adjustment_references_the_imported_settlement(): void
    {
        $user = $this->superAdmin();
        $graph = $this->importedGraph($user);
        $adjustmentId = DB::table('settlement_adjustments')->insertGetId([
            'agent_id' => $graph['agent']->id,
            'source_order_id' => null,
            'order_commission_id' => null,
            'original_settlement_id' => $graph['settlement']->id,
            'target_settlement_id' => null,
            'adjustment_key' => 'adjust-settlement-'.$graph['batch']->id,
            'eligible_period_start' => '2026-08-01',
            'consumption_delta_krw' => 0,
            'commission_delta_krw' => 0,
            'reason' => '测试差额',
            'created_by' => $user->id,
            'snapshot' => json_encode([], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $batch = $this->completeAfterFixtures($graph['batch']);

        $this->assertRollbackBlocked($batch, $user, ['禁止回滚', 'settlement_adjustments:'.$adjustmentId]);

        $this->assertDatabaseHas('settlements', ['id' => $graph['settlement']->id]);
        $this->assertDatabaseHas('settlement_adjustments', [
            'id' => $adjustmentId,
            'original_settlement_id' => $graph['settlement']->id,
        ]);
    }

    public function test_rollback_blocks_when_an_order_lifecycle_snapshot_references_the_imported_order(): void
    {
        $user = $this->superAdmin();
        $graph = $this->importedGraph($user);
        DB::table('order_lifecycle_snapshots')->insert([
            'order_id' => $graph['order']->id,
            'operation_id' => (string) Str::uuid(),
            'action' => 'updated',
            'payload_hash' => str_repeat('a', 64),
            'before_status' => 'completed',
            'before_record_status' => 'active',
            'before_version' => '1',
            'after_version' => '2',
            'snapshot' => json_encode([], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
        $batch = $this->completeAfterFixtures($graph['batch']);

        $this->assertRollbackBlocked($batch, $user, ['禁止回滚', 'order_lifecycle_snapshots:']);

        $this->assertDatabaseHas('orders', ['id' => $graph['order']->id]);
        $this->assertSame(1, DB::table('order_lifecycle_snapshots')->where('order_id', $graph['order']->id)->count());
    }

    public function test_rollback_blocks_when_a_reminder_references_the_imported_order(): void
    {
        $user = $this->superAdmin();
        $graph = $this->importedGraph($user);
        $reminderId = DB::table('reminders')->insertGetId([
            'customer_id' => $graph['customer']->id,
            'order_id' => $graph['order']->id,
            'source_type' => 'treatment',
            'reminder_type' => 'post_treatment',
            'title' => '术后提醒',
            'due_at' => now()->addDay(),
            'dedupe_key' => hash('sha256', 'reminder-'.$graph['order']->id),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $batch = $this->completeAfterFixtures($graph['batch']);

        $this->assertRollbackBlocked($batch, $user, ['禁止回滚', 'reminders:'.$reminderId]);

        $this->assertDatabaseHas('reminders', ['id' => $reminderId, 'order_id' => $graph['order']->id]);
        $this->assertDatabaseHas('orders', ['id' => $graph['order']->id]);
    }

    public function test_rollback_blocks_when_the_imported_order_already_has_a_bd_commission_item(): void
    {
        $user = $this->superAdmin();
        $graph = $this->importedGraph($user);
        $quarterId = $this->bdQuarter();
        $bdItemId = DB::table('bd_quarterly_commission_items')->insertGetId([
            'quarterly_commission_id' => $quarterId,
            'order_id' => $graph['order']->id,
            'occurred_on' => '2026-07-16',
            'basis_krw' => 12000000,
            'rate_bps' => 100,
            'commission_krw' => 120000,
            'currency' => 'KRW',
            'attribution_snapshot' => json_encode([], JSON_THROW_ON_ERROR),
            'rule_snapshot' => json_encode([], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $batch = $this->completeAfterFixtures($graph['batch']);

        $this->assertRollbackBlocked($batch, $user, ['禁止回滚', 'bd_quarterly_commission_items:'.$bdItemId]);

        $this->assertDatabaseHas('orders', ['id' => $graph['order']->id]);
        $this->assertDatabaseHas('bd_quarterly_commission_items', ['id' => $bdItemId, 'order_id' => $graph['order']->id]);
    }

    public function test_rollback_blocks_when_a_bd_commission_adjustment_references_the_imported_order(): void
    {
        $user = $this->superAdmin();
        $graph = $this->importedGraph($user);
        $quarterId = $this->bdQuarter();
        $adjustmentId = DB::table('bd_commission_adjustments')->insertGetId([
            'quarterly_commission_id' => $quarterId,
            'bd_user_id' => null,
            'amount_krw' => 120000,
            'currency' => 'KRW',
            'source' => 'manual',
            'source_order_id' => $graph['order']->id,
            'source_quarterly_commission_id' => null,
            'reason' => '测试调整',
            'created_by' => $user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $batch = $this->completeAfterFixtures($graph['batch']);

        $this->assertRollbackBlocked($batch, $user, ['禁止回滚', 'bd_commission_adjustments:'.$adjustmentId]);

        $this->assertDatabaseHas('orders', ['id' => $graph['order']->id]);
        $this->assertDatabaseHas('bd_commission_adjustments', [
            'id' => $adjustmentId,
            'source_order_id' => $graph['order']->id,
        ]);
    }

    public function test_rollback_blocks_when_a_direct_commission_references_the_imported_order(): void
    {
        $user = $this->superAdmin();
        $graph = $this->importedGraph($user);
        $directCommissionId = $this->directCommission($graph['order']);
        $batch = $this->completeAfterFixtures($graph['batch']);

        $this->assertRollbackBlocked($batch, $user, ['禁止回滚', 'direct_order_commissions:'.$directCommissionId]);

        $this->assertDatabaseHas('orders', ['id' => $graph['order']->id]);
        $this->assertDatabaseHas('direct_order_commissions', [
            'id' => $directCommissionId,
            'order_id' => $graph['order']->id,
        ]);
    }

    public function test_rollback_blocks_when_a_settlement_adjustment_references_the_imported_order(): void
    {
        $user = $this->superAdmin();
        $graph = $this->importedGraph($user);
        $adjustmentId = DB::table('settlement_adjustments')->insertGetId([
            'agent_id' => $graph['agent']->id,
            'source_order_id' => $graph['order']->id,
            'order_commission_id' => null,
            'original_settlement_id' => null,
            'target_settlement_id' => null,
            'adjustment_key' => 'adjust-order-'.$graph['batch']->id,
            'eligible_period_start' => '2026-08-01',
            'consumption_delta_krw' => 0,
            'commission_delta_krw' => 0,
            'reason' => '测试订单差额',
            'created_by' => $user->id,
            'snapshot' => json_encode([], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $batch = $this->completeAfterFixtures($graph['batch']);

        $this->assertRollbackBlocked($batch, $user, ['禁止回滚', 'settlement_adjustments:'.$adjustmentId]);

        $this->assertDatabaseHas('orders', ['id' => $graph['order']->id]);
        $this->assertDatabaseHas('settlement_adjustments', [
            'id' => $adjustmentId,
            'source_order_id' => $graph['order']->id,
        ]);
    }

    public function test_settlement_import_delete_guard_blocks_a_protected_settlement_without_the_precheck(): void
    {
        $user = $this->superAdmin();
        $graph = $this->importedGraph($user, 'paid');
        $batch = $this->completeAfterFixtures($graph['batch']);

        try {
            app(SettlementImportGateway::class)->deleteImportedByBatch($batch->id);
            $this->fail('Expected the settlement delete guard to block a paid imported settlement.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('禁止回滚', $exception->getMessage());
            $this->assertStringContainsString(
                'settlements:'.$graph['settlement']->id.':status:paid',
                $exception->getMessage(),
            );
        }

        $this->assertDatabaseHas('settlements', ['id' => $graph['settlement']->id, 'status' => 'paid']);
    }

    public function test_settlement_import_delete_guard_blocks_an_external_reference_without_the_precheck(): void
    {
        $user = $this->superAdmin();
        $graph = $this->importedGraph($user);
        $external = $this->externalSettlement($graph['agent']);
        $itemId = DB::table('settlement_items')->insertGetId([
            'settlement_id' => $external->id,
            'order_commission_id' => $graph['commission']->id,
            'consumption_krw' => 12000000,
            'commission_krw' => 1350000,
            'rule_snapshot' => json_encode(['source' => 'generated'], JSON_THROW_ON_ERROR),
            'import_batch_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $batch = $this->completeAfterFixtures($graph['batch']);

        try {
            app(SettlementImportGateway::class)->deleteImportedByBatch($batch->id);
            $this->fail('Expected the settlement delete guard to block an external settlement item reference.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('禁止回滚', $exception->getMessage());
            $this->assertStringContainsString('settlement_items:'.$itemId, $exception->getMessage());
        }

        $this->assertDatabaseHas('settlement_items', ['id' => $itemId]);
        $this->assertDatabaseHas('order_commissions', ['id' => $graph['commission']->id]);
        $this->assertDatabaseHas('settlements', ['id' => $graph['settlement']->id]);
    }

    public function test_order_import_delete_guard_blocks_reminder_bd_and_direct_commission_references(): void
    {
        $user = $this->superAdmin();
        $graph = $this->importedGraph($user);
        $reminderId = DB::table('reminders')->insertGetId([
            'customer_id' => $graph['customer']->id,
            'order_id' => $graph['order']->id,
            'source_type' => 'treatment',
            'reminder_type' => 'post_treatment',
            'title' => '术后提醒',
            'due_at' => now()->addDay(),
            'dedupe_key' => hash('sha256', 'delete-guard-'.$graph['order']->id),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $quarterId = $this->bdQuarter();
        $bdAdjustmentId = DB::table('bd_commission_adjustments')->insertGetId([
            'quarterly_commission_id' => $quarterId,
            'bd_user_id' => null,
            'amount_krw' => 120000,
            'currency' => 'KRW',
            'source' => 'manual',
            'source_order_id' => $graph['order']->id,
            'source_quarterly_commission_id' => null,
            'reason' => '测试调整',
            'created_by' => $user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $directCommissionId = $this->directCommission($graph['order']);
        $batch = $this->completeAfterFixtures($graph['batch']);

        try {
            app(OrderImportGateway::class)->deleteImportedByBatch($batch->id);
            $this->fail('Expected the order delete guard to block referenced orders.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('禁止回滚', $exception->getMessage());
            $this->assertStringContainsString('reminders:'.$reminderId, $exception->getMessage());
            $this->assertStringContainsString('bd_commission_adjustments:'.$bdAdjustmentId, $exception->getMessage());
            $this->assertStringContainsString('direct_order_commissions:'.$directCommissionId, $exception->getMessage());
        }

        $this->assertDatabaseHas('orders', ['id' => $graph['order']->id]);
        $this->assertDatabaseHas('reminders', ['id' => $reminderId, 'order_id' => $graph['order']->id]);
        $this->assertDatabaseHas('bd_commission_adjustments', [
            'id' => $bdAdjustmentId,
            'source_order_id' => $graph['order']->id,
        ]);
        $this->assertDatabaseHas('direct_order_commissions', [
            'id' => $directCommissionId,
            'order_id' => $graph['order']->id,
        ]);
    }

    private function superAdmin(): User
    {
        return User::factory()->superAdmin()->withTwoFactor()->create();
    }

    /**
     * Create one imported agent/customer/order/commission/settlement graph.
     *
     * @return array{batch: ImportBatch, agent: Agent, customer: Customer, order: Order, commission: OrderCommission, settlement: Settlement}
     */
    private function importedGraph(User $user, string $settlementStatus = 'draft'): array
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $agentType = AgentTypeCode::query()->where('code', 'JG')->firstOrFail();
        $institution = Institution::query()->where('code', 'DOD')->firstOrFail();
        $batch = ImportBatch::query()->create([
            'created_by' => $user->id,
            'status' => ImportBatchStatus::Completed,
            'completed_at' => now()->subMinute(),
            'rollback_expires_at' => now()->addHours(23),
        ]);
        $agent = Agent::query()->create([
            'agent_type_code_id' => $agentType->id,
            'code' => 'IMP-JG',
            'name' => '导入代理商',
            'cooperation_status' => 'active',
            'import_batch_id' => $batch->id,
        ]);
        $customer = Customer::query()->create([
            'code' => 'IMP-JG-0001',
            'name' => '导入客户',
            'source_agent_id' => $agent->id,
            'import_batch_id' => $batch->id,
        ]);
        $order = Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $institution->id,
            'agent_id' => $agent->id,
            'project_name' => '导入项目',
            'amount_krw' => 12000000,
            'status' => 'completed',
            'completed_on' => '2026-07-16',
            'occurred_on' => '2026-07-16',
            'completed_at' => CarbonImmutable::parse('2026-07-16 00:00:00', 'Asia/Shanghai'),
            'completion_precision' => 'date',
            'import_batch_id' => $batch->id,
        ]);
        $commission = OrderCommission::query()->create([
            'order_id' => $order->id,
            'agent_id' => $agent->id,
            'rate_bps' => 1125,
            'amount_krw' => 1350000,
            'rule_snapshot' => ['source' => 'historical_import'],
            'override_reason' => '历史导入保留原比例及金额',
            'import_batch_id' => $batch->id,
        ]);
        $settlement = Settlement::query()->create([
            'agent_id' => $agent->id,
            'period_start' => CarbonImmutable::parse('2026-07-01'),
            'period_end' => CarbonImmutable::parse('2026-07-31'),
            'status' => $settlementStatus,
            'generation_status' => 'not_applicable',
            'total_consumption_krw' => 12000000,
            'total_commission_krw' => 1350000,
            'payout_amount_cny_fen' => 0,
            'import_batch_id' => $batch->id,
            'snapshot' => ['source' => 'historical_import'],
        ]);

        return [
            'batch' => $batch,
            'agent' => $agent,
            'customer' => $customer,
            'order' => $order,
            'commission' => $commission,
            'settlement' => $settlement,
        ];
    }

    private function completeAfterFixtures(ImportBatch $batch): ImportBatch
    {
        DB::table('import_batches')->where('id', $batch->id)->update([
            'completed_at' => now(),
            'rollback_expires_at' => now()->addHours(23),
        ]);

        return $batch->fresh();
    }

    private function externalSettlement(Agent $agent): Settlement
    {
        return Settlement::query()->create([
            'agent_id' => $agent->id,
            'period_start' => CarbonImmutable::parse('2026-08-01'),
            'period_end' => CarbonImmutable::parse('2026-08-31'),
            'status' => 'pending_review',
            'generation_status' => 'generated',
            'total_consumption_krw' => 0,
            'total_commission_krw' => 0,
            'import_batch_id' => null,
        ]);
    }

    private function bdQuarter(): int
    {
        return DB::table('bd_quarterly_commissions')->insertGetId([
            'quarter_start' => '2026-07-01',
            'quarter_end' => '2026-09-30',
            'status' => 'confirmed',
            'currency' => 'KRW',
            'total_basis_krw' => 12000000,
            'total_adjustment_krw' => 0,
            'total_commission_krw' => 120000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function directCommission(Order $order): int
    {
        return DB::table('direct_order_commissions')->insertGetId([
            'order_id' => $order->id,
            'owner_id' => null,
            'rate_bps' => 500,
            'order_amount_krw' => 12000000,
            'commission_amount_krw' => 600000,
            'completed_at' => now(),
            'status' => 'active',
            'rule_snapshot' => json_encode([], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @param list<string> $expectedFragments */
    private function assertRollbackBlocked(ImportBatch $batch, User $user, array $expectedFragments): void
    {
        try {
            app(ImportBatchRollback::class)->rollback($batch, $user->id);
        } catch (RuntimeException $exception) {
            foreach ($expectedFragments as $fragment) {
                $this->assertStringContainsString($fragment, $exception->getMessage());
            }
            $this->assertSame(ImportBatchStatus::Completed, $batch->fresh()->status);

            return;
        }

        $this->fail('Expected rollback to be blocked by: '.implode(', ', $expectedFragments));
    }
}
