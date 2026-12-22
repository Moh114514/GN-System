<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\Auth\Domain\UserRole;
use App\Modules\Config\Infrastructure\Models\Institution;
use App\Modules\Customer\Application\Data\CustomerProfileData;
use App\Modules\Customer\Application\Services\CustomerProfileManager;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Customer\Infrastructure\Models\CustomerStatus;
use App\Modules\Order\Application\Data\OrderActionData;
use App\Modules\Order\Application\Data\OrderEvidenceUploadData;
use App\Modules\Order\Application\Services\OrderManagementWorkspace;
use App\Modules\Order\Infrastructure\Models\Appointment;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Order\Presentation\Livewire\OrderDetail;
use App\Modules\Order\Presentation\Livewire\OrderEdit;
use App\Modules\Reminder\Infrastructure\Models\Reminder;
use App\Modules\Settlement\Application\Contracts\DirectCommissionConfigurationGateway;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class OrderDetailActionsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $owner;

    private Institution $institution;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-25 10:00:00', 'Asia/Shanghai'));
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $this->admin = User::factory()->superAdmin()->withTwoFactor()->create(['name' => '订单操作超管']);
        $this->owner = User::factory()->create(['name' => '订单负责人', 'role' => UserRole::DirectCustomerManager]);
        $this->institution = Institution::query()->firstOrFail();
        config([
            'order_lifecycle.recovery_enabled' => true,
            'order_lifecycle.combined_actions_enabled' => true,
        ]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        app()->setLocale((string) config('app.locale'));
        parent::tearDown();
    }

    public function test_pending_order_first_completion_needs_evidence_and_creates_commission_reminders_and_customer_effects(): void
    {
        $this->saveDirectRate();
        ['customer' => $customer, 'appointment' => $appointment] = $this->createArrivedDirectCustomer('首次确认客户');
        $order = $this->createPendingOrder($customer, $appointment);

        $component = Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->assertSee(__('orders.detail.actions_title'))
            ->assertSee(__('orders.detail.pending_first_hint'))
            ->assertSee(__('orders.detail.complete_panel_title'))
            ->assertSee(__('orders.actions.complete_existing'))
            ->assertSee(__('orders.detail.evidence_none'))
            ->assertSee(__('orders.errors.order_evidence_required'))
            ->assertSee(__('orders.errors.occurred_on_required'))
            ->assertSee('data-test="complete-panel"', false)
            ->assertSee('wire:click="completeExisting"', false)
            ->assertDontSee(__('orders.detail.pending_snapshot_hint'))
            ->assertDontSee(__('orders.detail.awaiting_institution_return'))
            ->assertDontSee(__('orders.detail.save_status'))
            ->assertDontSee('data-test="action-preview"', false);

        $component->set('reasonCode', 'other')
            ->set('reason', '核对后首次确认')
            ->set('occurredOn', '2026-09-20')
            ->call('completeExisting')
            ->assertHasErrors('evidence');

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertDatabaseCount('direct_order_commissions', 0);
        $this->assertDatabaseCount('reminders', 0);
        $this->assertNull($order->fresh()->completed_at);

        $component->set('communicationScreenshots', [UploadedFile::fake()->image('proof.png')])
            ->call('completeExisting')
            ->assertHasNoErrors();

        $completed = $order->fresh();
        $this->assertSame($order->id, $completed->id);
        $this->assertSame('completed', $completed->status);
        $this->assertSame('2026-09-20', $completed->occurred_on?->toDateString());
        $this->assertSame('2026-09-20', $completed->completed_on?->toDateString());
        $this->assertSame('2026-09-25 10:00:00', $completed->completed_at?->format('Y-m-d H:i:s'));
        $this->assertDatabaseHas('order_evidence_files', [
            'order_id' => $order->id,
            'type' => 'communication_screenshot',
            'original_name' => 'proof.png',
        ]);
        $this->assertDatabaseHas('direct_order_commissions', [
            'order_id' => $order->id,
            'owner_id' => $this->owner->id,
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
        $this->assertDatabaseHas('order_lifecycle_snapshots', ['order_id' => $order->id, 'action' => 'complete_existing']);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'order', 'subject_id' => $order->id, 'event' => 'completed_existing']);

        $component->assertSee(__('orders.detail.completed_actions_hint'))
            ->assertSee(__('orders.actions.rollback_completed'))
            ->assertSee(__('orders.actions.void_completed'))
            ->assertSee(__('orders.actions.delete_with_effects'))
            ->assertSee(__('orders.detail.edit_completed'))
            ->assertDontSee('data-test="complete-panel"', false);
    }

    public function test_pending_order_hard_blockers_hide_the_complete_panel_and_reject_direct_calls(): void
    {
        // 缺预约：即便其它条件齐备也不能确认完成
        ['customer' => $customerA, 'appointment' => $appointmentA] = $this->createArrivedDirectCustomer('缺预约客户');
        $orderA = $this->createPendingOrder($customerA, $appointmentA, ['appointment_id' => null]);

        $pageA = Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $orderA->id])
            ->assertSee(__('orders.detail.pending_first_hint'))
            ->assertSee(__('order_lifecycle.errors.appointment_missing'))
            ->assertSee(__('orders.detail.blocked_reasons'))
            ->assertSee('data-test="action-blockers"', false)
            ->assertDontSee(__('orders.detail.complete_panel_title'))
            ->assertDontSee('data-test="complete-panel"', false)
            ->assertDontSee('wire:click="completeExisting"', false);

        $pageA->set('reasonCode', 'misentry')
            ->set('reason', '绕过按钮直接提交')
            ->set('occurredOn', '2026-09-20')
            ->set('communicationScreenshots', [UploadedFile::fake()->image('bypass.png')])
            ->call('completeExisting')
            ->assertHasNoErrors();

        $this->assertSame('pending', $orderA->fresh()->status);
        $this->assertDatabaseCount('direct_order_commissions', 0);
        $this->assertDatabaseCount('order_evidence_files', 0);
        $this->assertDatabaseCount('reminders', 0);

        // 缺费率：未配置直客提成规则
        ['customer' => $customerB, 'appointment' => $appointmentB] = $this->createArrivedDirectCustomer('缺费率客户');
        $orderB = $this->createPendingOrder($customerB, $appointmentB);

        $pageB = Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $orderB->id])
            ->assertSee(__('settlements.direct_commission.errors.rate_missing'))
            ->assertSee('data-test="action-blockers"', false)
            ->assertDontSee(__('orders.detail.complete_panel_title'))
            ->assertDontSee('data-test="complete-panel"', false);

        $pageB->set('reasonCode', 'misentry')
            ->set('reason', '缺费率仍提交')
            ->set('occurredOn', '2026-09-20')
            ->set('communicationScreenshots', [UploadedFile::fake()->image('bypass.png')])
            ->call('completeExisting')
            ->assertHasNoErrors();

        $this->assertSame('pending', $orderB->fresh()->status);
        $this->assertDatabaseCount('direct_order_commissions', 0);
        $this->assertDatabaseCount('reminders', 0);
    }

    public function test_completed_order_rollback_preview_and_restore_completion_preserve_identity_and_first_registration_time(): void
    {
        $this->saveDirectRate();
        ['customer' => $customer, 'appointment' => $appointment] = $this->createArrivedDirectCustomer('回退恢复客户');
        $order = $this->createPendingOrder($customer, $appointment);
        $this->completeDirectOrder($order);

        $page = Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->assertSee(__('orders.actions.rollback_completed'))
            ->assertSee(__('orders.actions.void_completed'))
            ->assertSee(__('orders.actions.delete_with_effects'))
            ->assertSee(__('orders.detail.edit_completed'))
            ->assertSee('href="'.route('orders.edit', $order->id).'"', false)
            ->assertSee('wire:click="preview(\'rollback_completed\')"', false)
            ->assertDontSee('data-test="action-preview"', false);

        $page->call('preview', 'rollback_completed')
            ->assertSee(__('orders.detail.preview_title').' · '.__('orders.actions.rollback_completed'))
            ->assertSee(__('orders.preview.fields.previous_status'))
            ->assertSee(__('orders.statuses.completed'))
            ->assertSee(__('orders.preview.fields.amount_krw'))
            ->assertSee('₩ 100,000')
            ->assertSee(__('orders.preview.fields.commission_original'))
            ->assertSee('₩ 3,000')
            ->assertSee(__('orders.preview.fields.commission_delta'))
            ->assertSee('-₩ 3,000')
            ->assertSee(__('orders.preview.fields.reminder_count'))
            ->assertSee(__('orders.preview.fields.snapshot_will_be_created'))
            ->assertSee(__('orders.preview.fields.will_rollback'))
            ->assertSee(__('orders.preview.fields.appointment'))
            ->assertSee(__('orders.preview.fields.customer_status_key'))
            ->assertSee(__('customers.statuses.treatment_completed'))
            ->assertSee(__('orders.detail.preview_confirm'))
            ->assertSee('wire:click="rollbackCompleted"', false)
            ->assertSee('data-test="action-preview"', false);

        $page->set('reasonCode', 'test')->set('reason', '测试订单撤销完成')->call('rollbackCompleted')->assertHasNoErrors();

        $rolledBack = $order->fresh();
        $this->assertSame('pending', $rolledBack->status);
        $this->assertNull($rolledBack->occurred_on);
        $this->assertNull($rolledBack->completed_on);
        $this->assertNull($rolledBack->completed_at);
        $this->assertSame('date', $rolledBack->completion_precision);
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $order->id,
            'action' => 'rollback_completed',
            'before_status' => 'completed',
            'restored_from_snapshot_id' => null,
        ]);
        $snapshot = DB::table('order_lifecycle_snapshots')
            ->where('order_id', $order->id)
            ->where('action', 'rollback_completed')
            ->first();
        $this->assertNotNull($snapshot);
        $snapshotPayload = json_decode((string) $snapshot->snapshot, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('2026-09-20', $snapshotPayload['order']['occurred_on'] ?? null);
        $this->assertStringStartsWith('2026-09-25T10:00:00', (string) ($snapshotPayload['order']['completed_at'] ?? ''));
        $this->assertSame('completed', $snapshotPayload['original_status'] ?? null);
        $this->assertSame(0, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count());
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'voided')->count());
        $this->assertSame(0, Reminder::query()->where('order_id', $order->id)->where('status', 'pending')->count());
        $this->assertDatabaseHas('activity_log', ['log_name' => 'order', 'subject_id' => $order->id, 'event' => 'completion_rolled_back']);
        $rolledBackAudit = DB::table('activity_log')
            ->where('log_name', 'order')
            ->where('subject_id', $order->id)
            ->where('event', 'completion_rolled_back')
            ->latest('id')
            ->value('properties');
        $this->assertStringContainsString('"occurred_on":"2026-09-20"', (string) $rolledBackAudit);

        // 回退后的待完成页：提示已撤销完成，展示快照原记录，可恢复原完成状态或重新确认
        $pendingPage = Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->assertSee(__('orders.detail.pending_snapshot_hint'))
            ->assertSee(__('orders.detail.snapshot_meta', ['status' => __('orders.statuses.completed'), 'captured_at' => '2026-09-25 10:00']))
            ->assertSee(__('orders.detail.snapshot_original_record', ['occurred_on' => '2026-09-20', 'amount_krw' => '100,000']))
            ->assertSee(__('orders.actions.restore_completion'))
            ->assertSee(__('orders.actions.reconfirm'))
            ->assertSee('wire:click="preview(\'restore_completion\')"', false)
            ->assertSee('wire:click="completeExisting"', false)
            ->assertDontSee(__('orders.detail.pending_first_hint'))
            ->assertDontSee('data-test="snapshot-diff"', false);

        $pendingPage->call('preview', 'restore_completion')
            ->assertSee(__('orders.detail.preview_title').' · '.__('orders.actions.restore_completion'))
            ->assertSee(__('orders.preview.fields.previous_status'))
            ->assertSee(__('orders.statuses.pending'))
            ->assertSee(__('orders.preview.fields.original_status'))
            ->assertSee(__('orders.statuses.completed'))
            ->assertSee(__('orders.preview.fields.occurred_on_expected'))
            ->assertSee('2026-09-20')
            ->assertSee(__('orders.preview.fields.amount_krw'))
            ->assertSee('₩ 100,000')
            ->assertSee(__('orders.preview.fields.commission_original'))
            ->assertSee(__('orders.preview.fields.commission_expected'))
            ->assertSee('₩ 3,000')
            ->assertSee(__('orders.preview.fields.commission_delta'))
            ->assertSee('₩ 0')
            ->assertSee(__('orders.preview.fields.reminder_count'))
            ->assertSee(__('orders.preview.fields.snapshot_operation_id'))
            ->assertSee(__('orders.detail.snapshot_diff_same'))
            ->assertSee('wire:click="restoreCompletion"', false);

        $pendingPage->set('reasonCode', 'misentry')->set('reason', '误回退，恢复原完成状态')->call('restoreCompletion')->assertHasNoErrors();

        $restored = $order->fresh();
        $this->assertSame($order->id, $restored->id);
        $this->assertSame('completed', $restored->status);
        $this->assertSame('2026-09-20', $restored->occurred_on?->toDateString());
        $this->assertSame('2026-09-20', $restored->completed_on?->toDateString());
        $this->assertSame('2026-09-25 10:00:00', $restored->completed_at?->format('Y-m-d H:i:s'));
        $this->assertSame('datetime', $restored->completion_precision);
        $this->assertNull($restored->deleted_at);
        $this->assertDatabaseHas('direct_order_commissions', [
            'order_id' => $order->id,
            'owner_id' => $this->owner->id,
            'status' => 'active',
            'rate_bps' => 300,
            'order_amount_krw' => 100000,
            'commission_amount_krw' => 3000,
        ]);
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count());
        $this->assertSame(2, Reminder::query()
            ->where('order_id', $order->id)
            ->where('reminder_type', 'post_treatment')
            ->where('status', 'pending')
            ->count());
        $restoreSnapshot = DB::table('order_lifecycle_snapshots')
            ->where('order_id', $order->id)
            ->where('action', 'restore_completion')
            ->first();
        $this->assertNotNull($restoreSnapshot);
        $this->assertSame((int) $snapshot->id, (int) $restoreSnapshot->restored_from_snapshot_id);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'order', 'subject_id' => $order->id, 'event' => 'restored_completion']);
    }

    public function test_edited_rollback_order_requires_reconfirmation_and_preserves_first_registration_time(): void
    {
        $this->saveDirectRate();
        ['customer' => $customer, 'appointment' => $appointment] = $this->createArrivedDirectCustomer('回退编辑重新确认客户');
        $order = $this->createPendingOrder($customer, $appointment);
        $this->completeDirectOrder($order);

        // 旧 changeStatus 兼容入口仍可执行回退（预览/确认仍走同一服务端规则）
        Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->set('reasonCode', 'misentry')
            ->set('reason', '先回退用于更正')
            ->set('statusSelection', 'pending')
            ->call('changeStatus')
            ->assertHasNoErrors();
        $this->assertSame('pending', $order->fresh()->status);

        Livewire::actingAs($this->admin)->test(OrderEdit::class, ['order' => $order->id])
            ->set('items.0.amount_krw', '120000')
            ->set('items.0.unit_price_krw', '120000')
            ->set('occurredOn', '2026-09-22')
            ->set('reasonCode', 'misentry')
            ->set('reason', '回退后更正金额与消费日期')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('orders.show', $order->id));
        $edited = $order->fresh();
        $this->assertSame(120000, (int) $edited->amount_krw);
        $this->assertSame('2026-09-22', $edited->occurred_on?->toDateString());

        $page = Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->assertSee(__('orders.detail.pending_snapshot_hint'))
            ->assertSee(__('orders.detail.snapshot_diff_changed'))
            ->assertSee(__('orders.preview.fields.occurred_on'))
            ->assertSee('2026-09-22')
            ->assertSee(__('orders.preview.fields.amount_krw'))
            ->assertSee('₩ 120,000')
            ->assertSee(__('orders.preview.fields.items_changed'))
            ->assertSee(__('orders.preview.fields.financial_fields_changed'))
            ->assertSee(__('order_lifecycle.errors.reconfirmation_required'))
            ->assertSee(__('orders.detail.reconfirm_panel_title'))
            ->assertSee(__('orders.detail.reconfirm_panel_description'))
            ->assertSee(__('orders.actions.reconfirm'))
            ->assertSee('data-test="complete-panel"', false)
            ->assertSee('wire:click="completeExisting"', false)
            ->assertDontSee('wire:click="preview(\'restore_completion\')"', false);

        // 已修改的回退单不会被“恢复原完成状态”覆盖：预览与直接调用都会被拒绝
        $page->call('preview', 'restore_completion')
            ->assertSee(__('order_lifecycle.errors.reconfirmation_required'))
            ->assertDontSee('wire:click="restoreCompletion"', false);
        $page->set('reasonCode', 'other')->set('reason', '绕过重新确认')->call('restoreCompletion')->assertHasNoErrors();
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(120000, (int) $order->fresh()->amount_krw);
        $this->assertSame(0, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count());

        // 核对差异后重新确认：保留原首次登记时间，按当前金额与消费日期重新固化
        $page->set('reasonCode', 'misentry')->set('reason', '核对差异后重新确认')->call('completeExisting')->assertHasNoErrors();

        $reconfirmed = $order->fresh();
        $this->assertSame('completed', $reconfirmed->status);
        $this->assertSame(120000, (int) $reconfirmed->amount_krw);
        $this->assertSame('2026-09-22', $reconfirmed->occurred_on?->toDateString());
        $this->assertSame('2026-09-25 10:00:00', $reconfirmed->completed_at?->format('Y-m-d H:i:s'));
        $this->assertDatabaseHas('direct_order_commissions', [
            'order_id' => $order->id,
            'owner_id' => $this->owner->id,
            'status' => 'active',
            'rate_bps' => 300,
            'order_amount_krw' => 120000,
            'commission_amount_krw' => 3600,
        ]);
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count());
        $this->assertSame(2, Reminder::query()
            ->where('order_id', $order->id)
            ->where('reminder_type', 'post_treatment')
            ->where('status', 'pending')
            ->count());
        $this->assertDatabaseHas('activity_log', ['log_name' => 'order', 'subject_id' => $order->id, 'event' => 'reconfirmed']);
    }

    public function test_completed_order_hides_actions_when_flags_off_and_shows_settlement_lock_blockers(): void
    {
        $this->saveDirectRate();
        ['customer' => $customer, 'appointment' => $appointment] = $this->createArrivedDirectCustomer('锁定与开关客户');
        $order = $this->createPendingOrder($customer, $appointment);
        $this->completeDirectOrder($order);

        config(['order_lifecycle.recovery_enabled' => false, 'order_lifecycle.combined_actions_enabled' => false]);

        Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->assertSee(__('orders.detail.edit_completed'))
            ->assertSee('href="'.route('orders.edit', $order->id).'"', false)
            ->assertDontSee('wire:click="preview(\'rollback_completed\')"', false)
            ->assertDontSee('wire:click="preview(\'void_completed\')"', false)
            ->assertDontSee('wire:click="preview(\'delete_with_effects\')"', false)
            ->assertDontSee('data-test="action-blockers"', false)
            ->assertDontSee(__('order_lifecycle.errors.lifecycle_recovery_disabled'))
            ->assertDontSee(__('order_lifecycle.errors.lifecycle_combined_actions_disabled'))
            ->assertDontSee(__('orders.detail.completed_actions_hint'));

        config(['order_lifecycle.recovery_enabled' => true, 'order_lifecycle.combined_actions_enabled' => true]);

        $agent = $this->createAgent();
        DB::table('settlement_adjustments')->insert([
            'agent_id' => $agent->id,
            'source_order_id' => $order->id,
            'order_commission_id' => null,
            'original_settlement_id' => null,
            'target_settlement_id' => null,
            'adjustment_key' => 'ui-test-lock-'.$order->id,
            'eligible_period_start' => '2026-09-01',
            'consumption_delta_krw' => 0,
            'commission_delta_krw' => 0,
            'reason' => '测试月结锁定',
            'created_by' => $this->admin->id,
            'snapshot' => '{}',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->assertSee(__('orders.detail.completed_actions_hint'))
            ->assertSee(__('orders.detail.blocked_reasons'))
            ->assertSee(__('settlements.errors.order_in_settlement'))
            ->assertSee('data-test="action-blockers"', false)
            ->assertDontSee('wire:click="preview(\'rollback_completed\')"', false)
            ->assertDontSee('wire:click="preview(\'void_completed\')"', false)
            ->assertDontSee('wire:click="preview(\'delete_with_effects\')"', false)
            ->assertSee(__('orders.detail.edit_completed'));

        // 直接调用服务端同样被财务锁定拒绝，订单与提成、提醒保持不变
        Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->call('preview', 'rollback_completed')
            ->assertSee(__('settlements.errors.order_in_settlement'))
            ->assertDontSee('wire:click="rollbackCompleted"', false);
        Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->set('reasonCode', 'test')
            ->set('reason', '锁定状态下强行回退')
            ->call('rollbackCompleted')
            ->assertHasNoErrors();
        $locked = $order->fresh();
        $this->assertSame('completed', $locked->status);
        $this->assertSame('2026-09-20', $locked->occurred_on?->toDateString());
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count());
        $this->assertSame(2, Reminder::query()->where('order_id', $order->id)->where('status', 'pending')->count());
        $this->assertDatabaseMissing('order_lifecycle_snapshots', ['order_id' => $order->id, 'action' => 'rollback_completed']);
    }

    public function test_completed_order_void_and_delete_with_effects_use_preview_and_require_reason(): void
    {
        $this->saveDirectRate();

        ['customer' => $voidCustomer, 'appointment' => $voidAppointment] = $this->createArrivedDirectCustomer('作废订单客户');
        $voidOrder = $this->createPendingOrder($voidCustomer, $voidAppointment);
        $this->completeDirectOrder($voidOrder);

        $voidPage = Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $voidOrder->id])
            ->call('preview', 'void_completed')
            ->assertSee(__('orders.detail.preview_title').' · '.__('orders.actions.void_completed'))
            ->assertSee(__('orders.preview.fields.previous_status'))
            ->assertSee(__('orders.statuses.completed'))
            ->assertSee(__('orders.preview.fields.will_rollback'))
            ->assertSee(__('orders.preview.fields.will_cancel'))
            ->assertSee(__('orders.preview.fields.commission_original'))
            ->assertSee('-₩ 3,000')
            ->assertSee(__('orders.preview.fields.reminder_count'))
            ->assertSee(__('orders.preview.fields.appointment'))
            ->assertSee(__('orders.preview.fields.customer_status_key'))
            ->assertSee('wire:click="voidCompleted"', false)
            ->assertSee('data-test="action-preview"', false);

        // 选择“其他”但未填写说明：校验拦截，订单不变
        $voidPage->set('reasonCode', 'other')->set('reason', '')->call('voidCompleted')->assertHasErrors('reason');
        $this->assertSame('completed', $voidOrder->fresh()->status);
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $voidOrder->id)->where('status', 'active')->count());

        $voidPage->set('reasonCode', 'test')->set('reason', '测试订单作废')->call('voidCompleted')->assertHasNoErrors();

        $voided = $voidOrder->fresh();
        $this->assertSame('cancelled', $voided->status);
        $this->assertSame('测试订单作废', $voided->cancellation_reason);
        $this->assertNull($voided->occurred_on);
        $this->assertNull($voided->completed_at);
        $this->assertNull($voided->deleted_at);
        $this->assertSame(0, DB::table('direct_order_commissions')->where('order_id', $voidOrder->id)->where('status', 'active')->count());
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $voidOrder->id)->where('status', 'voided')->count());
        $this->assertSame(0, Reminder::query()->where('order_id', $voidOrder->id)->where('status', 'pending')->count());
        $this->assertDatabaseHas('order_lifecycle_snapshots', ['order_id' => $voidOrder->id, 'action' => 'void_completed']);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'order', 'subject_id' => $voidOrder->id, 'event' => 'voided']);

        ['customer' => $deleteCustomer, 'appointment' => $deleteAppointment] = $this->createArrivedDirectCustomer('删除订单客户');
        $deleteOrder = $this->createPendingOrder($deleteCustomer, $deleteAppointment);
        $this->completeDirectOrder($deleteOrder);

        $deletePage = Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $deleteOrder->id])
            ->call('preview', 'delete_with_effects')
            ->assertSee(__('orders.detail.preview_title').' · '.__('orders.actions.delete_with_effects'))
            ->assertSee(__('orders.preview.fields.will_rollback'))
            ->assertSee(__('orders.preview.fields.will_cancel'))
            ->assertSee(__('orders.preview.fields.will_delete'))
            ->assertSee(__('orders.preview.fields.commission_original'))
            ->assertSee('-₩ 3,000')
            ->assertSee('wire:click="deleteWithEffects"', false);

        $deletePage->set('reasonCode', 'duplicate')->set('reason', '重复录入清理')->call('deleteWithEffects')->assertHasNoErrors();

        $deleted = Order::withTrashed()->findOrFail($deleteOrder->id);
        $this->assertNotNull($deleted->deleted_at);
        $this->assertSame('cancelled', $deleted->status);
        $this->assertSame('重复录入清理', $deleted->deletion_reason);
        $this->assertNull($deleted->occurred_on);
        $this->assertNull($deleted->completed_at);
        $this->assertSame(0, DB::table('direct_order_commissions')->where('order_id', $deleteOrder->id)->where('status', 'active')->count());
        $this->assertSame(0, Reminder::query()->where('order_id', $deleteOrder->id)->where('status', 'pending')->count());
        $this->assertDatabaseHas('order_lifecycle_snapshots', ['order_id' => $deleteOrder->id, 'action' => 'delete_with_effects']);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'order', 'subject_id' => $deleteOrder->id, 'event' => 'deleted']);
    }

    public function test_cancelled_order_reopen_delete_with_effects_and_deleted_default_restore(): void
    {
        ['customer' => $customer, 'appointment' => $appointment] = $this->createArrivedDirectCustomer('取消重开回收站客户');
        $order = $this->createPendingOrder($customer, $appointment);

        $page = Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->assertSee(__('orders.detail.pending_first_hint'))
            ->assertSee('wire:click="cancel"', false);

        // 原因码与原因校验
        $page->set('reasonCode', 'bogus')->set('reason', '无效原因类型')->call('cancel')
            ->assertHasErrors('reasonCode');
        $this->assertSame('pending', $order->fresh()->status);
        $page->set('reasonCode', 'other')->set('reason', '')->call('cancel')
            ->assertHasErrors('reason');
        $this->assertSame('pending', $order->fresh()->status);

        $page->set('reasonCode', 'duplicate')->set('reason', '重复录入')->call('cancel')->assertHasNoErrors();
        $cancelled = $order->fresh();
        $this->assertSame('cancelled', $cancelled->status);
        $this->assertSame('重复录入', $cancelled->cancellation_reason);
        $this->assertNull($cancelled->deleted_at);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'order', 'subject_id' => $order->id, 'event' => 'cancelled']);
        $cancelAudit = DB::table('activity_log')
            ->where('log_name', 'order')
            ->where('subject_id', $order->id)
            ->where('event', 'cancelled')
            ->latest('id')
            ->value('properties');
        $this->assertStringContainsString('"reason_code":"duplicate"', (string) $cancelAudit);

        // 已取消：重新打开 + 删除订单（组合开关开启时优先使用一键删除预览）
        $cancelledPage = Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->assertSee(__('orders.detail.cancel_info'))
            ->assertSee('重复录入')
            ->assertSee(__('orders.actions.reopen'))
            ->assertSee(__('orders.actions.delete_with_effects'))
            ->assertSee('wire:click="reopen"', false)
            ->assertSee('wire:click="preview(\'delete_with_effects\')"', false)
            ->assertDontSee('wire:click="softDelete"', false);

        $cancelledPage->call('preview', 'delete_with_effects')
            ->assertSee(__('orders.preview.fields.previous_status'))
            ->assertSee(__('orders.statuses.cancelled'))
            ->assertSee(__('orders.preview.fields.will_delete'))
            ->assertDontSee(__('orders.preview.fields.will_cancel'))
            ->assertDontSee(__('orders.preview.fields.will_rollback'))
            ->assertSee('wire:click="deleteWithEffects"', false);

        $cancelledPage->set('reasonCode', 'duplicate')->set('reason', '重复订单清理')->call('deleteWithEffects')->assertHasNoErrors();
        $trashed = Order::withTrashed()->findOrFail($order->id);
        $this->assertNotNull($trashed->deleted_at);
        $this->assertSame('cancelled', $trashed->status);
        $this->assertSame('重复订单清理', $trashed->deletion_reason);
        $this->assertSame('重复录入', $trashed->cancellation_reason);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'order', 'subject_id' => $order->id, 'event' => 'deleted']);

        // 已删除：默认恢复为已取消，不自动重算提成或提醒
        $deletedPage = Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->assertSee(__('orders.detail.deleted_actions_hint'))
            ->assertSee(__('orders.detail.deleted_info'))
            ->assertSee('重复订单清理')
            ->assertSee(__('orders.actions.restore'))
            ->assertSee('wire:click="restore"', false)
            ->assertDontSee('wire:click="preview(\'restore_original\')"', false)
            ->assertDontSee('data-test="action-reason"', false);

        $deletedPage->call('restore')->assertHasNoErrors();
        $restored = Order::withTrashed()->findOrFail($order->id);
        $this->assertNull($restored->deleted_at);
        $this->assertSame('cancelled', $restored->status);
        $this->assertNull($restored->deletion_reason);
        $this->assertDatabaseCount('direct_order_commissions', 0);
        $this->assertDatabaseCount('reminders', 0);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'order', 'subject_id' => $order->id, 'event' => 'restored']);

        // 恢复后重新打开：原因必填
        $reopenPage = Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->assertSee(__('orders.detail.cancelled_hint'))
            ->assertSee(__('orders.actions.reopen'));
        $reopenPage->set('reasonCode', 'other')->set('reason', '')->call('reopen')->assertHasErrors('reason');
        $this->assertSame('cancelled', $order->fresh()->status);
        $reopenPage->set('reasonCode', 'other')->set('reason', '确认客户仍需继续办理')->call('reopen')->assertHasNoErrors();
        $reopened = $order->fresh();
        $this->assertSame('pending', $reopened->status);
        $this->assertNull($reopened->cancelled_at);
        $this->assertNull($reopened->cancellation_reason);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'order', 'subject_id' => $order->id, 'event' => 'reopened']);
    }

    public function test_deleted_order_with_snapshot_restores_original_completion_after_preview(): void
    {
        $this->saveDirectRate();
        ['customer' => $customer, 'appointment' => $appointment] = $this->createArrivedDirectCustomer('回收站恢复原状态客户');
        $order = $this->createPendingOrder($customer, $appointment);
        $this->completeDirectOrder($order);

        Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->set('reasonCode', 'misentry')->set('reason', '回退待核对')->call('rollbackCompleted')->assertHasNoErrors();
        Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->set('reasonCode', 'misentry')->set('reason', '客户取消')->call('cancel')->assertHasNoErrors();
        Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->set('reasonCode', 'duplicate')->set('reason', '误录清理')->call('deleteWithEffects')->assertHasNoErrors();

        $trashed = Order::withTrashed()->findOrFail($order->id);
        $this->assertNotNull($trashed->deleted_at);
        $this->assertSame('cancelled', $trashed->status);

        $page = Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->assertSee(__('orders.detail.deleted_actions_hint'))
            ->assertSee(__('orders.detail.deleted_snapshot_hint'))
            ->assertSee(__('orders.detail.snapshot_original_record', ['occurred_on' => '2026-09-20', 'amount_krw' => '100,000']))
            ->assertSee(__('orders.actions.restore'))
            ->assertSee(__('orders.actions.restore_original'))
            ->assertSee('wire:click="restore"', false)
            ->assertSee('wire:click="preview(\'restore_original\')"', false)
            ->assertDontSee('wire:click="preview(\'restore_completion\')"', false)
            ->assertSee('data-test="action-reason"', false);

        $page->call('preview', 'restore_original')
            ->assertSee(__('orders.detail.preview_title').' · '.__('orders.actions.restore_original'))
            ->assertSee(__('orders.preview.fields.deleted'))
            ->assertSee(__('orders.preview.fields.previous_status'))
            ->assertSee(__('orders.statuses.cancelled'))
            ->assertSee(__('orders.preview.fields.original_status'))
            ->assertSee(__('orders.statuses.completed'))
            ->assertSee(__('orders.preview.fields.occurred_on_expected'))
            ->assertSee('2026-09-20')
            ->assertSee(__('orders.preview.fields.amount_krw'))
            ->assertSee('₩ 100,000')
            ->assertSee(__('orders.preview.fields.commission_original'))
            ->assertSee(__('orders.preview.fields.commission_expected'))
            ->assertSee('₩ 3,000')
            ->assertSee(__('orders.detail.snapshot_diff_same'))
            ->assertSee('wire:click="restoreCompletion"', false);

        // “其他”未填写说明：拦截，订单保持删除状态
        $page->set('reasonCode', 'other')->set('reason', '')->call('restoreCompletion')->assertHasErrors('reason');
        $this->assertNotNull(Order::withTrashed()->findOrFail($order->id)->deleted_at);

        $page->set('reasonCode', 'misentry')->set('reason', '核对快照后恢复原完成状态')->call('restoreCompletion')->assertHasNoErrors();

        $restored = Order::withTrashed()->findOrFail($order->id);
        $this->assertNull($restored->deleted_at);
        $this->assertNull($restored->deletion_reason);
        $this->assertNull($restored->cancellation_reason);
        $this->assertSame('completed', $restored->status);
        $this->assertSame('2026-09-20', $restored->occurred_on?->toDateString());
        $this->assertSame('2026-09-20', $restored->completed_on?->toDateString());
        $this->assertSame('2026-09-25 10:00:00', $restored->completed_at?->format('Y-m-d H:i:s'));
        $this->assertSame('datetime', $restored->completion_precision);
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count());
        $this->assertDatabaseHas('direct_order_commissions', [
            'order_id' => $order->id,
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
        $this->assertDatabaseHas('activity_log', ['log_name' => 'order', 'subject_id' => $order->id, 'event' => 'restored_original']);
        $restoreSnapshot = DB::table('order_lifecycle_snapshots')
            ->where('order_id', $order->id)
            ->where('action', 'restore_original')
            ->first();
        $this->assertNotNull($restoreSnapshot);
        $this->assertNotNull($restoreSnapshot->restored_from_snapshot_id);
    }

    public function test_order_reminders_show_real_statuses_and_unknown_fallback(): void
    {
        ['customer' => $customer, 'appointment' => $appointment] = $this->createArrivedDirectCustomer('提醒状态客户');
        $order = $this->createPendingOrder($customer, $appointment);
        $statuses = ['pending', 'completed', 'cancelled', 'snoozed', 'transferred', 'escalated'];
        foreach ($statuses as $index => $status) {
            Reminder::query()->create([
                'customer_id' => $customer->id,
                'order_id' => $order->id,
                'appointment_id' => $appointment->id,
                'assigned_to' => $this->owner->id,
                'source_type' => 'system',
                'reminder_type' => 'post_treatment',
                'title' => '提醒状态-'.$status,
                'due_at' => CarbonImmutable::parse('2026-10-0'.($index + 1).' 09:00:00'),
                'status' => $status,
                'notification_status' => 'pending',
                'dedupe_key' => hash('sha256', 'reminder-status-'.$order->id.'-'.$status),
            ]);
        }

        $page = Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id]);

        foreach (['pending', 'completed', 'cancelled', 'snoozed', 'transferred'] as $status) {
            $page->assertSee('data-reminder-status="'.$status.'"', false);
            if (Lang::has('reminders.statuses.'.$status)) {
                $page->assertSee(__('reminders.statuses.'.$status));
                $page->assertSee('data-reminder-status="'.$status.'">'.__('reminders.statuses.'.$status).'</span>', false);
            }
        }

        $unknownLabel = Lang::has('reminders.statuses.unknown')
            ? __('reminders.statuses.unknown', ['status' => 'escalated'])
            : __('orders.detail.reminder_unknown_status', ['status' => 'escalated']);
        $page->assertSee('data-reminder-status="escalated"', false)
            ->assertSee('data-reminder-status="escalated">'.$unknownLabel.'</span>', false)
            ->assertSee('crm-pill tone-red" data-test="reminder-status" data-reminder-status="cancelled"', false)
            ->assertSee('crm-pill tone-blue" data-test="reminder-status" data-reminder-status="snoozed"', false)
            ->assertSee('crm-pill tone-blue" data-test="reminder-status" data-reminder-status="transferred"', false)
            ->assertSee('crm-pill tone-green" data-test="reminder-status" data-reminder-status="completed"', false)
            ->assertSee('crm-pill tone-amber" data-test="reminder-status" data-reminder-status="pending"', false);
    }

    public function test_order_action_pages_render_chinese_and_korean_labels_without_raw_keys(): void
    {
        $this->saveDirectRate();
        ['customer' => $customer, 'appointment' => $appointment] = $this->createArrivedDirectCustomer('本地化客户');
        $order = $this->createPendingOrder($customer, $appointment);

        // 中文待完成页：关键文案来自翻译文件，不输出 raw key
        Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->assertSee('订单操作')
            ->assertSee('该单尚未正式完成，请核对消费日、凭证与到院后确认完成。')
            ->assertSee('确认完成订单')
            ->assertSee('确认完成')
            ->assertSee('沟通截图或结算小票合计至少需要上传 1 个。')
            ->assertSee('原因类型')
            ->assertSee('其他')
            ->assertDontSee('orders.detail.')
            ->assertDontSee('orders.actions.')
            ->assertDontSee('orders.preview.')
            ->assertDontSee('orders.errors.')
            ->assertDontSee('orders.reasons.')
            ->assertDontSee('order_lifecycle.')
            ->assertDontSee('reminders.statuses.');

        $this->completeDirectOrder($order);

        $koAdmin = User::factory()->superAdmin()->withTwoFactor()->create([
            'name' => '주문 작업 관리자',
            'preferred_locale' => 'ko_KR',
        ]);
        app()->setLocale('ko_KR');

        $koPage = Livewire::actingAs($koAdmin)->test(OrderDetail::class, ['order' => $order->id])
            ->assertSee('주문 작업')
            ->assertSee(__('orders.actions.rollback_completed'))
            ->assertSee(__('orders.actions.void_completed'))
            ->assertSee(__('orders.actions.delete_with_effects'))
            ->assertSee(__('orders.detail.edit_completed'))
            ->assertDontSee('订单操作')
            ->assertDontSee('撤销完成')
            ->assertDontSee('作废订单')
            ->assertDontSee('orders.detail.')
            ->assertDontSee('orders.actions.')
            ->assertDontSee('orders.preview.')
            ->assertDontSee('orders.errors.')
            ->assertDontSee('orders.reasons.')
            ->assertDontSee('order_lifecycle.')
            ->assertDontSee('reminders.statuses.');

        $koPage->call('preview', 'rollback_completed')
            ->assertSee(__('orders.detail.preview_title').' · '.__('orders.actions.rollback_completed'))
            ->assertSee(__('orders.preview.fields.commission_original'))
            ->assertSee(__('orders.preview.fields.commission_delta'))
            ->assertSee(__('orders.preview.fields.reminder_count'))
            ->assertSee(__('orders.preview.fields.will_rollback'))
            ->assertSee(__('orders.detail.preview_confirm'))
            ->assertDontSee('原有效提成')
            ->assertDontSee('提成差额')
            ->assertDontSee('关联提醒数量')
            ->assertDontSee('确认执行');

        app()->setLocale((string) config('app.locale'));
    }

    public function test_stale_confirmation_after_preview_is_rejected_without_partial_writes(): void
    {
        $this->saveDirectRate();
        ['customer' => $customer, 'appointment' => $appointment] = $this->createArrivedDirectCustomer('过期预览客户');
        $order = $this->createPendingOrder($customer, $appointment);
        $this->completeDirectOrder($order);

        $page = Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->call('preview', 'rollback_completed')
            ->assertSee('wire:click="rollbackCompleted"', false);

        // 预览之后订单被其他操作更新：确认时必须重新校验版本
        Order::query()->whereKey($order->id)->update(['updated_at' => CarbonImmutable::parse('2026-09-25 10:00:05')]);

        $page->set('reasonCode', 'test')->set('reason', '旧版本预览提交')->call('rollbackCompleted')->assertHasNoErrors();

        $fresh = $order->fresh();
        $this->assertSame('completed', $fresh->status);
        $this->assertSame('2026-09-20', $fresh->occurred_on?->toDateString());
        $this->assertSame('2026-09-25 10:00:00', $fresh->completed_at?->format('Y-m-d H:i:s'));
        $this->assertDatabaseMissing('order_lifecycle_snapshots', ['order_id' => $order->id, 'action' => 'rollback_completed']);
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count());
        $this->assertSame(2, Reminder::query()->where('order_id', $order->id)->where('status', 'pending')->count());
        $this->assertDatabaseMissing('activity_log', ['log_name' => 'order', 'subject_id' => $order->id, 'event' => 'completion_rolled_back']);
    }

    private function saveDirectRate(int $rateBps = 300, string $effectiveFrom = '2026-09-01'): void
    {
        $this->actingAs($this->admin);
        app(DirectCommissionConfigurationGateway::class)->saveRate(
            rateBps: $rateBps,
            effectiveFrom: CarbonImmutable::parse($effectiveFrom),
            effectiveUntil: null,
            reason: '订单操作测试费率',
            actorId: $this->admin->id,
            ipAddress: null,
        );
    }

    /**
     * @return array{customer: Customer, appointment: Appointment}
     */
    private function createArrivedDirectCustomer(string $name, string $arrivedOn = '2026-09-20'): array
    {
        $manager = app(CustomerProfileManager::class);
        $channelId = (int) DB::table('direct_customer_channels')->where('code', 'wechat')->value('id');
        $customerId = $manager->create(
            profile: new CustomerProfileData(
                name: $name,
                gender: null,
                birthDate: CarbonImmutable::parse('1990-01-01'),
                sourceAgentId: null,
                contactValue: '1380000'.random_int(1000, 9999),
                identityDocument: 'P'.random_int(100000, 999999),
                projectIntention: '皮肤管理',
                notes: '订单操作测试客户',
                sourceType: 'direct',
                directChannelId: $channelId,
            ),
            institutionId: $this->institution->id,
            arrivalAt: CarbonImmutable::parse($arrivedOn.' 10:00'),
            translatorName: null,
            actorId: $this->admin->id,
            ownerId: $this->owner->id,
            confirmedCode: $manager->previewDirectCode(),
            automaticCode: true,
            ipAddress: null,
        );
        $arrived = CustomerStatus::query()->where('key', 'arrived')->firstOrFail();
        Customer::query()->whereKey($customerId)->update([
            'current_status_id' => $arrived->id,
            'arrived_at' => CarbonImmutable::parse($arrivedOn.' 10:00'),
            'treatment_completed_at' => null,
        ]);
        DB::table('appointments')->where('customer_id', $customerId)->update([
            'status' => 'arrived',
            'arrived_at' => CarbonImmutable::parse($arrivedOn.' 10:00'),
        ]);

        return [
            'customer' => Customer::query()->findOrFail($customerId),
            'appointment' => Appointment::query()->where('customer_id', $customerId)->firstOrFail(),
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createPendingOrder(Customer $customer, ?Appointment $appointment, array $overrides = []): Order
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
            'owner_id' => $this->owner->id,
            ...$overrides,
        ]);
    }

    private function completeDirectOrder(Order $order, string $occurredOn = '2026-09-20', string $reason = '首次确认完成'): void
    {
        $this->actingAs($this->admin);
        $workspace = app(OrderManagementWorkspace::class);
        $detail = $workspace->detail($order->id);
        $workspace->completeExisting(new OrderActionData(
            orderId: $order->id,
            expectedVersion: (string) ($detail['version'] ?? ''),
            requestId: (string) Str::uuid(),
            reasonCode: 'misentry',
            reason: $reason,
            actorId: $this->admin->id,
            ipAddress: null,
            occurredOn: $occurredOn,
            evidence: [new OrderEvidenceUploadData(
                type: 'communication_screenshot',
                originalName: 'proof.png',
                mimeType: 'image/png',
                contents: 'proof-image-bytes',
            )],
        ));
    }

    private function createAgent(): Agent
    {
        return Agent::query()->firstOrCreate(
            ['code' => 'UI-TEST-AGENT'],
            [
                'agent_type_code_id' => AgentTypeCode::query()->where('code', 'JG')->value('id') ?? AgentTypeCode::query()->firstOrFail()->id,
                'name' => 'UI 测试代理商',
                'cooperation_started_on' => '2026-01-01',
                'cooperation_status' => 'active',
            ],
        );
    }
}
