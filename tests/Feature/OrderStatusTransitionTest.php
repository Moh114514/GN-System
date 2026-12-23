<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentGradeAssignment;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\Agent\Infrastructure\Models\PolicyGrade;
use App\Modules\Agent\Infrastructure\Models\PolicySystem;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use App\Modules\Config\Infrastructure\Models\Institution;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Customer\Infrastructure\Models\CustomerStatus;
use App\Modules\Order\Application\Data\CompletedOrderItemData;
use App\Modules\Order\Application\Data\CompletedOrderRegistrationData;
use App\Modules\Order\Application\Data\OrderEvidenceUploadData;
use App\Modules\Order\Application\Data\OrderStatusChangeData;
use App\Modules\Order\Application\Services\CompletedOrderRegistrar;
use App\Modules\Order\Application\Services\OrderManagementWorkspace;
use App\Modules\Order\Infrastructure\Models\Appointment;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Reminder\Infrastructure\Models\Reminder;
use App\Modules\Settlement\Application\Contracts\DirectCommissionConfigurationGateway;
use App\Modules\Settlement\Infrastructure\Models\CommissionRule;
use App\Modules\Settlement\Infrastructure\Models\OrderCommission;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Unified unsettled-order status transition entry point (ADR-0015).
 *
 * Covers the six transitions, permission matrix, unified financial guard,
 * historical completion classification, rollback recoverability, legacy
 * appointment backfill, one-step atomicity, idempotency/optimistic locking and
 * the staged feature switches.
 */
