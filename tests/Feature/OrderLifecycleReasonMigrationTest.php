<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Config\Infrastructure\Models\Institution;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Customer\Infrastructure\Models\CustomerStatus;
use App\Modules\Order\Infrastructure\Models\Order;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * 2026_12_24_000100_extend_order_lifecycle_snapshot_reason_codes:
 * the reason-code CHECK constraint accepts all eight reason codes, rejects
 * unknown codes, and its down() refuses to drop the extended constraint while
 * new-code history exists. Without new-code data the migration can round-trip
 * back to the old five-code constraint and up again.
 */
final class OrderLifecycleReasonMigrationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Institution $institution;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-12-10 10:00:00');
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

    public function test_new_migration_is_applied_and_accepts_all_eight_reason_codes(): void
    {
        $this->assertTrue(DB::table('migrations')
            ->where('migration', '2026_12_24_000100_extend_order_lifecycle_snapshot_reason_codes')
            ->exists());

        $order = $this->pendingOrder();
        $codes = [
            'duplicate', 'misentry', 'test', 'wrong_link',
            'no_arrival', 'customer_cancel', 'customer_request', 'other',
        ];

        foreach ($codes as $code) {
            $this->insertSnapshot($order, $code);
        }

        $this->assertSame(8, DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->count());
        foreach ($codes as $code) {
            $this->assertDatabaseHas('order_lifecycle_snapshots', [
                'order_id' => $order->id,
                'reason_code' => $code,
            ]);
        }

        // A null reason code (normal first completion) stays valid.
        $this->insertSnapshot($order, null);
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $order->id,
            'reason_code' => null,
        ]);
    }

    public function test_check_constraint_rejects_unknown_reason_code(): void
    {
        $order = $this->pendingOrder();
        $this->insertSnapshot($order, 'misentry');

        try {
            DB::transaction(function () use ($order): void {
                $this->insertSnapshot($order, 'legacy_reason');
            });
            $this->fail('未知原因码必须被数据库 CHECK 约束拒绝。');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('order_lifecycle_snapshots_reason_code_check', $exception->getMessage());
        }

        $this->assertSame(1, DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->count());
    }

    public function test_down_refuses_when_new_reason_code_history_exists(): void
    {
        $order = $this->pendingOrder();
        $this->insertSnapshot($order, 'no_arrival');

        $migration = require database_path('migrations/2026_12_24_000100_extend_order_lifecycle_snapshot_reason_codes.php');

        try {
            $migration->down();
            $this->fail('存在新增原因码快照时 down() 必须拒绝回滚。');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('新增原因码', $exception->getMessage());
        }

        // The extended constraint must still be in place: another new code can
        // be written and the foreign code list remains accepted.
        $this->insertSnapshot($order, 'customer_request');
        $this->assertSame(2, DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->count());

        // A failed down() must be repeatable without side effects.
        try {
            $migration->down();
            $this->fail('第二次 down() 仍必须拒绝回滚。');
        } catch (RuntimeException) {
            // expected
        }

        $this->expectException(QueryException::class);
        DB::transaction(function () use ($order): void {
            $this->insertSnapshot($order, 'not_a_reason');
        });
    }

    public function test_down_refuses_for_each_new_reason_code(): void
    {
        $migration = require database_path('migrations/2026_12_24_000100_extend_order_lifecycle_snapshot_reason_codes.php');

        foreach (['no_arrival', 'customer_cancel', 'customer_request'] as $code) {
            $order = $this->pendingOrder();
            $this->insertSnapshot($order, $code);

            try {
                $migration->down();
                $this->fail("新原因码 {$code} 存在时 down() 必须拒绝回滚。");
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('新增原因码', $exception->getMessage());
            }

            $this->assertDatabaseHas('order_lifecycle_snapshots', [
                'order_id' => $order->id,
                'reason_code' => $code,
            ]);
        }
    }

    public function test_down_succeeds_without_new_codes_and_old_constraint_accepts_only_old_codes(): void
    {
        $order = $this->pendingOrder();
        // Historical data using only the old five codes does not block down().
        $this->insertSnapshot($order, 'misentry');
        $this->insertSnapshot($order, 'other');

        $migration = require database_path('migrations/2026_12_24_000100_extend_order_lifecycle_snapshot_reason_codes.php');
        $migration->down();

        // Old codes remain accepted.
        $this->insertSnapshot($order, 'duplicate');
        $this->insertSnapshot($order, null);
        $this->assertSame(4, DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->count());

        // Every newly introduced code is rejected by the restored old constraint.
        foreach (['no_arrival', 'customer_cancel', 'customer_request'] as $code) {
            try {
                DB::transaction(function () use ($order, $code): void {
                    $this->insertSnapshot($order, $code);
                });
                $this->fail("旧约束必须拒绝新原因码 {$code}。");
            } catch (QueryException $exception) {
                $this->assertStringContainsString('order_lifecycle_snapshots_reason_code_check', $exception->getMessage());
            }
        }
        $this->assertSame(4, DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->count());

        // up() is repeatable and restores acceptance of the new codes.
        $migration->up();
        foreach (['no_arrival', 'customer_cancel', 'customer_request'] as $code) {
            $this->insertSnapshot($order, $code);
        }
        $this->assertSame(7, DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->count());

        // Unknown codes are still rejected after up().
        try {
            DB::transaction(function () use ($order): void {
                $this->insertSnapshot($order, 'legacy_reason');
            });
            $this->fail('扩展后的约束仍必须拒绝未知原因码。');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('order_lifecycle_snapshots_reason_code_check', $exception->getMessage());
        }
    }

    public function test_down_with_only_null_or_old_code_history_is_allowed(): void
    {
        $order = $this->pendingOrder();
        $this->insertSnapshot($order, null);

        $migration = require database_path('migrations/2026_12_24_000100_extend_order_lifecycle_snapshot_reason_codes.php');
        $migration->down();
        $this->insertSnapshot($order, 'test');

        $migration->up();
        $this->insertSnapshot($order, 'no_arrival');

        $this->assertSame(3, DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->count());
    }

    private function pendingOrder(): Order
    {
        $this->sequence++;
        $channelId = (int) DB::table('direct_customer_channels')->where('code', 'wechat')->value('id');
        if ($channelId === 0) {
            $channelId = (int) DB::table('direct_customer_channels')->value('id');
        }
        $arrivedStatus = CustomerStatus::query()->where('key', 'arrived')->firstOrFail();
        $customer = Customer::query()->create([
            'code' => 'REASON-MIG-'.$this->sequence,
            'name' => '原因码迁移测试客户'.$this->sequence,
            'source_type' => 'direct',
            'direct_channel_id' => $channelId,
            'owner_id' => $this->admin->id,
            'current_status_id' => $arrivedStatus->id,
            'arrived_at' => CarbonImmutable::parse('2026-12-05 10:00:00'),
        ]);

        return Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institution->id,
            'appointment_id' => null,
            'agent_id' => null,
            'source_type' => 'direct',
            'project_name' => '原因码迁移测试项目',
            'amount_krw' => 100000,
            'status' => 'pending',
            'owner_id' => $this->admin->id,
        ]);
    }

    private function insertSnapshot(Order $order, ?string $reasonCode): void
    {
        DB::table('order_lifecycle_snapshots')->insert([
            'order_id' => $order->id,
            'operation_id' => (string) Str::uuid(),
            'action' => 'rollback_completed',
            'payload_hash' => str_repeat('a', 64),
            'before_status' => 'completed',
            'before_record_status' => 'active',
            'before_deleted_at' => null,
            'before_version' => '2026-12-10 10:00:00',
            'after_version' => '2026-12-10 10:00:01',
            'snapshot' => json_encode(['order' => ['id' => $order->id]], JSON_THROW_ON_ERROR),
            'provenance' => 'runtime',
            'restored_from_snapshot_id' => null,
            'actor_id' => $this->admin->id,
            'reason_code' => $reasonCode,
            'reason' => $reasonCode === null ? null : '迁移约束测试',
            'ip_address' => null,
            'created_at' => now(),
        ]);
    }
}
