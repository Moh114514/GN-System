<?php

namespace Tests\Feature;

use App\Infrastructure\Concurrency\SettlementPeriodLock;
use App\Models\User;
use App\Modules\Settlement\Application\Contracts\DailyCommissionGateway;
use App\Modules\Settlement\Application\Data\CompletedOrderCommissionCorrectionData;
use App\Modules\Settlement\Application\Data\CompletedOrderCommissionData;
use App\Modules\Settlement\Application\Data\RestoreAgentOrderCommissionData;
use App\Modules\Settlement\Application\Services\SettlementFreshnessChecker;
use App\Modules\Settlement\Application\Services\SettlementGenerator;
use App\Modules\Settlement\Application\Services\SettlementTaskAuthorization;
use App\Modules\Settlement\Application\Services\SettlementUpdateOperationService;
use App\Modules\Settlement\Application\Services\SettlementUpdatePreviewService;
use App\Modules\Settlement\Application\Services\SettlementWorkflow;
use App\Modules\Settlement\Infrastructure\Models\OrderCommission;
use App\Modules\Settlement\Infrastructure\Models\Settlement;
use App\Modules\Settlement\Infrastructure\Models\SettlementAdjustment;
use App\Modules\Settlement\Infrastructure\Models\SettlementRun;
use App\Modules\Settlement\Infrastructure\Models\SettlementRunMember;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PDO;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Real-concurrency coverage for the agent + consumption-month mutex shared by
 * settlement operations and order/commission writes.
 *
 * Base reference rows and every row written by the "order side" worker are
 * committed through an independent PDO connection so the worker transaction is
 * visible to the main test session. Rows created by the main session stay in
 * the RefreshDatabase transaction and roll back before committed fixtures are
 * cleaned up in tearDown().
 */