final class OrderStatusTransitionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Institution $institution;

    private int $sequence = 0;

    private int $roleSequence = 0;

    private ?Agent $agent = null;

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
        app()->setLocale((string) config('app.locale'));
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // 1. Six transitions and their completion effects
    // ------------------------------------------------------------------

    public function test_pending_first_completion_records_effects_and_allows_evidence_backfill(): void
    {
        $this->saveDirectRate();
        [$customer, $appointment] = $this->directArrivedCustomer('首次完成客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);

        $panel = $this->panel($order->id, 'completed', '2026-12-05');
        $selected = $panel['selected_target'];
        $this->assertNotNull($selected);
        $this->assertSame('completed', $selected['status']);
        $this->assertSame('complete_existing', $selected['action']);
        $this->assertSame('never_completed', $selected['history_kind']);
        $this->assertTrue($selected['allowed']);
        $this->assertFalse($selected['requires_appointment']);
        $this->assertTrue($selected['requires_evidence']);
        $this->assertTrue($selected['requires_occurred_on']);
        $this->assertSame('direct.orders.complete', $selected['requires_permissions'][0] ?? null);
        $this->assertContains('direct.order_evidence.upload', $selected['requires_permissions']);
        $this->assertSame($appointment->id, $panel['current_appointment']['id'] ?? null);
        $this->assertSame('cancel', $panel['targets']['cancelled']['action']);

        $returnedId = $this->change($order, 'completed', [
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reason' => '补齐凭证并首次完成',
        ]);

        $this->assertSame($order->id, $returnedId);
        $completed = $order->fresh();
        $this->assertSame('completed', $completed->status);
        $this->assertSame('2026-12-05', $completed->occurred_on?->toDateString());
        $this->assertSame('2026-12-05', $completed->completed_on?->toDateString());
        $this->assertSame('2026-12-10 10:00:00', $completed->completed_at?->format('Y-m-d H:i:s'));
        $this->assertSame('datetime', $completed->completion_precision);
        $this->assertSame($appointment->id, $completed->appointment_id);
        $this->assertDatabaseHas('order_evidence_files', [
            'order_id' => $order->id,
            'type' => 'communication_screenshot',
            'original_name' => 'proof.png',
        ]);
        $this->assertDatabaseHas('direct_order_commissions', [
            'order_id' => $order->id,
            'owner_id' => $this->admin->id,
            'status' => 'active',
            'rate_bps' => 300,
            'order_amount_krw' => 100000,
            'commission_amount_krw' => 3000,
        ]);
        $this->assertSame(2, Reminder::query()
            ->where('order_id', $order->id)
            ->where('reminder_type', 'post_treatment')
            ->where('status', 'pending')
            ->count());
        $this->assertSame('treatment_completed', $customer->fresh()->currentStatus?->key);
        $this->assertSame('completed', $appointment->fresh()->status);
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $order->id,
            'action' => 'complete_existing',
        ]);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'completed_existing',
        ]);
        $this->assertSame(1, DB::table('orders')->count());
        $this->assertSame(1, DB::table('appointments')->count());
    }

    public function test_pending_cancel_and_reopen_cycle_preserves_order_identity(): void
    {
        [$customer, $appointment] = $this->directArrivedCustomer('取消重开客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);

        $cancelPanel = $this->panel($order->id, 'cancelled');
        $this->assertSame('cancel', $cancelPanel['selected_target']['action']);
        $this->assertTrue($cancelPanel['selected_target']['allowed']);
        $this->assertNull($cancelPanel['selected_target']['history_kind']);
        $this->assertSame(['direct.orders.cancel'], $cancelPanel['selected_target']['requires_permissions']);

        $cancelId = $this->change($order, 'cancelled', ['reason' => '误取消待重开']);
        $this->assertSame($order->id, $cancelId);
        $cancelled = $order->fresh();
        $this->assertSame('cancelled', $cancelled->status);
        $this->assertSame('2026-12-10 10:00:00', $cancelled->cancelled_at?->format('Y-m-d H:i:s'));
        $this->assertSame($this->admin->id, $cancelled->cancelled_by);
        $this->assertSame('误取消待重开', $cancelled->cancellation_reason);
        $this->assertNull($cancelled->occurred_on);
        $this->assertNull($cancelled->completed_at);
        $this->assertSame($appointment->id, $cancelled->appointment_id);
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $order->id,
            'action' => 'cancelled',
        ]);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'cancelled',
        ]);
        $this->assertSame(0, DB::table('direct_order_commissions')->where('order_id', $order->id)->count());

        $reopenPanel = $this->panel($order->id, 'pending');
        $this->assertSame('reopen', $reopenPanel['selected_target']['action']);
        $this->assertTrue($reopenPanel['selected_target']['allowed']);
        $this->assertNull($reopenPanel['selected_target']['history_kind']);
        $this->assertSame(['direct.orders.reopen'], $reopenPanel['selected_target']['requires_permissions']);

        $reopenId = $this->change($order, 'pending', ['reason' => '核实后重新打开']);
        $this->assertSame($order->id, $reopenId);
        $reopened = $order->fresh();
        $this->assertSame('pending', $reopened->status);
        $this->assertNull($reopened->cancelled_at);
        $this->assertNull($reopened->cancelled_by);
        $this->assertNull($reopened->cancellation_reason);
        $this->assertSame($appointment->id, $reopened->appointment_id);
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $order->id,
            'action' => 'reopened',
        ]);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'reopened',
        ]);
        $this->assertSame(1, DB::table('orders')->count());
        $this->assertSame('arrived', $appointment->fresh()->status);
        $this->assertSame(0, DB::table('direct_order_commissions')->where('order_id', $order->id)->count());
    }

    public function test_snapshot_restore_and_edited_reconfirm_keep_first_registration_time(): void
    {
        $this->saveDirectRate();
        [$customer, $appointment] = $this->directArrivedCustomer('快照恢复重确认客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);

        $this->change($order, 'completed', [
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reason' => '首次确认完成',
        ]);
        $firstCompletedAt = $order->fresh()->completed_at?->format('Y-m-d H:i:s');
        $this->assertSame('2026-12-10 10:00:00', $firstCompletedAt);

        // completed -> pending: captures the first completion facts in a snapshot.
        $this->change($order, 'pending', ['reason' => '误确认后回退']);
        $snapshot = DB::table('order_lifecycle_snapshots')
            ->where('order_id', $order->id)
            ->where('action', 'rollback_completed')
            ->sole();
        $this->assertNotNull($snapshot->snapshot);

        $pendingPanel = $this->panel($order->id, 'completed', '2026-12-05');
        $this->assertSame('snapshot', $pendingPanel['selected_target']['history_kind']);
        // The unified pending -> completed entry always maps to complete_existing;
        // with an unconsumed snapshot the evaluator/gateway automatically run the
        // reconfirm path (order row action=reconfirmed, restore_completion permission).
        $this->assertSame('complete_existing', $pendingPanel['selected_target']['action']);
        $this->assertTrue($pendingPanel['selected_target']['allowed']);
        $this->assertSame(['direct.orders.restore_completion'], $pendingPanel['selected_target']['requires_permissions']);

        // Pending -> completed with a snapshot reconfirms and preserves the first registration time.
        $this->change($order, 'completed', [
            'occurredOn' => '2026-12-05',
            'reason' => '误回退，恢复原完成状态',
        ]);
        $restored = $order->fresh();
        $this->assertSame('completed', $restored->status);
        $this->assertSame($firstCompletedAt, $restored->completed_at?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-05', $restored->occurred_on?->toDateString());
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $order->id,
            'action' => 'reconfirmed',
            'restored_from_snapshot_id' => $snapshot->id,
        ]);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'reconfirmed',
        ]);
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count());
        $this->assertSame(2, Reminder::query()->where('order_id', $order->id)->where('status', 'pending')->count());

        // Rollback again, then edit the pending order: the snapshot is stale and
        // must be reconfirmed instead of silently restored.
        $this->change($order, 'pending', ['reason' => '再次回退用于更正']);
        DB::table('orders')->where('id', $order->id)->update(['notes' => '回退后编辑的备注']);

        $reconfirmPanel = $this->panel($order->id, 'completed', '2026-12-05');
        $this->assertSame('snapshot', $reconfirmPanel['selected_target']['history_kind']);
        $this->assertSame('complete_existing', $reconfirmPanel['selected_target']['action']);
        $this->assertTrue($reconfirmPanel['selected_target']['allowed']);
        $this->assertSame(['direct.orders.restore_completion'], $reconfirmPanel['selected_target']['requires_permissions']);

        $this->change($order, 'completed', [
            'occurredOn' => '2026-12-05',
            'reason' => '核对差异后重新确认',
        ]);
        $reconfirmed = $order->fresh();
        $this->assertSame('completed', $reconfirmed->status);
        $this->assertSame($firstCompletedAt, $reconfirmed->completed_at?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-05', $reconfirmed->occurred_on?->toDateString());
        $this->assertSame('回退后编辑的备注', $reconfirmed->notes);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'reconfirmed',
        ]);
        $reconfirmRow = DB::table('order_lifecycle_snapshots')
            ->where('order_id', $order->id)
            ->where('action', 'reconfirmed')
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($reconfirmRow);
        $this->assertNotNull($reconfirmRow->restored_from_snapshot_id);
        $this->assertDatabaseHas('direct_order_commissions', [
            'order_id' => $order->id,
            'status' => 'active',
            'rate_bps' => 300,
            'commission_amount_krw' => 3000,
        ]);
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count());
        $this->assertSame($order->id, $reconfirmed->id);
    }

    public function test_completed_void_and_restore_keep_first_completion_time_and_original_direct_rate(): void
    {
        $this->saveDirectRate(300, '2026-09-01');
        [$customer, $appointment] = $this->directArrivedCustomer('作废恢复费率客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);

        $this->change($order, 'completed', [
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reason' => '首次完成用于作废恢复',
        ]);
        $firstCompletedAt = $order->fresh()->completed_at?->format('Y-m-d H:i:s');
        $this->assertSame(300, (int) DB::table('direct_order_commissions')->where('order_id', $order->id)->value('rate_bps'));

        // The rate effective afterwards must not replace the original direct rate
        // captured by the first registration.
        $this->saveDirectRate(500, '2026-12-01');

        $completedPanel = $this->panel($order->id);
        $this->assertSame('rollback_completed', $completedPanel['targets']['pending']['action']);
        $this->assertSame('void_completed', $completedPanel['targets']['cancelled']['action']);
        $this->assertTrue($completedPanel['targets']['pending']['allowed']);
        $this->assertTrue($completedPanel['targets']['cancelled']['allowed']);

        // completed -> cancelled (void) creates a restorable snapshot and undoes completion effects.
        $voidPanel = $this->panel($order->id, 'cancelled');
        $this->assertSame('void_completed', $voidPanel['selected_target']['action']);
        $this->assertSame(['direct.orders.rollback_completed', 'direct.orders.cancel'], $voidPanel['selected_target']['requires_permissions']);

        $this->change($order, 'cancelled', ['reason' => '客户取消后作废完成']);
        $voided = $order->fresh();
        $this->assertSame('cancelled', $voided->status);
        $this->assertSame('2026-12-10 10:00:00', $voided->cancelled_at?->format('Y-m-d H:i:s'));
        $this->assertNull($voided->occurred_on);
        $this->assertNull($voided->completed_on);
        $this->assertNull($voided->completed_at);
        $this->assertSame(0, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count());
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'voided')->count());
        $this->assertSame(0, Reminder::query()->where('order_id', $order->id)->where('status', 'pending')->count());
        $voidSnapshot = DB::table('order_lifecycle_snapshots')
            ->where('order_id', $order->id)
            ->where('action', 'void_completed')
            ->sole();
        $this->assertNotNull($voidSnapshot->snapshot);
        $snapshotPayload = json_decode((string) $voidSnapshot->snapshot, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('2026-12-05', $snapshotPayload['order']['occurred_on'] ?? null);
        $this->assertSame('completed', $snapshotPayload['original_status'] ?? null);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'voided',
        ]);

        // cancelled -> completed restores the original completion, first time and rate.
        $restorePanel = $this->panel($order->id, 'completed', '2026-12-05');
        $this->assertSame('snapshot', $restorePanel['selected_target']['history_kind']);
        $this->assertSame('restore_completion', $restorePanel['selected_target']['action']);
        $this->assertTrue($restorePanel['selected_target']['allowed']);
        $this->assertSame(
            ['direct.orders.restore_completion', 'direct.orders.reopen'],
            $restorePanel['selected_target']['requires_permissions'],
        );

        $restoreId = $this->change($order, 'completed', [
            'occurredOn' => '2026-12-05',
            'reason' => '确认恢复到原完成状态',
        ]);
        $this->assertSame($order->id, $restoreId);
        $restored = $order->fresh();
        $this->assertSame('completed', $restored->status);
        $this->assertSame('2026-12-05', $restored->occurred_on?->toDateString());
        $this->assertSame('2026-12-05', $restored->completed_on?->toDateString());
        $this->assertSame($firstCompletedAt, $restored->completed_at?->format('Y-m-d H:i:s'));
        $this->assertNull($restored->cancelled_at);
        $this->assertSame($appointment->id, $restored->appointment_id);
        $this->assertDatabaseHas('direct_order_commissions', [
            'order_id' => $order->id,
            'owner_id' => $this->admin->id,
            'status' => 'active',
            'rate_bps' => 300,
            'order_amount_krw' => 100000,
            'commission_amount_krw' => 3000,
        ]);
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count());
        $this->assertSame(2, Reminder::query()->where('order_id', $order->id)->where('reminder_type', 'post_treatment')->where('status', 'pending')->count());
        $this->assertSame('treatment_completed', $customer->fresh()->currentStatus?->key);
        $this->assertSame('completed', $appointment->fresh()->status);
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $order->id,
            'action' => 'restore_completion',
            'restored_from_snapshot_id' => $voidSnapshot->id,
        ]);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'restored_completion',
        ]);
        $this->assertSame(1, DB::table('orders')->count());
        $this->assertSame(1, DB::table('appointments')->count());
    }

    public function test_cancelled_first_completion_runs_in_one_step_without_reopen_or_snapshot(): void
    {
        $this->saveDirectRate();
        [$customer, $appointment] = $this->directArrivedCustomer('取消后首次完成客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);
        $this->change($order, 'cancelled', ['reason' => '先取消再完成']);

        $panel = $this->panel($order->id, 'completed', '2026-12-05');
        $this->assertSame('complete_existing', $panel['selected_target']['action']);
        $this->assertSame('never_completed', $panel['selected_target']['history_kind']);
        $this->assertTrue($panel['selected_target']['allowed']);
        $this->assertSame(
            ['direct.orders.complete', 'direct.orders.reopen', 'direct.order_evidence.upload'],
            $panel['selected_target']['requires_permissions'],
        );

        $returnedId = $this->change($order, 'completed', [
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reason' => '取消后首次完成',
        ]);

        $this->assertSame($order->id, $returnedId);
        $completed = $order->fresh();
        $this->assertSame('completed', $completed->status);
        $this->assertNull($completed->cancelled_at);
        $this->assertNull($completed->cancelled_by);
        $this->assertNull($completed->cancellation_reason);
        $this->assertSame('2026-12-10 10:00:00', $completed->completed_at?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-05', $completed->occurred_on?->toDateString());
        $this->assertSame(0, DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $order->id)->where('event', 'reopened')->count());
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'completed_existing',
        ]);
        $this->assertDatabaseHas('direct_order_commissions', [
            'order_id' => $order->id,
            'status' => 'active',
            'rate_bps' => 300,
            'commission_amount_krw' => 3000,
        ]);
        $this->assertSame(2, Reminder::query()->where('order_id', $order->id)->where('status', 'pending')->count());
        $this->assertSame($appointment->id, $completed->appointment_id);
        $this->assertDatabaseMissing('order_lifecycle_snapshots', [
            'order_id' => $order->id,
            'action' => 'restore_completion',
        ]);
    }

    // ------------------------------------------------------------------
    // 2. Permission matrix
    // ------------------------------------------------------------------

    public function test_unprivileged_employee_is_denied_and_order_state_is_unchanged(): void
    {
        [$customer, $appointment] = $this->directArrivedCustomer('无权限客户', '2026-12-05');
        $employee = $this->employee('无权限员工');
        $order = $this->pendingDirectOrder($customer, $appointment, ['owner_id' => $employee->id]);
        $before = $this->stateOf($order->id);

        $this->actingAs($employee);
        try {
            $this->change($order, 'cancelled', ['actorId' => $employee->id, 'reason' => '无权限取消']);
            $this->fail('An employee without order permissions must not change the status.');
        } catch (ModelNotFoundException|AuthorizationException) {
            // Without customer/order view scope the order cannot even be loaded for
            // the current employee (404-style denial); either way the write is denied.
            // expected
        }
        $this->assertSame($before, $this->stateOf($order->id));

        // A viewer with only view scope can preview the panel but the action is
        // reported as forbidden and the server rejects the write.
        $viewer = $this->employee('只读员工');
        [$viewerCustomer, $viewerAppointment] = $this->directArrivedCustomer('只读权限客户', '2026-12-05', $viewer);
        $viewerOrder = $this->pendingDirectOrder($viewerCustomer, $viewerAppointment);
        $this->asEmployeeWithRole($viewer, [
            'direct.customers.view' => ['own'],
            'direct.orders.view' => ['own'],
        ]);
        $viewerBefore = $this->stateOf($viewerOrder->id);

        $panel = $this->panel($viewerOrder->id, 'cancelled');
        $this->assertFalse($panel['selected_target']['allowed']);
        $this->assertSame('forbidden', $panel['selected_target']['reason_code']);
        $this->assertSame(['direct.orders.cancel'], $panel['selected_target']['requires_permissions']);
        $codes = array_column($panel['selected_target']['blockers'], 'code');
        $this->assertContains('forbidden', $codes);

        try {
            $this->change($viewerOrder, 'cancelled', ['actorId' => $viewer->id, 'reason' => '只读员工尝试取消']);
            $this->fail('A view-only employee must not cancel an order.');
        } catch (AuthorizationException) {
            // expected
        }
        $this->assertSame($viewerBefore, $this->stateOf($viewerOrder->id));
    }

    public function test_own_scope_direct_permissions_execute_all_six_directions(): void
    {
        $this->saveDirectRate();
        $employee = $this->employee('直客权限员工');
        [$customer, $appointment] = $this->directArrivedCustomer('直客权限客户', '2026-12-05', $employee);
        $order = $this->pendingDirectOrder($customer, $appointment);
        $this->asEmployeeWithRole($employee, $this->directRolePermissions([
            'complete', 'cancel', 'reopen', 'rollback_completed', 'restore_completion',
        ]));

        // pending -> completed (complete + evidence upload)
        $panel = $this->panel($order->id, 'completed', '2026-12-05');
        $this->assertTrue($panel['selected_target']['allowed']);
        $this->assertSame(
            ['direct.orders.complete', 'direct.order_evidence.upload'],
            $panel['selected_target']['requires_permissions'],
        );
        $this->change($order, 'completed', [
            'actorId' => $employee->id,
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reason' => '员工首次完成',
        ]);
        $this->assertSame('completed', $order->fresh()->status);

        // completed -> pending (rollback_completed)
        $this->change($order, 'pending', ['actorId' => $employee->id, 'reason' => '员工回退']);
        $this->assertSame('pending', $order->fresh()->status);

        // pending -> completed (reconfirm on unchanged snapshot; restore_completion permission)
        $this->change($order, 'completed', [
            'actorId' => $employee->id,
            'occurredOn' => '2026-12-05',
            'reason' => '员工恢复完成',
        ]);
        $this->assertSame('completed', $order->fresh()->status);

        // completed -> cancelled (rollback_completed + cancel)
        $voidPanel = $this->panel($order->id, 'cancelled');
        $this->assertTrue($voidPanel['selected_target']['allowed']);
        $this->assertSame(
            ['direct.orders.rollback_completed', 'direct.orders.cancel'],
            $voidPanel['selected_target']['requires_permissions'],
        );
        $this->change($order, 'cancelled', ['actorId' => $employee->id, 'reason' => '员工作废完成']);
        $this->assertSame('cancelled', $order->fresh()->status);

        // cancelled -> completed (reopen + restore_completion)
        $this->change($order, 'completed', [
            'actorId' => $employee->id,
            'occurredOn' => '2026-12-05',
            'reason' => '员工从取消恢复完成',
        ]);
        $this->assertSame('completed', $order->fresh()->status);

        // pending -> cancelled -> pending (cancel + reopen) on a second owned order.
        [$pendingCustomer, $pendingAppointment] = $this->directArrivedCustomer('直客取消重开权限客户', '2026-12-05', $employee);
        $pendingOrder = $this->pendingDirectOrder($pendingCustomer, $pendingAppointment);
        $this->actingAs($employee->fresh());
        $this->change($pendingOrder, 'cancelled', ['actorId' => $employee->id, 'reason' => '员工取消']);
        $this->assertSame('cancelled', $pendingOrder->fresh()->status);
        $this->change($pendingOrder, 'pending', ['actorId' => $employee->id, 'reason' => '员工重开']);
        $this->assertSame('pending', $pendingOrder->fresh()->status);

        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $pendingOrder->id,
            'event' => 'cancelled',
        ]);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $pendingOrder->id,
            'event' => 'reopened',
        ]);
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count());
    }

    public function test_offline_own_permissions_work_for_agent_orders_but_not_direct_orders(): void
    {
        $agent = $this->agent();
        $employee = $this->employee('代理权限员工');
        [$customer, $appointment] = $this->agentArrivedCustomer('代理权限客户', '2026-12-05', $agent, $employee);
        $order = $this->pendingAgentOrder($customer, $appointment, $agent, $employee);
        $this->asEmployeeWithRole($employee, $this->offlineRolePermissions([
            'complete', 'cancel', 'reopen', 'rollback_completed', 'restore_completion',
        ]));

        // pending -> completed
        $this->change($order, 'completed', [
            'actorId' => $employee->id,
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reason' => '代理员工首次完成',
        ]);
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertDatabaseHas('order_commissions', [
            'order_id' => $order->id,
            'agent_id' => $agent->id,
            'rate_bps' => 1000,
            'amount_krw' => 10000,
        ]);

        // completed -> pending -> completed (rollback + restore)
        $this->change($order, 'pending', ['actorId' => $employee->id, 'reason' => '代理员工回退']);
        $this->assertSame('pending', $order->fresh()->status);
        $this->change($order, 'completed', [
            'actorId' => $employee->id,
            'occurredOn' => '2026-12-05',
            'reason' => '代理员工恢复完成',
        ]);
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertDatabaseHas('order_commissions', [
            'order_id' => $order->id,
            'agent_id' => $agent->id,
            'rate_bps' => 1000,
            'amount_krw' => 10000,
        ]);

        // A second pending order exercises cancel/reopen with the same role.
        [, $secondAppointment] = $this->addArrivedAppointment($customer, '2026-12-05', $employee);
        $secondOrder = $this->pendingAgentOrder($customer, $secondAppointment, $agent, $employee);
        $this->actingAs($employee->fresh());
        $this->change($secondOrder, 'cancelled', ['actorId' => $employee->id, 'reason' => '代理员工取消']);
        $this->assertSame('cancelled', $secondOrder->fresh()->status);
        $this->change($secondOrder, 'pending', ['actorId' => $employee->id, 'reason' => '代理员工重开']);
        $this->assertSame('pending', $secondOrder->fresh()->status);

        // Offline action keys (even with direct view) must never authorize direct orders.
        $directEmployee = $this->employee('直客误用代理权限员工');
        [$directCustomer, $directAppointment] = $this->directArrivedCustomer('跨来源权限客户', '2026-12-05', $directEmployee);
        $directOrder = $this->pendingDirectOrder($directCustomer, $directAppointment, ['owner_id' => $directEmployee->id]);
        $this->asEmployeeWithRole($directEmployee, [
            'direct.customers.view' => ['own'],
            'direct.orders.view' => ['own'],
            ...$this->offlineRolePermissions(['complete', 'cancel', 'reopen', 'rollback_completed', 'restore_completion']),
        ]);
        $before = $this->stateOf($directOrder->id);

        $panel = $this->panel($directOrder->id, 'cancelled');
        $this->assertFalse($panel['selected_target']['allowed']);
        $this->assertSame('forbidden', $panel['selected_target']['reason_code']);
        $this->assertSame(['direct.orders.cancel'], $panel['selected_target']['requires_permissions']);

        try {
            $this->change($directOrder, 'cancelled', ['actorId' => $directEmployee->id, 'reason' => '代理权限尝试取消直客订单']);
            $this->fail('Offline permissions must not authorize a direct order transition.');
        } catch (AuthorizationException) {
            // expected
        }
        $this->assertSame($before, $this->stateOf($directOrder->id));
    }

    public function test_cancelled_to_completed_requires_reopen_completion_and_evidence_permissions(): void
    {
        $this->saveDirectRate();

        // --- First completion from cancelled: complete + reopen (+ evidence upload) ---
        $employee = $this->employee('取消完成权限员工');
        [$customer, $appointment] = $this->directArrivedCustomer('取消完成权限客户', '2026-12-05', $employee);
        $firstOrder = $this->pendingDirectOrder($customer, $appointment);
        $this->change($firstOrder, 'cancelled', ['reason' => '先取消用于权限组合测试']);

        $cases = [
            'missing reopen' => ['complete'],
            'missing complete' => ['reopen'],
            'missing evidence upload' => ['complete', 'reopen'],
        ];
        foreach ($cases as $label => $actions) {
            $this->asEmployeeWithRole($employee, $this->directRolePermissions($actions, withEvidenceUpload: false));
            $before = $this->stateOf($firstOrder->id);
            try {
                $this->change($firstOrder, 'completed', [
                    'actorId' => $employee->id,
                    'occurredOn' => '2026-12-05',
                    'evidence' => [$this->evidence()],
                    'reason' => '权限组合测试：'.$label,
                ]);
                $this->fail('Expected AuthorizationException for case: '.$label);
            } catch (AuthorizationException) {
                // expected
            }
            $this->assertSame($before, $this->stateOf($firstOrder->id), 'Case must not write: '.$label);
        }

        // Without evidence upload, passing no evidence is also rejected as forbidden.
        $this->asEmployeeWithRole($employee, $this->directRolePermissions(['complete', 'reopen'], withEvidenceUpload: false));
        $beforeNoEvidence = $this->stateOf($firstOrder->id);
        try {
            $this->change($firstOrder, 'completed', [
                'actorId' => $employee->id,
                'occurredOn' => '2026-12-05',
                'reason' => '无凭证且无上传权限',
            ]);
            $this->fail('First completion without evidence upload permission must be forbidden.');
        } catch (AuthorizationException) {
            // expected
        }
        $this->assertSame($beforeNoEvidence, $this->stateOf($firstOrder->id));

        // All required permissions grant the one-step cancelled -> completed transition.
        $this->asEmployeeWithRole($employee, $this->directRolePermissions([
            'complete', 'reopen', 'cancel', 'rollback_completed', 'restore_completion',
        ]));
        $completed = $this->change($firstOrder, 'completed', [
            'actorId' => $employee->id,
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reason' => '权限齐备后首次完成',
        ]);
        $this->assertSame($firstOrder->id, $completed);
        $this->assertSame('completed', $firstOrder->fresh()->status);
        $this->assertSame(0, DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $firstOrder->id)->where('event', 'reopened')->count());

        // --- Snapshot restore from cancelled: restore_completion + reopen ---
        $this->actingAs($this->admin);
        $restoreEmployee = $this->employee('恢复完成权限员工');
        [$restoreCustomer, $restoreAppointment] = $this->directArrivedCustomer('恢复权限客户', '2026-12-05', $restoreEmployee);
        $restoreOrder = $this->pendingDirectOrder($restoreCustomer, $restoreAppointment);
        $this->change($restoreOrder, 'completed', [
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reason' => '准备快照恢复权限测试',
        ]);
        $firstCompletedAt = $restoreOrder->fresh()->completed_at?->format('Y-m-d H:i:s');
        $this->change($restoreOrder, 'cancelled', ['reason' => '作废以制造快照']);

        // complete + reopen is not enough when the unified entry selects restore_completion.
        $this->asEmployeeWithRole($restoreEmployee, $this->directRolePermissions([
            'complete', 'reopen', 'cancel', 'rollback_completed',
        ], withEvidenceUpload: false));
        $beforeRestore = $this->stateOf($restoreOrder->id);
        try {
            $this->change($restoreOrder, 'completed', [
                'actorId' => $restoreEmployee->id,
                'occurredOn' => '2026-12-05',
                'reason' => '缺少 restore_completion 权限',
            ]);
            $this->fail('Restoring a snapshot must require restore_completion even when complete is granted.');
        } catch (AuthorizationException) {
            // expected
        }
        $this->assertSame($beforeRestore, $this->stateOf($restoreOrder->id));

        // restore_completion without reopen is also rejected.
        $this->asEmployeeWithRole($restoreEmployee, $this->directRolePermissions([
            'restore_completion',
        ], withEvidenceUpload: false));
        $beforeRestoreNoReopen = $this->stateOf($restoreOrder->id);
        try {
            $this->change($restoreOrder, 'completed', [
                'actorId' => $restoreEmployee->id,
                'occurredOn' => '2026-12-05',
                'reason' => '缺少 reopen 权限',
            ]);
            $this->fail('Cancelled -> completed restore must require reopen.');
        } catch (AuthorizationException) {
            // expected
        }
        $this->assertSame($beforeRestoreNoReopen, $this->stateOf($restoreOrder->id));

        // reopen + restore_completion is sufficient for the snapshot restore path.
        $this->asEmployeeWithRole($restoreEmployee, $this->directRolePermissions([
            'restore_completion', 'reopen', 'complete', 'cancel', 'rollback_completed',
        ], withEvidenceUpload: false));
        $this->change($restoreOrder, 'completed', [
            'actorId' => $restoreEmployee->id,
            'occurredOn' => '2026-12-05',
            'reason' => '权限齐备后恢复完成',
        ]);
        $restored = $restoreOrder->fresh();
        $this->assertSame('completed', $restored->status);
        $this->assertSame($firstCompletedAt, $restored->completed_at?->format('Y-m-d H:i:s'));
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $restoreOrder->id)->where('status', 'active')->count());
    }

    // ------------------------------------------------------------------
    // 3. Unified unsettled financial guard
    // ------------------------------------------------------------------

    public function test_unified_financial_guard_blocks_all_six_directions_and_panel_is_locked(): void
    {
        $this->saveDirectRate();
        $transitions = [
            ['pending', 'completed'],
            ['pending', 'cancelled'],
            ['completed', 'pending'],
            ['completed', 'cancelled'],
            ['cancelled', 'pending'],
            ['cancelled', 'completed'],
        ];

        foreach ($transitions as $index => [$from, $to]) {
            $order = $this->orderInStatus($from, '财务守卫'.$from.$to.$index);
            $this->insertSettlementAdjustment($order);
            $before = $this->stateOf($order->id);

            $panel = $this->panel($order->id, $to);
            $this->assertTrue($panel['locked'], "{$from} -> {$to} panel must be locked.");
            $this->assertSame('order_in_settlement', $panel['locked_blockers'][0]['code'] ?? null);
            $this->assertFalse($panel['targets'][$to]['allowed']);
            $this->assertSame('order_in_settlement', $panel['targets'][$to]['reason_code']);
            $this->assertSame([], $panel['targets'][$to]['requires_permissions']);
            $this->assertSame('order_in_settlement', $panel['selected_target']['reason_code']);
            $this->assertContains('order_in_settlement', array_column($panel['selected_target']['blockers'], 'code'));

            try {
                $this->change($order, $to, [
                    'occurredOn' => '2026-12-05',
                    'reason' => '财务锁定下的转换应被拒绝：'.$from.' -> '.$to,
                ]);
                $this->fail("Financial guard must block {$from} -> {$to}.");
            } catch (DomainException $exception) {
                $this->assertSame(__('settlements.errors.order_in_settlement'), $exception->getMessage());
            }
            $this->assertSame($before, $this->stateOf($order->id), "Blocked {$from} -> {$to} must not write.");
        }
    }

    public function test_bd_reviewed_quarter_and_draft_settlement_reference_lock_transitions(): void
    {
        $this->saveDirectRate();

        // BD reviewed quarter locks a pending cancellation and a completed rollback.
        $pending = $this->orderInStatus('pending', 'BD锁定待取消');
        $completed = $this->orderInStatus('completed', 'BD锁定已完成后回退');
        $quarterId = $this->insertBdReviewedPeriod();
        $this->insertBdReviewedItem($quarterId, $pending);
        $this->insertBdReviewedItem($quarterId, $completed);

        $pendingBefore = $this->stateOf($pending->id);
        $pendingPanel = $this->panel($pending->id, 'cancelled');
        $this->assertTrue($pendingPanel['locked']);
        $this->assertSame(['bd_locked'], array_column($pendingPanel['locked_blockers'], 'code'));
        $this->assertFalse($pendingPanel['selected_target']['allowed']);
        $this->assertSame('bd_locked', $pendingPanel['selected_target']['reason_code']);
        try {
            $this->change($pending, 'cancelled', ['reason' => 'BD 锁定下取消应被拒绝']);
            $this->fail('BD reviewed quarter must block cancellation.');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.bd_locked'), $exception->getMessage());
        }
        $this->assertSame($pendingBefore, $this->stateOf($pending->id));

        $completedBefore = $this->stateOf($completed->id);
        $completedPanel = $this->panel($completed->id, 'pending');
        $this->assertTrue($completedPanel['locked']);
        $this->assertSame(['bd_locked'], array_column($completedPanel['locked_blockers'], 'code'));
        $this->assertSame('bd_locked', $completedPanel['selected_target']['reason_code']);
        try {
            $this->change($completed, 'pending', ['reason' => 'BD 锁定下回退应被拒绝']);
            $this->fail('BD reviewed quarter must block rollback.');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.bd_locked'), $exception->getMessage());
        }
        $this->assertSame($completedBefore, $this->stateOf($completed->id));

        // Draft settlement items already reference the order commission and must lock it.
        $agent = $this->agent();
        [$order, $commissionId] = $this->registerAgentCompleted($agent, '草稿月结锁定代理', '2026-12-05', 100000);
        $this->insertDraftSettlementItem($agent, $order, $commissionId);
        $draftBefore = $this->stateOf($order->id);
        $draftPanel = $this->panel($order->id, 'pending');
        $this->assertTrue($draftPanel['locked']);
        $this->assertSame('order_in_settlement', $draftPanel['locked_blockers'][0]['code'] ?? null);
        $this->assertSame('order_in_settlement', $draftPanel['selected_target']['reason_code']);
        try {
            $this->change($order, 'pending', ['reason' => '草稿月结明细已引用，回退应被拒绝']);
            $this->fail('Draft settlement items must lock the order transition.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.errors.order_in_settlement'), $exception->getMessage());
        }
        $this->assertSame($draftBefore, $this->stateOf($order->id));
    }

    // ------------------------------------------------------------------
    // 4. Historical completion classification
    // ------------------------------------------------------------------

    public function test_legacy_completion_audit_without_snapshot_requires_manual_review(): void
    {
        $this->saveDirectRate();
        [$customer, $appointment] = $this->directArrivedCustomer('历史无快照客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);
        $this->change($order, 'completed', [
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reason' => '首次完成以制造历史审计',
        ]);
        $this->change($order, 'pending', ['reason' => '回退完成以制造历史审计']);
        DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->delete();

        $pending = $order->fresh();
        $this->assertSame('pending', $pending->status);
        $this->assertNull($pending->completed_at);
        $this->assertSame(0, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count());
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'voided')->count());
        $completionAuditBefore = $this->completionAuditCount($order->id);
        $auditBefore = DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $order->id)->count();

        $panel = $this->panel($order->id, 'completed', '2026-12-05');
        $this->assertFalse($panel['selected_target']['allowed']);
        $this->assertNull($panel['selected_target']['action']);
        $this->assertSame('legacy_completion_manual_review', $panel['selected_target']['reason_code']);
        $this->assertSame('legacy_audit_no_snapshot', $panel['selected_target']['history_kind']);
        $this->assertContains('legacy_completion_manual_review', array_column($panel['selected_target']['blockers'], 'code'));

        $inspector = $panel['selected_target']['legacy_inspector'];
        $this->assertIsArray($inspector);
        $this->assertSame('B_NEEDS_REVIEW', $inspector['classification']);
        $this->assertSame('2026-12-05', $inspector['candidate']['occurred_on']);
        $this->assertNotEmpty($inspector['candidate']['completed_at']);
        $this->assertContains('snapshot_unavailable', $inspector['missing']);
        $this->assertSame('manual_review_and_reconfirm', $inspector['next_step']);

        try {
            $this->change($order, 'completed', [
                'occurredOn' => '2026-12-05',
                'evidence' => [$this->evidence()],
                'reason' => '历史无快照仍尝试完成',
            ]);
            $this->fail('A legacy completion without a snapshot must require manual review.');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.legacy_completion_manual_review'), $exception->getMessage());
        }
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertNull($order->fresh()->completed_at);
        $this->assertSame(0, $this->completionAuditCount($order->id) - $completionAuditBefore);
        $this->assertSame($auditBefore, DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $order->id)->count());
        $this->assertSame(0, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count());

        // The same legacy order once cancelled must also be blocked instead of treated as a first completion.
        $this->change($order, 'cancelled', ['reason' => '历史无快照单取消']);
        $cancelled = $order->fresh();
        $this->assertSame('cancelled', $cancelled->status);
        $this->assertNull($cancelled->completed_at);
        $auditAfterCancel = DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $order->id)->count();
        $voidedBefore = DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'voided')->count();

        $cancelledPanel = $this->panel($order->id, 'completed', '2026-12-05');
        $this->assertFalse($cancelledPanel['selected_target']['allowed']);
        $this->assertSame('legacy_completion_manual_review', $cancelledPanel['selected_target']['reason_code']);
        $this->assertSame('legacy_audit_no_snapshot', $cancelledPanel['selected_target']['history_kind']);
        // A non-trashed cancelled order is not an automatic recovery state, so
        // the inspector reports it as blocked while still exposing the legacy facts.
        $this->assertSame('C_BLOCKED', $cancelledPanel['selected_target']['legacy_inspector']['classification']);
        $this->assertSame('resolve_blockers', $cancelledPanel['selected_target']['legacy_inspector']['next_step']);
        $this->assertSame('2026-12-05', $cancelledPanel['selected_target']['legacy_inspector']['candidate']['occurred_on']);
        $this->assertNotEmpty($cancelledPanel['selected_target']['legacy_inspector']['candidate']['completed_at']);

        try {
            $this->change($order, 'completed', [
                'occurredOn' => '2026-12-05',
                'evidence' => [$this->evidence()],
                'reason' => '历史无快照已取消仍尝试完成',
            ]);
            $this->fail('A cancelled legacy completion without a snapshot must require manual review.');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.legacy_completion_manual_review'), $exception->getMessage());
        }
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertNull($order->fresh()->completed_at);
        $this->assertSame($auditAfterCancel, DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $order->id)->count());
        $this->assertSame($voidedBefore, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'voided')->count());
        $this->assertSame(0, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count());
    }

    // ------------------------------------------------------------------
    // 5. Rollback recoverability
    // ------------------------------------------------------------------

    public function test_rollback_and_void_require_associable_appointment_and_restore_snapshot_after_linking(): void
    {
        $this->saveDirectRate();
        [$customer, $appointment] = $this->directArrivedCustomer('缺预约回退客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);
        $this->change($order, 'completed', [
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reason' => '首次完成用于缺预约回退测试',
        ]);

        // Simulate a legacy order whose visit link is missing while the arrived record still exists.
        DB::table('orders')->where('id', $order->id)->update(['appointment_id' => null]);
        $order->refresh();

        $pendingPanel = $this->panel($order->id, 'pending');
        $this->assertTrue($pendingPanel['selected_target']['allowed']);
        $this->assertTrue($pendingPanel['selected_target']['requires_appointment']);
        $this->assertContains('appointment_missing', array_column($pendingPanel['selected_target']['blockers'], 'code'));
        $this->assertCount(1, $pendingPanel['appointment_candidates']);
        $this->assertSame($appointment->id, $pendingPanel['appointment_candidates'][0]['id']);
        $this->assertFalse($pendingPanel['appointment_candidates'][0]['is_current']);

        $voidPanel = $this->panel($order->id, 'cancelled');
        $this->assertTrue($voidPanel['selected_target']['allowed']);
        $this->assertTrue($voidPanel['selected_target']['requires_appointment']);
        $this->assertContains('appointment_missing', array_column($voidPanel['selected_target']['blockers'], 'code'));
        $this->assertCount(1, $voidPanel['appointment_candidates']);
        $this->assertSame($appointment->id, $voidPanel['appointment_candidates'][0]['id']);
        $directCandidates = $this->workspace()->statusAppointmentCandidates($order->id, '2026-12-05');
        $this->assertCount(1, $directCandidates);
        $this->assertSame($appointment->id, $directCandidates[0]['id']);

        // Without an explicit association both rollback and void are rejected before writing.
        $before = $this->stateOf($order->id);
        try {
            $this->change($order, 'pending', ['reason' => '未关联预约直接回退']);
            $this->fail('Rollback without an effective appointment must be rejected.');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.appointment_missing'), $exception->getMessage());
        }
        $this->assertSame($before, $this->stateOf($order->id));

        try {
            $this->change($order, 'cancelled', ['reason' => '未关联预约直接作废']);
            $this->fail('Void without an effective appointment must be rejected.');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.appointment_missing'), $exception->getMessage());
        }
        $this->assertSame($before, $this->stateOf($order->id));

        // Associating the candidate lets rollback succeed and the snapshot remains restorable.
        $this->change($order, 'pending', [
            'appointmentId' => $appointment->id,
            'reason' => '关联原到院记录后回退',
        ]);
        $rolledBack = $order->fresh();
        $this->assertSame('pending', $rolledBack->status);
        $this->assertSame($appointment->id, $rolledBack->appointment_id);
        $rollbackSnapshot = DB::table('order_lifecycle_snapshots')
            ->where('order_id', $order->id)
            ->where('action', 'rollback_completed')
            ->sole();
        $payload = json_decode((string) $rollbackSnapshot->snapshot, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($appointment->id, $payload['order']['appointment_id'] ?? null);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'appointment_associated',
        ]);
        $this->assertSame(0, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count());

        $this->change($order, 'completed', [
            'occurredOn' => '2026-12-05',
            'reason' => '关联后恢复完成快照',
        ]);
        $restored = $order->fresh();
        $this->assertSame('completed', $restored->status);
        $this->assertSame($appointment->id, $restored->appointment_id);
        $this->assertSame('2026-12-05', $restored->occurred_on?->toDateString());
        $this->assertSame('2026-12-10 10:00:00', $restored->completed_at?->format('Y-m-d H:i:s'));
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $order->id,
            'action' => 'reconfirmed',
            'restored_from_snapshot_id' => $rollbackSnapshot->id,
        ]);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'reconfirmed',
        ]);
        $this->assertDatabaseHas('direct_order_commissions', [
            'order_id' => $order->id,
            'status' => 'active',
            'rate_bps' => 300,
            'commission_amount_krw' => 3000,
        ]);
        $this->assertSame(1, DB::table('orders')->count());
        $this->assertSame(1, DB::table('appointments')->count());
    }

    public function test_rollback_rejects_missing_commission_registration_time_and_items_mismatch(): void
    {
        $this->saveDirectRate();

        // Missing active direct commission snapshot.
        $missingCommission = $this->completedDirectOrder('缺提成快照客户');
        DB::table('direct_order_commissions')->where('order_id', $missingCommission->id)->delete();
        $missingCommissionPanel = $this->panel($missingCommission->id, 'pending');
        $this->assertFalse($missingCommissionPanel['locked']);
        $this->assertFalse($missingCommissionPanel['targets']['pending']['allowed']);
        $this->assertSame('commission_snapshot_invalid', $missingCommissionPanel['targets']['pending']['reason_code']);
        $this->assertContains('commission_snapshot_invalid', array_column($missingCommissionPanel['targets']['pending']['blockers'], 'code'));
        $beforeMissingCommission = $this->stateOf($missingCommission->id);
        try {
            $this->change($missingCommission, 'pending', ['reason' => '缺提成快照回退']);
            $this->fail('Rollback without a consistent direct commission must be rejected.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.errors.commission_snapshot_invalid'), $exception->getMessage());
        }
        $this->assertSame($beforeMissingCommission, $this->stateOf($missingCommission->id));

        // Missing first registration time (completed_at).
        $missingCompletedAt = $this->completedDirectOrder('缺首次登记时间客户');
        DB::table('orders')->where('id', $missingCompletedAt->id)->update(['completed_at' => null]);
        $missingCompletedAtPanel = $this->panel($missingCompletedAt->id, 'pending');
        $this->assertFalse($missingCompletedAtPanel['targets']['pending']['allowed']);
        $this->assertSame('first_registration_time_missing', $missingCompletedAtPanel['targets']['pending']['reason_code']);
        $this->assertContains('first_registration_time_missing', array_column($missingCompletedAtPanel['targets']['pending']['blockers'], 'code'));
        $beforeMissingTime = $this->stateOf($missingCompletedAt->id);
        try {
            $this->change($missingCompletedAt, 'pending', ['reason' => '缺首次登记时间回退']);
            $this->fail('Rollback without first registration time must be rejected.');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.first_registration_time_missing'), $exception->getMessage());
        }
        $this->assertSame($beforeMissingTime, $this->stateOf($missingCompletedAt->id));

        // Order items total does not equal the order amount.
        $itemsMismatch = $this->completedDirectOrder('明细金额不一致客户');
        DB::table('order_items')->where('order_id', $itemsMismatch->id)->update(['amount_krw' => 90000]);
        $itemsMismatchPanel = $this->panel($itemsMismatch->id, 'pending');
        $this->assertFalse($itemsMismatchPanel['targets']['pending']['allowed']);
        $this->assertSame('order_items_amount_mismatch', $itemsMismatchPanel['targets']['pending']['reason_code']);
        $this->assertContains('order_items_amount_mismatch', array_column($itemsMismatchPanel['targets']['pending']['blockers'], 'code'));
        $beforeItemsMismatch = $this->stateOf($itemsMismatch->id);
        try {
            $this->change($itemsMismatch, 'pending', ['reason' => '明细金额不一致回退']);
            $this->fail('Rollback with mismatched item total must be rejected.');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.order_items_amount_mismatch'), $exception->getMessage());
        }
        $this->assertSame($beforeItemsMismatch, $this->stateOf($itemsMismatch->id));
    }

    // ------------------------------------------------------------------
    // 6. Legacy orders without an appointment
    // ------------------------------------------------------------------

    public function test_no_appointment_history_ignores_customer_arrived_at_and_backfills_real_arrival(): void
    {
        $this->saveDirectRate();
        [$customer, $initialAppointment] = $this->directArrivedCustomer('无预约历史客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, null, ['occurred_on' => null]);
        DB::table('appointments')->where('customer_id', $customer->id)->delete();
        $arrivedAtBefore = $customer->fresh()->arrived_at?->toDateTimeString();
        $this->assertNotNull($arrivedAtBefore);
        $this->assertSame(0, DB::table('appointments')->where('customer_id', $customer->id)->count());

        // The customer profile's arrived_at alone must never become a candidate or completion date.
        $panel = $this->panel($order->id, 'completed', '2026-12-05');
        $this->assertTrue($panel['selected_target']['allowed']);
        $this->assertTrue($panel['selected_target']['requires_appointment']);
        $this->assertTrue($panel['selected_target']['requires_evidence']);
        $this->assertTrue($panel['selected_target']['requires_occurred_on']);
        $this->assertSame([], $panel['appointment_candidates']);
        $this->assertNull($panel['current_appointment']);
        $this->assertNull($panel['selected_target']['summary']['occurred_on_expected'] ?? null);
        $this->assertSame([], $this->workspace()->statusAppointmentCandidates($order->id, '2026-12-05'));

        $returnedId = $this->change($order, 'completed', [
            'occurredOn' => '2026-12-05',
            'appointmentArrivedAt' => CarbonImmutable::parse('2026-12-05 10:00:00', 'Asia/Shanghai'),
            'evidence' => [$this->evidence()],
            'reason' => '补录真实到院时间后首次完成',
        ]);
        $this->assertSame($order->id, $returnedId);

        $completed = $order->fresh();
        $this->assertSame('completed', $completed->status);
        $this->assertNotNull($completed->appointment_id);
        $this->assertSame('2026-12-05', $completed->occurred_on?->toDateString());
        $this->assertSame('2026-12-10 10:00:00', $completed->completed_at?->format('Y-m-d H:i:s'));
        $newAppointments = Appointment::query()->where('customer_id', $customer->id)->get();
        $this->assertCount(1, $newAppointments);
        $created = $newAppointments->first();
        $this->assertSame($completed->appointment_id, $created->id);
        $this->assertSame('2026-12-05', $created->arrived_at?->setTimezone('Asia/Shanghai')->toDateString());
        $this->assertContains($created->status, ['arrived', 'completed']);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'completed_existing',
        ]);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'appointment_backfilled',
        ]);
        $this->assertDatabaseHas('order_evidence_files', ['order_id' => $order->id]);
        $this->assertSame($arrivedAtBefore, $customer->fresh()->arrived_at?->toDateTimeString());
        $this->assertSame('treatment_completed', $customer->fresh()->currentStatus?->key);
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count());
    }

    public function test_multiple_same_day_arrivals_are_listed_never_auto_selected_and_selection_completes(): void
    {
        $this->saveDirectRate();
        [$customer, $firstAppointment] = $this->directArrivedCustomer('多到院候选客户', '2026-12-05');
        [, $secondAppointment] = $this->addArrivedAppointment($customer, '2026-12-05', $this->admin, '09:00:00');
        $order = $this->pendingDirectOrder($customer, null, ['occurred_on' => null]);
        $this->assertSame(2, DB::table('appointments')->where('customer_id', $customer->id)->count());

        $panel = $this->panel($order->id, 'completed', '2026-12-05');
        $this->assertTrue($panel['selected_target']['allowed']);
        $this->assertTrue($panel['selected_target']['requires_appointment']);
        $this->assertNull($panel['current_appointment']);
        $this->assertNull($panel['selected_target']['summary']['appointment'] ?? null);
        $this->assertCount(2, $panel['appointment_candidates']);
        $candidateIds = array_map(static fn (array $candidate): int => (int) $candidate['id'], $panel['appointment_candidates']);
        $this->assertContains($firstAppointment->id, $candidateIds);
        $this->assertContains($secondAppointment->id, $candidateIds);
        $this->assertCount(2, $this->workspace()->statusAppointmentCandidates($order->id, '2026-12-05'));

        // Without an explicit appointment id the server never guesses between candidates.
        $before = $this->stateOf($order->id);
        try {
            $this->change($order, 'completed', [
                'occurredOn' => '2026-12-05',
                'evidence' => [$this->evidence()],
                'reason' => '未选择到院候选直接完成',
            ]);
            $this->fail('Multiple same-day candidates must require explicit selection.');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.appointment_missing'), $exception->getMessage());
        }
        $this->assertSame($before, $this->stateOf($order->id));
        $this->assertSame(2, DB::table('appointments')->where('customer_id', $customer->id)->count());

        // Selecting one candidate links and completes that visit without creating another appointment.
        $this->change($order, 'completed', [
            'occurredOn' => '2026-12-05',
            'appointmentId' => $secondAppointment->id,
            'evidence' => [$this->evidence()],
            'reason' => '人工选择 09:00 到院记录',
        ]);
        $completed = $order->fresh();
        $this->assertSame('completed', $completed->status);
        $this->assertSame($secondAppointment->id, $completed->appointment_id);
        $this->assertSame('2026-12-05', $completed->occurred_on?->toDateString());
        $this->assertCount(2, Appointment::query()->where('customer_id', $customer->id)->get());
        $this->assertSame('completed', $secondAppointment->fresh()->status);
        $this->assertSame('arrived', $firstAppointment->fresh()->status);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'appointment_associated',
        ]);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'completed_existing',
        ]);
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count());
    }

    public function test_future_arrival_time_and_mismatched_business_date_are_rejected(): void
    {
        $this->saveDirectRate();

        // No arrival record: future arrival time and date mismatch are rejected before creating anything.
        [$customer, $initialAppointment] = $this->directArrivedCustomer('未来到院客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, null, ['occurred_on' => null]);
        DB::table('appointments')->where('customer_id', $customer->id)->delete();
        $before = $this->stateOf($order->id);

        try {
            $this->change($order, 'completed', [
                'occurredOn' => '2026-12-11',
                'appointmentArrivedAt' => CarbonImmutable::parse('2026-12-11 10:00:00', 'Asia/Shanghai'),
                'evidence' => [$this->evidence()],
                'reason' => '未来到院时间不应被接受',
            ]);
            $this->fail('A future arrival time must be rejected.');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.legacy_arrival_invalid'), $exception->getMessage());
        }
        $this->assertSame($before, $this->stateOf($order->id));

        try {
            $this->change($order, 'completed', [
                'occurredOn' => '2026-12-06',
                'appointmentArrivedAt' => CarbonImmutable::parse('2026-12-05 10:00:00', 'Asia/Shanghai'),
                'evidence' => [$this->evidence()],
                'reason' => '到院日期与消费日期不一致',
            ]);
            $this->fail('A business date that differs from the supplied arrival date must be rejected.');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.occurred_on_arrival_mismatch'), $exception->getMessage());
        }
        $this->assertSame($before, $this->stateOf($order->id));
        $this->assertSame(0, DB::table('appointments')->where('customer_id', $customer->id)->count());

        // An existing valid arrival still rejects a future business date.
        [$futureCustomer, $futureAppointment] = $this->directArrivedCustomer('未来消费日期客户', '2026-12-05');
        $futureOrder = $this->pendingDirectOrder($futureCustomer, $futureAppointment);
        $futureBefore = $this->stateOf($futureOrder->id);
        try {
            $this->change($futureOrder, 'completed', [
                'occurredOn' => '2026-12-11',
                'evidence' => [$this->evidence()],
                'reason' => '未来消费日期应被拒绝',
            ]);
            $this->fail('A future business date must be rejected.');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.business_date_in_future'), $exception->getMessage());
        }
        $this->assertSame($futureBefore, $this->stateOf($futureOrder->id));
    }

    // ------------------------------------------------------------------
    // 7. One-step cancelled -> completed atomicity
    // ------------------------------------------------------------------

    public function test_cancelled_completion_failure_is_atomic_and_retry_succeeds(): void
    {
        $this->saveDirectRate();
        [$customer, $appointment] = $this->directArrivedCustomer('一步失败原子性客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);
        $this->change($order, 'completed', [
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reason' => '首次完成用于一步失败测试',
        ]);
        $firstCompletedAt = $order->fresh()->completed_at?->format('Y-m-d H:i:s');
        $this->change($order, 'cancelled', ['reason' => '作废后尝试一步恢复']);

        // Editing after void forces the reconfirm path where occurredOn is validated.
        DB::table('orders')->where('id', $order->id)->update(['notes' => '作废后更正备注']);
        $voidSnapshot = DB::table('order_lifecycle_snapshots')
            ->where('order_id', $order->id)
            ->where('action', 'void_completed')
            ->sole();

        [$otherCustomer, $otherAppointment] = $this->directArrivedCustomer('错误预约客户', '2026-12-05');
        $auditBefore = DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $order->id)->count();
        $completionAuditBefore = $this->completionAuditCount($order->id);
        $before = $this->stateOf($order->id);

        // Wrong appointment (belongs to another customer) fails and rolls back.
        try {
            $this->change($order, 'completed', [
                'occurredOn' => '2026-12-05',
                'appointmentId' => $otherAppointment->id,
                'reason' => '错误预约应回滚',
            ]);
            $this->fail('A mismatched appointment must fail the cancelled -> completed transition.');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.appointment_not_found'), $exception->getMessage());
        }
        $this->assertSame($before, $this->stateOf($order->id));
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame($appointment->id, $order->fresh()->appointment_id);
        $this->assertSame(0, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count());
        $this->assertSame($auditBefore, DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $order->id)->count());
        $this->assertSame($completionAuditBefore, $this->completionAuditCount($order->id));
        $this->assertSame($voidSnapshot->id, (int) DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->where('action', 'void_completed')->value('id'));
        $this->assertSame(0, DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->where('restored_from_snapshot_id', $voidSnapshot->id)->count());

        // Wrong occurredOn (future date) also fails without consuming the snapshot.
        try {
            $this->change($order, 'completed', [
                'occurredOn' => '2026-12-11',
                'appointmentId' => $appointment->id,
                'reason' => '错误消费日期应回滚',
            ]);
            $this->fail('A future occurredOn must fail the cancelled -> completed transition.');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.business_date_in_future'), $exception->getMessage());
        }
        $this->assertSame($before, $this->stateOf($order->id));
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame(0, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count());
        $this->assertSame($auditBefore, DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $order->id)->count());
        $this->assertSame(0, DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->where('restored_from_snapshot_id', $voidSnapshot->id)->count());

        // The correct retry succeeds and only then consumes the snapshot.
        $retryId = $this->change($order, 'completed', [
            'occurredOn' => '2026-12-05',
            'appointmentId' => $appointment->id,
            'reason' => '正确重试一步恢复完成',
        ]);
        $this->assertSame($order->id, $retryId);
        $restored = $order->fresh();
        $this->assertSame('completed', $restored->status);
        $this->assertSame('2026-12-05', $restored->occurred_on?->toDateString());
        $this->assertSame($firstCompletedAt, $restored->completed_at?->format('Y-m-d H:i:s'));
        $this->assertSame($appointment->id, $restored->appointment_id);
        $this->assertSame('作废后更正备注', $restored->notes);
        $this->assertSame(1, DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->where('restored_from_snapshot_id', $voidSnapshot->id)->count());
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'reconfirmed',
        ]);
        $this->assertDatabaseHas('direct_order_commissions', [
            'order_id' => $order->id,
            'status' => 'active',
            'rate_bps' => 300,
            'commission_amount_krw' => 3000,
        ]);
        $this->assertSame(1, DB::table('orders')->count());
        $this->assertSame(1, DB::table('appointments')->where('customer_id', $customer->id)->count());
    }

    // ------------------------------------------------------------------
    // 8. Idempotency and optimistic locking
    // ------------------------------------------------------------------

    public function test_replaying_same_request_returns_same_result_without_duplicate_writes(): void
    {
        $this->saveDirectRate();
        [$customer, $appointment] = $this->directArrivedCustomer('幂等重放客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);
        $firstVersion = $this->version($order->id);
        $firstRequest = (string) Str::uuid();
        $firstPayload = [
            'expectedVersion' => $firstVersion,
            'requestId' => $firstRequest,
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reason' => '首次完成幂等请求',
            'reasonCode' => 'misentry',
        ];

        $firstId = $this->change($order, 'completed', $firstPayload);
        $this->assertSame($order->id, $firstId);
        $afterFirst = $this->stateOf($order->id);
        $this->assertSame('completed', $afterFirst['status']);
        $this->assertSame(1, $afterFirst['snapshots']);
        $this->assertSame(1, $afterFirst['audits']);
        $this->assertSame(1, $afterFirst['active_direct_commissions']);
        $this->assertSame(2, $afterFirst['reminders']);
        $this->assertSame(1, $afterFirst['evidence']);

        // Replay the exact same completion request: same id, no duplicate writes.
        $replayId = $this->change($order, 'completed', $firstPayload);
        $this->assertSame($order->id, $replayId);
        $this->assertSame($afterFirst, $this->stateOf($order->id));

        // Rollback with a request id and replay it.
        $rollbackRequest = (string) Str::uuid();
        $rollbackVersion = $this->version($order->id);
        $rollbackPayload = [
            'expectedVersion' => $rollbackVersion,
            'requestId' => $rollbackRequest,
            'reason' => '回退幂等请求',
            'reasonCode' => 'misentry',
        ];
        $this->change($order, 'pending', $rollbackPayload);
        $afterRollback = $this->stateOf($order->id);
        $this->assertSame('pending', $afterRollback['status']);
        $this->assertSame(0, $afterRollback['active_direct_commissions']);
        $this->assertSame(1, $afterRollback['voided_direct_commissions']);

        $this->change($order, 'pending', $rollbackPayload);
        $this->assertSame($afterRollback, $this->stateOf($order->id));

        // Restore with a request id and replay it.
        $restoreRequest = (string) Str::uuid();
        $restoreVersion = $this->version($order->id);
        $restorePayload = [
            'expectedVersion' => $restoreVersion,
            'requestId' => $restoreRequest,
            'occurredOn' => '2026-12-05',
            'reason' => '恢复幂等请求',
            'reasonCode' => 'misentry',
        ];
        $this->change($order, 'completed', $restorePayload);
        $afterRestore = $this->stateOf($order->id);
        $this->assertSame('completed', $afterRestore['status']);
        $this->assertSame(1, $afterRestore['active_direct_commissions']);
        $this->assertSame(2, $afterRestore['reminders']);

        $this->change($order, 'completed', $restorePayload);
        $this->assertSame($afterRestore, $this->stateOf($order->id));
        $this->assertSame(1, DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $order->id)->where('event', 'reconfirmed')->count());
        $this->assertSame(1, DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->where('action', 'reconfirmed')->count());
    }

    public function test_same_request_with_different_appointment_or_date_payload_throws_idempotency_conflict(): void
    {
        $this->saveDirectRate();
        [$customer, $appointment] = $this->directArrivedCustomer('幂等冲突客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);
        $version = $this->version($order->id);
        $requestId = (string) Str::uuid();
        $payload = [
            'expectedVersion' => $version,
            'requestId' => $requestId,
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reason' => '幂等冲突基准请求',
            'reasonCode' => 'misentry',
        ];
        $this->change($order, 'completed', $payload);
        $afterCompletion = $this->stateOf($order->id);

        // Same request id with a different occurredOn.
        try {
            $this->change($order, 'completed', [
                ...$payload,
                'occurredOn' => '2026-12-06',
            ]);
            $this->fail('Reusing a request id with a different business date must be an idempotency conflict.');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.idempotency_conflict'), $exception->getMessage());
        }
        $this->assertSame($afterCompletion, $this->stateOf($order->id));

        // Same request id with a different appointment payload.
        try {
            $this->change($order, 'completed', [
                ...$payload,
                'appointmentId' => $appointment->id,
            ]);
            $this->fail('Reusing a request id with a different appointment payload must be an idempotency conflict.');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.idempotency_conflict'), $exception->getMessage());
        }
        $this->assertSame($afterCompletion, $this->stateOf($order->id));

        // Reusing the same request id for another action is also a conflict.
        try {
            $this->change($order, 'cancelled', [
                'expectedVersion' => $version,
                'requestId' => $requestId,
                'reason' => '幂等冲突基准请求',
                'reasonCode' => 'misentry',
            ]);
            $this->fail('Reusing a request id for another action must be an idempotency conflict.');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.idempotency_conflict'), $exception->getMessage());
        }
        $this->assertSame($afterCompletion, $this->stateOf($order->id));
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count());
    }

    public function test_stale_expected_version_is_rejected_without_partial_writes(): void
    {
        $this->saveDirectRate();
        $completed = $this->completedDirectOrder('过期版本回退客户');
        $staleVersion = '2026-01-01 00:00:00';
        $beforeRollback = $this->stateOf($completed->id);

        try {
            $this->change($completed, 'pending', [
                'expectedVersion' => $staleVersion,
                'reason' => '旧版本回退尝试',
            ]);
            $this->fail('A stale expected version must reject rollback.');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.stale_version'), $exception->getMessage());
        }
        $this->assertSame($beforeRollback, $this->stateOf($completed->id));
        $this->assertDatabaseMissing('order_lifecycle_snapshots', [
            'order_id' => $completed->id,
            'action' => 'rollback_completed',
        ]);
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $completed->id)->where('status', 'active')->count());
        $this->assertSame(2, Reminder::query()->where('order_id', $completed->id)->where('status', 'pending')->count());

        [$customer, $appointment] = $this->directArrivedCustomer('过期版本取消客户', '2026-12-05');
        $pending = $this->pendingDirectOrder($customer, $appointment);
        $beforeCancel = $this->stateOf($pending->id);
        try {
            $this->change($pending, 'cancelled', [
                'expectedVersion' => $staleVersion,
                'reason' => '旧版本取消尝试',
            ]);
            $this->fail('A stale expected version must reject cancellation.');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.stale_version'), $exception->getMessage());
        }
        $this->assertSame($beforeCancel, $this->stateOf($pending->id));
    }

    // ------------------------------------------------------------------
    // 9. Staged feature switches
    // ------------------------------------------------------------------

    public function test_recovery_flag_disables_completion_and_rollback_but_cancel_reopen_still_work(): void
    {
        $this->saveDirectRate();
        $completed = $this->completedDirectOrder('开关回退客户');
        [$customer, $appointment] = $this->directArrivedCustomer('开关取消客户', '2026-12-05');
        $pending = $this->pendingDirectOrder($customer, $appointment);
        config([
            'order_lifecycle.recovery_enabled' => false,
            'order_lifecycle.combined_actions_enabled' => true,
        ]);

        // pending -> completed is rejected with feature_disabled.
        $pendingPanel = $this->panel($pending->id, 'completed', '2026-12-05');
        $this->assertFalse($pendingPanel['selected_target']['allowed']);
        $this->assertSame('feature_disabled', $pendingPanel['selected_target']['reason_code']);
        $this->assertSame('order_lifecycle.errors.lifecycle_recovery_disabled', $pendingPanel['selected_target']['blockers'][0]['message_key'] ?? null);
        $this->assertSame([], $pendingPanel['selected_target']['requires_permissions']);
        $beforePending = $this->stateOf($pending->id);
        try {
            $this->change($pending, 'completed', [
                'occurredOn' => '2026-12-05',
                'evidence' => [$this->evidence()],
                'reason' => '恢复开关关闭时完成应被拒绝',
            ]);
            $this->fail('Pending completion must be disabled when recovery_enabled is false.');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.lifecycle_recovery_disabled'), $exception->getMessage());
        }
        $this->assertSame($beforePending, $this->stateOf($pending->id));

        // completed -> pending is rejected with feature_disabled.
        $completedPanel = $this->panel($completed->id, 'pending');
        $this->assertFalse($completedPanel['selected_target']['allowed']);
        $this->assertSame('feature_disabled', $completedPanel['selected_target']['reason_code']);
        $this->assertSame('order_lifecycle.errors.lifecycle_recovery_disabled', $completedPanel['selected_target']['blockers'][0]['message_key'] ?? null);
        $beforeCompleted = $this->stateOf($completed->id);
        try {
            $this->change($completed, 'pending', ['reason' => '恢复开关关闭时回退应被拒绝']);
            $this->fail('Rollback must be disabled when recovery_enabled is false.');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.lifecycle_recovery_disabled'), $exception->getMessage());
        }
        $this->assertSame($beforeCompleted, $this->stateOf($completed->id));

        // void_completed needs both switches: combined is on, recovery is off.
        try {
            $this->change($completed, 'cancelled', ['reason' => '恢复开关关闭时作废应被拒绝']);
            $this->fail('Void must be disabled when recovery_enabled is false.');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.lifecycle_recovery_disabled'), $exception->getMessage());
        }
        $this->assertSame($beforeCompleted, $this->stateOf($completed->id));

        // cancel/reopen do not depend on the recovery switch.
        $cancelId = $this->change($pending, 'cancelled', ['reason' => '恢复开关关闭仍可取消']);
        $this->assertSame($pending->id, $cancelId);
        $this->assertSame('cancelled', $pending->fresh()->status);
        $reopenId = $this->change($pending, 'pending', ['reason' => '恢复开关关闭仍可重开']);
        $this->assertSame($pending->id, $reopenId);
        $this->assertSame('pending', $pending->fresh()->status);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $pending->id,
            'event' => 'cancelled',
        ]);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $pending->id,
            'event' => 'reopened',
        ]);
        $this->assertSame($appointment->id, $pending->fresh()->appointment_id);
    }

    public function test_combined_actions_flag_disables_void_but_cancel_reopen_still_work(): void
    {
        $this->saveDirectRate();
        $completed = $this->completedDirectOrder('组合开关作废客户');
        [$customer, $appointment] = $this->directArrivedCustomer('组合开关取消客户', '2026-12-05');
        $pending = $this->pendingDirectOrder($customer, $appointment);
        config([
            'order_lifecycle.recovery_enabled' => true,
            'order_lifecycle.combined_actions_enabled' => false,
        ]);

        $voidPanel = $this->panel($completed->id, 'cancelled');
        $this->assertFalse($voidPanel['selected_target']['allowed']);
        $this->assertSame('feature_disabled', $voidPanel['selected_target']['reason_code']);
        $this->assertSame('order_lifecycle.errors.lifecycle_combined_actions_disabled', $voidPanel['selected_target']['blockers'][0]['message_key'] ?? null);
        $this->assertSame([], $voidPanel['selected_target']['requires_permissions']);
        $beforeCompleted = $this->stateOf($completed->id);

        try {
            $this->change($completed, 'cancelled', ['reason' => '组合开关关闭时作废应被拒绝']);
            $this->fail('Void must be disabled when combined_actions_enabled is false.');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.lifecycle_combined_actions_disabled'), $exception->getMessage());
        }
        $this->assertSame($beforeCompleted, $this->stateOf($completed->id));

        // Rollback is governed by the recovery switch only and remains available.
        $rollbackPanel = $this->panel($completed->id, 'pending');
        $this->assertTrue($rollbackPanel['selected_target']['allowed']);
        $this->assertSame('rollback_completed', $rollbackPanel['selected_target']['action']);

        // cancel/reopen remain available.
        $this->change($pending, 'cancelled', ['reason' => '组合开关关闭仍可取消']);
        $this->assertSame('cancelled', $pending->fresh()->status);
        $this->change($pending, 'pending', ['reason' => '组合开关关闭仍可重开']);
        $this->assertSame('pending', $pending->fresh()->status);
        $this->assertSame($appointment->id, $pending->fresh()->appointment_id);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $pending->id,
            'event' => 'cancelled',
        ]);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $pending->id,
            'event' => 'reopened',
        ]);
    }

    // ------------------------------------------------------------------
    // Helpers: transitions and state assertions
    // ------------------------------------------------------------------

    private function workspace(): OrderManagementWorkspace
    {
        return app(OrderManagementWorkspace::class);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function change(Order $order, string $target, array $options = []): int
    {
        return $this->workspace()->changeStatus(new OrderStatusChangeData(
            orderId: (int) $order->id,
            targetStatus: $target,
            expectedVersion: $options['expectedVersion'] ?? $this->version((int) $order->id),
            requestId: $options['requestId'] ?? (string) Str::uuid(),
            reasonCode: array_key_exists('reasonCode', $options) ? $options['reasonCode'] : 'misentry',
            reason: (string) ($options['reason'] ?? '状态更正测试'),
            actorId: (int) ($options['actorId'] ?? $this->admin->id),
            ipAddress: null,
            occurredOn: $options['occurredOn'] ?? null,
            evidence: $options['evidence'] ?? [],
            appointmentId: array_key_exists('appointmentId', $options) ? $options['appointmentId'] : null,
            appointmentArrivedAt: $options['appointmentArrivedAt'] ?? null,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function panel(int $orderId, ?string $target = null, ?string $occurredOn = null): array
    {
        return $this->workspace()->statusTransitionPanel($orderId, $target, $occurredOn);
    }

    private function version(int $orderId): string
    {
        return Order::withTrashed()->findOrFail($orderId)->updated_at?->format('Y-m-d H:i:s') ?? '';
    }

    /**
     * Snapshot of every observable side effect used to prove a rejected/replayed
     * transition wrote nothing.
     *
     * @return array<string, mixed>
     */
    private function stateOf(int $orderId): array
    {
        $order = Order::withTrashed()->findOrFail($orderId);

        return [
            'status' => (string) $order->status,
            'record_status' => (string) $order->record_status,
            'updated_at' => $order->updated_at?->format('Y-m-d H:i:s'),
            'occurred_on' => $order->occurred_on?->format('Y-m-d'),
            'completed_on' => $order->completed_on?->format('Y-m-d'),
            'completed_at' => $order->completed_at?->format('Y-m-d H:i:s'),
            'cancelled_at' => $order->cancelled_at?->format('Y-m-d H:i:s'),
            'appointment_id' => $order->appointment_id === null ? null : (int) $order->appointment_id,
            'snapshots' => DB::table('order_lifecycle_snapshots')->where('order_id', $orderId)->count(),
            'audits' => DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $orderId)->count(),
            'active_direct_commissions' => DB::table('direct_order_commissions')->where('order_id', $orderId)->where('status', 'active')->count(),
            'voided_direct_commissions' => DB::table('direct_order_commissions')->where('order_id', $orderId)->where('status', 'voided')->count(),
            'order_commissions' => DB::table('order_commissions')->where('order_id', $orderId)->count(),
            'reminders' => DB::table('reminders')->where('order_id', $orderId)->count(),
            'evidence' => DB::table('order_evidence_files')->where('order_id', $orderId)->count(),
            'orders' => DB::table('orders')->count(),
            'appointments' => DB::table('appointments')->count(),
        ];
    }

    private function completionAuditCount(int $orderId): int
    {
        return DB::table('activity_log')
            ->where('log_name', 'order')
            ->where('subject_id', $orderId)
            ->whereIn('event', ['completed_existing', 'reconfirmed', 'restored_completion'])
            ->count();
    }

    // ------------------------------------------------------------------
    // Helpers: permissions
    // ------------------------------------------------------------------

    private function employee(string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        DB::table('user_business_roles')->where('user_id', $user->id)->delete();

        return $user->fresh();
    }

    /**
     * @param  array<string, list<string>>  $permissions
     */
    private function asEmployeeWithRole(User $employee, array $permissions): void
    {
        $this->actingAs($this->admin);
        $gateway = app(PermissionManagementGateway::class);
        $key = 'status_role_'.(++$this->roleSequence);
        $roleId = $gateway->saveRole(
            null,
            $key,
            '状态转换测试角色',
            '',
            $permissions,
            '状态转换权限测试',
            $this->admin->id,
        );
        $gateway->assignRoles(
            $employee->id,
            [$roleId],
            '状态转换权限测试',
            $this->admin->id,
            (int) $employee->fresh()->permission_version,
        );
        $this->actingAs($employee->fresh());
    }

    /**
     * @param  list<string>  $actions
     * @return array<string, list<string>>
     */
    private function directRolePermissions(array $actions, bool $withEvidenceUpload = true): array
    {
        $permissions = [
            'direct.customers.view' => ['own'],
            'direct.orders.view' => ['own'],
        ];
        foreach ($actions as $action) {
            $permissions['direct.orders.'.$action] = ['own'];
        }
        if ($withEvidenceUpload) {
            $permissions['direct.order_evidence.upload'] = ['own'];
        }

        return $permissions;
    }

    /**
     * @param  list<string>  $actions
     * @return array<string, list<string>>
     */
    private function offlineRolePermissions(array $actions, bool $withEvidenceUpload = true): array
    {
        $permissions = [
            'offline.customers.view' => ['own'],
            'offline.orders.view' => ['own'],
        ];
        foreach ($actions as $action) {
            $permissions['offline.orders.'.$action] = ['own'];
        }
        if ($withEvidenceUpload) {
            $permissions['offline.order_evidence.upload'] = ['own'];
        }

        return $permissions;
    }

    // ------------------------------------------------------------------
    // Helpers: fixtures
    // ------------------------------------------------------------------

    private function evidence(string $originalName = 'proof.png'): OrderEvidenceUploadData
    {
        return new OrderEvidenceUploadData(
            type: 'communication_screenshot',
            originalName: $originalName,
            mimeType: 'image/png',
            contents: 'proof-image-bytes',
        );
    }

    private function saveDirectRate(int $rateBps = 300, string $effectiveFrom = '2026-09-01'): void
    {
        app(DirectCommissionConfigurationGateway::class)->saveRate(
            rateBps: $rateBps,
            effectiveFrom: CarbonImmutable::parse($effectiveFrom),
            effectiveUntil: null,
            reason: '状态转换测试费率',
            actorId: $this->admin->id,
            ipAddress: null,
        );
    }

    /**
     * @return array{0: Customer, 1: Appointment}
     */
    private function directArrivedCustomer(string $name, string $arrivedOn = '2026-12-05', ?User $owner = null): array
    {
        $this->sequence++;
        $owner ??= $this->admin;
        $channelId = (int) DB::table('direct_customer_channels')->where('code', 'wechat')->value('id');
        if ($channelId === 0) {
            $channelId = (int) DB::table('direct_customer_channels')->value('id');
        }
        $arrivedStatus = CustomerStatus::query()->where('key', 'arrived')->firstOrFail();
        $customer = Customer::query()->create([
            'code' => 'STATUS-D-'.$this->sequence,
            'name' => $name,
            'source_type' => 'direct',
            'direct_channel_id' => $channelId,
            'owner_id' => $owner->id,
            'current_status_id' => $arrivedStatus->id,
            'arrived_at' => CarbonImmutable::parse($arrivedOn.' 10:00:00'),
        ]);
        $appointment = Appointment::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institution->id,
            'owner_id' => $owner->id,
            'status' => 'arrived',
            'arrived_at' => CarbonImmutable::parse($arrivedOn.' 10:00:00'),
            'scheduled_at' => CarbonImmutable::parse($arrivedOn.' 10:00:00'),
        ]);

        return [$customer, $appointment];
    }

    /**
     * @return array{0: Customer, 1: Appointment}
     */
    private function agentArrivedCustomer(string $name, string $arrivedOn, Agent $agent, ?User $owner = null): array
    {
        $this->sequence++;
        $owner ??= $this->admin;
        $arrivedStatus = CustomerStatus::query()->where('key', 'arrived')->firstOrFail();
        $customer = Customer::query()->create([
            'code' => 'STATUS-A-'.$this->sequence,
            'name' => $name,
            'source_type' => 'agent',
            'source_agent_id' => $agent->id,
            'owner_id' => $owner->id,
            'current_status_id' => $arrivedStatus->id,
            'arrived_at' => CarbonImmutable::parse($arrivedOn.' 10:00:00'),
        ]);
        $appointment = Appointment::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institution->id,
            'owner_id' => $owner->id,
            'status' => 'arrived',
            'arrived_at' => CarbonImmutable::parse($arrivedOn.' 10:00:00'),
            'scheduled_at' => CarbonImmutable::parse($arrivedOn.' 10:00:00'),
        ]);

        return [$customer, $appointment];
    }

    /**
     * @return array{0: Appointment, 1: Appointment}
     */
    private function addArrivedAppointment(Customer $customer, string $arrivedOn, ?User $owner = null, string $time = '09:00:00'): array
    {
        $existing = Appointment::query()->where('customer_id', $customer->id)->orderBy('id')->firstOrFail();
        $owner ??= $this->admin;
        $appointment = Appointment::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institution->id,
            'owner_id' => $owner->id,
            'status' => 'arrived',
            'arrived_at' => CarbonImmutable::parse($arrivedOn.' '.$time),
            'scheduled_at' => CarbonImmutable::parse($arrivedOn.' '.$time),
        ]);

        return [$existing, $appointment];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function pendingDirectOrder(Customer $customer, ?Appointment $appointment, array $overrides = []): Order
    {
        return Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institution->id,
            'appointment_id' => $appointment?->id,
            'agent_id' => null,
            'source_type' => 'direct',
            'project_name' => '皮肤管理',
            'amount_krw' => 100000,
            'status' => 'pending',
            'owner_id' => $customer->owner_id,
            ...$overrides,
        ]);
    }

    private function pendingAgentOrder(Customer $customer, ?Appointment $appointment, Agent $agent, ?User $owner = null): Order
    {
        $owner ??= $this->admin;

        return Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institution->id,
            'appointment_id' => $appointment?->id,
            'agent_id' => $agent->id,
            'source_type' => 'agent',
            'project_name' => '代理项目',
            'amount_krw' => 100000,
            'status' => 'pending',
            'owner_id' => $owner->id,
        ]);
    }

    private function completedDirectOrder(string $name, string $arrivedOn = '2026-12-05', string $occurredOn = '2026-12-05'): Order
    {
        [$customer, $appointment] = $this->directArrivedCustomer($name, $arrivedOn);
        $order = $this->pendingDirectOrder($customer, $appointment);
        $this->change($order, 'completed', [
            'occurredOn' => $occurredOn,
            'evidence' => [$this->evidence()],
            'reason' => '首次完成用于测试夹具',
        ]);

        return $order->fresh();
    }

    private function orderInStatus(string $status, string $name): Order
    {
        [$customer, $appointment] = $this->directArrivedCustomer($name, '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);

        if ($status === 'completed') {
            $this->change($order, 'completed', [
                'occurredOn' => '2026-12-05',
                'evidence' => [$this->evidence()],
                'reason' => '夹具：首次完成',
            ]);
        } elseif ($status === 'cancelled') {
            $this->change($order, 'cancelled', ['reason' => '夹具：取消订单']);
        }

        return $order->fresh();
    }

    private function agent(): Agent
    {
        if ($this->agent !== null) {
            return $this->agent;
        }
        $typeId = (int) AgentTypeCode::query()->where('code', 'JG')->value('id');
        $agent = Agent::query()->create([
            'agent_type_code_id' => $typeId,
            'code' => 'STATUS-AGENT',
            'name' => '状态转换测试代理商',
            'cooperation_started_on' => '2026-01-01',
            'cooperation_status' => 'active',
        ]);
        $system = PolicySystem::query()->firstOrCreate(['name' => '状态转换测试政策'], ['is_active' => true]);
        $grade = PolicyGrade::query()->firstOrCreate(
            ['policy_system_id' => $system->id, 'name' => '状态转换测试等级'],
            ['sort_order' => 1, 'is_active' => true],
        );
        AgentGradeAssignment::query()->firstOrCreate(
            ['agent_id' => $agent->id, 'effective_month' => '2026-01-01'],
            ['policy_grade_id' => $grade->id, 'reason' => '状态转换测试'],
        );
        CommissionRule::query()->firstOrCreate(
            ['policy_grade_id' => $grade->id, 'institution_id' => $this->institution->id, 'effective_month' => '2026-01-01'],
            ['rate_bps' => 1000, 'is_active' => true],
        );

        return $this->agent = $agent;
    }

    /**
     * @return array{0: Order, 1: int}
     */
    private function registerAgentCompleted(Agent $agent, string $name, string $occurredOn, int $amount): array
    {
        $this->sequence++;
        [$customer, $appointment] = $this->agentArrivedCustomer($name, $occurredOn, $agent);
        $orderId = app(CompletedOrderRegistrar::class)->register(new CompletedOrderRegistrationData(
            customerId: (int) $customer->id,
            institutionId: $this->institution->id,
            agentId: (int) $agent->id,
            items: [new CompletedOrderItemData('代理商项目', $amount)],
            occurredOn: CarbonImmutable::parse($occurredOn),
            actorId: $this->admin->id,
            ipAddress: null,
            ownerId: $this->admin->id,
            source: 'status_transition_test',
            evidence: [new OrderEvidenceUploadData('communication_screenshot', '凭证.png', 'image/png', 'evidence-bytes')],
            requireArrived: true,
            requireEvidence: true,
            appointmentId: (int) $appointment->id,
        ));
        $commissionId = (int) OrderCommission::query()->where('order_id', $orderId)->value('id');

        return [Order::query()->findOrFail($orderId), $commissionId];
    }

    // ------------------------------------------------------------------
    // Helpers: financial locks
    // ------------------------------------------------------------------

    private function insertSettlementAdjustment(Order $order): void
    {
        $agent = $this->agent();
        DB::table('settlement_adjustments')->insert([
            'agent_id' => $agent->id,
            'source_order_id' => $order->id,
            'order_commission_id' => null,
            'original_settlement_id' => null,
            'target_settlement_id' => null,
            'adjustment_key' => 'status-lock-'.$order->id.'-'.Str::lower(Str::random(6)),
            'eligible_period_start' => '2026-12-01',
            'consumption_delta_krw' => 0,
            'commission_delta_krw' => 0,
            'reason' => '状态转换财务锁定测试',
            'created_by' => $this->admin->id,
            'snapshot' => '{}',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertBdReviewedPeriod(): int
    {
        return (int) DB::table('bd_quarterly_commissions')->insertGetId([
            'quarter_start' => '2026-10-01',
            'quarter_end' => '2026-12-31',
            'status' => 'reviewed',
            'currency' => 'KRW',
            'total_basis_krw' => 200000,
            'total_adjustment_krw' => 0,
            'total_commission_krw' => 20000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertBdReviewedItem(int $periodId, Order $order): void
    {
        DB::table('bd_quarterly_commission_items')->insert([
            'quarterly_commission_id' => $periodId,
            'order_id' => $order->id,
            'occurred_on' => $order->occurred_on?->format('Y-m-d') ?? '2026-12-05',
            'basis_krw' => 100000,
            'rate_bps' => 1000,
            'commission_krw' => 10000,
            'currency' => 'KRW',
            'attribution_snapshot' => json_encode([], JSON_THROW_ON_ERROR),
            'rule_snapshot' => json_encode([], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertDraftSettlementItem(Agent $agent, Order $order, int $commissionId): void
    {
        $settlementId = (int) DB::table('settlements')->insertGetId([
            'agent_id' => $agent->id,
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'status' => 'draft',
            'total_consumption_krw' => 100000,
            'total_commission_krw' => 10000,
            'payout_amount_cny_fen' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('settlement_items')->insert([
            'settlement_id' => $settlementId,
            'order_commission_id' => $commissionId,
            'consumption_krw' => 100000,
            'commission_krw' => 10000,
            'rule_snapshot' => json_encode(['order' => ['id' => $order->id]], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
