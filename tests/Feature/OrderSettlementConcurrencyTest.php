<?php

namespace Tests\Feature;

use App\Infrastructure\Concurrency\SettlementPeriodLock;
use App\Models\User;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentGradeAssignment;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\Agent\Infrastructure\Models\PolicyGrade;
use App\Modules\Agent\Infrastructure\Models\PolicySystem;
use App\Modules\Config\Infrastructure\Models\Institution;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Customer\Infrastructure\Models\CustomerStatus;
use App\Modules\Order\Application\Contracts\OrderLifecycleGateway;
use App\Modules\Order\Application\Data\CompletedOrderItemData;
use App\Modules\Order\Application\Data\CompletedOrderRegistrationData;
use App\Modules\Order\Application\Data\OrderEvidenceUploadData;
use App\Modules\Order\Application\Data\OrderUpdateData;
use App\Modules\Order\Application\Services\CompletedOrderRegistrar;
use App\Modules\Order\Application\Services\OrderManagementWorkspace;
use App\Modules\Order\Infrastructure\Models\Appointment;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Settlement\Infrastructure\Models\CommissionRule;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PDO;
use Tests\TestCase;

/**
 * Proves that Order write paths acquire the same agent+consumption-month
 * advisory lock used by settlement generation/refresh, before touching orders
 * or commissions. A second real PostgreSQL connection holds the lock.
 */
