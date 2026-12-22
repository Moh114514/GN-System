<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Config\Infrastructure\Models\Institution;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Customer\Infrastructure\Models\CustomerStatus;
use App\Modules\Order\Application\Contracts\OrderLifecycleGateway;
use App\Modules\Order\Application\Data\CompletedOrderItemData;
use App\Modules\Order\Application\Data\CompletedOrderRegistrationData;
use App\Modules\Order\Application\Data\OrderActionData;
use App\Modules\Order\Application\Data\OrderEvidenceUploadData;
use App\Modules\Order\Application\Services\CompletedOrderRegistrar;
use App\Modules\Order\Application\Services\OrderManagementWorkspace;
use App\Modules\Order\Infrastructure\Models\Appointment;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Order\Infrastructure\Models\OrderItem;
use App\Modules\Settlement\Application\Contracts\DirectCommissionConfigurationGateway;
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
 * Real cross-connection concurrency proof for the visit/appointment row lock.
 *
 * The fixtures are committed (DatabaseTruncation, no wrapping test
 * transaction) so an independent PDO connection can hold the appointment row
 * lock while Laravel services run on their own connection.
 */
final class OrderAppointmentConcurrencyTest extends TestCase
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
        $this->saveDirectRate(300, '2026-11-20');
        DB::statement("SET lock_timeout = '0'");
    }

    protected function tearDown(): void
    {
        DB::statement("SET lock_timeout = '0'");
        // DatabaseTruncation empties migration-seeded reference rows (builtin
        // business roles, permissions) as well as test data. Rebuild the
        // isolated test schema so later RefreshDatabase tests see the same
        // migration-only baseline they would after a fresh test run.
        $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_rollback_and_restore_serialize_on_the_appointment_row(): void
    {
        [$customer, $appointment] = $this->directVisit('并发回退直客', '2026-12-05');
        $first = $this->registerDirect($customer, $appointment, 100000, '2026-12-05');
        $second = $this->registerDirect($customer, $appointment, 200000, '2026-12-05');
        $this->assertSame(2, DB::table('reminders')->where('status', 'pending')->count());
        // The shared set is anchored on the earliest effective direct order.
        $this->assertSame($first, (int) DB::table('reminders')->where('status', 'pending')->value('order_id'));

        $gateway = app(OrderLifecycleGateway::class);

        // While another connection holds the appointment row, rollback must wait
        // (or fail with lock_timeout) instead of reading the other order's state.
        $this->withAppointmentLock($appointment, function () use ($gateway, $first): void {
            $this->assertBlockedByAppointmentLock(fn () => $gateway->rollbackCompleted(
                $first,
                $this->admin->id,
                '并发回退测试',
                null,
                $this->version($first),
                (string) Str::uuid(),
                'test',
            ));
        });
        $this->assertSame('completed', Order::query()->findOrFail($first)->status);

        $gateway->rollbackCompleted($first, $this->admin->id, '并发回退测试', null, $this->version($first), (string) Str::uuid(), 'test');
        $this->assertSame('pending', Order::query()->findOrFail($first)->status);
        $this->assertSame('completed', Order::query()->findOrFail($second)->status);
        $this->assertSame(2, DB::table('reminders')->where('status', 'pending')->count());
        $this->assertSame($second, (int) DB::table('reminders')->where('status', 'pending')->value('order_id'));

        // Restoring one of two orders (1->many) must also serialize on the visit.
        $this->withAppointmentLock($appointment, function () use ($gateway, $first): void {
            $this->assertBlockedByAppointmentLock(fn () => $gateway->restoreCompletion(new OrderActionData(
                orderId: $first,
                expectedVersion: $this->version($first),
                requestId: (string) Str::uuid(),
                reasonCode: 'test',
                reason: '并发恢复测试',
                actorId: $this->admin->id,
                ipAddress: null,
            )));
        });
        $this->assertSame('pending', Order::query()->findOrFail($first)->status);

        $gateway->restoreCompletion(new OrderActionData(
            orderId: $first,
            expectedVersion: $this->version($first),
            requestId: (string) Str::uuid(),
            reasonCode: 'test',
            reason: '并发恢复测试',
            actorId: $this->admin->id,
            ipAddress: null,
        ));
        $this->assertSame('completed', Order::query()->findOrFail($first)->status);
        $this->assertSame(2, DB::table('reminders')->where('status', 'pending')->count());
        $this->assertSame($first, (int) DB::table('reminders')->where('status', 'pending')->value('order_id'));
    }

    public function test_append_registration_and_first_completion_lock_the_appointment_row(): void
    {
        [$customer, $appointment] = $this->directVisit('并发追加快照直客', '2026-12-05');
        $existing = $this->registerDirect($customer, $appointment, 100000, '2026-12-05');
        $this->assertSame(2, DB::table('reminders')->where('status', 'pending')->count());

        // Appending another completed order to a visit that already has an
        // effective order must wait for the appointment lock before scheduling.
        $this->withAppointmentLock($appointment, function () use ($customer, $appointment): void {
            $this->assertBlockedByAppointmentLock(fn () => $this->registerDirect($customer, $appointment, 200000, '2026-12-05', requireArrived: false));
        });
        $this->assertSame(1, Order::query()->where('appointment_id', $appointment->id)->count());

        $appended = $this->registerDirect($customer, $appointment, 200000, '2026-12-05', requireArrived: false);
        $this->assertSame(2, Order::query()->where('appointment_id', $appointment->id)->count());
        $this->assertSame(2, DB::table('reminders')->where('status', 'pending')->count());
        $this->assertSame($existing, (int) DB::table('reminders')->where('status', 'pending')->value('order_id'));

        // A pending order on the same visit going through first completion is
        // an append (1->many) and must also hold the appointment row lock.
        $pending = Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institution->id,
            'appointment_id' => $appointment->id,
            'source_type' => 'direct',
            'agent_id' => null,
            'project_name' => '并发补录项目',
            'amount_krw' => 300000,
            'status' => 'pending',
            'record_status' => 'active',
            'owner_id' => $this->admin->id,
            'occurred_on' => null,
            'completed_on' => null,
            'completed_at' => null,
            'completion_precision' => 'date',
        ]);
        OrderItem::query()->create([
            'order_id' => $pending->id,
            'project_snapshot' => '并发补录项目',
            'quantity' => '1',
            'unit_price_krw' => 300000,
            'amount_krw' => 300000,
        ]);
        $workspace = app(OrderManagementWorkspace::class);
        $complete = fn () => $workspace->completeExisting(new OrderActionData(
            orderId: (int) $pending->id,
            expectedVersion: $this->version((int) $pending->id),
            requestId: (string) Str::uuid(),
            reasonCode: 'other',
            reason: '并发首次确认测试',
            actorId: $this->admin->id,
            ipAddress: null,
            occurredOn: '2026-12-05',
            evidence: [new OrderEvidenceUploadData('communication_screenshot', '凭证.png', 'image/png', 'evidence-bytes')],
        ));
        $this->withAppointmentLock($appointment, function () use ($complete): void {
            $this->assertBlockedByAppointmentLock($complete);
        });
        $this->assertSame('pending', Order::query()->findOrFail($pending->id)->status);
        $complete();
        $this->assertSame('completed', Order::query()->findOrFail($pending->id)->status);
        $this->assertSame(2, DB::table('reminders')->where('status', 'pending')->count());
        $this->assertSame($existing, (int) DB::table('reminders')->where('status', 'pending')->value('order_id'));
    }

    private function withAppointmentLock(Appointment $appointment, callable $callback): void
    {
        $pdo = $this->independentConnection();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('SELECT id FROM appointments WHERE id = ? FOR UPDATE')->execute([(int) $appointment->id]);
            DB::statement("SET lock_timeout = '700ms'");
            $callback();
        } finally {
            DB::statement("SET lock_timeout = '0'");
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    private function assertBlockedByAppointmentLock(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected the operation to wait for the appointment row lock.');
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

    private function saveDirectRate(int $rateBps, string $effectiveFrom): void
    {
        app(DirectCommissionConfigurationGateway::class)->saveRate(
            rateBps: $rateBps,
            effectiveFrom: CarbonImmutable::parse($effectiveFrom),
            effectiveUntil: null,
            reason: '并发测试费率',
            actorId: $this->admin->id,
            ipAddress: null,
        );
    }

    /** @return array{0: Customer, 1: Appointment} */
    private function directVisit(string $name, string $occurredOn): array
    {
        $this->sequence++;
        $channelId = (int) DB::table('direct_customer_channels')->where('code', 'wechat')->value('id');
        if ($channelId === 0) {
            $channelId = (int) DB::table('direct_customer_channels')->value('id');
        }
        $arrivedStatus = CustomerStatus::query()->where('key', 'arrived')->firstOrFail();
        $customer = Customer::query()->create([
            'code' => 'APPT-C-'.$this->sequence,
            'name' => $name,
            'source_type' => 'direct',
            'direct_channel_id' => $channelId === 0 ? null : $channelId,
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

        return [$customer, $appointment];
    }

    private function registerDirect(Customer $customer, Appointment $appointment, int $amount, string $occurredOn, bool $requireArrived = true): int
    {
        return app(CompletedOrderRegistrar::class)->register(new CompletedOrderRegistrationData(
            customerId: (int) $customer->id,
            institutionId: (int) $this->institution->id,
            agentId: null,
            items: [new CompletedOrderItemData('并发直客项目', $amount)],
            occurredOn: CarbonImmutable::parse($occurredOn),
            actorId: (int) $this->admin->id,
            ipAddress: null,
            ownerId: (int) $this->admin->id,
            source: 'appointment_concurrency_test',
            evidence: [new OrderEvidenceUploadData('communication_screenshot', '凭证.png', 'image/png', 'evidence-bytes')],
            requireArrived: $requireArrived,
            requireEvidence: false,
            appointmentId: (int) $appointment->id,
        ));
    }

    private function version(int $orderId): string
    {
        $order = Order::query()->findOrFail($orderId);

        return $order->updated_at?->format('Y-m-d H:i:s') ?? '';
    }
}
