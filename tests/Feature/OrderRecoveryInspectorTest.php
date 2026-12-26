<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Config\Infrastructure\Models\Institution;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Customer\Infrastructure\Models\CustomerStatus;
use App\Modules\Order\Application\Contracts\OrderLifecycleGateway;
use App\Modules\Order\Application\Data\CompletedOrderItemData;
use App\Modules\Order\Application\Data\CompletedOrderRegistrationData;
use App\Modules\Order\Application\Data\OrderEvidenceUploadData;
use App\Modules\Order\Application\Services\CompletedOrderRegistrar;
use App\Modules\Order\Application\Services\OrderRecoveryInspector;
use App\Modules\Order\Infrastructure\Models\Appointment;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Settlement\Application\Contracts\DirectCommissionConfigurationGateway;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class OrderRecoveryInspectorTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Institution $institution;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        CarbonImmutable::setTestNow('2026-12-10 10:00:00');
        Carbon::setTestNow('2026-12-10 10:00:00');
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $this->admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->institution = Institution::query()->firstOrFail();
        $this->actingAs($this->admin);
        config([
            'order_lifecycle.recovery_enabled' => true,
            'order_lifecycle.combined_actions_enabled' => true,
        ]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_inspector_is_read_only_and_classifies_snapshot_rollback_as_restorable(): void
    {
        $this->saveDirectRate(300, '2026-11-20');
        [$customer, $appointment] = $this->directCustomer('检查直客', '2026-12-05');
        $orderId = $this->registerDirect($customer, $appointment, 100000, '2026-12-05');
        app(OrderLifecycleGateway::class)->rollbackCompleted($orderId, $this->admin->id, '误回退待核查', null, $this->version($orderId), (string) Str::uuid(), 'misentry');

        $before = $this->tableCounts($orderId);
        $exit = Artisan::call('orders:inspect-recovery', ['--order' => (string) $orderId, '--json' => true]);
        $this->assertSame(0, $exit);
        $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('A_RESTORABLE', $report['classification']);
        $this->assertSame('snapshot', $report['candidate']['provenance']);
        $this->assertSame('snapshot', $report['candidate']['occurred_on_source']);
        $this->assertSame('2026-12-05', $report['candidate']['occurred_on']);
        $this->assertTrue($report['snapshot']['available']);
        $this->assertSame('rollback_completed', $report['snapshot']['action']);
        $this->assertSame([], $report['blocking_reasons']);
        $this->assertSame([], $report['missing_fields']);
        $this->assertTrue($report['read_only']);
        $this->assertSame('restore_completion', $report['next_step']);
        $this->assertSame($before, $this->tableCounts($orderId));
        $this->assertSame('pending', Order::query()->findOrFail($orderId)->status);

        // Direct inspector call produces the same classification and never writes.
        $again = app(OrderRecoveryInspector::class)->inspect($orderId);
        $this->assertSame('A_RESTORABLE', $again['classification']);
        $this->assertSame($before, $this->tableCounts($orderId));
    }

    public function test_legacy_rollback_without_snapshot_is_needs_review_with_audit_candidate(): void
    {
        [$customer, $appointment] = $this->directCustomer('历史回退直客', '2026-12-05');
        $order = Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institution->id,
            'appointment_id' => $appointment->id,
            'source_type' => 'direct',
            'agent_id' => null,
            'project_name' => '历史回退项目',
            'amount_krw' => 100000,
            'status' => 'pending',
            'owner_id' => $this->admin->id,
        ]);
        app(AuditRecorder::class)->record(
            description: '订单已受控回退至待完成',
            properties: [
                'before' => ['status' => 'completed', 'completed_on' => '2026-12-05', 'completed_at' => '2026-12-10T10:00:00+08:00', 'completion_precision' => 'datetime'],
                'after' => ['status' => 'pending', 'completed_on' => null, 'completed_at' => null, 'completion_precision' => 'date'],
            ],
            causerId: $this->admin->id,
            subject: $order,
            logName: 'order',
            event: 'completion_rolled_back',
        );
        $before = $this->tableCounts((int) $order->id);
        $report = app(OrderRecoveryInspector::class)->inspect((int) $order->id);
        $this->assertSame('B_NEEDS_REVIEW', $report['classification']);
        $this->assertSame('audit_reconstruction', $report['candidate']['provenance']);
        $this->assertSame('audit_before_completed_on', $report['candidate']['occurred_on_source']);
        $this->assertSame('2026-12-05', $report['candidate']['occurred_on']);
        $this->assertSame('2026-12-10T10:00:00+08:00', $report['candidate']['completed_at']);
        $this->assertFalse($report['snapshot']['available']);
        $this->assertContains('snapshot_unavailable', $report['missing_fields']);
        $this->assertContains('original_commission', $report['missing_fields']);
        $this->assertContains('evidence', $report['missing_fields']);
        $this->assertSame('manual_review_and_reconfirm', $report['next_step']);
        $this->assertSame($before, $this->tableCounts((int) $order->id));
    }

    public function test_financial_and_reentry_conflicts_are_classified_as_blocked(): void
    {
        $this->saveDirectRate(300, '2026-11-20');
        $gateway = app(OrderLifecycleGateway::class);
        $inspector = app(OrderRecoveryInspector::class);

        // BD locked quarter blocks automatic recovery of a snapshot-backed rollback.
        [$customer, $appointment] = $this->directCustomer('BD锁定检查直客', '2026-12-05');
        $bdOrder = $this->registerDirect($customer, $appointment, 100000, '2026-12-05');
        $gateway->rollbackCompleted($bdOrder, $this->admin->id, '误回退', null, $this->version($bdOrder), (string) Str::uuid(), 'misentry');
        $quarterId = DB::table('bd_quarterly_commissions')->insertGetId([
            'quarter_start' => '2026-10-01',
            'quarter_end' => '2026-12-31',
            'status' => 'confirmed',
            'currency' => 'KRW',
            'total_basis_krw' => 100000,
            'total_adjustment_krw' => 0,
            'total_commission_krw' => 10000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('bd_quarterly_commission_items')->insert([
            'quarterly_commission_id' => $quarterId,
            'order_id' => $bdOrder,
            'occurred_on' => '2026-12-05',
            'basis_krw' => 100000,
            'rate_bps' => 1000,
            'commission_krw' => 10000,
            'currency' => 'KRW',
            'attribution_snapshot' => json_encode([], JSON_THROW_ON_ERROR),
            'rule_snapshot' => json_encode([], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $bdReport = $inspector->inspect($bdOrder);
        $this->assertSame('C_BLOCKED', $bdReport['classification']);
        $this->assertContains('bd_locked', $bdReport['blocking_reasons']);
        $this->assertSame('resolve_blockers', $bdReport['next_step']);

        // A new completed order for the same visit/amount created after the rollback is a re-entry warning.
        [$customer2, $appointment2] = $this->directCustomer('重录嫌疑直客', '2026-12-05');
        $firstOrder = $this->registerDirect($customer2, $appointment2, 100000, '2026-12-05');
        $gateway->rollbackCompleted($firstOrder, $this->admin->id, '误回退待重录', null, $this->version($firstOrder), (string) Str::uuid(), 'misentry');
        CarbonImmutable::setTestNow('2026-12-10 10:00:05');
        Carbon::setTestNow('2026-12-10 10:00:05');
        $reentryOrder = $this->registerDirect($customer2, $appointment2, 100000, '2026-12-05');
        $this->assertGreaterThan($firstOrder, $reentryOrder);
        $reentryReport = $inspector->inspect($firstOrder);
        $this->assertSame('C_BLOCKED', $reentryReport['classification']);
        $this->assertContains('reentry_suspected', $reentryReport['blocking_reasons']);
        $this->assertContains($reentryOrder, $reentryReport['related_orders']);
        $this->assertSame('resolve_blockers', $reentryReport['next_step']);
    }

    public function test_command_rejects_invalid_or_missing_order(): void
    {
        $this->assertSame(1, Artisan::call('orders:inspect-recovery'));
        $this->assertSame(1, Artisan::call('orders:inspect-recovery', ['--order' => 'abc']));
        $this->assertSame(1, Artisan::call('orders:inspect-recovery', ['--order' => '999999']));
    }

    // ------------------------------------------------------------------

    /**
     * @return array<string, int|string>
     */
    private function tableCounts(int $orderId): array
    {
        return [
            'orders' => Order::withTrashed()->count(),
            'orders_row' => json_encode((array) DB::table('orders')->where('id', $orderId)->first(), JSON_THROW_ON_ERROR),
            'snapshots' => DB::table('order_lifecycle_snapshots')->count(),
            'activity_log' => DB::table('activity_log')->count(),
            'direct_commissions' => DB::table('direct_order_commissions')->where('order_id', $orderId)->count(),
            'order_commissions' => DB::table('order_commissions')->where('order_id', $orderId)->count(),
            'reminders' => DB::table('reminders')->where('order_id', $orderId)->count(),
            'evidence' => DB::table('order_evidence_files')->where('order_id', $orderId)->count(),
            'items' => DB::table('order_items')->where('order_id', $orderId)->count(),
        ];
    }

    private function version(int $orderId): string
    {
        return Order::query()->findOrFail($orderId)->updated_at?->format('Y-m-d H:i:s') ?? '';
    }

    private function saveDirectRate(int $rateBps, string $effectiveFrom): void
    {
        app(DirectCommissionConfigurationGateway::class)->saveRate(
            rateBps: $rateBps,
            effectiveFrom: CarbonImmutable::parse($effectiveFrom),
            effectiveUntil: null,
            reason: '检查器测试费率',
            actorId: $this->admin->id,
            ipAddress: null,
        );
    }

    /** @return array{0: Customer, 1: Appointment} */
    private function directCustomer(string $name, string $arrivedOn): array
    {
        $this->sequence++;
        $channelId = (int) DB::table('direct_customer_channels')->where('code', 'wechat')->value('id');
        if ($channelId === 0) {
            $channelId = (int) DB::table('direct_customer_channels')->value('id');
        }
        $arrivedStatus = CustomerStatus::query()->where('key', 'arrived')->firstOrFail();
        $customer = Customer::query()->create([
            'code' => 'LIFE-INS-'.$this->sequence,
            'name' => $name,
            'source_type' => 'direct',
            'direct_channel_id' => $channelId,
            'owner_id' => $this->admin->id,
            'current_status_id' => $arrivedStatus->id,
            'arrived_at' => CarbonImmutable::parse($arrivedOn.' 10:00:00'),
        ]);
        $appointment = Appointment::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institution->id,
            'owner_id' => $this->admin->id,
            'status' => 'arrived',
            'arrived_at' => CarbonImmutable::parse($arrivedOn.' 10:00:00'),
            'scheduled_at' => CarbonImmutable::parse($arrivedOn.' 10:00:00'),
        ]);

        return [$customer, $appointment];
    }

    private function registerDirect(Customer $customer, Appointment $appointment, int $amount, string $occurredOn): int
    {
        return app(CompletedOrderRegistrar::class)->register(new CompletedOrderRegistrationData(
            customerId: (int) $customer->id,
            institutionId: $this->institution->id,
            agentId: null,
            items: [new CompletedOrderItemData('检查项目', $amount)],
            occurredOn: CarbonImmutable::parse($occurredOn),
            actorId: $this->admin->id,
            ipAddress: null,
            ownerId: null,
            source: 'lifecycle_test',
            evidence: [new OrderEvidenceUploadData('communication_screenshot', '凭证.png', 'image/png', 'bytes')],
            requireArrived: true,
            requireEvidence: true,
            appointmentId: (int) $appointment->id,
        ));
    }
}