final class OrderSettlementConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

    private User $admin;

    private Institution $institution;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        CarbonImmutable::setTestNow('2026-12-10 10:00:00');
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $this->admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->institution = Institution::query()->firstOrFail();
        $this->actingAs($this->admin);
        config([
            'order_lifecycle.recovery_enabled' => true,
            'order_lifecycle.combined_actions_enabled' => true,
        ]);
        DB::statement("SET lock_timeout = '0'");
    }

    protected function tearDown(): void
    {
        DB::statement("SET lock_timeout = '0'");
        // Restore migration-seeded reference rows (builtin roles, permissions)
        // that DatabaseTruncation removed, so later tests see the standard
        // migration-only test baseline.
        $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_order_correction_rollback_and_month_move_wait_for_agent_month_locks(): void
    {
        $agent = $this->agent();
        [$orderId] = $this->registerAgentOrder($agent, '月结锁代理商客户', '2026-12-05', 100000);
        $workspace = app(OrderManagementWorkspace::class);
        $gateway = app(OrderLifecycleGateway::class);
        $december = SettlementPeriodLock::forDate((int) $agent->id, '2026-12-05');
        $january = SettlementPeriodLock::forDate((int) $agent->id, '2027-01-05');
        $this->assertStringEndsWith(':month:2026-12', $december);
        $this->assertStringEndsWith(':month:2027-01', $january);

        $edit = function (int $amount, string $occurredOn) use ($orderId, $agent, $workspace): void {
            $workspace->updatePending(new OrderUpdateData(
                orderId: $orderId,
                institutionId: (int) $this->institution->id,
                agentId: (int) $agent->id,
                projectName: '代理商项目',
                amountKrw: $amount,
                translatorName: null,
                notes: null,
                treatmentProjectId: null,
                translatorLanguageId: null,
                translatorLanguageName: null,
                occurredOn: CarbonImmutable::parse($occurredOn),
                items: [[
                    'project_name' => '代理商项目',
                    'treatment_project_id' => null,
                    'specification' => null,
                    'quantity' => '1',
                    'unit_price_krw' => $amount,
                    'amount_krw' => $amount,
                    'notes' => null,
                ]],
                reason: '并发更正测试',
                expectedUpdatedAt: $this->version($orderId),
                requestId: (string) Str::uuid(),
                reasonCode: 'misentry',
            ), (int) $this->admin->id, null);
        };

        // Same-month amount correction blocks while another connection holds
        // the December agent-month lock.
        $this->withAdvisoryLock($december, function () use ($edit): void {
            $this->assertBlocked(fn () => $edit(200000, '2026-12-05'));
        });
        $this->assertSame(100000, (int) Order::query()->findOrFail($orderId)->amount_krw);

        // Rollback (voiding the commission) uses the same lock.
        $this->withAdvisoryLock($december, function () use ($gateway, $orderId): void {
            $this->assertBlocked(fn () => $gateway->rollbackCompleted(
                $orderId,
                $this->admin->id,
                '并发回退测试',
                null,
                $this->version($orderId),
                (string) Str::uuid(),
                'test',
            ));
        });
        $this->assertSame('completed', Order::query()->findOrFail($orderId)->status);

        // Moving an order to another consumption month acquires BOTH months in
        // sorted order; holding only the target month must block it.
        $this->withAdvisoryLock($january, function () use ($edit): void {
            $this->assertBlocked(fn () => $edit(100000, '2027-01-05'));
        });
        $this->assertSame('2026-12-05', Order::query()->findOrFail($orderId)->occurred_on?->format('Y-m-d'));

        // Once the concurrent transaction releases, the correction succeeds and
        // leaves the original month intact.
        $edit(200000, '2026-12-05');
        $this->assertSame(200000, (int) Order::query()->findOrFail($orderId)->amount_krw);
    }

    public function test_historical_month_correction_locks_the_current_business_month_for_paid_adjustments(): void
    {
        $agent = $this->agent();
        // The order belongs to November, while "now" is December 2026. A paid
        // correction would append an adjustment eligible from December, so the
        // December settlement writer must be mutually exclusive with the edit.
        [$orderId] = $this->registerAgentOrder($agent, '已付款更正跨月客户', '2026-11-05', 100000);
        $december = SettlementPeriodLock::forDate((int) $agent->id, '2026-12-10');
        $workspace = app(OrderManagementWorkspace::class);
        $edit = function () use ($orderId, $agent, $workspace): void {
            $workspace->updatePending(new OrderUpdateData(
                orderId: $orderId,
                institutionId: (int) $this->institution->id,
                agentId: (int) $agent->id,
                projectName: '代理商项目',
                amountKrw: 150000,
                translatorName: null,
                notes: null,
                treatmentProjectId: null,
                translatorLanguageId: null,
                translatorLanguageName: null,
                occurredOn: CarbonImmutable::parse('2026-11-05'),
                items: [[
                    'project_name' => '代理商项目',
                    'treatment_project_id' => null,
                    'specification' => null,
                    'quantity' => '1',
                    'unit_price_krw' => 150000,
                    'amount_krw' => 150000,
                    'notes' => null,
                ]],
                reason: '跨月已付款更正月锁测试',
                expectedUpdatedAt: $this->version($orderId),
                requestId: (string) Str::uuid(),
                reasonCode: 'misentry',
            ), (int) $this->admin->id, null);
        };

        $this->withAdvisoryLock($december, function () use ($edit): void {
            $this->assertBlocked($edit);
        });
        $this->assertSame(100000, (int) Order::query()->findOrFail($orderId)->amount_krw);

        $edit();
        $this->assertSame(150000, (int) Order::query()->findOrFail($orderId)->amount_krw);
    }

    private function withAdvisoryLock(string $scope, callable $callback): void
    {
        $pdo = $this->independentConnection();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))')->execute([$scope]);
            DB::statement("SET lock_timeout = '700ms'");
            $callback();
        } finally {
            DB::statement("SET lock_timeout = '0'");
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    private function assertBlocked(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected the order write to wait for the agent-month advisory lock.');
        } catch (QueryException $exception) {
            $message = $exception->getMessage();
            $this->assertTrue(
                str_contains($message, '55P03') || str_contains($message, 'lock timeout'),
                'Expected a PostgreSQL lock timeout, got: '.$message,
            );
        }
    }

    private function independentConnection(): PDO
    {
        $config = DB::connection()->getConfig();
        $this->assertMatchesRegularExpression('/(?:^gn_system_test$|_test$|_testing$)/', (string) $config['database']);

        return new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s', $config['host'], $config['port'], $config['database']),
            $config['username'],
            $config['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }

    private function agent(): Agent
    {
        $typeId = (int) AgentTypeCode::query()->where('code', 'JG')->value('id');
        $agent = Agent::query()->create([
            'agent_type_code_id' => $typeId,
            'code' => 'LOCK-AGENT-'.$this->sequence++,
            'name' => '月结锁测试代理商',
            'cooperation_started_on' => '2026-01-01',
            'cooperation_status' => 'active',
        ]);
        $system = PolicySystem::query()->firstOrCreate(['name' => '月结锁测试政策'], ['is_active' => true]);
        $grade = PolicyGrade::query()->firstOrCreate(
            ['policy_system_id' => $system->id, 'name' => '月结锁测试等级'],
            ['sort_order' => 1, 'is_active' => true],
        );
        AgentGradeAssignment::query()->firstOrCreate(
            ['agent_id' => $agent->id, 'effective_month' => '2026-01-01'],
            ['policy_grade_id' => $grade->id, 'reason' => '月结锁测试'],
        );
        CommissionRule::query()->firstOrCreate(
            ['policy_grade_id' => $grade->id, 'institution_id' => $this->institution->id, 'effective_month' => '2026-01-01'],
            ['rate_bps' => 1000, 'is_active' => true],
        );

        return $agent;
    }

    /** @return array{0: int, 1: int} */
    private function registerAgentOrder(Agent $agent, string $name, string $occurredOn, int $amount): array
    {
        $this->sequence++;
        $arrivedStatus = CustomerStatus::query()->where('key', 'arrived')->firstOrFail();
        $customer = Customer::query()->create([
            'code' => 'LOCK-A-'.$this->sequence,
            'name' => $name,
            'source_type' => 'agent',
            'source_agent_id' => $agent->id,
            'owner_id' => $this->admin->id,
            'current_status_id' => $arrivedStatus->id,
            'arrived_at' => CarbonImmutable::parse($occurredOn.' 10:00:00'),
        ]);
        $appointment = Appointment::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institution->id,
            'owner_id' => $this->admin->id,
            'status' => 'arrived',
            'arrived_at' => CarbonImmutable::parse($occurredOn.' 10:00:00'),
            'scheduled_at' => CarbonImmutable::parse($occurredOn.' 10:00:00'),
        ]);
        $orderId = app(CompletedOrderRegistrar::class)->register(new CompletedOrderRegistrationData(
            customerId: (int) $customer->id,
            institutionId: (int) $this->institution->id,
            agentId: (int) $agent->id,
            items: [new CompletedOrderItemData('代理商项目', $amount)],
            occurredOn: CarbonImmutable::parse($occurredOn),
            actorId: (int) $this->admin->id,
            ipAddress: null,
            ownerId: (int) $this->admin->id,
            source: 'settlement_lock_test',
            evidence: [new OrderEvidenceUploadData('communication_screenshot', '凭证.png', 'image/png', 'evidence-bytes')],
            requireArrived: true,
            requireEvidence: true,
            appointmentId: (int) $appointment->id,
        ));
        $commissionId = (int) DB::table('order_commissions')->where('order_id', $orderId)->value('id');

        return [$orderId, $commissionId];
    }

    private function version(int $orderId): string
    {
        $order = Order::query()->findOrFail($orderId);

        return $order->updated_at?->format('Y-m-d H:i:s') ?? '';
    }
}
