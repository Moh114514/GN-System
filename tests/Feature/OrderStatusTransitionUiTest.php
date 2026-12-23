<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\Config\Infrastructure\Models\Institution;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Customer\Infrastructure\Models\CustomerStatus;
use App\Modules\Order\Application\Data\OrderActionData;
use App\Modules\Order\Application\Data\OrderEvidenceUploadData;
use App\Modules\Order\Application\Services\OrderManagementWorkspace;
use App\Modules\Order\Infrastructure\Models\Appointment;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Order\Presentation\Livewire\OrderDetail;
use App\Modules\Settlement\Application\Contracts\DirectCommissionConfigurationGateway;
use App\Modules\Settlement\Infrastructure\Models\OrderCommission;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

final class OrderStatusTransitionUiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $owner;

    private Institution $institution;

    private int $sequence = 0;

    private ?int $agentId = null;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        CarbonImmutable::setTestNow('2026-12-10 10:00:00');
        Carbon::setTestNow('2026-12-10 10:00:00');
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $this->admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->owner = User::factory()->create(['name' => '状态更正面板负责人']);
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
        parent::tearDown();
    }

    public function test_unified_status_panel_completes_pending_order_with_evidence(): void
    {
        [$customer, $appointment] = $this->arrivedCustomer('面板首次完成客户', '2026-12-05');
        $order = $this->pendingOrder($customer, $appointment);

        $component = Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->assertSee(__('orders.detail.status_panel_title'))
            ->assertSee('data-test="status-transition-panel"', false)
            ->assertSee('data-test="status-target-select"', false)
            ->assertSee(__('orders.detail.direct_payment_gap_title'))
            ->assertSee('data-test="status-direct-warning"', false)
            ->assertSee(__('orders.detail.complete_panel_title'));

        $component->set('targetStatus', 'completed')
            ->assertSee('data-test="status-transition-form"', false)
            ->assertSee('data-test="status-change-submit"', false)
            ->assertSet('selectedAppointmentId', (string) $appointment->id)
            ->assertSet('occurredOn', '2026-12-05')
            ->set('reasonCode', 'other')
            ->set('reason', '客服核对后通过统一入口完成')
            ->set('communicationScreenshots', [UploadedFile::fake()->image('proof.png')])
            ->call('changeOrderStatus')
            ->assertHasNoErrors();

        $completed = $order->fresh();
        $this->assertSame($order->id, $completed->id);
        $this->assertSame('completed', $completed->status);
        $this->assertSame('2026-12-05', $completed->occurred_on?->toDateString());
        $this->assertSame((int) $appointment->id, (int) $completed->appointment_id);
        $this->assertDatabaseHas('direct_order_commissions', [
            'order_id' => $order->id,
            'owner_id' => $this->owner->id,
            'status' => 'active',
            'rate_bps' => 300,
            'commission_amount_krw' => 3000,
        ]);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'completed_existing',
        ]);
        $this->assertDatabaseHas('order_evidence_files', [
            'order_id' => $order->id,
            'original_name' => 'proof.png',
        ]);
    }

    public function test_panel_uses_unique_matching_arrival_and_never_customer_profile_arrival(): void
    {
        // Customer profile was updated on 12-05, but the only real arrival
        // record is 12-04; the panel must recommend the arrival record.
        [$customer, $appointment] = $this->arrivedCustomer('唯一到院匹配客户', '2026-12-04', '2026-12-05');
        $order = $this->pendingOrder($customer, null);

        $component = Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->set('targetStatus', 'completed')
            ->assertSee(__('orders.detail.appointment_unique_match'))
            ->assertSet('selectedAppointmentId', (string) $appointment->id)
            ->assertSet('occurredOn', '2026-12-04')
            ->set('reasonCode', 'misentry')
            ->set('reason', '补全历史到院后完成')
            ->set('communicationScreenshots', [UploadedFile::fake()->image('proof.png')])
            ->call('changeOrderStatus')
            ->assertHasNoErrors();

        $completed = $order->fresh();
        $this->assertSame('completed', $completed->status);
        $this->assertSame('2026-12-04', $completed->occurred_on?->toDateString());
        $this->assertSame((int) $appointment->id, (int) $completed->appointment_id);
        $this->assertSame('2026-12-05', $customer->fresh()->arrived_at?->toDateString());
        $this->assertSame(1, Appointment::query()->where('customer_id', $customer->id)->count());
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'appointment_associated',
        ]);
    }

    public function test_panel_backfills_real_arrival_when_no_record_exists(): void
    {
        [$customer, $appointment] = $this->arrivedCustomer('无预约补录客户', '2026-12-04', '2026-12-05');
        // Remove the arrival record created by the helper: the order has no
        // usable appointment, but the customer profile still shows 12-05.
        $appointment->delete();
        $order = $this->pendingOrder($customer, null);

        $component = Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->set('targetStatus', 'completed')
            ->assertSee(__('orders.detail.appointment_no_match'))
            ->assertSee('data-test="status-appointment"', false)
            ->assertSet('selectedAppointmentId', '')
            ->set('reasonCode', 'misentry')
            ->set('reason', '核对聊天记录后补录真实到院时间')
            ->set('occurredOn', '2026-12-04')
            ->set('appointmentArrivedAt', '2026-12-04T09:30')
            ->set('communicationScreenshots', [UploadedFile::fake()->image('proof.png')])
            ->call('changeOrderStatus')
            ->assertHasNoErrors();

        $completed = $order->fresh();
        $this->assertSame('completed', $completed->status);
        $this->assertSame('2026-12-04', $completed->occurred_on?->toDateString());
        $created = Appointment::query()->where('customer_id', $customer->id)->sole();
        $this->assertSame((int) $created->id, (int) $completed->appointment_id);
        $this->assertSame('completed', $created->status);
        $this->assertSame('2026-12-04', $created->arrived_at?->setTimezone('Asia/Shanghai')->toDateString());
        $this->assertSame('09:30', $created->arrived_at?->setTimezone('Asia/Shanghai')->format('H:i'));
        $this->assertSame('2026-12-05', $customer->fresh()->arrived_at?->toDateString());
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'appointment_backfilled',
        ]);
    }

    public function test_panel_requires_employee_selection_when_multiple_arrivals_match(): void
    {
        [$customer, $first] = $this->arrivedCustomer('多次到访客户', '2026-12-04', '2026-12-05');
        $second = Appointment::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institution->id,
            'owner_id' => $this->owner->id,
            'status' => 'arrived',
            'arrived_at' => CarbonImmutable::parse('2026-12-04 15:00:00'),
            'scheduled_at' => CarbonImmutable::parse('2026-12-04 15:00:00'),
        ]);
        $order = $this->pendingOrder($customer, null);

        $component = Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->set('targetStatus', 'completed')
            ->set('occurredOn', '2026-12-04')
            ->assertSee(__('orders.detail.appointment_multiple_matches'))
            ->assertSet('selectedAppointmentId', '')
            ->set('reasonCode', 'misentry')
            ->set('reason', '多次到访需人工选择')
            ->set('communicationScreenshots', [UploadedFile::fake()->image('proof.png')])
            ->call('changeOrderStatus')
            ->assertHasErrors('appointment');

        $this->assertSame('pending', $order->fresh()->status);

        $component->set('selectedAppointmentId', (string) $second->id)
            ->call('changeOrderStatus')
            ->assertHasNoErrors();

        $completed = $order->fresh();
        $this->assertSame('completed', $completed->status);
        $this->assertSame((int) $second->id, (int) $completed->appointment_id);
        $this->assertNotSame((int) $first->id, (int) $completed->appointment_id);
    }

    public function test_locked_order_shows_lock_reason_and_cannot_submit_transition(): void
    {
        [$customer, $appointment] = $this->arrivedCustomer('已锁定面板客户', '2026-12-05');
        $order = $this->pendingOrder($customer, $appointment);
        DB::table('settlement_adjustments')->insert([
            'agent_id' => $this->agentId(),
            'source_order_id' => $order->id,
            'order_commission_id' => null,
            'original_settlement_id' => null,
            'target_settlement_id' => null,
            'adjustment_key' => 'ui-status-lock-'.$order->id,
            'eligible_period_start' => '2026-12-01',
            'consumption_delta_krw' => 0,
            'commission_delta_krw' => 0,
            'reason' => '面板锁定测试',
            'created_by' => $this->admin->id,
            'snapshot' => '{}',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->assertSee(__('orders.detail.status_locked_title'))
            ->assertSee(__('settlements.errors.order_in_settlement'))
            ->assertSee('data-test="status-transition-locked"', false)
            ->assertDontSee('data-test="status-target-select"', false)
            ->set('targetStatus', 'completed')
            ->set('reasonCode', 'other')
            ->set('reason', '锁定单尝试提交')
            ->call('changeOrderStatus')
            ->assertHasErrors('targetStatus');

        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_panel_rolls_back_with_association_and_reconfirms_preserving_first_time(): void
    {
        [$customer, $appointment] = $this->arrivedCustomer('回退关联客户', '2026-12-05');
        $order = $this->pendingOrder($customer, $appointment);
        $this->completeOrder($order);
        $firstCompletedAt = $order->fresh()->completed_at?->format('Y-m-d H:i:s');
        // Simulate a legacy completed row that lost its appointment link.
        DB::table('orders')->where('id', $order->id)->update(['appointment_id' => null]);

        $component = Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->set('targetStatus', 'pending')
            ->assertSee(__('orders.detail.appointment_unique_match'))
            ->assertSet('selectedAppointmentId', (string) $appointment->id)
            ->set('reasonCode', 'misentry')
            ->set('reason', '缺预约历史单关联后回退')
            ->call('changeOrderStatus')
            ->assertHasNoErrors();

        $rolledBack = $order->fresh();
        $this->assertSame('pending', $rolledBack->status);
        $this->assertNull($rolledBack->completed_at);
        $this->assertSame((int) $appointment->id, (int) $rolledBack->appointment_id);
        $this->assertDatabaseHas('order_lifecycle_snapshots', ['order_id' => $order->id, 'action' => 'rollback_completed']);
        $snapshot = DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->latest('id')->first();
        $payload = json_decode((string) $snapshot->snapshot, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame((int) $appointment->id, (int) ($payload['order']['appointment_id'] ?? 0));

        $component->set('targetStatus', 'completed')
            ->set('reasonCode', 'misentry')
            ->set('reason', '核对后重新确认')
            ->call('changeOrderStatus')
            ->assertHasNoErrors();

        $restored = $order->fresh();
        $this->assertSame('completed', $restored->status);
        $this->assertSame($firstCompletedAt, $restored->completed_at?->format('Y-m-d H:i:s'));
        $this->assertSame(1, Order::query()->whereKey($order->id)->count());
        $this->assertDatabaseHas('order_lifecycle_snapshots', ['order_id' => $order->id, 'action' => 'reconfirmed']);
        $this->assertDatabaseHas('direct_order_commissions', [
            'order_id' => $order->id,
            'status' => 'active',
            'rate_bps' => 300,
            'commission_amount_krw' => 3000,
        ]);
    }

    public function test_panel_cancels_then_restores_completion_and_blocks_legacy_without_snapshot(): void
    {
        [$customer, $appointment] = $this->arrivedCustomer('取消恢复面板客户', '2026-12-05');
        $order = $this->pendingOrder($customer, $appointment);
        $this->completeOrder($order);
        $firstCompletedAt = $order->fresh()->completed_at?->format('Y-m-d H:i:s');

        $component = Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $order->id])
            ->set('targetStatus', 'cancelled')
            ->set('reasonCode', 'other')
            ->set('reason', '客户取消后改为已完成')
            ->call('changeOrderStatus')
            ->assertHasNoErrors();

        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertDatabaseHas('order_lifecycle_snapshots', ['order_id' => $order->id, 'action' => 'void_completed']);

        $component->set('targetStatus', 'completed')
            ->assertSee(__('orders.detail.status_selected_target', ['status' => __('orders.statuses.completed')]))
            ->set('reasonCode', 'other')
            ->set('reason', '确认恢复到原完成状态')
            ->call('changeOrderStatus')
            ->assertHasNoErrors();

        $restored = $order->fresh();
        $this->assertSame('completed', $restored->status);
        $this->assertSame($firstCompletedAt, $restored->completed_at?->format('Y-m-d H:i:s'));
        $this->assertDatabaseHas('order_lifecycle_snapshots', ['order_id' => $order->id, 'action' => 'restore_completion']);
        $this->assertDatabaseHas('direct_order_commissions', [
            'order_id' => $order->id,
            'status' => 'active',
            'rate_bps' => 300,
            'commission_amount_krw' => 3000,
        ]);

        // Legacy: rollback audit exists but the snapshot row is missing.
        [$legacyCustomer, $legacyAppointment] = $this->arrivedCustomer('历史无快照客户', '2026-12-05');
        $legacyOrder = $this->pendingOrder($legacyCustomer, $legacyAppointment);
        $this->completeOrder($legacyOrder);
        $workspace = app(OrderManagementWorkspace::class);
        $workspace->rollbackCompleted(
            $legacyOrder->id,
            $this->admin->id,
            '制造历史无快照场景',
            null,
            (string) $legacyOrder->fresh()->updated_at?->format('Y-m-d H:i:s'),
            (string) Str::uuid(),
            'misentry',
        );
        DB::table('order_lifecycle_snapshots')->where('order_id', $legacyOrder->id)->delete();
        $workspace->cancel(
            $legacyOrder->id,
            $this->admin->id,
            '历史单取消',
            null,
            (string) $legacyOrder->fresh()->updated_at?->format('Y-m-d H:i:s'),
            (string) Str::uuid(),
            'other',
        );
        $legacyOrder->refresh();
        $this->assertSame('cancelled', $legacyOrder->status);

        $legacyComponent = Livewire::actingAs($this->admin)->test(OrderDetail::class, ['order' => $legacyOrder->id])
            ->set('targetStatus', 'completed')
            ->assertSee(__('orders.detail.status_legacy_inspector_title'))
            ->assertSee(__('order_lifecycle.errors.legacy_completion_manual_review'))
            ->assertSee('data-test="status-legacy-inspector"', false)
            ->assertDontSee('data-test="status-change-submit"', false)
            ->set('reasonCode', 'other')
            ->set('reason', '历史无快照仍尝试完成')
            ->call('changeOrderStatus')
            ->assertHasErrors('targetStatus');

        $this->assertSame('cancelled', $legacyOrder->fresh()->status);
        $this->assertSame(0, OrderCommission::query()->where('order_id', $legacyOrder->id)->count());
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    private function saveDirectRate(): void
    {
        app(DirectCommissionConfigurationGateway::class)->saveRate(
            rateBps: 300,
            effectiveFrom: CarbonImmutable::parse('2026-11-20'),
            effectiveUntil: null,
            reason: '状态更正面板测试费率',
            actorId: $this->admin->id,
            ipAddress: null,
        );
    }

    private function agentId(): int
    {
        if ($this->agentId !== null) {
            return $this->agentId;
        }
        $agent = Agent::query()->create([
            'agent_type_code_id' => AgentTypeCode::query()->where('code', 'JG')->value('id') ?? AgentTypeCode::query()->firstOrFail()->id,
            'code' => 'STATUS-UI-AGENT',
            'name' => '状态更正面板测试代理商',
            'cooperation_started_on' => '2026-01-01',
            'cooperation_status' => 'active',
        ]);

        return $this->agentId = (int) $agent->id;
    }

    /**
     * @return array{0: Customer, 1: Appointment}
     */
    private function arrivedCustomer(string $name, string $arrivedOn, ?string $customerArrivedOn = null): array
    {
        $this->sequence++;
        $channelId = (int) DB::table('direct_customer_channels')->where('code', 'wechat')->value('id');
        if ($channelId === 0) {
            $channelId = (int) DB::table('direct_customer_channels')->value('id');
        }
        $arrivedStatus = CustomerStatus::query()->where('key', 'arrived')->firstOrFail();
        $profileDate = $customerArrivedOn ?? $arrivedOn;
        $customer = Customer::query()->create([
            'code' => 'STATUS-UI-'.$this->sequence,
            'name' => $name,
            'source_type' => 'direct',
            'direct_channel_id' => $channelId,
            'owner_id' => $this->owner->id,
            'current_status_id' => $arrivedStatus->id,
            'arrived_at' => CarbonImmutable::parse($profileDate.' 10:00:00'),
        ]);
        $appointment = Appointment::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institution->id,
            'owner_id' => $this->owner->id,
            'status' => 'arrived',
            'arrived_at' => CarbonImmutable::parse($arrivedOn.' 10:00:00'),
            'scheduled_at' => CarbonImmutable::parse($arrivedOn.' 10:00:00'),
        ]);

        return [$customer, $appointment];
    }

    private function pendingOrder(Customer $customer, ?Appointment $appointment): Order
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
        ]);
    }

    private function completeOrder(Order $order, string $occurredOn = '2026-12-05'): void
    {
        $this->actingAs($this->admin);
        $detail = app(OrderManagementWorkspace::class)->detail($order->id);
        app(OrderManagementWorkspace::class)->completeExisting(new OrderActionData(
            orderId: $order->id,
            expectedVersion: (string) ($detail['version'] ?? ''),
            requestId: (string) Str::uuid(),
            reasonCode: 'misentry',
            reason: '首次确认完成',
            actorId: $this->admin->id,
            ipAddress: null,
            occurredOn: $occurredOn,
            evidence: [new OrderEvidenceUploadData('communication_screenshot', 'proof.png', 'image/png', 'proof-bytes')],
        ));
    }
}
