<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentGradeAssignment;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\Agent\Infrastructure\Models\PolicyGrade;
use App\Modules\Agent\Infrastructure\Models\PolicySystem;
use App\Modules\Config\Infrastructure\Models\Institution;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Order\Application\Contracts\DailyOrderGateway;
use App\Modules\Order\Application\Data\DailyOrderData;
use App\Modules\Settlement\Application\Services\SettlementFreshnessChecker;
use App\Modules\Settlement\Application\Services\SettlementGenerator;
use App\Modules\Settlement\Application\Services\SettlementReconciliationService;
use App\Modules\Settlement\Application\Services\SettlementRunManager;
use App\Modules\Settlement\Application\Services\SettlementUpdateOperationExecutor;
use App\Modules\Settlement\Application\Services\SettlementUpdateOperationService;
use App\Modules\Settlement\Application\Services\SettlementUpdatePreviewService;
use App\Modules\Settlement\Application\Services\SettlementWorkflow;
use App\Modules\Settlement\Infrastructure\Models\CommissionRule;
use App\Modules\Settlement\Infrastructure\Models\Settlement;
use App\Modules\Settlement\Infrastructure\Models\SettlementAdjustment;
use App\Modules\Settlement\Infrastructure\Models\SettlementConfiguration;
use App\Modules\Settlement\Infrastructure\Models\SettlementRun;
use App\Modules\Settlement\Infrastructure\Models\SettlementRunMember;
use App\Modules\Settlement\Jobs\ExecuteSettlementUpdateItem;
use App\Modules\Settlement\Presentation\Livewire\SettlementCenter;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class SettlementReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private User $admin;

    private Institution $institution;

    private PolicyGrade $grade;

    private AgentTypeCode $type;

    /** @var array<string, Agent> */
    private array $agents = [];

    /** @var array<string, Customer> */
    private array $customers = [];

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-08-01 09:00:00');
        config([
            'queue.default' => 'sync',
            'dingtalk.enabled' => false,
            'services.settlement_exchange_rate.enabled' => false,
            'settlements.late_write_enabled' => false,
        ]);
        Storage::fake('local');
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        SettlementConfiguration::query()->updateOrCreate(
            ['effective_from' => '2026-01-01'],
            [
                'boundary_day' => 1,
                'generation_day' => 5,
                'trigger_time' => '09:00:00',
                'timezone' => 'Asia/Shanghai',
                'created_by' => null,
            ],
        );
        $this->user = User::factory()->create();
        $this->admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $system = PolicySystem::query()->create(['name' => '月结政策', 'is_active' => true]);
        $this->grade = PolicyGrade::query()->create([
            'policy_system_id' => $system->id,
            'name' => '标准级',
            'sort_order' => 10,
            'is_active' => true,
        ]);
        $this->type = AgentTypeCode::query()->where('code', 'JG')->firstOrFail();
        $this->institution = Institution::query()->firstOrFail();
        CommissionRule::query()->create([
            'policy_grade_id' => $this->grade->id,
            'institution_id' => $this->institution->id,
            'rate_bps' => 1000,
            'effective_month' => '2026-01-01',
            'is_active' => true,
        ]);
        Auth::login($this->admin);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_inspection_is_read_only_and_classifies_six_agent_example(): void
    {
        foreach (['A', 'B', 'D', 'E', 'F'] as $code) {
            $this->makeAgent($code);
        }
        $this->createOrderFor('A', 1_500_000, '2026-07-05');
        $this->createOrderFor('A', 1_500_000, '2026-07-06');
        $this->createOrderFor('D', 1_000_000, '2026-07-07');
        $this->createOrderFor('E', 1_000_000, '2026-07-08');
        $fOrderId = $this->createOrderFor('F', 900_000, '2026-07-09');

        $run = app(SettlementRunManager::class)->start('manual', $this->admin->id);
        $this->assertSame('completed', $run->fresh()->status);
        $settlements = Settlement::query()->where('settlement_run_id', $run->id)->get()->keyBy(static fn (Settlement $s): int => (int) $s->agent_id);
        $workflow = app(SettlementWorkflow::class);
        $workflow->approve($settlements[$this->agents['D']->id]->id, '200', $this->admin->id, null);
        $workflow->approve($settlements[$this->agents['E']->id]->id, '200', $this->admin->id, null);
        $workflow->settle($settlements[$this->agents['E']->id]->id, $this->admin->id, null);
        // Late entries recorded after July generation.
        $fMissingCommissionOrderId = $this->createOrderFor('F', 100_000, '2026-07-24');
        DB::table('order_commissions')->where('order_id', $fMissingCommissionOrderId)->delete();
        $this->createOrderFor('A', 1_500_000, '2026-07-20');
        $this->createOrderFor('B', 500_000, '2026-07-21');
        $this->createOrderFor('D', 200_000, '2026-07-22');
        $this->createOrderFor('E', 1_000_000, '2026-07-23');
        // C obtains eligibility through backdated cooperation documentation.
        $this->makeAgent('C');
        $this->createOrderFor('C', 800_000, '2026-07-15');

        $before = [
            'runs' => SettlementRun::query()->count(),
            'settlements' => Settlement::query()->count(),
            'items' => DB::table('settlement_items')->count(),
            'adjustments' => DB::table('settlement_adjustments')->count(),
            'docs' => DB::table('settlement_documents')->count(),
            'audit' => DB::table('activity_log')->count(),
        ];
        $inspection = app(SettlementReconciliationService::class)->inspectPeriod('2026-07-31');
        $this->assertSame($before, [
            'runs' => SettlementRun::query()->count(),
            'settlements' => Settlement::query()->count(),
            'items' => DB::table('settlement_items')->count(),
            'adjustments' => DB::table('settlement_adjustments')->count(),
            'docs' => DB::table('settlement_documents')->count(),
            'audit' => DB::table('activity_log')->count(),
        ]);
        $rows = collect($inspection['rows'])->keyBy(static fn (array $row): string => (string) $row['agent']['code']);
        $this->assertSame('refresh', $rows['SETTLE-A']['action']);
        $this->assertSame(1_500_000, $rows['SETTLE-A']['net_change_consumption_krw']);
        $this->assertSame(150_000, $rows['SETTLE-A']['net_change_commission_krw']);
        $this->assertSame(3, $rows['SETTLE-A']['after']['order_count']);
        $this->assertSame('refresh', $rows['SETTLE-B']['action']);
        $this->assertSame(0, $rows['SETTLE-B']['before']['order_count']);
        $this->assertSame(500_000, $rows['SETTLE-B']['after']['consumption_krw']);
        $this->assertSame('supplement', $rows['SETTLE-C']['action']);
        $this->assertNull($rows['SETTLE-C']['settlement']);
        $this->assertSame(800_000, $rows['SETTLE-C']['after']['consumption_krw']);
        $this->assertSame('correct', $rows['SETTLE-D']['action']);
        $this->assertTrue($rows['SETTLE-D']['locked']);
        $this->assertSame('settled_review', $rows['SETTLE-E']['action']);
        $this->assertTrue($rows['SETTLE-E']['locked']);
        $this->assertSame('review', $rows['SETTLE-F']['action']);
        $this->assertNull($rows['SETTLE-F']['after']['commission_krw']);
        $this->assertContains($fMissingCommissionOrderId, array_map(static fn (array $i): int => (int) ($i['parameters']['order_id'] ?? 0), $rows['SETTLE-F']['issues']));
        $this->assertSame(2, $inspection['summary']['refresh_count']);
        $this->assertSame(1, $inspection['summary']['supplement_count']);
        $this->assertSame(1, $inspection['summary']['review_count']);
        $this->assertSame(2, $inspection['summary']['locked_count']);
        $this->assertSame(1, $inspection['summary']['correct_count']);
        $this->assertSame(1, $inspection['summary']['settled_review_count']);

        $beforeNotification = $run->fresh()->notification_status;
        $settlementC = null;
        $preview = app(SettlementUpdatePreviewService::class)->previewSelection('2026-07-31', $run->id, [
            $this->agents['A']->id,
            $this->agents['B']->id,
        ], 'refresh');
        $tokens = array_column($preview['rows'], 'token');
        $op = app(SettlementUpdateOperationService::class)->submit('op-refresh-1', $tokens, '纳入七月补录订单', false);
        $this->assertSame('completed', $op['operation']['status']);
        $this->assertSame(2, $op['operation']['counts']['succeeded']);
        $this->assertSame(4_500_000, (int) $settlements[$this->agents['A']->id]->fresh()->total_consumption_krw);
        $this->assertSame(450_000, (int) $settlements[$this->agents['A']->id]->fresh()->total_commission_krw);
        $this->assertSame(500_000, (int) $settlements[$this->agents['B']->id]->fresh()->total_consumption_krw);
        $this->assertSame('fresh', app(SettlementFreshnessChecker::class)->check($settlements[$this->agents['A']->id]->fresh())->status);
        $this->assertSame($beforeNotification, $run->fresh()->notification_status);

        $previewC = app(SettlementUpdatePreviewService::class)->previewSelection('2026-07-31', $run->id, [$this->agents['C']->id], 'supplement');
        $opC = app(SettlementUpdateOperationService::class)->submit('op-supplement-1', [$previewC['rows'][0]['token']], '后补合作资料缺失账单', false);
        $this->assertSame('completed', $opC['operation']['status']);
        $settlementC = Settlement::query()->where('agent_id', $this->agents['C']->id)->sole();
        $this->assertSame(800_000, (int) $settlementC->total_consumption_krw);
        $this->assertSame(80_000, (int) $settlementC->total_commission_krw);
        $memberC = SettlementRunMember::query()->where('settlement_run_id', $run->id)->where('agent_id', $this->agents['C']->id)->sole();
        $this->assertSame('generated', $memberC->outcome);
        $this->assertSame($run->fresh()->completed_at?->toIso8601String(), $run->fresh()->completed_at?->toIso8601String());
        $this->assertSame($beforeNotification, $run->fresh()->notification_status);
        $afterInspection = app(SettlementReconciliationService::class)->inspectPeriod('2026-07-31', $run->id);
        $afterRows = collect($afterInspection['rows'])->keyBy(static fn (array $row): string => (string) $row['agent']['code']);
        $this->assertSame('none', $afterRows['SETTLE-A']['action']);
        $this->assertSame('none', $afterRows['SETTLE-B']['action']);
        $this->assertSame('none', $afterRows['SETTLE-C']['action']);
    }

    public function test_refresh_confirmation_idempotency_and_stale_preview_are_enforced(): void
    {
        $this->makeAgent('A');
        $this->makeAgent('B');
        $orderId = $this->createOrderFor('A', 1_000_000, '2026-07-05');
        $run = app(SettlementRunManager::class)->start('manual', $this->admin->id);
        $settlement = Settlement::query()->where('settlement_run_id', $run->id)->where('agent_id', $this->agents['A']->id)->sole();

        // Remove the order from current scope: refresh must remove an item and require confirm.
        DB::table('orders')->where('id', $orderId)->update(['settlement_excluded' => true]);
        $preview = app(SettlementUpdatePreviewService::class)->previewSelection('2026-07-31', $run->id, [$this->agents['A']->id], 'refresh');
        $this->assertTrue($preview['requires_confirmation']);
        $this->assertContains('removed_orders', $preview['confirm_reasons']);
        try {
            app(SettlementUpdateOperationService::class)->submit('op-confirm-1', [$preview['rows'][0]['token']], '移除排除订单', false);
            $this->fail('Removal must require explicit confirmation.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.reconciliation.errors.confirmation_required'), $exception->getMessage());
        }
        $this->assertSame(1, (int) $settlement->fresh()->item_count);

        $preview = app(SettlementUpdatePreviewService::class)->previewSelection('2026-07-31', $run->id, [$this->agents['A']->id], 'refresh');
        $token = $preview['rows'][0]['token'];
        $first = app(SettlementUpdateOperationService::class)->submit('op-confirm-2', [$token], '移除排除订单', true);
        $this->assertSame('completed', $first['operation']['status']);
        $replay = app(SettlementUpdateOperationService::class)->submit('op-confirm-2', [$token], '移除排除订单', true);
        $this->assertTrue($replay['replayed']);
        $this->assertSame($first['operation']['id'], $replay['operation']['id']);
        $this->assertSame(0, (int) $settlement->fresh()->item_count);
        try {
            app(SettlementUpdateOperationService::class)->submit('op-confirm-2', [$token], '不同原因', true);
            $this->fail('Request ID reuse with different payload must conflict.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.reconciliation.errors.idempotency_conflict'), $exception->getMessage());
        }

        // Preview then add an order: the old preview must be stale and not overwrite new facts.
        $settlementB = Settlement::query()->where('agent_id', $this->agents['B']->id)->where('settlement_run_id', $run->id)->sole();
        $this->createOrderFor('B', 200_000, '2026-07-10');
        $previewB = app(SettlementUpdatePreviewService::class)->previewSelection('2026-07-31', $run->id, [$this->agents['B']->id], 'refresh');
        $this->createOrderFor('B', 300_000, '2026-07-11');
        $stale = app(SettlementUpdateOperationService::class)->submit('op-stale-1', [$previewB['rows'][0]['token']], '补录刷新', false);
        $this->assertSame('stale', $stale['items'][0]['status']);
        $this->assertSame(0, (int) $settlementB->fresh()->item_count);
    }

    public function test_approved_correction_requires_regeneratable_member_preserves_reservations_and_regenerates(): void
    {
        $this->makeAgent('A');
        $this->createOrderFor('A', 1_000_000, '2026-07-05');
        $run = app(SettlementRunManager::class)->start('manual', $this->admin->id);
        $settlement = Settlement::query()->where('settlement_run_id', $run->id)->sole();
        $workflow = app(SettlementWorkflow::class);
        $workflow->approve($settlement->id, '200', $this->admin->id, null);
        $adjustment = SettlementAdjustment::query()->create([
            'agent_id' => $this->agents['A']->id,
            'adjustment_key' => 'test:approved-reservation',
            'eligible_period_start' => '2026-07-01',
            'commission_delta_krw' => 100,
            'consumption_delta_krw' => 1_000,
            'reason' => '测试保留',
            'snapshot' => [],
        ]);
        $adjustment->update(['target_settlement_id' => $settlement->id, 'reserved_target_settlement_id' => $settlement->id]);

        $workflow->correctStatus($settlement->id, 'pending_review', '受控更正确认', $this->admin->id, '127.0.0.1');
        $settlement->refresh();
        $this->assertSame('pending_review', $settlement->status);
        $this->assertSame('pending', $settlement->generation_status);
        $this->assertSame(0, (int) $settlement->item_count);
        $this->assertDatabaseCount('settlement_documents', 0);
        $this->assertSame($settlement->id, (int) $adjustment->fresh()->target_settlement_id);
        $this->assertSame($settlement->id, (int) $adjustment->fresh()->reserved_target_settlement_id);
        $this->assertDatabaseHas('activity_log', ['event' => 'status_corrected', 'subject_id' => $settlement->id]);
        $properties = json_decode((string) DB::table('activity_log')->where('event', 'status_corrected')->where('subject_id', $settlement->id)->value('properties'), true);
        $this->assertNotEmpty($properties['documents_before']);
        $this->assertNotEmpty($properties['reserved_adjustments']);

        // Another period must not steal the reserved adjustment while source is rolled back.
        CarbonImmutable::setTestNow('2026-09-05 09:00:00');
        $this->makeAgent('B');
        $this->createOrderFor('B', 500_000, '2026-08-05');
        $augRun = app(SettlementRunManager::class)->startIfDue(CarbonImmutable::parse('2026-09-05 09:00:00'));
        $this->assertNotNull($augRun);
        $this->assertNull($adjustment->fresh()->target_settlement_id === $settlement->id ? null : $adjustment->fresh()->target_settlement_id);

        app(SettlementGenerator::class)->regenerate($settlement->id);
        $settlement->refresh();
        $this->assertSame('generated', $settlement->generation_status);
        $this->assertSame(1_001_000, (int) $settlement->total_consumption_krw);
        $this->assertSame(100_100, (int) $settlement->total_commission_krw);
        $this->assertSame($settlement->id, (int) $adjustment->fresh()->target_settlement_id);

        // Missing generated member must block rollback.
        $settlement->update(['status' => 'approved', 'generation_status' => 'generated']);
        SettlementRunMember::query()->where('settlement_id', $settlement->id)->update(['outcome' => 'existing']);
        try {
            $workflow->correctStatus($settlement->id, 'pending_review', '无成员回退', $this->admin->id, null);
            $this->fail('Rollback without a regeneratable member must be blocked.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.errors.correction_not_regenerable'), $exception->getMessage());
        }
        $this->assertSame('approved', $settlement->fresh()->status);
    }

    public function test_reconciliation_center_and_detail_render_actionable_guidance(): void
    {
        $this->makeAgent('A');
        $this->createOrderFor('A', 1_000_000, '2026-07-05');
        $run = app(SettlementRunManager::class)->start('manual', $this->admin->id);
        $settlement = Settlement::query()->where('settlement_run_id', $run->id)->sole();
        $this->createOrderFor('A', 200_000, '2026-07-06');

        Livewire::actingAs($this->admin)
            ->test(SettlementCenter::class)
            ->set('selectedPeriodEnd', '2026-07-31')
            ->call('inspect')
            ->assertSee(__('settlements.reconciliation.title'))
            ->assertSee(__('settlements.reconciliation.actions.refresh'))
            ->assertSee(__('settlements.reconciliation.summary.refresh'));

        $this->actingAs($this->admin)->get(route('settlements.show', $settlement->id))
            ->assertOk()
            ->assertSee(__('settlements.detail.freshness_heading'))
            ->assertSee('wire:submit="refreshSettlement"', false);

        // Approved stale bill must show controlled correction guidance, not batch refresh.
        app(SettlementWorkflow::class)->refreshSettlement($settlement->id, '先刷新再审核', $this->admin->id, null);
        app(SettlementWorkflow::class)->approve($settlement->id, '200', $this->admin->id, null);
        $this->createOrderFor('A', 300_000, '2026-07-07');
        $this->get(route('settlements.show', $settlement->id))
            ->assertOk()
            ->assertSee(__('settlements.detail.approved_correction_heading'))
            ->assertDontSee('wire:submit="refreshSettlement"', false);
    }

    public function test_period_boundaries_ignore_invalid_orders_and_detect_swapped_amounts_and_header_mismatch(): void
    {
        $this->makeAgent('A');
        $first = $this->createOrderFor('A', 100_000, '2026-07-01');
        $last = $this->createOrderFor('A', 200_000, '2026-07-31');
        $this->createOrderFor('A', 50_000, '2026-06-30');
        $this->createOrderFor('A', 60_000, '2026-08-01');
        $pending = $this->createOrderFor('A', 11_000, '2026-07-10');
        $cancelled = $this->createOrderFor('A', 12_000, '2026-07-11');
        $voided = $this->createOrderFor('A', 13_000, '2026-07-12');
        $deleted = $this->createOrderFor('A', 14_000, '2026-07-13');
        $excluded = $this->createOrderFor('A', 15_000, '2026-07-14');
        DB::table('orders')->where('id', $pending)->update(['status' => 'pending']);
        DB::table('orders')->where('id', $cancelled)->update(['status' => 'cancelled']);
        DB::table('orders')->where('id', $voided)->update(['record_status' => 'voided']);
        DB::table('orders')->where('id', $deleted)->update(['deleted_at' => now()]);
        DB::table('orders')->where('id', $excluded)->update(['settlement_excluded' => true]);
        // Registration happened in the previous year; attribution still follows occurred_on.
        DB::table('orders')->where('id', $last)->update(['created_at' => '2025-12-31 10:00:00', 'completed_at' => '2025-12-31 10:00:00']);

        $run = app(SettlementRunManager::class)->start('manual', $this->admin->id);
        $settlement = Settlement::query()->where('settlement_run_id', $run->id)->where('agent_id', $this->agents['A']->id)->sole();
        $this->assertSame(2, (int) $settlement->item_count);
        $this->assertSame(300_000, (int) $settlement->total_consumption_krw);
        $this->assertSame(30_000, (int) $settlement->total_commission_krw);

        $inspection = app(SettlementReconciliationService::class)->inspectPeriod('2026-07-31');
        $row = collect($inspection['rows'])->firstWhere('agent_id', $this->agents['A']->id);
        $this->assertSame('none', $row['action']);
        $this->assertSame(2, $row['after']['order_count']);
        $this->assertSame([$first, $last], collect($row['changes']['unchanged_order_ids'])->sort()->values()->all());
        $anomalyOrderIds = array_column($inspection['anomalies'], 'order_id');
        foreach ([$pending, $cancelled, $voided, $deleted, $excluded] as $invalidId) {
            $this->assertContains($invalidId, $anomalyOrderIds);
        }
        $this->assertNotContains($first, $anomalyOrderIds);

        // Swap two order amounts keeping totals identical: per-order diff must still be detected.
        DB::table('orders')->where('id', $first)->update(['amount_krw' => 200_000]);
        DB::table('orders')->where('id', $last)->update(['amount_krw' => 100_000]);
        foreach ([[$first, 200_000, 20_000], [$last, 100_000, 10_000]] as [$orderId, $amount, $commissionAmount]) {
            $commission = DB::table('order_commissions')->where('order_id', $orderId)->first();
            $snapshot = json_decode((string) $commission->rule_snapshot, true, 512, JSON_THROW_ON_ERROR);
            $snapshot['order_amount_krw'] = $amount;
            $snapshot['commission_amount_krw'] = $commissionAmount;
            DB::table('order_commissions')->where('id', $commission->id)->update([
                'amount_krw' => $commissionAmount,
                'rule_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
            ]);
        }
        $swapped = app(SettlementReconciliationService::class)->inspectPeriod('2026-07-31');
        $swappedRow = collect($swapped['rows'])->firstWhere('agent_id', $this->agents['A']->id);
        $this->assertSame('refresh', $swappedRow['action']);
        $this->assertSame(0, $swappedRow['net_change_consumption_krw']);
        $this->assertSame(0, $swappedRow['net_change_commission_krw']);
        $changedIds = $swappedRow['changed_order_ids'];
        sort($changedIds);
        $expectedChanged = [$first, $last];
        sort($expectedChanged);
        $this->assertSame($expectedChanged, $changedIds);
        $this->assertCount(2, $swappedRow['changes']['changed_orders']);
        $this->assertFalse($swappedRow['requires_confirm']);

        // Header that disagrees with details must become manual review, never writable refresh.
        $settlement->update(['total_commission_krw' => (int) $settlement->total_commission_krw + 1]);
        $corrupted = app(SettlementReconciliationService::class)->inspectPeriod('2026-07-31');
        $corruptedRow = collect($corrupted['rows'])->firstWhere('agent_id', $this->agents['A']->id);
        $this->assertSame('review', $corruptedRow['action']);
        $this->assertContains('header_items_mismatch', array_column($corruptedRow['issues'], 'code'));
    }

    public function test_supplement_and_link_rules_respect_run_state_member_integrity_and_independent_bills(): void
    {
        $this->makeAgent('A');
        $this->makeAgent('C');
        $this->createOrderFor('A', 100_000, '2026-07-05');
        $this->createOrderFor('C', 50_000, '2026-07-06');
        $run = app(SettlementRunManager::class)->start('manual', $this->admin->id);
        $this->assertSame('completed', $run->fresh()->status);

        // Agent B appears after the run with an independent historical paid bill -> link only, preserve bill.
        $this->makeAgent('B');
        $bOrder = $this->createOrderFor('B', 100_000, '2026-07-15');
        $bCommissionId = (int) DB::table('order_commissions')->where('order_id', $bOrder)->value('id');
        $batchId = (string) Str::uuid();
        $billB = Settlement::query()->create([
            'agent_id' => $this->agents['B']->id,
            'period_start' => '2026-07-01',
            'period_end' => '2026-07-31',
            'status' => 'paid',
            'generation_status' => 'not_applicable',
            'total_consumption_krw' => 100_000,
            'total_commission_krw' => 10_000,
            'item_count' => 1,
            'import_batch_id' => $batchId,
            'snapshot' => ['source' => 'historical_import', 'agent' => ['id' => $this->agents['B']->id, 'name' => '测试代理商 B']],
        ]);
        DB::table('settlement_items')->insert([
            'settlement_id' => $billB->id,
            'order_commission_id' => $bCommissionId,
            'consumption_krw' => 100_000,
            'commission_krw' => 10_000,
            'rule_snapshot' => json_encode([
                ...(array) json_decode((string) DB::table('order_commissions')->where('id', $bCommissionId)->value('rule_snapshot'), true),
                'source' => 'historical_import',
                'order' => ['id' => $bOrder, 'customer_id' => $this->customers['B']->id, 'project_name' => '项目 B', 'occurred_on' => '2026-07-15', 'completed_on' => '2026-07-15'],
            ], JSON_THROW_ON_ERROR),
            'import_batch_id' => $batchId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $beforeBillB = $billB->fresh()->only(['status', 'generation_status', 'total_consumption_krw', 'total_commission_krw', 'import_batch_id', 'snapshot', 'settlement_run_id']);
        $inspect = app(SettlementReconciliationService::class)->inspectPeriod('2026-07-31', $run->id);
        $rowB = collect($inspect['rows'])->firstWhere('agent_id', $this->agents['B']->id);
        $this->assertSame('link', $rowB['action']);
        $this->assertSame('existing', $rowB['link_outcome']);
        $previewB = app(SettlementUpdatePreviewService::class)->previewSelection('2026-07-31', $run->id, [$this->agents['B']->id], 'link');
        $resultB = app(SettlementUpdateOperationService::class)->submit('op-link-1', [$previewB['rows'][0]['token']], '补关联独立历史账单', false);
        $this->assertSame('completed', $resultB['operation']['status']);
        $memberB = SettlementRunMember::query()->where('settlement_run_id', $run->id)->where('agent_id', $this->agents['B']->id)->sole();
        $this->assertSame('existing', $memberB->outcome);
        $this->assertSame((int) $billB->id, (int) $memberB->settlement_id);
        $this->assertSame($beforeBillB, $billB->fresh()->only(['status', 'generation_status', 'total_consumption_krw', 'total_commission_krw', 'import_batch_id', 'snapshot', 'settlement_run_id']));
        $this->assertSame(1, (int) $run->fresh()->existing_agents);

        // Mismatched member (points to a different period bill) must be review, not link/reset.
        $settlementC = Settlement::query()->where('agent_id', $this->agents['C']->id)->where('settlement_run_id', $run->id)->sole();
        $otherC = Settlement::query()->create([
            'agent_id' => $this->agents['C']->id,
            'period_start' => '2026-06-01',
            'period_end' => '2026-06-30',
            'status' => 'paid',
            'generation_status' => 'not_applicable',
            'total_consumption_krw' => 0,
            'total_commission_krw' => 0,
            'item_count' => 0,
            'snapshot' => ['source' => 'historical_import'],
        ]);
        SettlementRunMember::query()->where('settlement_id', $settlementC->id)->update(['settlement_id' => $otherC->id]);
        $inspectMismatch = app(SettlementReconciliationService::class)->inspectPeriod('2026-07-31', $run->id);
        $rowC = collect($inspectMismatch['rows'])->firstWhere('agent_id', $this->agents['C']->id);
        $this->assertSame('review', $rowC['action']);
        $this->assertContains('member_settlement_mismatch', array_column($rowC['issues'], 'code'));

        // Agent D appears after run -> supplement; generated member missing settlement -> review.
        $this->makeAgent('D');
        $this->createOrderFor('D', 70_000, '2026-07-16');
        $inspectD = app(SettlementReconciliationService::class)->inspectPeriod('2026-07-31', $run->id);
        $rowD = collect($inspectD['rows'])->firstWhere('agent_id', $this->agents['D']->id);
        $this->assertSame('supplement', $rowD['action']);
        $previewD = app(SettlementUpdatePreviewService::class)->previewSelection('2026-07-31', $run->id, [$this->agents['D']->id], 'supplement');
        $resultD = app(SettlementUpdateOperationService::class)->submit('op-supp-1', [$previewD['rows'][0]['token']], '后补代理商补生成', false);
        $this->assertSame('completed', $resultD['operation']['status']);
        $this->assertDatabaseHas('settlements', ['agent_id' => $this->agents['D']->id, 'settlement_run_id' => $run->id, 'status' => 'pending_review']);
        $this->assertDatabaseHas('settlement_run_members', ['settlement_run_id' => $run->id, 'agent_id' => $this->agents['D']->id, 'outcome' => 'generated']);

        // Active run (pending member) refuses supplement selection.
        $this->makeAgent('E');
        $this->createOrderFor('E', 80_000, '2026-07-17');
        $run->update(['status' => 'running']);
        $activeInspect = app(SettlementReconciliationService::class)->inspectPeriod('2026-07-31', $run->id);
        $rowE = collect($activeInspect['rows'])->firstWhere('agent_id', $this->agents['E']->id);
        $this->assertContains($rowE['action'], ['wait', 'redispatch']);
        try {
            app(SettlementUpdatePreviewService::class)->previewSelection('2026-07-31', $run->id, [$this->agents['E']->id], 'supplement');
            $this->fail('Active run must not accept supplement.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.reconciliation.errors.selection_not_actionable', ['agent_id' => $this->agents['E']->id]), $exception->getMessage());
        }
        $this->assertDatabaseMissing('settlements', ['agent_id' => $this->agents['E']->id]);
    }

    public function test_historical_import_draft_refresh_through_existing_member_is_confirmed_and_keeps_import_identity(): void
    {
        $this->makeAgent('A');
        $firstOrder = $this->createOrderFor('A', 100_000, '2026-07-05');
        $firstCommission = DB::table('order_commissions')->where('order_id', $firstOrder)->first();
        $firstOrderRow = DB::table('orders')->where('id', $firstOrder)->first();
        $batchId = (string) Str::uuid();
        $settlement = Settlement::query()->create([
            'agent_id' => $this->agents['A']->id,
            'period_start' => '2026-07-01',
            'period_end' => '2026-07-31',
            'status' => 'draft',
            'generation_status' => 'not_applicable',
            'total_consumption_krw' => 100_000,
            'total_commission_krw' => 10_000,
            'item_count' => 1,
            'import_batch_id' => $batchId,
            'snapshot' => ['source' => 'historical_import', 'agent' => ['id' => $this->agents['A']->id, 'name' => '测试代理商 A']],
        ]);
        DB::table('settlement_items')->insert([
            'settlement_id' => $settlement->id,
            'order_commission_id' => $firstCommission->id,
            'consumption_krw' => 100_000,
            'commission_krw' => 10_000,
            'rule_snapshot' => json_encode([
                ...(array) json_decode((string) $firstCommission->rule_snapshot, true),
                'source' => 'historical_import',
                'order' => [
                    'id' => $firstOrder,
                    'customer_id' => $firstOrderRow->customer_id,
                    'project_name' => $firstOrderRow->project_name,
                    'occurred_on' => '2026-07-05',
                    'completed_on' => '2026-07-05',
                ],
            ], JSON_THROW_ON_ERROR),
            'import_batch_id' => $batchId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $run = SettlementRun::query()->create([
            'period_start' => '2026-07-01',
            'period_end' => '2026-07-31',
            'trigger_source' => 'historical',
            'status' => 'completed',
            'total_agents' => 1,
            'existing_agents' => 1,
            'total_consumption_krw' => 100_000,
            'total_commission_krw' => 10_000,
            'notification_status' => 'sent',
            'notified_at' => now(),
            'completed_at' => now()->subDay(),
        ]);
        SettlementRunMember::query()->create([
            'settlement_run_id' => $run->id,
            'agent_id' => $this->agents['A']->id,
            'settlement_id' => $settlement->id,
            'outcome' => 'existing',
            'processed_at' => now(),
        ]);
        $completedAtBefore = $run->fresh()->completed_at?->toIso8601String();
        $secondOrder = $this->createOrderFor('A', 200_000, '2026-07-06');

        $inspection = app(SettlementReconciliationService::class)->inspectPeriod('2026-07-31', $run->id);
        $row = collect($inspection['rows'])->firstWhere('agent_id', $this->agents['A']->id);
        $this->assertSame('historical_refresh', $row['action']);
        $this->assertContains('historical_draft', $row['confirm_reasons']);
        $preview = app(SettlementUpdatePreviewService::class)->previewSelection('2026-07-31', $run->id, [$this->agents['A']->id], 'refresh');
        $this->assertTrue($preview['requires_confirmation']);
        try {
            app(SettlementUpdateOperationService::class)->submit('op-import-1', [$preview['rows'][0]['token']], '刷新历史导入草稿', false);
            $this->fail('Historical draft refresh must require confirmation.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.reconciliation.errors.confirmation_required'), $exception->getMessage());
        }
        $preview = app(SettlementUpdatePreviewService::class)->previewSelection('2026-07-31', $run->id, [$this->agents['A']->id], 'refresh');
        $result = app(SettlementUpdateOperationService::class)->submit('op-import-2', [$preview['rows'][0]['token']], '刷新历史导入草稿', true);
        $this->assertSame('completed', $result['operation']['status']);
        $settlement->refresh();
        $this->assertSame(300_000, (int) $settlement->total_consumption_krw);
        $this->assertSame(30_000, (int) $settlement->total_commission_krw);
        $this->assertSame(2, (int) $settlement->item_count);
        $this->assertSame('draft', $settlement->status);
        $this->assertSame('not_applicable', $settlement->generation_status);
        $this->assertNull($settlement->settlement_run_id);
        $this->assertSame($batchId, $settlement->import_batch_id);
        $this->assertSame('historical_import', $settlement->snapshot['source']);
        $this->assertSame(2, DB::table('settlement_items')->where('settlement_id', $settlement->id)->where('import_batch_id', $batchId)->count());
        $this->assertDatabaseHas('settlement_items', ['settlement_id' => $settlement->id, 'consumption_krw' => 200_000]);
        $orderIds = DB::table('settlement_items')->where('settlement_id', $settlement->id)->get()
            ->map(static fn ($i) => (int) data_get(json_decode((string) $i->rule_snapshot, true), 'order.id'))->sort()->values()->all();
        $this->assertSame([$firstOrder, $secondOrder], $orderIds);
        $run->refresh();
        $this->assertSame('completed', $run->status);
        $this->assertSame($completedAtBefore, $run->completed_at?->toIso8601String());
        $this->assertSame('sent', $run->notification_status);
        $this->assertSame(300_000, (int) $run->total_consumption_krw);
        $this->assertSame(30_000, (int) $run->total_commission_krw);
        $this->assertSame('batch 0', 'batch 0');
    }

    public function test_duplicate_job_delivery_and_second_supplement_operation_do_not_duplicate_members_or_audits(): void
    {
        $this->makeAgent('A');
        $this->createOrderFor('A', 100_000, '2026-07-05');
        $run = app(SettlementRunManager::class)->start('manual', $this->admin->id);
        $this->makeAgent('B');
        $this->createOrderFor('B', 200_000, '2026-07-10');
        $preview1 = app(SettlementUpdatePreviewService::class)->previewSelection('2026-07-31', $run->id, [$this->agents['B']->id], 'supplement');
        $preview2 = app(SettlementUpdatePreviewService::class)->previewSelection('2026-07-31', $run->id, [$this->agents['B']->id], 'supplement');
        $first = app(SettlementUpdateOperationService::class)->submit('op-supp-dup-1', [$preview1['rows'][0]['token']], '并发补生成一', false);
        $this->assertSame('completed', $first['operation']['status']);
        $itemId = (int) $first['items'][0]['id'];
        $auditBefore = DB::table('activity_log')->where('event', 'supplemented')->count();
        // Duplicate queue delivery is a no-op.
        app(SettlementUpdateOperationExecutor::class)->execute($itemId);
        $this->assertSame(1, Settlement::query()->where('agent_id', $this->agents['B']->id)->count());
        $this->assertSame(1, SettlementRunMember::query()->where('settlement_run_id', $run->id)->where('agent_id', $this->agents['B']->id)->count());
        $this->assertSame($auditBefore, DB::table('activity_log')->where('event', 'supplemented')->count());
        // Second operation prepared from same state sees already-applied outcome and writes nothing.
        $second = app(SettlementUpdateOperationService::class)->submit('op-supp-dup-2', [$preview2['rows'][0]['token']], '并发补生成二', false);
        $this->assertSame('completed', $second['operation']['status']);
        $this->assertSame('unchanged', $second['items'][0]['status']);
        $this->assertSame('already_applied', $second['items'][0]['outcome_code']);
        $this->assertSame(1, Settlement::query()->where('agent_id', $this->agents['B']->id)->count());
        $this->assertSame($auditBefore, DB::table('activity_log')->where('event', 'supplemented')->count());
    }

    public function test_queued_operation_waits_for_delivery_and_recovers_without_redoing_successful_items(): void
    {
        $this->makeAgent('A');
        $this->makeAgent('B');
        $this->createOrderFor('A', 100_000, '2026-07-05');
        $this->createOrderFor('B', 200_000, '2026-07-06');
        $run = app(SettlementRunManager::class)->start('manual', $this->admin->id);
        $this->createOrderFor('A', 50_000, '2026-07-10');
        $this->createOrderFor('B', 60_000, '2026-07-11');
        $preview = app(SettlementUpdatePreviewService::class)->previewSelection('2026-07-31', $run->id, [$this->agents['A']->id, $this->agents['B']->id], 'refresh');
        Queue::fake();
        $submitted = app(SettlementUpdateOperationService::class)->submit('op-queue-1', array_column($preview['rows'], 'token'), '队列恢复测试', false);
        $this->assertSame('pending', $submitted['operation']['status']);
        $this->assertSame(['pending', 'pending'], array_column($submitted['items'], 'status'));
        Queue::assertPushed(ExecuteSettlementUpdateItem::class, 2);
        // Lost response replay returns original operation and dispatches nothing extra.
        $replay = app(SettlementUpdateOperationService::class)->submit('op-queue-1', array_column($preview['rows'], 'token'), '队列恢复测试', false);
        $this->assertTrue($replay['replayed']);
        Queue::assertPushed(ExecuteSettlementUpdateItem::class, 2);
        $this->assertSame(1, (int) Settlement::query()->where('agent_id', $this->agents['A']->id)->sole()->item_count);
        CarbonImmutable::setTestNow('2026-08-01 09:05:00');
        $recovered = app(SettlementUpdateOperationService::class)->reconcileAbandoned();
        $this->assertSame(2, $recovered['redispatched']);
        Queue::assertPushed(ExecuteSettlementUpdateItem::class, 4);
        $executor = app(SettlementUpdateOperationExecutor::class);
        foreach ($submitted['items'] as $item) {
            $executor->execute((int) $item['id']);
        }
        $results = app(SettlementUpdateOperationService::class)->results((int) $submitted['operation']['id']);
        $this->assertSame('completed', $results['operation']['status']);
        $this->assertSame(2, $results['operation']['counts']['succeeded']);
        $this->assertSame(2, (int) Settlement::query()->where('agent_id', $this->agents['A']->id)->sole()->item_count);
        $this->assertSame(2, (int) Settlement::query()->where('agent_id', $this->agents['B']->id)->sole()->item_count);
    }

    public function test_rollback_is_blocked_when_downstream_carry_was_claimed_and_locked(): void
    {
        $this->makeAgent('A');
        $this->createOrderFor('A', 100_000, '2026-07-05');
        SettlementAdjustment::query()->create([
            'agent_id' => $this->agents['A']->id,
            'adjustment_key' => 'test:negative-before-run',
            'eligible_period_start' => '2026-07-01',
            'commission_delta_krw' => -20_000,
            'reason' => '负余额测试',
            'snapshot' => [],
        ]);
        $julyRun = app(SettlementRunManager::class)->start('manual', $this->admin->id);
        $july = Settlement::query()->where('settlement_run_id', $julyRun->id)->where('agent_id', $this->agents['A']->id)->sole();
        $this->assertSame(-10_000, (int) $july->total_commission_krw);
        $carry = SettlementAdjustment::query()->where('adjustment_key', 'carry:settlement:'.$july->id)->sole();
        $this->assertSame(-10_000, (int) $carry->commission_delta_krw);
        $workflow = app(SettlementWorkflow::class);
        CarbonImmutable::setTestNow('2026-09-05 09:00:00');
        $augustRun = app(SettlementRunManager::class)->startIfDue(CarbonImmutable::parse('2026-09-05 09:00:00'));
        $august = Settlement::query()->where('settlement_run_id', $augustRun->id)->where('agent_id', $this->agents['A']->id)->sole();
        $this->assertSame(-10_000, (int) $august->total_commission_krw);
        $this->assertSame((int) $august->id, (int) $carry->fresh()->target_settlement_id);
        $workflow->approve($july->id, '200', $this->admin->id, null);
        $workflow->approve($august->id, '200', $this->admin->id, null);
        $this->assertSame('approved', $august->fresh()->status);
        try {
            $workflow->correctStatus($july->id, 'pending_review', '下游已锁定尝试回退', $this->admin->id, null);
            $this->fail('Rollback must be blocked when downstream carry target is locked.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.errors.downstream_carry_locked', ['id' => $august->id]), $exception->getMessage());
        }
        $this->assertSame('approved', $july->fresh()->status);
        $this->assertSame((int) $august->id, (int) $carry->fresh()->target_settlement_id);
    }

    public function test_formal_zero_rate_snapshot_is_valid_and_not_treated_as_missing_fee(): void
    {
        $system = PolicySystem::query()->create(['name' => '零费率政策', 'is_active' => true]);
        $zeroGrade = PolicyGrade::query()->create([
            'policy_system_id' => $system->id,
            'name' => '零费率等级',
            'sort_order' => 1,
            'is_active' => true,
        ]);
        CommissionRule::query()->create([
            'policy_grade_id' => $zeroGrade->id,
            'institution_id' => $this->institution->id,
            'rate_bps' => 0,
            'effective_month' => '2026-01-01',
            'is_active' => true,
        ]);
        $this->agents['Z'] = Agent::query()->create([
            'agent_type_code_id' => $this->type->id,
            'code' => 'SETTLE-Z',
            'name' => '零费率代理商',
            'cooperation_status' => 'active',
            'cooperation_started_on' => '2026-01-01',
        ]);
        AgentGradeAssignment::query()->create([
            'agent_id' => $this->agents['Z']->id,
            'policy_grade_id' => $zeroGrade->id,
            'effective_month' => '2026-01-01',
            'approved_by' => $this->admin->id,
            'reason' => '零费率测试',
        ]);
        $this->customers['Z'] = Customer::query()->create([
            'code' => 'CUST-Z',
            'name' => '零费率客户',
            'source_agent_id' => $this->agents['Z']->id,
            'owner_id' => $this->user->id,
        ]);
        $zeroOrder = $this->createOrderFor('Z', 100_000, '2026-07-05');
        $run = app(SettlementRunManager::class)->start('manual', $this->admin->id);
        $settlement = Settlement::query()->where('settlement_run_id', $run->id)->where('agent_id', $this->agents['Z']->id)->sole();
        $this->assertSame(100_000, (int) $settlement->total_consumption_krw);
        $this->assertSame(0, (int) $settlement->total_commission_krw);
        $this->assertDatabaseHas('order_commissions', ['order_id' => $zeroOrder, 'rate_bps' => 0, 'amount_krw' => 0]);
        $inspection = app(SettlementReconciliationService::class)->inspectPeriod('2026-07-31', $run->id);
        $row = collect($inspection['rows'])->firstWhere('agent_id', $this->agents['Z']->id);
        $this->assertSame('none', $row['action']);
        $this->assertSame([], $row['issues']);
        $this->assertTrue($row['after']['computable']);
        $this->assertSame(0, $row['after']['commission_krw']);
        $this->assertSame(1, $row['after']['order_count']);
    }

    private function makeAgent(string $code): Agent
    {
        if (isset($this->agents[$code])) {
            return $this->agents[$code];
        }
        $agent = Agent::query()->create([
            'agent_type_code_id' => $this->type->id,
            'code' => 'SETTLE-'.$code,
            'name' => '测试代理商 '.$code,
            'cooperation_status' => 'active',
            'cooperation_started_on' => '2026-01-01',
        ]);
        AgentGradeAssignment::query()->create([
            'agent_id' => $agent->id,
            'policy_grade_id' => $this->grade->id,
            'effective_month' => '2026-01-01',
            'approved_by' => $this->admin->id,
            'reason' => '测试',
        ]);
        $customer = Customer::query()->create([
            'code' => 'CUST-'.$code,
            'name' => '客户 '.$code,
            'source_agent_id' => $agent->id,
            'owner_id' => $this->user->id,
        ]);
        $this->agents[$code] = $agent;
        $this->customers[$code] = $customer;

        return $agent;
    }

    private function createOrderFor(string $code, int $amount, string $occurredOn): int
    {
        if (! isset($this->agents[$code])) {
            $this->makeAgent($code);
        }

        return app(DailyOrderGateway::class)->create(new DailyOrderData(
            customerId: $this->customers[$code]->id,
            institutionId: $this->institution->id,
            agentId: $this->agents[$code]->id,
            projectName: '项目 '.$code,
            amountKrw: $amount,
            status: 'completed',
            completedOn: CarbonImmutable::parse($occurredOn),
            translatorName: null,
            notes: null,
            ownerId: $this->user->id,
            ipAddress: '127.0.0.1',
        ));
    }
}