final class SettlementOrderConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    private ?PDO $pdo = null;

    private ?int $adminId = null;

    private ?int $agentTypeCodeId = null;

    private ?int $policySystemId = null;

    private ?int $policyGradeId = null;

    private ?int $gradeAssignmentId = null;

    private ?int $agentId = null;

    private string $agentCode = '';

    private ?int $institutionId = null;

    private ?int $ruleId = null;

    private ?int $customerId = null;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-08-01 09:00:00');
        config([
            'queue.default' => 'sync',
            'dingtalk.enabled' => false,
            'services.settlement_exchange_rate.enabled' => false,
        ]);
        Storage::fake('local');
        $this->pdo = $this->connection();
        $this->createCommittedFixtures();
        Auth::login(User::query()->findOrFail($this->adminId));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        $pdo = $this->pdo;
        try {
            // Roll back the RefreshDatabase transaction first so committed
            // fixture deletes do not wait on locks held by uncommitted test rows.
            parent::tearDown();
        } finally {
            if ($pdo !== null) {
                $this->cleanupCommittedFixtures($pdo);
            }
        }
    }

    public function test_generation_waits_for_in_flight_order_write_and_includes_it(): void
    {
        $first = $this->createOrder(10000, '2026-07-15');
        [$run, $member] = $this->createRunAndMember();
        $writer = $this->startLockHolder(
            [SettlementPeriodLock::forDate($this->agentId, '2026-07-15')],
            $this->newOrderStatements('并发补录订单', 20000, '2026-07-20'),
        );
        try {
            app(SettlementGenerator::class)->generate((string) $member->id);
            $this->assertWriterCommitted($writer);
            $settlement = Settlement::query()->where('settlement_run_id', $run->id)->sole();
            $this->assertSame(2, (int) $settlement->item_count);
            $this->assertSame(30000, (int) $settlement->total_consumption_krw);
            $this->assertSame(3000, (int) $settlement->total_commission_krw);
            $this->assertDatabaseHas('settlement_items', [
                'settlement_id' => $settlement->id,
                'order_commission_id' => $first['commission_id'],
            ]);
            $this->assertDatabaseHas('settlement_items', [
                'settlement_id' => $settlement->id,
                'consumption_krw' => 20000,
            ]);
        } finally {
            $this->stopWriter($writer);
        }
    }

    public function test_generation_locks_the_next_period_used_by_negative_balance_carry_forward(): void
    {
        $this->createOrder(10000, '2026-07-15');
        [$run, $member] = $this->createRunAndMember();
        // A negative July balance is written into an August adjustment, so July
        // generation/refresh must also hold the August key.
        $writer = $this->startLockHolder(
            [SettlementPeriodLock::forDate($this->agentId, '2026-08-10')],
            $this->newOrderStatements('下月并发订单', 20000, '2026-08-10'),
        );
        try {
            app(SettlementGenerator::class)->generate((string) $member->id);
            $this->assertWriterCommitted($writer);
            $settlement = Settlement::query()->where('settlement_run_id', $run->id)->sole();
            $this->assertSame(1, (int) $settlement->item_count);
            $this->assertSame(10000, (int) $settlement->total_consumption_krw);
            $this->assertSame(1000, (int) $settlement->total_commission_krw);
        } finally {
            $this->stopWriter($writer);
        }
    }

    public function test_refresh_waits_for_in_flight_order_write_and_includes_it(): void
    {
        $fixture = $this->createFreshSettlement();
        $writer = $this->startLockHolder(
            [SettlementPeriodLock::forDate($this->agentId, '2026-07-15')],
            $this->newOrderStatements('刷新并发订单', 20000, '2026-07-20'),
        );
        try {
            app(SettlementWorkflow::class)->refreshSettlement($fixture['settlement']->id, '并发刷新', (int) $this->adminId, null);
            $this->assertWriterCommitted($writer);
            $settlement = $fixture['settlement']->fresh();
            $this->assertSame(2, (int) $settlement->item_count);
            $this->assertSame(30000, (int) $settlement->total_consumption_krw);
            $this->assertSame(3000, (int) $settlement->total_commission_krw);
            $this->assertSame(2, DB::table('settlement_items')->where('settlement_id', $settlement->id)->count());
            $this->assertSame(30000, (int) $fixture['run']->fresh()->total_consumption_krw);
            $this->assertSame(3000, (int) $fixture['run']->fresh()->total_commission_krw);
        } finally {
            $this->stopWriter($writer);
        }
    }

    public function test_regenerate_waits_for_in_flight_order_write_and_includes_it(): void
    {
        [$run, $member] = $this->createRunAndMember();
        $settlement = Settlement::query()->create([
            'agent_id' => $this->agentId,
            'period_start' => '2026-07-01',
            'period_end' => '2026-07-31',
            'settlement_run_id' => $run->id,
            'status' => 'pending_review',
            'generation_status' => 'unverified',
            'item_count' => 0,
            'total_consumption_krw' => 0,
            'total_commission_krw' => 0,
            'payout_amount_cny_fen' => 0,
            'snapshot' => ['source' => 'phase_five_generation', 'adjustment_count' => 0, 'adjustments' => []],
        ]);
        $this->createOrder(10000, '2026-07-15');
        $writer = $this->startLockHolder(
            [SettlementPeriodLock::forDate($this->agentId, '2026-07-15')],
            $this->newOrderStatements('重生成并发订单', 20000, '2026-07-20'),
        );
        try {
            app(SettlementGenerator::class)->regenerate($settlement->id);
            $this->assertWriterCommitted($writer);
            $settlement->refresh();
            $this->assertSame('generated', $settlement->generation_status);
            $this->assertSame('pending_review', $settlement->status);
            $this->assertSame(2, (int) $settlement->item_count);
            $this->assertSame(30000, (int) $settlement->total_consumption_krw);
            $this->assertSame(3000, (int) $settlement->total_commission_krw);
        } finally {
            $this->stopWriter($writer);
        }
        $this->assertSame('generated', $member->fresh()->outcome);
    }

    public function test_approve_waits_for_in_flight_order_write_and_rejects_the_stale_settlement(): void
    {
        $fixture = $this->createFreshSettlement();
        $writer = $this->startLockHolder(
            [SettlementPeriodLock::forDate($this->agentId, '2026-07-15')],
            $this->newOrderStatements('审批并发订单', 20000, '2026-07-20'),
        );
        try {
            $caught = null;
            try {
                app(SettlementWorkflow::class)->approve($fixture['settlement']->id, '200', (int) $this->adminId, null);
            } catch (DomainException $exception) {
                $caught = $exception;
            }
            $this->assertWriterCommitted($writer);
            $this->assertInstanceOf(DomainException::class, $caught, 'A settlement must not be approved while an order write for the same period is in flight.');
            $this->assertSame(__('settlements.detail.freshness_description'), $caught->getMessage());
            $this->assertSame('pending_review', $fixture['settlement']->fresh()->status);
            $this->assertDatabaseCount('settlement_documents', 0);
        } finally {
            $this->stopWriter($writer);
        }
    }

    public function test_settle_waits_for_in_flight_order_write_and_rejects_the_stale_settlement(): void
    {
        $fixture = $this->createFreshSettlement('approved');
        $writer = $this->startLockHolder(
            [SettlementPeriodLock::forDate($this->agentId, '2026-07-15')],
            $this->newOrderStatements('结清并发订单', 20000, '2026-07-20'),
        );
        try {
            $caught = null;
            try {
                app(SettlementWorkflow::class)->settle($fixture['settlement']->id, (int) $this->adminId, null);
            } catch (DomainException $exception) {
                $caught = $exception;
            }
            $this->assertWriterCommitted($writer);
            $this->assertInstanceOf(DomainException::class, $caught, 'A settlement must not be settled while an order write for the same period is in flight.');
            $this->assertSame(__('settlements.detail.freshness_description'), $caught->getMessage());
            $this->assertSame('approved', $fixture['settlement']->fresh()->status);
        } finally {
            $this->stopWriter($writer);
        }
    }

    public function test_status_correction_waits_for_in_flight_order_write_and_rejects_the_stale_settlement(): void
    {
        $fixture = $this->createFreshSettlement('approved');
        $writer = $this->startLockHolder(
            [SettlementPeriodLock::forDate($this->agentId, '2026-07-15')],
            $this->newOrderStatements('状态更正并发订单', 20000, '2026-07-20'),
        );
        try {
            $caught = null;
            try {
                app(SettlementWorkflow::class)->correctStatus($fixture['settlement']->id, 'settled', '并发状态更正', (int) $this->adminId, null);
            } catch (DomainException $exception) {
                $caught = $exception;
            }
            $this->assertWriterCommitted($writer);
            $this->assertInstanceOf(DomainException::class, $caught, 'A status correction must not settle a settlement while an order write for the same period is in flight.');
            $this->assertSame(__('settlements.detail.freshness_description'), $caught->getMessage());
            $this->assertSame('approved', $fixture['settlement']->fresh()->status);
        } finally {
            $this->stopWriter($writer);
        }
    }

    public function test_reject_rereads_status_after_waiting_for_an_in_flight_approval(): void
    {
        $settlementId = $this->insertCommittedSettlement();
        $writer = $this->startLockHolder(
            [SettlementPeriodLock::forDate($this->agentId, '2026-07-15')],
            [[
                "UPDATE settlements SET status = 'approved', generation_status = 'generated', reviewed_by = ?, reviewed_at = now(), updated_at = now() WHERE id = ?",
                [(int) $this->adminId, $settlementId],
            ]],
        );
        try {
            $caught = null;
            try {
                app(SettlementWorkflow::class)->reject($settlementId, '并发驳回', (int) $this->adminId, null);
            } catch (DomainException $exception) {
                $caught = $exception;
            }
            $this->assertWriterCommitted($writer);
            $this->assertInstanceOf(DomainException::class, $caught, 'Reject must re-read the settlement status after waiting for the period lock.');
            $this->assertSame(__('settlements.errors.only_pending_review_reject'), $caught->getMessage());
            $this->assertSame('approved', DB::table('settlements')->where('id', $settlementId)->value('status'));
        } finally {
            $this->stopWriter($writer);
        }
    }

    public function test_daily_commission_record_waits_for_in_flight_period_lock(): void
    {
        $orderId = $this->createOrderRow(10000, '2026-07-15');
        $writer = $this->startLockHolder(
            [SettlementPeriodLock::forDate($this->agentId, '2026-07-15')],
            $this->newOrderStatements('提成并发订单', 20000, '2026-07-20'),
        );
        try {
            $commissionId = app(DailyCommissionGateway::class)->recordForCompletedOrder(new CompletedOrderCommissionData(
                orderId: $orderId,
                agentId: (int) $this->agentId,
                institutionId: (int) $this->institutionId,
                orderAmountKrw: 10000,
                completedOn: CarbonImmutable::parse('2026-07-15'),
                actorId: (int) $this->adminId,
                ipAddress: null,
            ));
            $this->assertWriterCommitted($writer);
            $this->assertDatabaseHas('order_commissions', [
                'id' => $commissionId,
                'order_id' => $orderId,
                'amount_krw' => 1000,
                'rate_bps' => 1000,
            ]);
        } finally {
            $this->stopWriter($writer);
        }
    }

    public function test_daily_commission_rollback_waits_for_in_flight_period_lock(): void
    {
        $order = $this->createOrder(10000, '2026-07-15');
        $writer = $this->startLockHolder(
            [SettlementPeriodLock::forDate($this->agentId, '2026-07-15')],
            $this->newOrderStatements('回退并发订单', 20000, '2026-07-20'),
        );
        try {
            app(DailyCommissionGateway::class)->rollbackForOrder($order['order_id']);
            $this->assertWriterCommitted($writer);
            $this->assertDatabaseMissing('order_commissions', ['id' => $order['commission_id']]);
        } finally {
            $this->stopWriter($writer);
        }
    }

    public function test_daily_commission_correction_locks_the_old_and_new_consumption_months(): void
    {
        $order = $this->createOrder(10000, '2026-07-15');
        // Only the old (July) month is held. The correction moves the order to
        // August, so it must discover and lock July from the order row as well.
        $writer = $this->startLockHolder(
            [SettlementPeriodLock::forDate($this->agentId, '2026-07-15')],
            $this->newOrderStatements('旧月并发订单', 30000, '2026-07-20'),
        );
        try {
            $result = app(DailyCommissionGateway::class)->correctForCompletedOrder(new CompletedOrderCommissionCorrectionData(
                orderId: $order['order_id'],
                agentId: (int) $this->agentId,
                institutionId: (int) $this->institutionId,
                currentOrderAmountKrw: 10000,
                newOrderAmountKrw: 20000,
                occurredOn: CarbonImmutable::parse('2026-08-10'),
                occurredOnChanged: true,
                reason: '并发跨月更正',
                actorId: (int) $this->adminId,
                ipAddress: null,
            ));
            $this->assertWriterCommitted($writer);
            $this->assertSame(1000, $result['rate_bps']);
            $this->assertSame(2000, $result['commission_krw']);
            $this->assertDatabaseHas('order_commissions', [
                'id' => $order['commission_id'],
                'amount_krw' => 2000,
                'rate_bps' => 1000,
            ]);
            $snapshot = OrderCommission::query()->findOrFail($order['commission_id'])->rule_snapshot;
            $this->assertSame(20000, $snapshot['order_amount_krw']);
            $this->assertSame('matched_effective_rule', $snapshot['last_correction_basis']);
            $this->assertSame('2026-08-10', data_get($snapshot, 'corrections.0.occurred_on'));
        } finally {
            $this->stopWriter($writer);
        }
    }

    public function test_daily_commission_restore_waits_for_in_flight_period_lock(): void
    {
        $orderId = $this->createOrderRow(10000, '2026-07-15');
        $writer = $this->startLockHolder(
            [SettlementPeriodLock::forDate($this->agentId, '2026-07-15')],
            $this->newOrderStatements('恢复并发订单', 20000, '2026-07-20'),
        );
        try {
            $commissionId = app(DailyCommissionGateway::class)->restoreForCompletedOrder(new RestoreAgentOrderCommissionData(
                orderId: $orderId,
                agentId: (int) $this->agentId,
                institutionId: (int) $this->institutionId,
                orderAmountKrw: 12000,
                occurredOn: CarbonImmutable::parse('2026-07-15'),
                occurredOnChanged: false,
                originalRateBps: 1000,
                originalOrderAmountKrw: 10000,
                originalCommissionAmountKrw: 1000,
                ruleSnapshot: $this->commissionSnapshot(10000),
                overrideReason: null,
                actorId: (int) $this->adminId,
                ipAddress: null,
                reason: '并发恢复原提成',
            ));
            $this->assertWriterCommitted($writer);
            $this->assertDatabaseHas('order_commissions', [
                'id' => $commissionId,
                'order_id' => $orderId,
                'amount_krw' => 1200,
                'rate_bps' => 1000,
            ]);
        } finally {
            $this->stopWriter($writer);
        }
    }

    // ---------------------------------------------------------------------
    // Fixtures
    // ---------------------------------------------------------------------

    private function createCommittedFixtures(): void
    {
        $now = '2026-08-01 09:00:00';
        $this->adminId = $this->fetchId(
            "INSERT INTO users (name, email, password, role, system_role, is_super_admin, is_active, invitation_status, permission_version, created_at, updated_at) VALUES ('并发管理员', ?, 'unused', 'super_admin', 'super_admin', true, true, 'accepted', 1, ?, ?) RETURNING id",
            ['concurrency-'.Str::lower(Str::random(12)).'@example.test', $now, $now],
        );
        $this->agentTypeCodeId = $this->fetchId(
            "INSERT INTO agent_type_codes (code, name, is_system, is_active, created_at, updated_at) VALUES ('JG', '机构', true, true, ?, ?) RETURNING id",
            [$now, $now],
        );
        $this->policySystemId = $this->fetchId(
            'INSERT INTO policy_systems (name, is_active, created_at, updated_at) VALUES (?, true, ?, ?) RETURNING id',
            ['并发政策-'.Str::lower(Str::random(8)), $now, $now],
        );
        $this->policyGradeId = $this->fetchId(
            "INSERT INTO policy_grades (policy_system_id, name, sort_order, is_active, created_at, updated_at) VALUES (?, '标准级', 10, true, ?, ?) RETURNING id",
            [$this->policySystemId, $now, $now],
        );
        $this->agentCode = 'CONC-JG-'.Str::upper(Str::random(8));
        $this->agentId = $this->fetchId(
            "INSERT INTO agents (agent_type_code_id, code, name, cooperation_started_on, cooperation_status, created_at, updated_at) VALUES (?, ?, '并发代理商', '2026-01-01', 'active', ?, ?) RETURNING id",
            [$this->agentTypeCodeId, $this->agentCode, $now, $now],
        );
        $this->gradeAssignmentId = $this->fetchId(
            "INSERT INTO agent_grade_assignments (agent_id, policy_grade_id, effective_month, approved_by, reason, created_at, updated_at) VALUES (?, ?, '2026-01-01', ?, '并发测试等级', ?, ?) RETURNING id",
            [$this->agentId, $this->policyGradeId, $this->adminId, $now, $now],
        );
        $this->institutionId = $this->fetchId(
            "INSERT INTO institutions (code, name, is_active, created_at, updated_at) VALUES (?, '并发机构', true, ?, ?) RETURNING id",
            ['CONC-'.Str::upper(Str::random(8)), $now, $now],
        );
        $this->ruleId = $this->fetchId(
            "INSERT INTO commission_rules (policy_grade_id, institution_id, rate_bps, effective_month, is_active, created_at, updated_at) VALUES (?, ?, 1000, '2026-01-01', true, ?, ?) RETURNING id",
            [$this->policyGradeId, $this->institutionId, $now, $now],
        );
        $this->customerId = $this->fetchId(
            "INSERT INTO customers (code, name, source_agent_id, source_type, owner_id, created_at, updated_at) VALUES (?, '并发客户', ?, 'agent', ?, ?, ?) RETURNING id",
            ['CONC-'.Str::upper(Str::random(8)), $this->agentId, $this->adminId, $now, $now],
        );
    }

    private function cleanupCommittedFixtures(PDO $pdo): void
    {
        if ($this->agentId !== null) {
            $agentId = $this->agentId;
            $pdo->exec('DELETE FROM settlement_adjustments WHERE agent_id = '.$agentId);
            $pdo->exec('DELETE FROM settlement_run_members WHERE agent_id = '.$agentId);
            $pdo->exec('DELETE FROM settlement_items WHERE settlement_id IN (SELECT id FROM settlements WHERE agent_id = '.$agentId.')');
            $pdo->exec('DELETE FROM settlement_documents WHERE settlement_id IN (SELECT id FROM settlements WHERE agent_id = '.$agentId.')');
            $pdo->exec('DELETE FROM settlements WHERE agent_id = '.$agentId);
            $pdo->exec('DELETE FROM order_commissions WHERE agent_id = '.$agentId);
            $pdo->exec('DELETE FROM orders WHERE agent_id = '.$agentId);
            $pdo->exec('DELETE FROM agent_grade_assignments WHERE agent_id = '.$agentId);
        }
        if ($this->customerId !== null) {
            $pdo->exec('DELETE FROM customers WHERE id = '.$this->customerId);
        }
        if ($this->ruleId !== null) {
            $pdo->exec('DELETE FROM commission_rules WHERE id = '.$this->ruleId);
        }
        if ($this->agentId !== null) {
            $pdo->exec('DELETE FROM agents WHERE id = '.$this->agentId);
        }
        if ($this->policyGradeId !== null) {
            $pdo->exec('DELETE FROM policy_grades WHERE id = '.$this->policyGradeId);
        }
        if ($this->policySystemId !== null) {
            $pdo->exec('DELETE FROM policy_systems WHERE id = '.$this->policySystemId);
        }
        if ($this->agentTypeCodeId !== null) {
            $pdo->exec('DELETE FROM agent_type_codes WHERE id = '.$this->agentTypeCodeId);
        }
        if ($this->institutionId !== null) {
            $pdo->exec('DELETE FROM institutions WHERE id = '.$this->institutionId);
        }
        if ($this->adminId !== null) {
            $pdo->exec('DELETE FROM users WHERE id = '.$this->adminId);
        }
    }

    /** @return array{order_id: int, commission_id: int, amount_krw: int, occurred_on: string} */
    private function createOrder(int $amountKrw, string $occurredOn): array
    {
        $orderId = $this->createOrderRow($amountKrw, $occurredOn);
        $commissionId = (int) DB::table('order_commissions')->insertGetId([
            'order_id' => $orderId,
            'agent_id' => $this->agentId,
            'rate_bps' => 1000,
            'amount_krw' => intdiv($amountKrw, 10),
            'rule_snapshot' => json_encode($this->commissionSnapshot($amountKrw), JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ['order_id' => $orderId, 'commission_id' => $commissionId, 'amount_krw' => $amountKrw, 'occurred_on' => $occurredOn];
    }

    private function createOrderRow(int $amountKrw, string $occurredOn): int
    {
        return (int) DB::table('orders')->insertGetId([
            'customer_id' => $this->customerId,
            'institution_id' => $this->institutionId,
            'agent_id' => $this->agentId,
            'source_type' => 'agent',
            'project_name' => '并发月结项目',
            'amount_krw' => $amountKrw,
            'status' => 'completed',
            'occurred_on' => $occurredOn,
            'completed_on' => $occurredOn,
            'completed_at' => now(),
            'completion_precision' => 'datetime',
            'record_status' => 'active',
            'settlement_excluded' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function commissionSnapshot(int $amountKrw): array
    {
        return [
            'agent' => ['id' => $this->agentId, 'code' => $this->agentCode, 'name' => '并发代理商'],
            'policy_system' => ['id' => $this->policySystemId, 'name' => '并发政策'],
            'policy_grade' => [
                'id' => $this->policyGradeId,
                'name' => '标准级',
                'assignment_id' => $this->gradeAssignmentId,
                'effective_month' => '2026-01-01',
            ],
            'institution_id' => $this->institutionId,
            'rule_source' => 'grade_institution_rule',
            'rule_id' => $this->ruleId,
            'rule_effective_month' => '2026-01-01',
            'rate_bps' => 1000,
            'order_amount_krw' => $amountKrw,
            'commission_amount_krw' => intdiv($amountKrw, 10),
            'calculated_at' => '2026-07-15T10:00:00+08:00',
        ];
    }

    /** @return array{0: SettlementRun, 1: SettlementRunMember} */
    private function createRunAndMember(): array
    {
        $run = SettlementRun::query()->create([
            'period_start' => '2026-07-01',
            'period_end' => '2026-07-31',
            'trigger_source' => 'manual',
            'status' => 'running',
            'total_agents' => 1,
            'progress_key' => 'settlement:concurrency:'.Str::uuid(),
            ...app(SettlementTaskAuthorization::class)->capture('settlements.generate'),
        ]);
        $member = SettlementRunMember::query()->create([
            'settlement_run_id' => $run->id,
            'agent_id' => $this->agentId,
            'outcome' => 'pending',
        ]);

        return [$run, $member];
    }

    /**
     * Create a settlement whose items exactly match the current orders and
     * commissions so the freshness check reports "fresh" before the writer runs.
     *
     * @return array{run: SettlementRun, member: SettlementRunMember, settlement: Settlement, order: array{order_id: int, commission_id: int, amount_krw: int, occurred_on: string}}
     */
    public function test_batch_refresh_waits_for_in_flight_order_write_and_rejects_stale_preview(): void
    {
        $fixture = $this->createFreshSettlement();
        $fixture['run']->update(['status' => 'completed', 'completed_at' => now(), 'notification_status' => 'sent']);
        $this->createOrder(20000, '2026-07-20');
        $preview = app(SettlementUpdatePreviewService::class)->previewSelection(
            '2026-07-31',
            $fixture['run']->id,
            [(int) $this->agentId],
            'refresh',
        );
        $writer = $this->startLockHolder(
            [SettlementPeriodLock::forDate($this->agentId, '2026-07-15')],
            $this->newOrderStatements('预览后并发补录', 30000, '2026-07-21'),
        );
        try {
            $result = app(SettlementUpdateOperationService::class)->submit(
                'concurrent-stale-preview',
                [$preview['rows'][0]['token']],
                '并发补录应使预览失效',
                false,
            );
            $this->assertWriterCommitted($writer);
            $this->assertSame('stale', $result['items'][0]['status']);
            $this->assertSame('preview_stale', $result['items'][0]['outcome_code']);
            $settlement = $fixture['settlement']->fresh();
            $this->assertSame(1, (int) $settlement->item_count);
            $this->assertSame(10000, (int) $settlement->total_consumption_krw);
            $this->assertDatabaseMissing('activity_log', [
                'log_name' => 'settlement',
                'subject_id' => $fixture['settlement']->id,
                'event' => 'refreshed',
            ]);
        } finally {
            $this->stopWriter($writer);
        }
    }

    public function test_approve_waits_for_upstream_period_lock_and_rejects_rolled_back_upstream(): void
    {
        $upstreamId = $this->fetchId(
            "INSERT INTO settlements (agent_id, period_start, period_end, status, generation_status, item_count, total_consumption_krw, total_commission_krw, payout_amount_cny_fen, snapshot, created_at, updated_at) VALUES (?, '2026-07-01', '2026-07-31', 'approved', 'generated', 0, 0, 0, 0, '{}'::jsonb, now(), now()) RETURNING id",
            [$this->agentId],
        );
        $downstream = Settlement::query()->create([
            'agent_id' => $this->agentId,
            'period_start' => '2026-08-01',
            'period_end' => '2026-08-31',
            'status' => 'pending_review',
            'generation_status' => 'generated',
            'generated_at' => now(),
            'payment_due_on' => '2026-09-10',
            'total_consumption_krw' => 0,
            'total_commission_krw' => -100,
            'payout_amount_cny_fen' => 0,
            'item_count' => 1,
            'snapshot' => ['source' => 'phase_five_generation', 'adjustment_count' => 1, 'adjustments' => []],
        ]);
        $adjustment = SettlementAdjustment::query()->create([
            'agent_id' => $this->agentId,
            'original_settlement_id' => $upstreamId,
            'target_settlement_id' => $downstream->id,
            'reserved_target_settlement_id' => $downstream->id,
            'adjustment_key' => 'test:concurrency-upstream-carry',
            'kind' => 'negative_balance_carry',
            'eligible_period_start' => '2026-08-01',
            'consumption_delta_krw' => 0,
            'commission_delta_krw' => -100,
            'reason' => '上游负余额结转',
            'snapshot' => [],
        ]);
        $downstream->update(['snapshot' => [
            'source' => 'phase_five_generation',
            'adjustment_count' => 1,
            'adjustments' => [[
                'id' => (int) $adjustment->id,
                'key' => 'test:concurrency-upstream-carry',
                'consumption_delta_krw' => 0,
                'commission_delta_krw' => -100,
                'reason' => '上游负余额结转',
            ]],
        ]]);
        $writer = $this->startLockHolder(
            [SettlementPeriodLock::forDate($this->agentId, '2026-07-15')],
            [[
                "UPDATE settlements SET status = 'rejected', updated_at = now() WHERE id = ?",
                [$upstreamId],
            ]],
        );
        try {
            $caught = null;
            try {
                app(SettlementWorkflow::class)->approve($downstream->id, '', (int) $this->adminId, null, 'KRW');
            } catch (DomainException $exception) {
                $caught = $exception;
            }
            $this->assertWriterCommitted($writer);
            $this->assertInstanceOf(DomainException::class, $caught, 'Downstream approval must wait for and re-check the upstream period lock.');
            $this->assertSame(
                __('settlements.errors.upstream_settlement_pending', ['id' => $upstreamId, 'settlement_id' => $upstreamId]),
                $caught->getMessage(),
            );
            $this->assertSame('pending_review', $downstream->fresh()->status);
            $this->assertSame('rejected', DB::table('settlements')->where('id', $upstreamId)->value('status'));
        } finally {
            $this->stopWriter($writer);
        }
    }

    private function createFreshSettlement(string $status = 'pending_review'): array
    {
        $order = $this->createOrder(10000, '2026-07-15');
        [$run, $member] = $this->createRunAndMember();
        $settlement = Settlement::query()->create([
            'agent_id' => $this->agentId,
            'period_start' => '2026-07-01',
            'period_end' => '2026-07-31',
            'settlement_run_id' => $run->id,
            'status' => $status,
            'generation_status' => 'generated',
            'generated_at' => now(),
            'payment_due_on' => '2026-08-10',
            'total_consumption_krw' => $order['amount_krw'],
            'total_commission_krw' => intdiv($order['amount_krw'], 10),
            'payout_amount_cny_fen' => 0,
            'item_count' => 1,
            'snapshot' => ['source' => 'phase_five_generation', 'adjustment_count' => 0, 'adjustments' => []],
        ]);
        DB::table('settlement_items')->insert([
            'settlement_id' => $settlement->id,
            'order_commission_id' => $order['commission_id'],
            'consumption_krw' => $order['amount_krw'],
            'commission_krw' => intdiv($order['amount_krw'], 10),
            'rule_snapshot' => json_encode([
                ...$this->commissionSnapshot($order['amount_krw']),
                'order' => [
                    'id' => $order['order_id'],
                    'customer_id' => $this->customerId,
                    'project_name' => '并发月结项目',
                    'occurred_on' => $order['occurred_on'],
                    'completed_on' => $order['occurred_on'],
                ],
            ], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $member->update([
            'settlement_id' => $settlement->id,
            'outcome' => 'generated',
            'processed_at' => now(),
        ]);
        $this->assertSame('fresh', app(SettlementFreshnessChecker::class)->check($settlement->fresh())->status);

        return ['run' => $run, 'member' => $member, 'settlement' => $settlement, 'order' => $order];
    }

    private function insertCommittedSettlement(): int
    {
        return $this->fetchId(
            "INSERT INTO settlements (agent_id, period_start, period_end, status, generation_status, item_count, total_consumption_krw, total_commission_krw, payout_amount_cny_fen, snapshot, created_at, updated_at) VALUES (?, '2026-07-01', '2026-07-31', 'pending_review', 'generated', 0, 0, 0, 0, '{}'::jsonb, now(), now()) RETURNING id",
            [$this->agentId],
        );
    }

    // ---------------------------------------------------------------------
    // Concurrency workers
    // ---------------------------------------------------------------------

    /**
     * Statements an order-side writer executes while holding the agent + month
     * lock: insert a completed order and its commission snapshot. `@last_id`
     * in the parameter list resolves to the id returned by the previous
     * INSERT ... RETURNING id statement.
     *
     * @return list<array{0: string, 1: list<mixed>}>
     */
    private function newOrderStatements(string $projectName, int $amountKrw, string $occurredOn): array
    {
        return [
            [
                "INSERT INTO orders (customer_id, institution_id, agent_id, source_type, project_name, amount_krw, status, occurred_on, completed_on, completed_at, completion_precision, record_status, settlement_excluded, created_at, updated_at) VALUES (?, ?, ?, 'agent', ?, ?, 'completed', ?, ?, now(), 'datetime', 'active', false, now(), now()) RETURNING id",
                [$this->customerId, $this->institutionId, $this->agentId, $projectName, $amountKrw, $occurredOn, $occurredOn],
            ],
            [
                'INSERT INTO order_commissions (order_id, agent_id, rate_bps, amount_krw, rule_snapshot, created_at, updated_at) VALUES (?, ?, 1000, ?, ?::jsonb, now(), now())',
                ['@last_id', $this->agentId, intdiv($amountKrw, 10), json_encode($this->commissionSnapshot($amountKrw), JSON_THROW_ON_ERROR)],
            ],
        ];
    }

    /**
     * Start an independent PDO process that holds the given advisory lock keys,
     * waits until the main test session is blocked on them, then executes its
     * statements and commits.
     *
     * @param  list<string>  $lockKeys
     * @param  list<array{0: string, 1: list<mixed>}>  $statements
     */
    private function startLockHolder(array $lockKeys, array $statements, float $waitSeconds = 3.0): Process
    {
        $config = DB::connection()->getConfig();
        $worker = <<<'PHP'
$config = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$pdo = new PDO($config['dsn'], $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("SET lock_timeout = '10s'");
$pdo->beginTransaction();
try {
    $lock = $pdo->prepare('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))');
    foreach ($config['lock_keys'] as $key) {
        $lock->execute([$key]);
    }
    echo "READY\n";
    flush();
    $blocked = $pdo->prepare('SELECT pg_backend_pid() = ANY(pg_blocking_pids(?))');
    $deadline = microtime(true) + (float) $config['wait_seconds'];
    $seen = false;
    do {
        $blocked->execute([$config['waiter']]);
        if ((bool) $blocked->fetchColumn()) {
            $seen = true;
            break;
        }
        usleep(10000);
    } while (microtime(true) < $deadline);
    if (! $seen) {
        $pdo->rollBack();
        echo "RESULT:not-blocked\n";
        exit(0);
    }
    $lastId = null;
    foreach ($config['statements'] as $statement) {
        $params = array_map(static fn ($value) => $value === '@last_id' ? (int) $lastId : $value, $statement[1]);
        $query = $pdo->prepare($statement[0]);
        $query->execute($params);
        if (stripos($statement[0], 'RETURNING') !== false) {
            $fetched = $query->fetchColumn();
            if ($fetched !== false) {
                $lastId = $fetched;
            }
        }
        $query->closeCursor();
    }
    $pdo->commit();
    echo "RESULT:committed\n";
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, $exception->getMessage()."\n");
    echo "RESULT:error\n";
    exit(1);
}
PHP;
        $process = new Process([PHP_BINARY, '-r', $worker]);
        $process->setTimeout(30);
        $process->setInput(json_encode([
            'dsn' => $this->dsn(),
            'username' => $config['username'],
            'password' => $config['password'],
            'lock_keys' => $lockKeys,
            'waiter' => (int) DB::scalar('SELECT pg_backend_pid()'),
            'wait_seconds' => $waitSeconds,
            'statements' => $statements,
        ], JSON_THROW_ON_ERROR)."\n");
        $process->start();
        $this->assertTrue(
            $process->waitUntil(fn (): bool => str_contains($process->getOutput().$process->getErrorOutput(), 'READY')),
            'The concurrent order-side writer did not become ready: '.$process->getErrorOutput(),
        );

        return $process;
    }

    private function assertWriterCommitted(Process $writer): void
    {
        $exitCode = $writer->wait();
        $this->assertSame(0, $exitCode, 'The concurrent order-side writer failed: '.$writer->getErrorOutput());
        $this->assertStringContainsString(
            'RESULT:committed',
            $writer->getOutput(),
            'The settlement operation returned without waiting for the in-flight order-side write: '.trim($writer->getOutput()),
        );
    }

    private function stopWriter(Process $writer): void
    {
        if ($writer->isRunning()) {
            $writer->stop(0.5);
        }
    }

    // ---------------------------------------------------------------------
    // Database helpers
    // ---------------------------------------------------------------------

    private function connection(): PDO
    {
        $config = DB::connection()->getConfig();
        $this->assertMatchesRegularExpression('/(?:^gn_system_test$|_test$|_testing$)/', (string) $config['database']);

        return new PDO($this->dsn(), $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    private function dsn(): string
    {
        $config = DB::connection()->getConfig();

        return sprintf('pgsql:host=%s;port=%s;dbname=%s', $config['host'], $config['port'], $config['database']);
    }

    private function pdo(): PDO
    {
        if ($this->pdo === null) {
            throw new RuntimeException('The committed fixture connection is not available.');
        }

        return $this->pdo;
    }

    /** @param list<mixed> $params */
    private function fetchId(string $sql, array $params = []): int
    {
        $statement = $this->pdo()->prepare($sql);
        $statement->execute($params);

        return (int) $statement->fetchColumn();
    }
}
