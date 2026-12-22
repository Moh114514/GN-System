<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentGradeAssignment;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\Agent\Infrastructure\Models\PolicyGrade;
use App\Modules\Agent\Infrastructure\Models\PolicySystem;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Data\AccessContext;
use App\Modules\Config\Infrastructure\Models\Institution;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Settlement\Application\Contracts\DailyCommissionGateway;
use App\Modules\Settlement\Application\Contracts\DirectCommissionConfigurationGateway;
use App\Modules\Settlement\Application\Contracts\DirectOrderCommissionGateway;
use App\Modules\Settlement\Application\Contracts\OrderFinancialReader;
use App\Modules\Settlement\Application\Contracts\PaidOrderCorrectionGateway;
use App\Modules\Settlement\Application\Data\DirectOrderCommissionData;
use App\Modules\Settlement\Application\Data\PaidOrderCorrectionData;
use App\Modules\Settlement\Application\Data\RestoreAgentOrderCommissionData;
use App\Modules\Settlement\Application\Data\RestoreDirectOrderCommissionData;
use App\Modules\Settlement\Infrastructure\Models\BdCommissionAdjustment;
use App\Modules\Settlement\Infrastructure\Models\BdQuarterlyCommission;
use App\Modules\Settlement\Infrastructure\Models\BdQuarterlyCommissionItem;
use App\Modules\Settlement\Infrastructure\Models\CommissionRule;
use App\Modules\Settlement\Infrastructure\Models\DirectOrderCommission;
use App\Modules\Settlement\Infrastructure\Models\OrderCommission;
use App\Modules\Settlement\Infrastructure\Models\Settlement;
use App\Modules\Settlement\Infrastructure\Models\SettlementAdjustment;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class OrderLifecycleFinanceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Institution $institution;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $this->admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->institution = Institution::query()->firstOrFail();
        $this->actingAs($this->admin);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_direct_commission_uses_half_up_rounding(): void
    {
        $this->saveDirectRate(1250, '2026-09-01');
        $order = $this->createDirectOrder($this->admin, 10005);

        $id = app(DirectOrderCommissionGateway::class)->recordForCompletedOrder(
            $this->directData($order, $this->admin, 10005),
        );

        $commission = DirectOrderCommission::query()->findOrFail($id);
        $this->assertSame(1251, (int) $commission->commission_amount_krw);
        $this->assertSame(1251, (int) $commission->rule_snapshot['commission_amount_krw']);

        $halfOrder = $this->createDirectOrder($this->admin, 10004);
        $halfId = app(DirectOrderCommissionGateway::class)->recordForCompletedOrder(
            $this->directData($halfOrder, $this->admin, 10004),
        );
        $this->assertSame(1251, (int) DirectOrderCommission::query()->findOrFail($halfId)->commission_amount_krw);
    }

    public function test_existing_active_direct_commission_must_match_input(): void
    {
        $this->saveDirectRate(300, '2026-09-01');
        $order = $this->createDirectOrder($this->admin, 100000);
        $gateway = app(DirectOrderCommissionGateway::class);

        $firstId = $gateway->recordForCompletedOrder($this->directData($order, $this->admin, 100000));
        $secondId = $gateway->recordForCompletedOrder($this->directData($order, $this->admin, 100000));
        $this->assertSame($firstId, $secondId);
        $this->assertSame(1, DirectOrderCommission::query()->where('order_id', $order->id)->where('status', 'active')->count());

        try {
            $gateway->recordForCompletedOrder($this->directData($order, $this->admin, 110000));
            $this->fail('An active direct commission with a different order amount must be rejected.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.direct_commission.errors.active_conflict'), $exception->getMessage());
        }

        $this->assertSame(100000, (int) DirectOrderCommission::query()->findOrFail($firstId)->order_amount_krw);
        $this->assertSame(3000, (int) DirectOrderCommission::query()->findOrFail($firstId)->commission_amount_krw);
    }

    public function test_multiple_active_direct_commissions_block_automatic_processing(): void
    {
        $this->saveDirectRate(300, '2026-09-01');
        $order = $this->createDirectOrder($this->admin, 100000);
        $gateway = app(DirectOrderCommissionGateway::class);
        $firstId = $gateway->recordForCompletedOrder($this->directData($order, $this->admin, 100000));

        DB::statement('DROP INDEX direct_order_commissions_active_order_unique');
        $this->insertDirectCommission($order, 300, 100000, 3000, 'active');

        try {
            $gateway->recordForCompletedOrder($this->directData($order, $this->admin, 100000));
            $this->fail('Multiple active direct commissions must stop automatic processing.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.direct_commission.errors.multiple_active'), $exception->getMessage());
        }

        $this->assertSame(2, DirectOrderCommission::query()->where('order_id', $order->id)->where('status', 'active')->count());
        $this->assertNotNull(DirectOrderCommission::query()->find($firstId));
    }

    public function test_direct_restore_preserves_original_rate_and_first_registration_time_after_config_change(): void
    {
        $completedAt = CarbonImmutable::parse('2026-09-23 14:30:00', 'Asia/Shanghai');
        $this->saveDirectRate(300, '2026-09-01');
        $order = $this->createDirectOrder($this->admin, 100000, '2026-09-20', $completedAt);
        $gateway = app(DirectOrderCommissionGateway::class);
        $originalId = $gateway->recordForCompletedOrder($this->directData($order, $this->admin, 100000, $completedAt));

        $gateway->voidForOrder($order->id, $this->admin->id, '撤回误回退订单');
        $this->saveDirectRate(500, '2026-09-22');

        $originalRow = DB::table('direct_order_commissions')->where('id', $originalId)->firstOrFail();
        $originalSnapshot = json_decode((string) $originalRow->rule_snapshot, true, 512, JSON_THROW_ON_ERROR);
        $restoreData = new RestoreDirectOrderCommissionData(
            orderId: (int) $order->id,
            ownerId: (int) $this->admin->id,
            orderAmountKrw: 200000,
            completedAt: $completedAt,
            originalRateBps: 300,
            originalOrderAmountKrw: 100000,
            originalCommissionAmountKrw: 3000,
            ruleSnapshot: $originalSnapshot,
            actorId: (int) $this->admin->id,
            ipAddress: null,
            reason: '原单恢复',
            restoredFromCommissionId: (int) $originalId,
        );

        $restoredId = $gateway->restoreForCompletedOrder($restoreData);

        $restored = DirectOrderCommission::query()->findOrFail($restoredId);
        $this->assertSame('active', (string) $restored->status);
        $this->assertSame((int) $this->admin->id, (int) $restored->owner_id);
        $this->assertSame(300, (int) $restored->rate_bps);
        $this->assertSame(200000, (int) $restored->order_amount_krw);
        $this->assertSame(6000, (int) $restored->commission_amount_krw);
        $this->assertSame('2026-09-23 14:30:00', $restored->completed_at->format('Y-m-d H:i:s'));
        $this->assertSame(300, (int) $restored->rule_snapshot['rate_bps']);
        $this->assertSame(200000, (int) $restored->rule_snapshot['order_amount_krw']);
        $this->assertSame(6000, (int) $restored->rule_snapshot['commission_amount_krw']);
        $this->assertSame(100000, (int) $restored->rule_snapshot['replaced_order_amount_krw']);
        $this->assertSame(3000, (int) $restored->rule_snapshot['replaced_commission_amount_krw']);
        $this->assertSame((int) $originalId, (int) $restored->rule_snapshot['restored_from_commission_id']);
        $this->assertNotEmpty($restored->rule_snapshot['restored_at']);
        $this->assertSame('原单恢复', $restored->rule_snapshot['restore_reason']);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'direct-commission',
            'subject_id' => $restoredId,
            'event' => 'restored',
        ]);

        $this->assertDatabaseHas('direct_order_commissions', [
            'id' => $originalId,
            'status' => 'voided',
            'void_reason' => '撤回误回退订单',
        ]);
        $this->assertSame(2, DirectOrderCommission::query()->where('order_id', $order->id)->count());
        $this->assertSame(1, DirectOrderCommission::query()->where('order_id', $order->id)->where('status', 'active')->count());

        $againId = $gateway->restoreForCompletedOrder($restoreData);
        $this->assertSame($restoredId, $againId);
        $this->assertSame(1, DirectOrderCommission::query()->where('order_id', $order->id)->where('status', 'active')->count());
        $this->assertSame(2, DirectOrderCommission::query()->where('order_id', $order->id)->count());
    }

    public function test_direct_restore_blocks_incomplete_or_mismatched_snapshot(): void
    {
        $completedAt = CarbonImmutable::parse('2026-09-23 14:30:00', 'Asia/Shanghai');
        $this->saveDirectRate(300, '2026-09-01');
        $order = $this->createDirectOrder($this->admin, 100000, '2026-09-20', $completedAt);
        $gateway = app(DirectOrderCommissionGateway::class);
        $originalId = $gateway->recordForCompletedOrder($this->directData($order, $this->admin, 100000, $completedAt));
        $gateway->voidForOrder($order->id, $this->admin->id, '撤回');

        $base = [
            'orderId' => (int) $order->id,
            'ownerId' => (int) $this->admin->id,
            'orderAmountKrw' => 100000,
            'completedAt' => $completedAt,
            'originalRateBps' => 300,
            'originalOrderAmountKrw' => 100000,
            'originalCommissionAmountKrw' => 3000,
            'actorId' => (int) $this->admin->id,
            'ipAddress' => null,
            'reason' => '恢复',
            'restoredFromCommissionId' => (int) $originalId,
        ];

        foreach ([null, ['order_amount_krw' => 100000], ['order_amount_krw' => 100000, 'commission_amount_krw' => 3000, 'rate_bps' => 500, 'owner_id_at_completion' => $this->admin->id]] as $snapshot) {
            try {
                $gateway->restoreForCompletedOrder(new RestoreDirectOrderCommissionData(...[...$base, 'ruleSnapshot' => $snapshot]));
                $this->fail('An incomplete or mismatched direct snapshot must not be restored.');
            } catch (DomainException $exception) {
                $this->assertSame(__('settlements.direct_commission.errors.snapshot_invalid'), $exception->getMessage());
            }
        }

        $this->assertSame(0, DirectOrderCommission::query()->where('order_id', $order->id)->where('status', 'active')->count());
    }

    public function test_direct_restore_rejects_active_row_that_does_not_match_the_restore_target(): void
    {
        $this->saveDirectRate(300, '2026-09-01');
        $order = $this->createDirectOrder($this->admin, 100000);
        $gateway = app(DirectOrderCommissionGateway::class);
        $originalId = $gateway->recordForCompletedOrder($this->directData($order, $this->admin, 100000));
        $snapshot = DB::table('direct_order_commissions')->where('id', $originalId)->value('rule_snapshot');
        $snapshot = json_decode((string) $snapshot, true, 512, JSON_THROW_ON_ERROR);

        try {
            $gateway->restoreForCompletedOrder(new RestoreDirectOrderCommissionData(
                orderId: (int) $order->id,
                ownerId: (int) $this->admin->id,
                orderAmountKrw: 100000,
                completedAt: CarbonImmutable::parse('2026-09-23 14:30:00', 'Asia/Shanghai'),
                originalRateBps: 500,
                originalOrderAmountKrw: 100000,
                originalCommissionAmountKrw: 5000,
                ruleSnapshot: $snapshot,
                actorId: (int) $this->admin->id,
                ipAddress: null,
                reason: '错误恢复目标',
                restoredFromCommissionId: (int) $originalId,
            ));
            $this->fail('Restore must not silently accept an active row with a different rate.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.direct_commission.errors.active_conflict'), $exception->getMessage());
        }

        $this->assertSame(1, DirectOrderCommission::query()->where('order_id', $order->id)->where('status', 'active')->count());
        $this->assertSame(300, (int) DirectOrderCommission::query()->findOrFail($originalId)->rate_bps);
    }

    public function test_direct_active_unique_index_rejects_second_active_row(): void
    {
        $order = $this->createDirectOrder($this->admin, 100000);
        $this->insertDirectCommission($order, 300, 100000, 3000, 'active');

        $this->expectException(QueryException::class);
        $this->insertDirectCommission($order, 300, 100000, 3000, 'active');
    }

    public function test_direct_active_unique_index_migration_rejects_existing_duplicates_without_cleaning(): void
    {
        $order = $this->createDirectOrder($this->admin, 100000);
        DB::statement('DROP INDEX direct_order_commissions_active_order_unique');
        $this->insertDirectCommission($order, 300, 100000, 3000, 'active');
        $this->insertDirectCommission($order, 300, 100000, 3000, 'active');

        $migration = require database_path('migrations/2026_12_22_000200_add_direct_order_commission_active_unique_index.php');

        try {
            $migration->up();
            $this->fail('The migration must refuse to add the unique index while duplicate active rows exist.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('1 order(s)', $exception->getMessage());
            $this->assertStringContainsString((string) $order->id, $exception->getMessage());
        }

        $this->assertSame(2, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count());
    }

    public function test_agent_rollback_rejects_existing_settlement_adjustments(): void
    {
        $agent = $this->createAgent();
        $order = $this->createAgentOrder($agent);
        $commission = $this->createAgentCommission($order, $agent);
        SettlementAdjustment::query()->create([
            'agent_id' => $agent->id,
            'source_order_id' => $order->id,
            'order_commission_id' => $commission->id,
            'original_settlement_id' => null,
            'target_settlement_id' => null,
            'adjustment_key' => 'finance-test-adjustment-'.$order->id,
            'eligible_period_start' => '2026-08-01',
            'consumption_delta_krw' => 0,
            'commission_delta_krw' => -100,
            'reason' => '已生成差额',
            'created_by' => $this->admin->id,
            'snapshot' => [],
        ]);

        try {
            app(DailyCommissionGateway::class)->rollbackForOrder((int) $order->id);
            $this->fail('Rollback must be rejected while settlement adjustments reference the order.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.errors.order_in_settlement'), $exception->getMessage());
        }

        $this->assertDatabaseHas('order_commissions', ['id' => $commission->id, 'order_id' => $order->id]);
    }

    public function test_agent_rollback_deletes_unreferenced_commission(): void
    {
        $agent = $this->createAgent();
        $order = $this->createAgentOrder($agent);
        $commission = $this->createAgentCommission($order, $agent);

        app(DailyCommissionGateway::class)->rollbackForOrder((int) $order->id);

        $this->assertDatabaseMissing('order_commissions', ['id' => $commission->id]);
    }

    public function test_agent_restore_preserves_confirmed_rate_on_unchanged_date_and_is_idempotent(): void
    {
        $agent = $this->createAgent();
        $order = $this->createAgentOrder($agent);
        $ruleSnapshot = [
            'agent' => ['id' => $agent->id, 'code' => (string) $agent->code, 'name' => (string) $agent->name],
            'policy_system' => ['id' => 1, 'name' => '原政策'],
            'policy_grade' => ['id' => 2, 'name' => '原等级', 'assignment_id' => 3, 'effective_month' => '2026-07-01'],
            'institution_id' => $this->institution->id,
            'rule_source' => 'grade_institution_rule',
            'rule_id' => 99,
            'rule_effective_month' => '2026-07-01',
            'rate_bps' => 1000,
            'order_amount_krw' => 10000,
            'commission_amount_krw' => 1000,
            'calculated_at' => '2026-07-15T12:00:00+08:00',
        ];
        $data = new RestoreAgentOrderCommissionData(
            orderId: (int) $order->id,
            agentId: (int) $agent->id,
            institutionId: (int) $this->institution->id,
            orderAmountKrw: 12000,
            occurredOn: CarbonImmutable::parse('2026-07-15'),
            occurredOnChanged: false,
            originalRateBps: 1000,
            originalOrderAmountKrw: 10000,
            originalCommissionAmountKrw: 1000,
            ruleSnapshot: $ruleSnapshot,
            overrideReason: '原特批原因',
            actorId: (int) $this->admin->id,
            ipAddress: null,
            reason: '恢复原推广费',
        );

        $restoredId = app(DailyCommissionGateway::class)->restoreForCompletedOrder($data);
        $restored = OrderCommission::query()->findOrFail($restoredId);

        $this->assertSame((int) $agent->id, (int) $restored->agent_id);
        $this->assertSame(1000, (int) $restored->rate_bps);
        $this->assertSame(1200, (int) $restored->amount_krw);
        $this->assertSame('原特批原因', $restored->override_reason);
        $this->assertSame(12000, (int) $restored->rule_snapshot['order_amount_krw']);
        $this->assertSame(1200, (int) $restored->rule_snapshot['commission_amount_krw']);
        $this->assertSame(10000, (int) $restored->rule_snapshot['replaced_order_amount_krw']);
        $this->assertSame(1000, (int) $restored->rule_snapshot['replaced_commission_amount_krw']);
        $this->assertSame(1000, (int) $restored->rule_snapshot['original_rate_bps']);
        $this->assertNotEmpty($restored->rule_snapshot['restored_at']);
        $this->assertSame('恢复原推广费', $restored->rule_snapshot['restore_reason']);
        $this->assertSame('restored_with_confirmed_snapshot', $restored->rule_snapshot['corrections'][0]['basis']);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'commission',
            'subject_id' => $restoredId,
            'event' => 'restored',
        ]);

        $againId = app(DailyCommissionGateway::class)->restoreForCompletedOrder($data);
        $this->assertSame($restoredId, $againId);
        $this->assertSame(1, OrderCommission::query()->where('order_id', $order->id)->count());
    }

    public function test_agent_restore_blocks_incomplete_snapshot(): void
    {
        $agent = $this->createAgent();
        $order = $this->createAgentOrder($agent);

        try {
            app(DailyCommissionGateway::class)->restoreForCompletedOrder(new RestoreAgentOrderCommissionData(
                orderId: (int) $order->id,
                agentId: (int) $agent->id,
                institutionId: (int) $this->institution->id,
                orderAmountKrw: 10000,
                occurredOn: CarbonImmutable::parse('2026-07-15'),
                occurredOnChanged: false,
                originalRateBps: 1000,
                originalOrderAmountKrw: 10000,
                originalCommissionAmountKrw: 1000,
                ruleSnapshot: ['order_amount_krw' => 10000, 'commission_amount_krw' => 1000],
                overrideReason: null,
                actorId: (int) $this->admin->id,
                ipAddress: null,
                reason: '缺规则来源',
            ));
            $this->fail('An agent snapshot without rule source and rate must be rejected.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.errors.commission_snapshot_invalid'), $exception->getMessage());
        }

        $this->assertSame(0, OrderCommission::query()->where('order_id', $order->id)->count());
    }

    public function test_agent_restore_with_changed_date_matches_current_effective_rule(): void
    {
        $agent = $this->createAgent();
        $order = $this->createAgentOrder($agent);
        $system = PolicySystem::query()->create(['name' => '恢复测试政策', 'is_active' => true]);
        $grade = PolicyGrade::query()->create([
            'policy_system_id' => $system->id,
            'name' => '恢复测试等级',
            'sort_order' => 10,
            'is_active' => true,
        ]);
        AgentGradeAssignment::query()->create([
            'agent_id' => $agent->id,
            'policy_grade_id' => $grade->id,
            'effective_month' => '2026-07-01',
            'approved_by' => $this->admin->id,
            'reason' => '恢复测试等级',
        ]);
        $rule = CommissionRule::query()->create([
            'policy_grade_id' => $grade->id,
            'institution_id' => $this->institution->id,
            'rate_bps' => 2000,
            'effective_month' => '2026-07-01',
            'is_active' => true,
        ]);
        $data = new RestoreAgentOrderCommissionData(
            orderId: (int) $order->id,
            agentId: (int) $agent->id,
            institutionId: (int) $this->institution->id,
            orderAmountKrw: 12000,
            occurredOn: CarbonImmutable::parse('2026-08-10'),
            occurredOnChanged: true,
            originalRateBps: 1000,
            originalOrderAmountKrw: 10000,
            originalCommissionAmountKrw: 1000,
            ruleSnapshot: [
                'institution_id' => $this->institution->id,
                'rule_source' => 'grade_institution_rule',
                'rule_id' => 1,
                'rule_effective_month' => '2026-07-01',
                'rate_bps' => 1000,
                'order_amount_krw' => 10000,
                'commission_amount_krw' => 1000,
            ],
            overrideReason: '旧的已失效特批',
            actorId: (int) $this->admin->id,
            ipAddress: null,
            reason: '更改消费日后恢复',
        );

        $restoredId = app(DailyCommissionGateway::class)->restoreForCompletedOrder($data);
        $restored = OrderCommission::query()->findOrFail($restoredId);

        $this->assertSame(2000, (int) $restored->rate_bps);
        $this->assertSame(2400, (int) $restored->amount_krw);
        $this->assertNull($restored->override_reason);
        $this->assertSame('grade_institution_rule', $restored->rule_snapshot['rule_source']);
        $this->assertSame((int) $rule->id, (int) $restored->rule_snapshot['rule_id']);
        $this->assertSame('2026-07-01', $restored->rule_snapshot['rule_effective_month']);
        $this->assertSame(12000, (int) $restored->rule_snapshot['order_amount_krw']);
        $this->assertSame(2400, (int) $restored->rule_snapshot['commission_amount_krw']);
        $this->assertSame('matched_effective_rule', $restored->rule_snapshot['restore_basis']);
        $this->assertSame(1000, (int) $restored->rule_snapshot['original_rate_bps']);
        $this->assertSame('2026-08-10', $restored->rule_snapshot['restored_occurred_on']);

        $againId = app(DailyCommissionGateway::class)->restoreForCompletedOrder($data);
        $this->assertSame($restoredId, $againId);
        $this->assertSame(1, OrderCommission::query()->where('order_id', $order->id)->count());
    }

    public function test_lifecycle_lock_facts_reports_settlement_and_bd_locks(): void
    {
        $agent = $this->createAgent();
        $order = $this->createAgentOrder($agent);
        $commission = $this->createAgentCommission($order, $agent);
        $settlement = Settlement::query()->create([
            'agent_id' => $agent->id,
            'period_start' => '2026-07-01',
            'period_end' => '2026-07-31',
            'status' => 'pending_review',
            'generation_status' => 'generated',
            'total_consumption_krw' => 10000,
            'total_commission_krw' => 1000,
            'item_count' => 1,
        ]);
        $itemId = DB::table('settlement_items')->insertGetId([
            'settlement_id' => $settlement->id,
            'order_commission_id' => $commission->id,
            'consumption_krw' => 10000,
            'commission_krw' => 1000,
            'rule_snapshot' => json_encode(['order' => ['id' => $order->id]], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $adjustment = SettlementAdjustment::query()->create([
            'agent_id' => $agent->id,
            'source_order_id' => $order->id,
            'order_commission_id' => $commission->id,
            'original_settlement_id' => $settlement->id,
            'target_settlement_id' => null,
            'adjustment_key' => 'finance-facts-adjustment-'.$order->id,
            'eligible_period_start' => '2026-08-01',
            'consumption_delta_krw' => 0,
            'commission_delta_krw' => -100,
            'reason' => '守卫测试',
            'created_by' => $this->admin->id,
            'snapshot' => [],
        ]);
        $period = BdQuarterlyCommission::query()->create([
            'quarter_start' => '2026-07-01',
            'quarter_end' => '2026-09-30',
            'status' => 'generated',
            'currency' => 'KRW',
        ]);
        $bdItem = BdQuarterlyCommissionItem::query()->create([
            'quarterly_commission_id' => $period->id,
            'order_id' => $order->id,
            'bd_user_id' => null,
            'business_group_id' => null,
            'occurred_on' => '2026-07-15',
            'basis_krw' => 10000,
            'rate_bps' => 1000,
            'commission_krw' => 1000,
            'currency' => 'KRW',
            'attribution_snapshot' => [],
            'rule_snapshot' => [],
        ]);

        $reader = app(OrderFinancialReader::class);
        $facts = $reader->lifecycleLockFacts((int) $order->id);

        $this->assertSame([[
            'settlement_id' => (int) $settlement->id,
            'item_id' => (int) $itemId,
            'status' => 'pending_review',
            'period_start' => '2026-07-01',
            'period_end' => '2026-07-31',
        ]], $facts['settlement_refs']);
        $this->assertSame([[
            'id' => (int) $adjustment->id,
            'adjustment_key' => 'finance-facts-adjustment-'.$order->id,
            'target_settlement_id' => null,
            'eligible_period_start' => '2026-08-01',
            'commission_delta_krw' => -100,
        ]], $facts['settlement_adjustments']);
        $this->assertSame([[
            'id' => (int) $bdItem->id,
            'quarterly_commission_id' => (int) $period->id,
            'quarter_start' => '2026-07-01',
            'status' => 'generated',
            'commission_krw' => 1000,
            'bd_user_id' => null,
        ]], $facts['bd_items']);
        $this->assertFalse($facts['bd_locked']);
        $this->assertSame([], $facts['bd_adjustments']);
        $this->assertSame([
            'active' => [],
            'voided' => [],
        ], $facts['direct_commission']);
        $this->assertEquals([
            'id' => (int) $commission->id,
            'agent_id' => (int) $agent->id,
            'rate_bps' => 1000,
            'amount_krw' => 1000,
            'rule_snapshot' => $commission->rule_snapshot,
            'override_reason' => null,
        ], $facts['order_commission']);

        $period->update(['status' => 'reviewed']);
        $this->assertTrue($reader->lifecycleLockFacts((int) $order->id)['bd_locked']);

        $period->update(['status' => 'generated']);
        $bdAdjustment = BdCommissionAdjustment::query()->create([
            'quarterly_commission_id' => $period->id,
            'bd_user_id' => null,
            'amount_krw' => -100,
            'currency' => 'KRW',
            'source' => 'order_correction',
            'source_order_id' => $order->id,
            'source_quarterly_commission_id' => $period->id,
            'reason' => '守卫测试',
            'created_by' => $this->admin->id,
        ]);
        $afterAdjustment = $reader->lifecycleLockFacts((int) $order->id);
        $this->assertTrue($afterAdjustment['bd_locked']);
        $this->assertSame([[
            'id' => (int) $bdAdjustment->id,
            'quarterly_commission_id' => (int) $period->id,
            'source_order_id' => (int) $order->id,
            'amount_krw' => -100,
        ]], $afterAdjustment['bd_adjustments']);
    }

    public function test_lifecycle_lock_facts_reports_direct_commission_snapshots(): void
    {
        $this->saveDirectRate(300, '2026-09-01');
        $order = $this->createDirectOrder($this->admin, 100000);
        $gateway = app(DirectOrderCommissionGateway::class);
        $commissionId = $gateway->recordForCompletedOrder($this->directData($order, $this->admin, 100000));
        $reader = app(OrderFinancialReader::class);

        $activeFacts = $reader->lifecycleLockFacts((int) $order->id);
        $this->assertCount(1, $activeFacts['direct_commission']['active']);
        $this->assertSame((int) $commissionId, $activeFacts['direct_commission']['active'][0]['id']);
        $this->assertSame(300, $activeFacts['direct_commission']['active'][0]['rate_bps']);
        $this->assertSame([], $activeFacts['direct_commission']['voided']);
        $this->assertNull($activeFacts['order_commission']);
        $this->assertFalse($activeFacts['bd_locked']);

        $gateway->voidForOrder((int) $order->id, (int) $this->admin->id, '回退');
        $voidedFacts = $reader->lifecycleLockFacts((int) $order->id);
        $this->assertSame([], $voidedFacts['direct_commission']['active']);
        $this->assertCount(1, $voidedFacts['direct_commission']['voided']);
        $this->assertSame('回退', $voidedFacts['direct_commission']['voided'][0]['void_reason']);
        $this->assertSame(300, $voidedFacts['direct_commission']['voided'][0]['rate_bps']);
        $this->assertIsArray($voidedFacts['direct_commission']['voided'][0]['rule_snapshot']);
    }

    public function test_paid_order_correction_requires_super_admin_even_with_granted_permission(): void
    {
        $nonAdmin = User::factory()->create();
        $context = new AccessContext(
            userId: (int) $nonAdmin->id,
            role: 'employee',
            businessGroupIds: [],
            agentIds: [],
            groupUserIds: [],
            permissions: [
                'settlements.view' => [['scopes' => ['organization_read'], 'source' => 'test']],
                'settlements.paid_orders.correct' => [['scopes' => ['organization_read'], 'source' => 'test']],
            ],
            businessRoles: ['customer_service'],
        );

        app(AccessContextResolver::class)->using($context, function () use ($nonAdmin): void {
            try {
                app(PaidOrderCorrectionGateway::class)->record(new PaidOrderCorrectionData(
                    orderId: 1,
                    sourceType: 'agent',
                    customerOwnerId: null,
                    agentId: 1,
                    orderCommissionId: 1,
                    originalSettlementId: 1,
                    oldAmountKrw: 10000,
                    oldCommissionKrw: 1000,
                    oldRateBps: 1000,
                    oldOccurredOn: CarbonImmutable::parse('2026-07-15'),
                    newAmountKrw: 11000,
                    newCommissionKrw: 1100,
                    newRateBps: 1000,
                    newOccurredOn: CarbonImmutable::parse('2026-07-16'),
                    reason: '非超管尝试更正已付款订单',
                    actorId: (int) $nonAdmin->id,
                    correctionKey: hash('sha256', 'non-super-admin-with-granted-permission'),
                ));
                $this->fail('Paid order correction must remain super-admin only.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        });
    }

    private function saveDirectRate(int $rateBps, string $effectiveFrom): void
    {
        app(DirectCommissionConfigurationGateway::class)->saveRate(
            rateBps: $rateBps,
            effectiveFrom: CarbonImmutable::parse($effectiveFrom),
            effectiveUntil: null,
            reason: '财务生命周期测试规则',
            actorId: (int) $this->admin->id,
            ipAddress: null,
        );
    }

    private function createDirectOrder(User $owner, int $amountKrw = 100000, string $occurredOn = '2026-09-20', ?CarbonImmutable $completedAt = null): Order
    {
        $customer = Customer::query()->create([
            'code' => 'FIN-D-'.Str::upper(Str::random(8)),
            'name' => '财务测试直客',
            'source_type' => 'direct',
            'direct_channel_id' => (int) DB::table('direct_customer_channels')->where('code', 'wechat')->value('id'),
            'owner_id' => $owner->id,
        ]);

        return Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institution->id,
            'agent_id' => null,
            'source_type' => 'direct',
            'project_name' => '财务测试直客项目',
            'amount_krw' => $amountKrw,
            'occurred_on' => $occurredOn,
            'completed_on' => $occurredOn,
            'completed_at' => $completedAt ?? CarbonImmutable::parse('2026-09-23 14:30:00', 'Asia/Shanghai'),
            'completion_precision' => 'datetime',
            'owner_id' => $owner->id,
            'record_status' => 'active',
            'status' => 'completed',
        ]);
    }

    private function createAgent(): Agent
    {
        $type = AgentTypeCode::query()->firstOrFail();

        return Agent::query()->create([
            'agent_type_code_id' => $type->id,
            'code' => 'FIN-A-'.Str::upper(Str::random(6)),
            'name' => '财务测试代理商',
            'cooperation_status' => 'active',
            'cooperation_started_on' => '2026-01-01',
        ]);
    }

    private function createAgentOrder(Agent $agent): Order
    {
        $customer = Customer::query()->create([
            'code' => 'FIN-C-'.Str::upper(Str::random(8)),
            'name' => '财务测试代理客户',
            'source_type' => 'agent',
            'source_agent_id' => $agent->id,
            'owner_id' => $this->admin->id,
        ]);

        return Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institution->id,
            'agent_id' => $agent->id,
            'source_type' => 'agent',
            'project_name' => '财务测试代理项目',
            'amount_krw' => 10000,
            'occurred_on' => '2026-07-15',
            'completed_on' => '2026-07-15',
            'completed_at' => CarbonImmutable::parse('2026-07-15 12:00:00', 'Asia/Shanghai'),
            'completion_precision' => 'datetime',
            'owner_id' => $this->admin->id,
            'record_status' => 'active',
            'status' => 'completed',
        ]);
    }

    private function createAgentCommission(Order $order, Agent $agent): OrderCommission
    {
        return OrderCommission::query()->create([
            'order_id' => $order->id,
            'agent_id' => $agent->id,
            'rate_bps' => 1000,
            'amount_krw' => 1000,
            'rule_snapshot' => [
                'rule_source' => 'grade_institution_rule',
                'rule_id' => 99,
                'rule_effective_month' => '2026-07-01',
                'institution_id' => $this->institution->id,
                'rate_bps' => 1000,
                'order_amount_krw' => 10000,
                'commission_amount_krw' => 1000,
            ],
            'override_reason' => null,
        ]);
    }

    private function directData(Order $order, User $owner, int $amountKrw, ?CarbonImmutable $completedAt = null): DirectOrderCommissionData
    {
        return new DirectOrderCommissionData(
            orderId: (int) $order->id,
            ownerId: (int) $owner->id,
            orderAmountKrw: $amountKrw,
            completedAt: $completedAt ?? CarbonImmutable::parse('2026-09-23 14:30:00', 'Asia/Shanghai'),
            directChannel: null,
            actorId: (int) $this->admin->id,
            ipAddress: null,
        );
    }

    private function insertDirectCommission(Order $order, int $rateBps, int $orderAmountKrw, int $commissionAmountKrw, string $status): void
    {
        DB::table('direct_order_commissions')->insert([
            'order_id' => $order->id,
            'owner_id' => $this->admin->id,
            'rate_bps' => $rateBps,
            'order_amount_krw' => $orderAmountKrw,
            'commission_amount_krw' => $commissionAmountKrw,
            'completed_at' => CarbonImmutable::parse('2026-09-23 14:30:00', 'Asia/Shanghai'),
            'status' => $status,
            'rule_snapshot' => json_encode([
                'owner_id_at_completion' => $this->admin->id,
                'rate_bps' => $rateBps,
                'order_amount_krw' => $orderAmountKrw,
                'commission_amount_krw' => $commissionAmountKrw,
                'completed_at' => '2026-09-23T14:30:00+08:00',
            ], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
