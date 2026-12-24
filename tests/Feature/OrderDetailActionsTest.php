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

/**
 * Fifth-round order detail regressions: the detail page is driven by the
 * unified status modal and the independent delete/restore entry points; the
 * old persistent action list, reason panel and impact preview UI are gone.
 */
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

    public function test_pending_order_first_completion_uses_modal_requires_evidence_and_creates_effects(): void
    {
        $this->saveDirectRate();
        ['customer' => $customer, 'appointment' => $appointment] = $this->createArrivedDirectCustomer('首次确认客户');
        $order = $this->createPendingOrder($customer, $appointment);

        $component = Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->assertSee('data-test="order-header-actions"', false)
            ->assertSee(__('orders.detail.change_status_action'))
            ->assertSee(__('orders.detail.more_actions'))
            ->assertDontSee('data-test="order-actions"', false)
            ->assertDontSee('id="status-editor"', false)
            ->assertDontSee('data-test="status-reason-section"', false)
            ->assertDontSee(__('orders.detail.status_reason_section_title'));

        // Opening the modal without a target renders only the current status and
        // selectable targets: no reason, arrival, evidence or impact fields.
        $component->call('openStatusModal')
            ->assertSee('data-test="order-status-modal"', false)
            ->assertSee(__('orders.detail.status_panel_title'))
            ->assertSee(__('orders.detail.status_target_picker_hint'))
            ->assertDontSee('data-test="status-reason-section"', false)
            ->assertDontSee('data-test="status-appointment"', false)
            ->assertDontSee('data-test="status-evidence"', false)
            ->assertDontSee('data-test="status-impact"', false);

        $component->call('selectTargetStatus', 'completed')
            ->assertSee('data-test="status-modal-form"', false)
            // Normal first completion has no reason type and reuses the valid
            // arrival record and its expected business date.
            ->assertDontSee('data-test="status-reason-section"', false)
            ->assertDontSee('data-test="status-appointment"', false)
            ->assertSee('data-test="evidence-required-hint"', false)
            ->assertSee(__('orders.detail.evidence_required_hint'));

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertDatabaseCount('direct_order_commissions', 0);
        $this->assertDatabaseCount('reminders', 0);
        $this->assertNull($order->fresh()->completed_at);

        $component->set('occurredOn', '2026-09-20')
            ->call('changeOrderStatus')
            ->assertHasErrors('evidence');
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertDatabaseCount('order_evidence_files', 0);

        $component->set('communicationScreenshots', [UploadedFile::fake()->image('proof.png')])
            ->call('changeOrderStatus')
            ->assertHasNoErrors();

        $completed = $order->fresh();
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
        $firstOperation = DB::table('order_lifecycle_snapshots')
            ->where('order_id', $order->id)
            ->where('action', 'complete_existing')
            ->first();
        $this->assertNotNull($firstOperation);
        $this->assertNull($firstOperation->reason_code);
        $this->assertSame('', (string) $firstOperation->reason);

        // After completion the header offers the unified status/delete entries
        // instead of the old persistent action list.
        Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->assertSee('data-test="change-status-action"', false)
            ->assertSee('data-test="order-more-actions"', false)
            ->assertSee(__('orders.detail.edit_completed'))
            ->assertDontSee('id="status-editor"', false)
            ->assertDontSee(__('orders.detail.completed_actions_hint'));
    }

    public function test_hard_blocked_target_shows_blockers_only_and_rejects_submit_without_writes(): void
    {
        // No direct commission rate is configured: completing this pending
        // direct order is a hard business exception, not a supplementary field.
        ['customer' => $customer, 'appointment' => $appointment] = $this->createArrivedDirectCustomer('缺费率客户');
        $order = $this->createPendingOrder($customer, $appointment);

        $page = Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->assertDontSee(__('settlements.direct_commission.errors.rate_missing'))
            ->assertDontSee('data-test="status-hard-blockers"', false);

        $page->call('openStatusModal')
            ->assertDontSee(__('settlements.direct_commission.errors.rate_missing'))
            ->call('selectTargetStatus', 'completed')
            ->assertSee('data-test="status-hard-blockers"', false)
            ->assertSee(__('settlements.direct_commission.errors.rate_missing'))
            ->assertSee('data-test="status-change-submit"', false)
            ->assertSee('data-allowed="0"', false)
            ->assertDontSee('data-test="status-reason-section"', false)
            ->assertDontSee('data-test="status-appointment"', false)
            ->assertDontSee('data-test="status-evidence"', false)
            ->assertDontSee('data-test="status-impact"', false);

        $page->set('reasonCode', 'misentry')
            ->set('reason', '绕过按钮仍然不可提交')
            ->set('occurredOn', '2026-09-20')
            ->set('communicationScreenshots', [UploadedFile::fake()->image('bypass.png')])
            ->call('changeOrderStatus')
            ->assertHasErrors('targetStatus');

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertDatabaseCount('direct_order_commissions', 0);
        $this->assertDatabaseCount('order_evidence_files', 0);
        $this->assertDatabaseCount('reminders', 0);
        $this->assertDatabaseCount('order_lifecycle_snapshots', 0);
    }

    public function test_completed_order_rollback_and_reconfirmation_preserve_identity_and_first_registration_time(): void
    {
        $this->saveDirectRate();
        ['customer' => $customer, 'appointment' => $appointment] = $this->createArrivedDirectCustomer('回退恢复客户');
        $order = $this->createPendingOrder($customer, $appointment);
        $this->completeDirectOrder($order);

        $page = Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->assertSee('data-test="order-header-actions"', false)
            ->assertSee(__('orders.actions.delete_with_effects'))
            ->assertSee(__('orders.detail.edit_completed'))
            ->assertSee('href="'.route('orders.edit', $order->id).'"', false)
            ->assertDontSee('wire:click="preview(\'rollback_completed\')"', false);

        $page->call('openStatusModal')
            ->call('selectTargetStatus', 'pending')
            ->assertSee('data-test="status-reason-section"', false)
            ->assertSee(__('orders.fields.select'))
            ->assertDontSee('data-test="status-appointment"', false)
            ->assertDontSee('data-test="status-evidence"', false);

        $page->set('reasonCode', 'misentry')
            ->set('reason', '误录回退')
            ->call('changeOrderStatus')
            ->assertHasNoErrors();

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

        // The pending order after a rollback reconfirms via the unified modal:
        // the snapshot is consumed, reasons are required, and the original first
        // registration time must survive.
        $pendingPage = Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->assertSee('data-test="change-status-action"', false)
            ->assertDontSee(__('orders.detail.pending_first_hint'));

        $pendingPage->call('openStatusModal')
            ->call('selectTargetStatus', 'completed')
            ->assertSee('data-test="status-reason-section"', false)
            ->assertSee(__('orders.fields.select'))
            ->assertDontSee('data-test="status-appointment"', false)
            ->assertDontSee('data-test="evidence-required-hint"', false)
            ->assertSee(__('orders.actions.reconfirm'));

        $pendingPage->set('reasonCode', 'misentry')
            ->set('reason', '核对差异后重新确认')
            ->set('occurredOn', '2026-09-20')
            ->call('changeOrderStatus')
            ->assertHasNoErrors();

        $reconfirmed = $order->fresh();
        $this->assertSame('completed', $reconfirmed->status);
        $this->assertSame('2026-09-20', $reconfirmed->occurred_on?->toDateString());
        $this->assertSame('2026-09-20', $reconfirmed->completed_on?->toDateString());
        $this->assertSame('2026-09-25 10:00:00', $reconfirmed->completed_at?->format('Y-m-d H:i:s'));
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count());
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
        $this->assertDatabaseHas('activity_log', ['log_name' => 'order', 'subject_id' => $order->id, 'event' => 'reconfirmed']);
    }

    public function test_flags_off_hide_actions_and_financial_lock_shows_reasons_without_writes(): void
    {
        $this->saveDirectRate();
        ['customer' => $customer, 'appointment' => $appointment] = $this->createArrivedDirectCustomer('锁定与开关客户');
        $order = $this->createPendingOrder($customer, $appointment);
        $this->completeDirectOrder($order);

        config(['order_lifecycle.recovery_enabled' => false, 'order_lifecycle.combined_actions_enabled' => false]);

        Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->assertSee(__('orders.detail.edit_completed'))
            ->assertSee('href="'.route('orders.edit', $order->id).'"', false)
            ->assertDontSee('data-test="change-status-action"', false)
            ->assertDontSee('data-test="order-more-actions"', false)
            ->assertDontSee('data-test="order-actions"', false)
            ->assertDontSee('data-test="lock-reasons"', false)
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

        $lockedPage = Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->assertSee('data-test="lock-reasons"', false)
            ->assertSee('data-test="lock-badge"', false)
            ->assertSee('data-locked="1"', false)
            ->assertSee(__('orders.detail.lock_reasons_title'))
            ->assertSee(__('settlements.errors.order_in_settlement'))
            ->assertSee(__('orders.detail.lock_fact_settlement_adjustments', [
                'count' => 1,
                'periods' => '2026-09-01',
            ]))
            ->assertDontSee('data-test="change-status-action"', false)
            ->assertDontSee('data-test="order-more-actions"', false)
            ->assertDontSee('href="'.route('orders.edit', $order->id).'"', false)
            ->assertDontSee(__('orders.detail.status_reason_section_title'));

        // The locked page is rendered without actions, and a crafted Livewire
        // call cannot change state or write a snapshot/commission effect.
        $lockedPage->set('targetStatus', 'pending')
            ->set('reasonCode', 'misentry')
            ->set('reason', '锁定状态下强行回退')
            ->call('changeOrderStatus')
            ->assertHasErrors('targetStatus');

        $locked = $order->fresh();
        $this->assertSame('completed', $locked->status);
        $this->assertSame('2026-09-20', $locked->occurred_on?->toDateString());
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count());
        $this->assertSame(2, Reminder::query()->where('order_id', $order->id)->where('status', 'pending')->count());
        $this->assertDatabaseMissing('order_lifecycle_snapshots', ['order_id' => $order->id, 'action' => 'rollback_completed']);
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

    public function test_order_detail_renders_chinese_and_korean_labels_without_raw_keys(): void
    {
        $this->saveDirectRate();
        ['customer' => $customer, 'appointment' => $appointment] = $this->createArrivedDirectCustomer('本地化客户');
        $order = $this->createPendingOrder($customer, $appointment);

        Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->assertSee(__('orders.detail.order_info'))
            ->assertSee(__('orders.detail.change_status_action'))
            ->assertSee(__('orders.detail.more_actions'))
            ->assertSee(__('orders.detail.edit_completed'))
            ->assertDontSee('data-test="order-actions"', false)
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
            ->assertSee(__('orders.detail.change_status_action'))
            ->assertSee(__('orders.detail.more_actions'))
            ->assertSee(__('orders.detail.edit_completed'))
            ->assertDontSee('订单详情')
            ->assertDontSee('更改状态')
            ->assertDontSee('更多操作')
            ->assertDontSee('orders.detail.')
            ->assertDontSee('orders.actions.')
            ->assertDontSee('orders.preview.')
            ->assertDontSee('orders.errors.')
            ->assertDontSee('orders.reasons.')
            ->assertDontSee('order_lifecycle.')
            ->assertDontSee('reminders.statuses.');

        $koPage->call('openStatusModal')
            ->assertSee(__('orders.detail.status_panel_title'))
            ->assertSee(__('orders.detail.status_target_picker_hint'))
            ->call('selectTargetStatus', 'pending')
            ->assertSee(__('orders.fields.reason_code'))
            ->assertSee(__('orders.fields.select'))
            ->assertSee(__('order_lifecycle.reasons.misentry'))
            ->assertDontSee('原因类型')
            ->assertDontSee('请选择');

        app()->setLocale((string) config('app.locale'));
    }

    public function test_stale_version_submit_is_rejected_without_partial_writes(): void
    {
        $this->saveDirectRate();
        ['customer' => $customer, 'appointment' => $appointment] = $this->createArrivedDirectCustomer('过期页面客户');
        $order = $this->createPendingOrder($customer, $appointment);
        $this->completeDirectOrder($order);

        $page = Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->call('openStatusModal')
            ->call('selectTargetStatus', 'pending')
            ->set('reasonCode', 'misentry')
            ->set('reason', '旧版本提交');

        // Another operation changes the order before this modal is confirmed.
        Order::query()->whereKey($order->id)->update(['updated_at' => CarbonImmutable::parse('2026-09-25 10:00:05')]);

        $page->call('changeOrderStatus')
            ->assertHasNoErrors()
            ->assertSee(__('order_lifecycle.errors.stale_version'));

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
