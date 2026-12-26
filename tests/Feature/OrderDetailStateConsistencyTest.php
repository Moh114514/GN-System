<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use App\Modules\Config\Infrastructure\Models\Institution;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Customer\Infrastructure\Models\CustomerStatus;
use App\Modules\Order\Application\Data\OrderActionData;
use App\Modules\Order\Application\Data\OrderEvidenceUploadData;
use App\Modules\Order\Application\Data\OrderStatusChangeData;
use App\Modules\Order\Application\Services\OrderManagementWorkspace;
use App\Modules\Order\Infrastructure\Models\Appointment;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Order\Presentation\Livewire\OrderDetail;
use App\Modules\Settlement\Application\Contracts\DirectCommissionConfigurationGateway;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Round-seven state consistency: stale Livewire pages must be able to reach
 * the gateway's idempotent replay/idempotency-conflict checks instead of
 * failing in a panel query, and subsequent flow/replay must not re-run effects.
 */
final class OrderDetailStateConsistencyTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $owner;

    private Institution $institution;

    private int $sequence = 0;

    private int $roleSequence = 0;

    private ?int $agentId = null;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        CarbonImmutable::setTestNow('2026-12-10 10:00:00');
        Carbon::setTestNow('2026-12-10 10:00:00');
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $this->admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->owner = User::factory()->create(['name' => '状态一致性测试负责人']);
        $this->institution = Institution::query()->firstOrFail();
        $this->actingAs($this->admin);
        config([
            'order_lifecycle.recovery_enabled' => true,
            'order_lifecycle.combined_actions_enabled' => true,
        ]);
        $this->saveDirectRate();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        Carbon::setTestNow();
        app()->setLocale((string) config('app.locale'));
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // R7-01: stale delete page retries
    // ------------------------------------------------------------------

    public function test_default_switch_soft_delete_retry_from_stale_page_replays_without_404(): void
    {
        config(['order_lifecycle.recovery_enabled' => false, 'order_lifecycle.combined_actions_enabled' => false]);
        [$customer, $appointment] = $this->arrivedCustomer('旧页面软删除重试客户', '2026-12-05');
        $order = $this->pendingOrder($customer, $appointment);
        $this->change($order, 'cancelled', ['reasonCode' => 'customer_cancel', 'reason' => '']);

        $pageA = $this->detailPage($order)->call('openDeleteModal');
        $requestId = (string) $pageA->get('requestId');
        $pageB = $this->detailPage($order)->call('openDeleteModal');
        $pageB->set('requestId', $requestId);

        $pageA->call('deleteOrder')->assertHasNoErrors();
        $afterDelete = $this->stateOf($order);
        $this->assertNotSame($requestId, $pageA->get('requestId'));

        // B still holds the pre-delete snapshot (order active, same request id).
        $pageB->call('deleteOrder')->assertHasNoErrors();
        $this->assertSame($afterDelete, $this->stateOf($order));
        $this->assertTrue(Order::withTrashed()->findOrFail($order->id)->trashed());
        $this->assertSame(1, DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $order->id)->where('event', 'deleted')->count());
        $this->assertNotNull($pageB->get('orderDetails')['deleted_at'] ?? null, 'stale page should refresh to the latest deleted state');
    }

    public function test_combined_delete_retry_from_stale_page_replays_without_404(): void
    {
        [$customer, $appointment] = $this->arrivedCustomer('旧页面组合删除重试客户', '2026-12-05');
        $order = $this->pendingOrder($customer, $appointment);

        $pageA = $this->detailPage($order)->call('openDeleteModal');
        $requestId = (string) $pageA->get('requestId');
        $pageB = $this->detailPage($order)->call('openDeleteModal');
        $pageB->set('requestId', $requestId);
        $pageB->set('deleteReasonCode', 'misentry')->set('deleteReason', '');
        $pageA->set('deleteReasonCode', 'misentry')->set('deleteReason', '');

        $pageA->call('deleteOrder')->assertHasNoErrors();
        $afterDelete = $this->stateOf($order);
        $this->assertTrue(Order::withTrashed()->findOrFail($order->id)->trashed());
        $this->assertGreaterThanOrEqual(1, DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->where('action', 'delete_with_effects')->count());

        $pageB->call('deleteOrder')->assertHasNoErrors();
        $this->assertSame($afterDelete, $this->stateOf($order));
        $this->assertSame(1, DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $order->id)->where('event', 'deleted')->count());
        $this->assertSame(1, DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->where('action', 'delete_with_effects')->count());
    }

    public function test_stale_delete_snapshot_with_changed_reason_is_idempotency_conflict(): void
    {
        [$customer, $appointment] = $this->arrivedCustomer('旧页面删除改原因客户', '2026-12-05');
        $order = $this->pendingOrder($customer, $appointment);

        $pageA = $this->detailPage($order)->call('openDeleteModal');
        $requestId = (string) $pageA->get('requestId');
        $pageA->set('deleteReasonCode', 'misentry')->set('deleteReason', '');
        $pageB = $this->detailPage($order)->call('openDeleteModal');
        $pageB->set('requestId', $requestId);
        $pageB->set('deleteReasonCode', 'other')->set('deleteReason', '不同原因的删除说明');

        $pageA->call('deleteOrder')->assertHasNoErrors();
        $afterDelete = $this->stateOf($order);

        $pageB->call('deleteOrder');
        $this->assertSame(__('order_lifecycle.errors.idempotency_conflict'), $pageB->get('deleteError'));
        $this->assertSame($afterDelete, $this->stateOf($order));
        $this->assertSame(1, DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $order->id)->where('event', 'deleted')->count());
    }

    public function test_other_tab_deleting_first_makes_stale_delete_report_state_changed_without_404(): void
    {
        [$customer, $appointment] = $this->arrivedCustomer('其他页面先删除客户', '2026-12-05');
        $order = $this->pendingOrder($customer, $appointment);

        $pageA = $this->detailPage($order)->call('openDeleteModal');
        $pageA->set('deleteReasonCode', 'misentry')->set('deleteReason', '');
        $pageB = $this->detailPage($order)->call('openDeleteModal');
        $pageB->set('deleteReasonCode', 'misentry')->set('deleteReason', '');
        $this->assertNotSame((string) $pageA->get('requestId'), (string) $pageB->get('requestId'));

        $pageA->call('deleteOrder')->assertHasNoErrors();
        $afterDelete = $this->stateOf($order);

        $pageB->call('deleteOrder');
        $this->assertSame(__('orders.detail.state_changed_refresh_required'), $pageB->get('deleteError'));
        $this->assertSame($afterDelete, $this->stateOf($order));
        $this->assertSame($afterDelete['audits'], DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $order->id)->count());
    }

    public function test_replaying_old_delete_after_restore_does_not_delete_again_and_reports_latest_state(): void
    {
        [$customer, $appointment] = $this->arrivedCustomer('删除恢复后旧请求客户', '2026-12-05');
        $order = $this->pendingOrder($customer, $appointment);

        $pageA = $this->detailPage($order)->call('openDeleteModal');
        $requestId = (string) $pageA->get('requestId');
        $pageA->set('deleteReasonCode', 'misentry')->set('deleteReason', '');
        $pageB = $this->detailPage($order)->call('openDeleteModal');
        $pageB->set('requestId', $requestId)->set('deleteReasonCode', 'misentry')->set('deleteReason', '');

        $pageA->call('deleteOrder')->assertHasNoErrors();
        $this->assertTrue(Order::withTrashed()->findOrFail($order->id)->trashed());

        // Restore the order through the normal recycle-bin entry.
        $this->workspace()->restore(
            $order->id,
            $this->admin->id,
            null,
            Order::withTrashed()->findOrFail($order->id)->updated_at?->format('Y-m-d H:i:s'),
            (string) Str::uuid(),
        );
        $afterRestore = $this->stateOf($order);
        $this->assertFalse(Order::withTrashed()->findOrFail($order->id)->trashed());
        $this->assertSame('cancelled', $afterRestore['status']);

        // Replaying the original delete request must not delete the restored order.
        $pageB->call('deleteOrder');
        $this->assertSame($afterRestore, $this->stateOf($order));
        $this->assertFalse(Order::withTrashed()->findOrFail($order->id)->trashed());
        $this->assertSame('cancelled', Order::withTrashed()->findOrFail($order->id)->status);
        $this->assertSame(__('orders.detail.state_changed_refresh_required'), $pageB->get('deleteError'));
    }

    public function test_stale_page_render_after_external_delete_does_not_404_and_shows_refresh_notice(): void
    {
        [$customer, $appointment] = $this->arrivedCustomer('旧页面外部删除渲染客户', '2026-12-05');
        $order = $this->pendingOrder($customer, $appointment);

        $pageA = $this->detailPage($order)->call('openDeleteModal');
        $pageA->set('deleteReasonCode', 'misentry')->set('deleteReason', '');
        $pageB = $this->detailPage($order)->call('openDeleteModal');
        $this->assertNull($pageB->get('orderDetails')['deleted_at'] ?? null);

        $pageA->call('deleteOrder')->assertHasNoErrors();

        // Any interaction that re-renders the stale page must not throw 404.
        $pageB->set('deleteReasonCode', 'misentry')
            ->assertSee('data-test="state-changed-notice"', false)
            ->assertSee(__('orders.detail.state_changed_refresh_required'))
            ->assertDontSee('data-test="order-status-modal"', false)
            ->assertDontSee('data-test="change-status-action"', false)
            ->assertDontSee('data-test="delete-order-trigger"', false);
    }

    public function test_delete_without_recycle_bin_permission_redirects_and_stale_retry_replays(): void
    {
        config(['order_lifecycle.recovery_enabled' => false, 'order_lifecycle.combined_actions_enabled' => false]);
        $employee = $this->employee('无回收站权限删除员');
        $this->asEmployeeWithRole($employee, [
            'direct.customers.view' => ['own'],
            'direct.orders.view' => ['own'],
            'direct.orders.delete' => ['own'],
        ]);
        [$customer, $appointment] = $this->arrivedCustomer('无回收站权限客户', '2026-12-05', null, $employee);
        $order = $this->pendingOrder($customer, $appointment);
        $this->actingAs($this->admin);
        $this->change($order, 'cancelled', ['reasonCode' => 'customer_cancel', 'reason' => '']);
        $this->actingAs($employee);

        $pageA = $this->detailPage($order, $employee)->call('openDeleteModal');
        $requestId = (string) $pageA->get('requestId');
        $pageB = $this->detailPage($order, $employee)->call('openDeleteModal');
        $pageB->set('requestId', $requestId);

        $pageA->call('deleteOrder')->assertRedirect(route('orders.index'));
        $afterDelete = $this->stateOf($order);
        $this->assertTrue(Order::withTrashed()->findOrFail($order->id)->trashed());

        $pageB->call('deleteOrder')->assertRedirect(route('orders.index'));
        $this->assertSame($afterDelete, $this->stateOf($order));
        $this->assertSame(1, DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $order->id)->where('event', 'deleted')->count());
    }

    public function test_replay_after_delete_permission_is_revoked_is_rejected(): void
    {
        config(['order_lifecycle.recovery_enabled' => false, 'order_lifecycle.combined_actions_enabled' => false]);
        $employee = $this->employee('删除后失权员工');
        $this->asEmployeeWithRole($employee, [
            'direct.customers.view' => ['own'],
            'direct.orders.view' => ['own'],
            'direct.orders.delete' => ['own'],
        ]);
        [$customer, $appointment] = $this->arrivedCustomer('删除后失权客户', '2026-12-05', null, $employee);
        $order = $this->pendingOrder($customer, $appointment);
        $this->actingAs($this->admin);
        $this->change($order, 'cancelled', ['reasonCode' => 'customer_cancel', 'reason' => '']);
        $this->actingAs($employee);

        $pageA = $this->detailPage($order, $employee)->call('openDeleteModal');
        $requestId = (string) $pageA->get('requestId');
        $pageB = $this->detailPage($order, $employee)->call('openDeleteModal');
        $pageB->set('requestId', $requestId);

        $pageA->call('deleteOrder')->assertRedirect(route('orders.index'));
        $afterDelete = $this->stateOf($order);

        $roleId = (int) DB::table('user_business_roles')->where('user_id', $employee->id)->value('role_id');
        DB::table('role_permissions')->where('role_id', $roleId)->where('permission_key', 'direct.orders.delete')->delete();
        DB::table('users')->where('id', $employee->id)->increment('permission_version');

        try {
            $pageB->call('deleteOrder');
            $pageB->assertStatus(403);
        } catch (AuthorizationException) {
            // Direct exception is also an acceptable rejection path.
        }
        $this->assertSame($afterDelete, $this->stateOf($order));
        $this->assertSame(1, DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $order->id)->where('event', 'deleted')->count());
    }

    // ------------------------------------------------------------------
    // R7-01: same root cause in status / restore modal prechecks
    // ------------------------------------------------------------------

    public function test_stale_status_modal_replays_cancel_and_reopen_without_precheck_error(): void
    {
        // cancel replay
        [$customer, $appointment] = $this->arrivedCustomer('旧页面取消重试客户', '2026-12-05');
        $pending = $this->pendingOrder($customer, $appointment);
        $cancelA = $this->detailPage($pending)->call('openStatusModal')->call('selectTargetStatus', 'cancelled');
        $cancelRequest = (string) $cancelA->get('requestId');
        $cancelB = $this->detailPage($pending)->call('openStatusModal')->call('selectTargetStatus', 'cancelled');
        $cancelB->set('requestId', $cancelRequest)->set('reasonCode', 'misentry')->set('reason', '');
        $cancelA->set('reasonCode', 'misentry')->set('reason', '');
        $cancelA->call('changeOrderStatus')->assertHasNoErrors();
        $afterCancel = $this->stateOf($pending);
        $cancelB->call('changeOrderStatus');
        $this->assertSame([], $cancelB->errors()->toArray());
        $this->assertSame($afterCancel, $this->stateOf($pending));

        // reopen replay
        $reopenA = $this->detailPage($pending)->call('openStatusModal')->call('selectTargetStatus', 'pending');
        $reopenRequest = (string) $reopenA->get('requestId');
        $reopenB = $this->detailPage($pending)->call('openStatusModal')->call('selectTargetStatus', 'pending');
        $reopenB->set('requestId', $reopenRequest)->set('reasonCode', 'customer_request')->set('reason', '');
        $reopenA->set('reasonCode', 'customer_request')->set('reason', '');
        $reopenA->call('changeOrderStatus')->assertHasNoErrors();
        $afterReopen = $this->stateOf($pending);
        $reopenB->call('changeOrderStatus');
        $this->assertSame([], $reopenB->errors()->toArray());
        $this->assertSame($afterReopen, $this->stateOf($pending));
        $this->assertSame(1, DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $pending->id)->where('event', 'reopened')->count());
    }

    public function test_stale_cancel_replay_after_reopen_reports_state_changed_not_success(): void
    {
        [$customer, $appointment] = $this->arrivedCustomer('取消后重开后旧页面客户', '2026-12-05');
        $pending = $this->pendingOrder($customer, $appointment);
        $staleCancel = $this->detailPage($pending)->call('openStatusModal')->call('selectTargetStatus', 'cancelled');
        $cancelRequest = (string) $staleCancel->get('requestId');
        $staleCancel->set('reasonCode', 'misentry')->set('reason', '');
        $fresh = $this->detailPage($pending)->call('openStatusModal')->call('selectTargetStatus', 'cancelled');
        $fresh->set('requestId', $cancelRequest)->set('reasonCode', 'misentry')->set('reason', '');
        $fresh->call('changeOrderStatus')->assertHasNoErrors();

        $this->change($pending, 'pending', ['reasonCode' => 'customer_request', 'reason' => '']);
        $afterReopen = $this->stateOf($pending);
        $this->assertSame('pending', $afterReopen['status']);

        $staleCancel->call('changeOrderStatus');
        $this->assertSame($afterReopen, $this->stateOf($pending));
        $this->assertSame(__('orders.detail.state_changed_refresh_required'), $staleCancel->get('statusTransitionError'));
        $this->assertSame(1, DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $pending->id)->where('event', 'reopened')->count());
    }

    public function test_stale_restore_original_modal_retry_replays_without_duplicate_restore(): void
    {
        $completed = $this->completedOrder('旧页面恢复原完成重试客户');
        $this->workspace()->deleteWithEffects(new OrderActionData(
            orderId: (int) $completed->id,
            expectedVersion: (string) ($completed->fresh()->updated_at?->format('Y-m-d H:i:s') ?? ''),
            requestId: (string) Str::uuid(),
            reasonCode: 'misentry',
            reason: '',
            actorId: (int) $this->admin->id,
            ipAddress: null,
        ));
        $this->assertTrue(Order::withTrashed()->findOrFail($completed->id)->trashed());

        $pageA = $this->detailPage($completed)->call('openRestoreModal');
        $requestId = (string) $pageA->get('requestId');
        $pageA->set('restoreReasonCode', 'customer_request');
        $pageB = $this->detailPage($completed)->call('openRestoreModal');
        $pageB->set('requestId', $requestId)->set('restoreReasonCode', 'customer_request');

        $pageA->call('restoreOriginal')->assertHasNoErrors();
        $afterRestore = $this->stateOf($completed);
        $this->assertFalse(Order::withTrashed()->findOrFail($completed->id)->trashed());
        $this->assertSame('completed', $afterRestore['status']);

        $pageB->call('restoreOriginal');
        $this->assertSame([], $pageB->errors()->toArray());
        $this->assertSame($afterRestore, $this->stateOf($completed));
        $this->assertFalse(Order::withTrashed()->findOrFail($completed->id)->trashed());
        $this->assertSame(1, DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $completed->id)->where('event', 'restored_original')->count());
    }

    public function test_stale_restore_order_retry_replays_without_duplicate_restore(): void
    {
        config(['order_lifecycle.recovery_enabled' => false, 'order_lifecycle.combined_actions_enabled' => false]);
        [$customer, $appointment] = $this->arrivedCustomer('旧页面恢复订单重试客户', '2026-12-05');
        $order = $this->pendingOrder($customer, $appointment);
        $this->change($order, 'cancelled', ['reasonCode' => 'customer_cancel', 'reason' => '']);
        $pageDelete = $this->detailPage($order)->call('openDeleteModal');
        $pageDelete->call('deleteOrder')->assertHasNoErrors();
        $this->assertTrue(Order::withTrashed()->findOrFail($order->id)->trashed());

        $pageA = $this->detailPage($order);
        $requestId = (string) $pageA->get('requestId');
        $pageB = $this->detailPage($order);
        $pageB->set('requestId', $requestId);

        $pageA->call('restoreOrder')->assertHasNoErrors();
        $afterRestore = $this->stateOf($order);
        $this->assertFalse(Order::withTrashed()->findOrFail($order->id)->trashed());

        $pageB->call('restoreOrder');
        $this->assertSame($afterRestore, $this->stateOf($order));
        $this->assertSame(1, DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $order->id)->where('event', 'restored')->count());
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function detailPage(Order $order, ?User $user = null): Testable
    {
        return Livewire::actingAs($user ?? $this->admin)->test(OrderDetail::class, ['order' => $order->id]);
    }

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
            expectedVersion: $options['expectedVersion'] ?? (Order::withTrashed()->findOrFail($order->id)->updated_at?->format('Y-m-d H:i:s') ?? ''),
            requestId: $options['requestId'] ?? (string) Str::uuid(),
            reasonCode: array_key_exists('reasonCode', $options) ? $options['reasonCode'] : 'misentry',
            reason: (string) ($options['reason'] ?? '状态一致性测试'),
            actorId: (int) ($options['actorId'] ?? $this->admin->id),
            ipAddress: null,
            occurredOn: $options['occurredOn'] ?? null,
            evidence: $options['evidence'] ?? [],
            appointmentId: $options['appointmentId'] ?? null,
            appointmentArrivedAt: $options['appointmentArrivedAt'] ?? null,
        ));
    }

    /** @return array<string, mixed> */
    private function stateOf(Order $order): array
    {
        $fresh = Order::withTrashed()->findOrFail($order->id);

        return [
            'status' => (string) $fresh->status,
            'record_status' => (string) $fresh->record_status,
            'deleted_at' => $fresh->deleted_at?->format('Y-m-d H:i:s'),
            'deleted_by' => $fresh->deleted_by === null ? null : (int) $fresh->deleted_by,
            'deletion_reason' => $fresh->deletion_reason,
            'updated_at' => $fresh->updated_at?->format('Y-m-d H:i:s'),
            'occurred_on' => $fresh->occurred_on?->format('Y-m-d'),
            'completed_at' => $fresh->completed_at?->format('Y-m-d H:i:s'),
            'cancelled_at' => $fresh->cancelled_at?->format('Y-m-d H:i:s'),
            'appointment_id' => $fresh->appointment_id === null ? null : (int) $fresh->appointment_id,
            'snapshots' => DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->count(),
            'audits' => DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $order->id)->count(),
            'active_direct_commissions' => DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count(),
            'voided_direct_commissions' => DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'voided')->count(),
            'order_commissions' => DB::table('order_commissions')->where('order_id', $order->id)->count(),
            'reminders' => DB::table('reminders')->where('order_id', $order->id)->count(),
            'pending_reminders' => DB::table('reminders')->where('order_id', $order->id)->where('status', 'pending')->count(),
            'evidence' => DB::table('order_evidence_files')->where('order_id', $order->id)->count(),
        ];
    }

    private function saveDirectRate(): void
    {
        app(DirectCommissionConfigurationGateway::class)->saveRate(
            rateBps: 300,
            effectiveFrom: CarbonImmutable::parse('2026-11-20'),
            effectiveUntil: null,
            reason: '状态一致性测试费率',
            actorId: $this->admin->id,
            ipAddress: null,
        );
    }

    /**
     * @return array{0: Customer, 1: Appointment}
     */
    private function arrivedCustomer(string $name, string $arrivedOn, ?string $profileArrivedOn = null, ?User $owner = null): array
    {
        $this->sequence++;
        $owner ??= $this->admin;
        $channelId = (int) DB::table('direct_customer_channels')->where('code', 'wechat')->value('id');
        if ($channelId === 0) {
            $channelId = (int) DB::table('direct_customer_channels')->value('id');
        }
        $arrivedStatus = CustomerStatus::query()->where('key', 'arrived')->firstOrFail();
        $profileDate = $profileArrivedOn ?? $arrivedOn;
        $customer = Customer::query()->create([
            'code' => 'STATE7-D-'.$this->sequence,
            'name' => $name,
            'source_type' => 'direct',
            'direct_channel_id' => $channelId,
            'owner_id' => $owner->id,
            'current_status_id' => $arrivedStatus->id,
            'arrived_at' => CarbonImmutable::parse($profileDate.' 10:00:00'),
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
     * @param  array<string, mixed>  $overrides
     */
    private function pendingOrder(Customer $customer, ?Appointment $appointment, array $overrides = []): Order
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

    private function completedOrder(string $name, string $occurredOn = '2026-12-05'): Order
    {
        [$customer, $appointment] = $this->arrivedCustomer($name, $occurredOn);
        $order = $this->pendingOrder($customer, $appointment);
        $this->change($order, 'completed', [
            'occurredOn' => $occurredOn,
            'evidence' => [$this->evidence()],
            'reasonCode' => null,
            'reason' => '',
        ]);

        return $order->fresh();
    }

    private function evidence(): OrderEvidenceUploadData
    {
        return new OrderEvidenceUploadData(
            type: 'communication_screenshot',
            originalName: 'proof.png',
            mimeType: 'image/png',
            contents: 'proof-image-bytes',
        );
    }

    private function agentId(): int
    {
        if ($this->agentId !== null) {
            return $this->agentId;
        }
        $agent = Agent::query()->create([
            'agent_type_code_id' => AgentTypeCode::query()->where('code', 'JG')->value('id') ?? AgentTypeCode::query()->firstOrFail()->id,
            'code' => 'STATE7-AGENT',
            'name' => '状态一致性测试代理商',
            'cooperation_started_on' => '2026-01-01',
            'cooperation_status' => 'active',
        ]);

        return $this->agentId = (int) $agent->id;
    }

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
        $key = 'state7_role_'.(++$this->roleSequence);
        $roleId = $gateway->saveRole(
            null,
            $key,
            '状态一致性测试角色',
            '',
            $permissions,
            '状态一致性测试权限',
            $this->admin->id,
        );
        $gateway->assignRoles(
            $employee->id,
            [$roleId],
            '状态一致性测试权限',
            $this->admin->id,
            (int) $employee->fresh()->permission_version,
        );
        $this->actingAs($employee->fresh());
    }
}
