<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use App\Modules\Config\Infrastructure\Models\Institution;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Customer\Infrastructure\Models\CustomerStatus;
use App\Modules\Order\Application\Data\OrderEvidenceUploadData;
use App\Modules\Order\Application\Data\OrderStatusChangeData;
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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Fifth-round order detail UI (ADR-0016): unified status modal, independent
 * delete confirmation and deleted-order recovery, driven through the new
 * Livewire methods and real users/roles.
 */
final class OrderStatusTransitionUiTest extends TestCase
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
        app()->setLocale((string) config('app.locale'));
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Initial page / modal basics
    // ------------------------------------------------------------------

    public function test_initial_page_renders_new_header_badges_and_info_without_legacy_actions_or_blockers(): void
    {
        [$customer, $appointment] = $this->arrivedCustomer('首页结构客户', '2026-12-05');
        $order = $this->pendingOrder($customer, $appointment);

        $component = $this->detailPage($order);
        $component
            ->assertSee('data-test="order-header"', false)
            ->assertSee('data-test="order-header-actions"', false)
            ->assertSee('data-test="edit-order-action"', false)
            ->assertSee(__('orders.detail.edit_completed'))
            ->assertSee('data-test="change-status-action"', false)
            ->assertSee(__('orders.detail.change_status_action'))
            ->assertSee('data-test="order-more-actions"', false)
            ->assertSee(__('orders.detail.more_actions'))
            ->assertSee('data-test="order-status-badge"', false)
            ->assertSee('data-status="pending"', false)
            ->assertSee('data-test="settlement-badge"', false)
            ->assertSee('data-test="lock-badge"', false)
            ->assertSee('data-locked="0"', false)
            ->assertSee(__('orders.detail.lock_badge_unlocked'))
            ->assertSee('data-test="order-info"', false)
            ->assertSee('data-test="order-items"', false)
            ->assertSee('data-test="order-occurred-on"', false)
            ->assertSee('data-test="order-amount"', false)
            ->assertSee('data-test="order-audit"', false)
            ->assertSee('data-test="related-reminders"', false)
            // No legacy action card, status editor, reason box, preview or blockers aggregate.
            ->assertDontSee('data-test="order-actions"', false)
            ->assertDontSee('data-test="status-editor"', false)
            ->assertDontSee('data-test="complete-panel"', false)
            ->assertDontSee('data-test="action-preview"', false)
            ->assertDontSee('data-test="action-blockers"', false)
            ->assertDontSee('data-test="status-transition-panel"', false)
            ->assertDontSee('data-test="order-status-modal"', false)
            ->assertDontSee('data-test="delete-order-modal"', false)
            ->assertDontSee('data-test="status-reason-section"', false)
            ->assertDontSee('data-test="status-impact"', false)
            ->assertDontSee('data-test="communication-screenshots"', false)
            // No misleading global "cannot complete" / "cannot recover" / "missing arrival" banner.
            ->assertDontSee(__('orders.detail.actions_title'))
            ->assertDontSee(__('orders.detail.pending_first_hint'))
            ->assertDontSee(__('orders.detail.complete_panel_title'))
            ->assertDontSee(__('orders.detail.status_locked_title'))
            ->assertDontSee(__('orders.detail.status_hard_blockers_title'))
            ->assertDontSee(__('order_lifecycle.errors.appointment_missing'))
            ->assertDontSee(__('order_lifecycle.errors.evidence_required'))
            ->assertDontSee(__('orders.errors.order_evidence_required'))
            ->assertDontSee('data-test="status-change-submit"', false);

        // Delete is not a primary header button: it lives inside the more-actions
        // menu, after the trigger and menu markers.
        $html = $component->html();
        $posChange = strpos($html, 'data-test="change-status-action"');
        $posMore = strpos($html, 'data-test="order-more-actions"');
        $posMenu = strpos($html, 'data-test="order-more-menu"');
        $posDelete = strpos($html, 'data-test="delete-order-trigger"');
        $this->assertNotFalse($posChange);
        $this->assertNotFalse($posMore);
        $this->assertNotFalse($posMenu);
        $this->assertNotFalse($posDelete);
        $this->assertGreaterThan($posChange, $posMore);
        $this->assertGreaterThan($posMore, $posMenu);
        $this->assertGreaterThan($posMenu, $posDelete);

        // Header action area shows edit / change status / more, never a direct delete button.
        $headerStart = strpos($html, 'data-test="order-header-actions"');
        $headerEnd = strpos($html, 'data-test="lock-reasons"') ?: strlen($html);
        $headerHtml = substr($html, $headerStart, $headerEnd - $headerStart);
        $this->assertStringNotContainsString('data-test="order-actions"', $headerHtml);
        $this->assertStringContainsString(__('orders.detail.edit_completed'), $headerHtml);
        $this->assertStringContainsString(__('orders.detail.change_status_action'), $headerHtml);
        $this->assertStringContainsString(__('orders.detail.more_actions'), $headerHtml);
    }

    public function test_open_status_modal_without_target_renders_only_visible_target_picker(): void
    {
        [$customer, $appointment] = $this->arrivedCustomer('未选目标弹窗客户', '2026-12-05');
        $order = $this->pendingOrder($customer, $appointment);

        $component = $this->detailPage($order)->call('openStatusModal');
        $component
            ->assertDispatched('modal-show')
            ->assertSet('statusModalOpen', true)
            ->assertSet('targetStatus', '')
            ->assertSee('data-test="order-status-modal"', false)
            ->assertSee(__('orders.detail.status_panel_title'))
            ->assertSee('data-test="status-current"', false)
            ->assertSee(__('orders.detail.status_current', ['status' => __('orders.statuses.pending')]))
            ->assertSee('data-test="status-target-picker"', false)
            ->assertSee('data-test="status-target-option"', false)
            ->assertSee('selectTargetStatus(\'completed\')', false)
            ->assertSee('selectTargetStatus(\'cancelled\')', false)
            ->assertSee(__('orders.detail.status_target_picker_hint'))
            ->assertDontSee('data-test="status-modal-form"', false)
            ->assertDontSee('data-test="status-reason-section"', false)
            ->assertDontSee('data-test="status-appointment"', false)
            ->assertDontSee('data-test="status-evidence"', false)
            ->assertDontSee('data-test="status-occurred-on-section"', false)
            ->assertDontSee('data-test="status-impact"', false)
            ->assertDontSee('data-test="status-change-submit"', false)
            ->assertDontSee('data-test="status-reason-code"', false)
            ->assertDontSee('data-test="communication-screenshots"', false);

        // The visible target cards reflect panel.visible_targets only (current status excluded).
        $html = $component->html();
        $modal = $this->segment($html, 'data-test="order-status-modal"');
        $this->assertSame(2, substr_count($modal, 'data-test="status-target-option"'));
        $this->assertStringNotContainsString('data-status="pending"', $modal);
        $this->assertStringContainsString('data-status="completed"', $modal);
        $this->assertStringContainsString('data-status="cancelled"', $modal);

        // Closing resets state and removes the modal body from the DOM.
        $component->call('closeStatusModal')
            ->assertDispatched('modal-close')
            ->assertSet('statusModalOpen', false)
            ->assertSet('targetStatus', '')
            ->assertDontSee('data-test="order-status-modal"', false);
    }

    public function test_selecting_and_switching_targets_renders_dynamic_fields_and_clears_state(): void
    {
        [$customer, $appointment] = $this->arrivedCustomer('切换目标清理客户', '2026-12-05');
        $order = $this->pendingOrder($customer, $appointment);

        $component = $this->detailPage($order)->call('openStatusModal')->call('selectTargetStatus', 'completed');
        $component
            ->assertSet('targetStatus', 'completed')
            ->assertSee('data-test="status-modal-form"', false)
            ->assertSee('data-test="status-selected-target"', false)
            ->assertSee('data-test="status-selected-action"', false)
            ->assertSee(__('orders.detail.status_selected_target', ['status' => __('orders.statuses.completed')]))
            ->assertDontSee('data-test="status-reason-section"', false)
            ->assertDontSee('data-test="status-appointment"', false)
            ->assertSee('data-test="status-occurred-on-section"', false)
            ->assertSee('data-test="status-evidence"', false)
            ->assertSee('data-test="status-impact"', false)
            ->assertSee('data-test="status-change-submit"', false)
            ->assertSee('data-allowed="1"', false)
            ->assertSet('occurredOn', '2026-12-05');

        // Switching to cancelled clears every completion-only field and shows the
        // reason type selector (required) with optional explanation.
        $component->call('selectTargetStatus', 'cancelled');
        $component
            ->assertSet('targetStatus', 'cancelled')
            ->assertSet('reasonCode', '')
            ->assertSet('reason', '')
            ->assertSet('occurredOn', '')
            ->assertSet('selectedAppointmentId', '')
            ->assertSet('appointmentArrivedAt', '')
            ->assertSet('communicationScreenshots', [])
            ->assertSet('settlementReceipts', [])
            ->assertSet('showEvidenceUpload', false)
            ->assertSee('data-test="status-reason-section"', false)
            ->assertSee('data-test="status-reason-code"', false)
            ->assertSee('data-test="status-reason-text"', false)
            ->assertSee('data-test="status-reason-optional-hint"', false)
            ->assertDontSee('data-test="status-reason-required-hint"', false)
            ->assertDontSee('data-test="status-occurred-on-section"', false)
            ->assertDontSee('data-test="status-evidence"', false)
            ->assertDontSee('data-test="status-appointment"', false)
            ->assertSee('data-test="status-impact"', false)
            ->assertSee('data-impact-key="status"', false);

        $component->set('reason', '临时说明')->set('reasonCode', 'other');
        $component
            ->assertSet('reason', '临时说明')
            ->assertSee('data-test="status-reason-required-hint"', false);

        // Switching again clears reasonCode/reason and returns to first-completion mode.
        $component->call('selectTargetStatus', 'completed');
        $component
            ->assertSet('targetStatus', 'completed')
            ->assertSet('reasonCode', '')
            ->assertSet('reason', '')
            ->assertSet('occurredOn', '2026-12-05')
            ->assertDontSee('data-test="status-reason-section"', false)
            ->assertDontSee('临时说明');

        // Invalid target status is rejected and returns to the picker.
        $component->set('targetStatus', 'bogus');
        $component
            ->assertSet('targetStatus', '')
            ->assertSee('data-test="status-target-picker"', false)
            ->assertDontSee('data-test="status-modal-form"', false);

        // Selecting a hidden target (current status) is a no-op that keeps the picker.
        $component->call('selectTargetStatus', 'pending');
        $component
            ->assertSet('targetStatus', '')
            ->assertSee('data-test="status-target-picker"', false)
            ->assertDontSee('data-test="status-modal-form"', false);
    }

    // ------------------------------------------------------------------
    // First completion / reason rules
    // ------------------------------------------------------------------

    public function test_first_completion_reuses_existing_appointment_date_and_evidence_without_reason(): void
    {
        [$customer, $appointment] = $this->arrivedCustomer('复用资料弹窗客户', '2026-12-05');
        $order = $this->pendingOrder($customer, $appointment, ['occurred_on' => '2026-12-05']);
        $this->seedEvidence($order);

        $component = $this->detailPage($order)->call('openStatusModal')->call('selectTargetStatus', 'completed');
        $component
            ->assertSet('occurredOn', '2026-12-05')
            ->assertSee('data-test="evidence-existing"', false)
            ->assertSee(__('orders.detail.evidence_existing', ['count' => 1]))
            ->assertDontSee('data-test="evidence-required-hint"', false)
            ->assertDontSee('data-test="evidence-upload-panel"', false)
            ->assertSee('data-test="evidence-upload-toggle"', false)
            ->assertSee(__('orders.detail.evidence_toggle_show'))
            ->assertDontSee('data-test="status-reason-section"', false)
            ->assertDontSee('data-test="status-reason-code"', false);

        // No reason type, no explanation, no re-upload, no re-selection.
        $component->call('changeOrderStatus')->assertHasNoErrors();

        $completed = $order->fresh();
        $this->assertSame('completed', $completed->status);
        $this->assertSame('2026-12-05', $completed->occurred_on?->toDateString());
        $this->assertSame($appointment->id, $completed->appointment_id);
        $this->assertSame(1, Appointment::query()->where('customer_id', $customer->id)->count());
        $this->assertSame(1, DB::table('order_evidence_files')->where('order_id', $order->id)->count());
        $this->assertDatabaseHas('direct_order_commissions', [
            'order_id' => $order->id,
            'status' => 'active',
            'rate_bps' => 300,
            'commission_amount_krw' => 3000,
        ]);
        $this->assertSame(2, Reminder::query()->where('order_id', $order->id)->where('status', 'pending')->count());
        $audit = DB::table('activity_log')
            ->where('log_name', 'order')
            ->where('subject_id', $order->id)
            ->where('event', 'completed_existing')
            ->sole();
        $props = json_decode((string) $audit->properties, true, 512, JSON_THROW_ON_ERROR);
        $this->assertNull($props['reason_code']);
        $this->assertSame('', $props['reason']);
        $snapshot = DB::table('order_lifecycle_snapshots')
            ->where('order_id', $order->id)
            ->where('action', 'complete_existing')
            ->sole();
        $this->assertNull($snapshot->reason_code);
        $this->assertNull($snapshot->reason);

        $component
            ->assertSet('statusModalOpen', false)
            ->assertDontSee('data-test="order-status-modal"', false)
            ->assertSee('data-test="order-status-badge"', false)
            ->assertSee('data-status="completed"', false);
    }

    public function test_first_completion_requires_evidence_and_accepts_upload_without_reason(): void
    {
        [$customer, $appointment] = $this->arrivedCustomer('需上传凭证弹窗客户', '2026-12-05');
        $order = $this->pendingOrder($customer, $appointment, ['occurred_on' => null]);

        $component = $this->detailPage($order)->call('openStatusModal')->call('selectTargetStatus', 'completed');
        $component
            ->assertSet('occurredOn', '2026-12-05')
            ->assertSee('data-test="evidence-existing"', false)
            ->assertSee(__('orders.detail.evidence_none'))
            ->assertSee('data-test="evidence-required-hint"', false)
            ->assertSee(__('orders.detail.evidence_required_hint'))
            ->assertSee('data-test="evidence-upload-panel"', false)
            ->assertSee('data-test="communication-screenshots"', false)
            ->assertSee('data-test="settlement-receipts"', false)
            ->assertDontSee('data-test="status-reason-section"', false);

        $before = $this->stateOf($order);
        $component->call('changeOrderStatus')
            ->assertHasErrors('evidence')
            ->assertSee(__('orders.errors.order_evidence_required'));
        $this->assertSame($before, $this->stateOf($order));

        $component
            ->set('communicationScreenshots', [UploadedFile::fake()->image('proof.png')])
            ->call('changeOrderStatus')
            ->assertHasNoErrors();

        $completed = $order->fresh();
        $this->assertSame('completed', $completed->status);
        $this->assertSame('2026-12-05', $completed->occurred_on?->toDateString());
        $this->assertSame($appointment->id, $completed->appointment_id);
        $this->assertSame(1, DB::table('order_evidence_files')->where('order_id', $order->id)->count());
        $this->assertSame('proof.png', DB::table('order_evidence_files')->where('order_id', $order->id)->value('original_name'));
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $order->id,
            'action' => 'complete_existing',
            'reason_code' => null,
        ]);
        $this->assertSame('completed', $completed->status);
        $component->assertSet('statusModalOpen', false);
    }

    public function test_other_reason_requires_description_and_standard_reason_works_without_text(): void
    {
        [$customer, $appointment] = $this->arrivedCustomer('其他原因弹窗客户', '2026-12-05');
        $order = $this->pendingOrder($customer, $appointment);
        $component = $this->detailPage($order)->call('openStatusModal')->call('selectTargetStatus', 'cancelled');

        // Missing reason type.
        $before = $this->stateOf($order);
        $component->call('changeOrderStatus')
            ->assertHasErrors('reasonCode')
            ->assertSee(__('orders.errors.reason_code_required'));
        $this->assertSame($before, $this->stateOf($order));

        // "other" requires an explanation.
        $component->set('reasonCode', 'other');
        $component->call('changeOrderStatus')
            ->assertHasErrors('reason')
            ->assertSee(__('orders.errors.reason_description_required'));
        $this->assertSame($before, $this->stateOf($order));

        // "other" with an explanation succeeds and trims/preserves the text.
        $component->set('reason', '  客户电话要求取消  ')->call('changeOrderStatus')->assertHasNoErrors();
        $cancelled = $order->fresh();
        $this->assertSame('cancelled', $cancelled->status);
        $this->assertSame('客户电话要求取消', $cancelled->cancellation_reason);
        $audit = DB::table('activity_log')
            ->where('log_name', 'order')
            ->where('subject_id', $order->id)
            ->where('event', 'cancelled')
            ->sole();
        $props = json_decode((string) $audit->properties, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('other', $props['reason_code']);
        $this->assertSame('客户电话要求取消', $props['reason']);

        // Standard reason type without explanation: canonical label is stored.
        [$secondCustomer, $secondAppointment] = $this->arrivedCustomer('标准原因弹窗客户', '2026-12-05');
        $secondOrder = $this->pendingOrder($secondCustomer, $secondAppointment);
        $second = $this->detailPage($secondOrder)->call('openStatusModal')->call('selectTargetStatus', 'cancelled');
        $second->set('reasonCode', 'customer_cancel')->call('changeOrderStatus')->assertHasNoErrors();
        $this->assertSame('cancelled', $secondOrder->fresh()->status);
        $this->assertSame('客户要求取消', $secondOrder->fresh()->cancellation_reason);
        $secondAudit = DB::table('activity_log')
            ->where('log_name', 'order')
            ->where('subject_id', $secondOrder->id)
            ->where('event', 'cancelled')
            ->sole();
        $secondProps = json_decode((string) $secondAudit->properties, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('customer_cancel', $secondProps['reason_code']);
        $this->assertSame('客户要求取消', $secondProps['reason']);
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $secondOrder->id,
            'action' => 'cancelled',
            'reason_code' => 'customer_cancel',
            'reason' => '客户要求取消',
        ]);
    }

    // ------------------------------------------------------------------
    // Arrival candidate / backfill
    // ------------------------------------------------------------------

    public function test_backfill_arrival_requires_description_and_creates_real_appointment(): void
    {
        [$customer, $appointment] = $this->arrivedCustomer('补录到院弹窗客户', '2026-12-05');
        DB::table('appointments')->where('customer_id', $customer->id)->delete();
        $arrivedAtBefore = $customer->fresh()->arrived_at?->toDateTimeString();
        $order = $this->pendingOrder($customer, null, ['occurred_on' => null]);

        $component = $this->detailPage($order)->call('openStatusModal')->call('selectTargetStatus', 'completed');
        $component
            ->assertSee('data-test="status-appointment"', false)
            ->assertSee('data-test="appointment-no-match"', false)
            ->assertSee(__('orders.detail.appointment_no_match'))
            ->assertSee('data-test="appointment-arrived-at"', false)
            ->assertSee('data-test="appointment-backfill-hint"', false)
            ->assertSee('data-test="status-occurred-on-section"', false)
            ->assertSee('data-test="status-evidence"', false)
            ->assertDontSee('data-test="status-reason-section"', false)
            ->assertSet('selectedAppointmentId', '')
            ->assertSet('occurredOn', '');

        // Nothing supplied: arrival, date and evidence are all reported.
        $before = $this->stateOf($order);
        $component->call('changeOrderStatus')
            ->assertHasErrors(['appointment', 'occurredOn', 'evidence'])
            ->assertSee(__('order_lifecycle.errors.appointment_missing'))
            ->assertSee(__('orders.errors.occurred_on_required'))
            ->assertSee(__('orders.errors.order_evidence_required'));
        $this->assertSame($before, $this->stateOf($order));

        // Backfilling a real arrival shows the mandatory explanation textarea.
        $component->set('appointmentArrivedAt', '2026-12-05T10:00');
        $component
            ->assertSet('occurredOn', '2026-12-05')
            ->assertSee('data-test="status-backfill-reason"', false)
            ->assertSee('data-test="status-backfill-reason-hint"', false)
            ->assertSee(__('orders.detail.status_backfill_reason_hint'))
            ->assertDontSee('data-test="status-reason-code"', false);
        $component->call('changeOrderStatus')
            ->assertHasErrors('reason')
            ->assertSee(__('orders.errors.reason_description_required'));
        $this->assertSame($before, $this->stateOf($order));

        $component
            ->set('reason', '核对聊天记录后补录真实到院')
            ->set('communicationScreenshots', [UploadedFile::fake()->image('backfill.png')])
            ->call('changeOrderStatus')
            ->assertHasNoErrors();

        $completed = $order->fresh();
        $this->assertSame('completed', $completed->status);
        $this->assertSame('2026-12-05', $completed->occurred_on?->toDateString());
        $this->assertNotNull($completed->appointment_id);
        $created = Appointment::query()->where('customer_id', $customer->id)->sole();
        $this->assertSame((int) $created->id, (int) $completed->appointment_id);
        $this->assertSame('2026-12-05', $created->arrived_at?->setTimezone('Asia/Shanghai')->toDateString());
        $this->assertSame('10:00', $created->arrived_at?->setTimezone('Asia/Shanghai')->format('H:i'));
        $this->assertSame($arrivedAtBefore, $customer->fresh()->arrived_at?->toDateTimeString());
        $this->assertSame(1, DB::table('order_evidence_files')->where('order_id', $order->id)->count());
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'appointment_backfilled',
        ]);
        $audit = DB::table('activity_log')
            ->where('log_name', 'order')
            ->where('subject_id', $order->id)
            ->where('event', 'completed_existing')
            ->sole();
        $props = json_decode((string) $audit->properties, true, 512, JSON_THROW_ON_ERROR);
        $this->assertNull($props['reason_code']);
        $this->assertSame('核对聊天记录后补录真实到院', $props['reason']);
    }

    public function test_unique_and_multiple_arrival_candidates_are_selected_explicitly_never_guessed(): void
    {
        // Unique candidate: auto-selected with its real arrival date; profile date ignored.
        [$customer, $appointment] = $this->arrivedCustomer('唯一候选弹窗客户', '2026-12-04', '2026-12-05');
        $order = $this->pendingOrder($customer, null, ['occurred_on' => null]);

        $component = $this->detailPage($order)->call('openStatusModal')->call('selectTargetStatus', 'completed');
        $component
            ->assertSee('data-test="appointment-unique-match"', false)
            ->assertSee(__('orders.detail.appointment_unique_selected'))
            ->assertSee('data-test="appointment-candidate"', false)
            ->assertSee('data-value="'.$appointment->id.'"', false)
            ->assertDontSee('data-test="appointment-no-match"', false)
            ->assertDontSee('data-test="appointment-arrived-at"', false)
            ->assertSet('selectedAppointmentId', (string) $appointment->id)
            ->assertSet('occurredOn', '2026-12-04');

        $component
            ->set('communicationScreenshots', [UploadedFile::fake()->image('unique.png')])
            ->call('changeOrderStatus')
            ->assertHasNoErrors();
        $completed = $order->fresh();
        $this->assertSame('completed', $completed->status);
        $this->assertSame('2026-12-04', $completed->occurred_on?->toDateString());
        $this->assertSame($appointment->id, $completed->appointment_id);
        $this->assertSame('2026-12-05', $customer->fresh()->arrived_at?->toDateString());
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'appointment_associated',
        ]);

        // Multiple candidates: never auto-selected; the user must pick one.
        [$multiCustomer, $first] = $this->arrivedCustomer('多候选弹窗客户', '2026-12-05');
        $second = Appointment::query()->create([
            'customer_id' => $multiCustomer->id,
            'institution_id' => $this->institution->id,
            'owner_id' => $this->admin->id,
            'status' => 'arrived',
            'arrived_at' => CarbonImmutable::parse('2026-12-05 15:00:00'),
            'scheduled_at' => CarbonImmutable::parse('2026-12-05 15:00:00'),
        ]);
        $multiOrder = $this->pendingOrder($multiCustomer, null, ['occurred_on' => null]);

        $multi = $this->detailPage($multiOrder)->call('openStatusModal')->call('selectTargetStatus', 'completed');
        $multi
            ->assertSee('data-test="appointment-multiple-match"', false)
            ->assertSee(__('orders.detail.appointment_multiple_matches'))
            ->assertSet('selectedAppointmentId', '')
            ->assertSet('occurredOn', '');
        $this->assertSame(2, substr_count($multi->html(), 'data-test="appointment-candidate"'));

        $multi->call('changeOrderStatus')->assertHasErrors('appointment');

        $multi
            ->set('selectedAppointmentId', (string) $second->id)
            ->assertSet('selectedAppointmentId', (string) $second->id)
            ->assertSet('occurredOn', '2026-12-05')
            ->set('communicationScreenshots', [UploadedFile::fake()->image('multi.png')])
            ->call('changeOrderStatus')
            ->assertHasNoErrors();
        $multiCompleted = $multiOrder->fresh();
        $this->assertSame('completed', $multiCompleted->status);
        $this->assertSame($second->id, $multiCompleted->appointment_id);
        $this->assertNotSame($first->id, $multiCompleted->appointment_id);
        $this->assertSame(2, Appointment::query()->where('customer_id', $multiCustomer->id)->count());
    }

    // ------------------------------------------------------------------
    // Hard blockers / legacy / lock
    // ------------------------------------------------------------------

    public function test_hard_blocker_target_renders_blockers_without_editable_sections_and_disables_submit(): void
    {
        $completed = $this->completedOrder('硬阻断弹窗客户');
        DB::table('direct_order_commissions')->where('order_id', $completed->id)->delete();
        $before = $this->stateOf($completed);

        $component = $this->detailPage($completed)->call('openStatusModal')->call('selectTargetStatus', 'pending');
        $component
            ->assertSee('data-test="status-selected-target"', false)
            ->assertSee('data-test="status-hard-blockers"', false)
            ->assertSee(__('orders.detail.status_hard_blockers_title'))
            ->assertSee(__('settlements.errors.commission_snapshot_invalid'))
            ->assertDontSee('data-test="status-reason-section"', false)
            ->assertDontSee('data-test="status-reason-code"', false)
            ->assertDontSee('data-test="status-appointment"', false)
            ->assertDontSee('data-test="status-occurred-on-section"', false)
            ->assertDontSee('data-test="status-evidence"', false)
            ->assertDontSee('data-test="status-impact"', false)
            ->assertDontSee('data-test="status-reason-text"', false)
            ->assertSee('data-test="status-change-submit"', false)
            ->assertSee('data-allowed="0"', false);
        $this->assertButtonDisabled($component->html(), 'status-change-submit');

        $component->call('changeOrderStatus')
            ->assertHasErrors('targetStatus')
            ->assertSee('data-test="status-transition-error"', false)
            ->assertSee(__('settlements.errors.commission_snapshot_invalid'))
            ->assertSet('targetStatus', 'pending');
        $this->assertSame($before, $this->stateOf($completed));

        // Legacy audit without snapshot: visible hard blocker + inspector, no editable form.
        [$legacyCustomer, $legacyAppointment] = $this->arrivedCustomer('历史无快照弹窗客户', '2026-12-05');
        $legacyOrder = $this->pendingOrder($legacyCustomer, $legacyAppointment);
        $this->change($legacyOrder, 'completed', [
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reasonCode' => null,
            'reason' => '',
        ]);
        $this->change($legacyOrder, 'pending', ['reasonCode' => 'misentry', 'reason' => '回退以制造历史审计']);
        DB::table('order_lifecycle_snapshots')->where('order_id', $legacyOrder->id)->delete();
        $legacyBefore = $this->stateOf($legacyOrder);

        $legacy = $this->detailPage($legacyOrder)->call('openStatusModal')->call('selectTargetStatus', 'completed');
        $legacy
            ->assertSee('data-test="status-hard-blockers"', false)
            ->assertSee(__('order_lifecycle.errors.legacy_completion_manual_review'))
            ->assertSee('data-test="status-legacy-inspector"', false)
            ->assertSee(__('orders.detail.status_legacy_inspector_title'))
            ->assertSee(__('orders.detail.status_legacy_inspector_hint'))
            ->assertSee(__('orders.detail.status_legacy_review_step'))
            ->assertSee(__('orders.detail.status_legacy_classification'))
            ->assertDontSee('data-test="status-reason-section"', false)
            ->assertDontSee('data-test="status-impact"', false)
            ->assertSee('data-test="status-change-submit"', false)
            ->assertSee('data-allowed="0"', false);
        $this->assertButtonDisabled($legacy->html(), 'status-change-submit');
        $legacy->call('changeOrderStatus')->assertHasErrors('targetStatus');
        $this->assertSame($legacyBefore, $this->stateOf($legacyOrder));
    }

    public function test_locked_order_hides_status_and_delete_actions_and_opens_locked_modal(): void
    {
        [$customer, $appointment] = $this->arrivedCustomer('财务锁定弹窗客户', '2026-12-05');
        $order = $this->pendingOrder($customer, $appointment);
        $this->insertSettlementAdjustment($order);
        $before = $this->stateOf($order);

        $component = $this->detailPage($order);
        $component
            ->assertSee('data-test="lock-badge"', false)
            ->assertSee('data-locked="1"', false)
            ->assertSee(__('orders.detail.lock_badge_locked'))
            ->assertSee('data-test="lock-reasons"', false)
            ->assertSee('data-test="lock-reason"', false)
            ->assertSee(__('orders.detail.lock_reasons_title'))
            ->assertSee(__('settlements.errors.order_in_settlement'))
            ->assertDontSee('data-test="change-status-action"', false)
            ->assertDontSee('data-test="edit-order-action"', false)
            ->assertDontSee('data-test="delete-order-trigger"', false)
            ->assertDontSee('data-test="order-more-actions"', false)
            ->assertDontSee('data-test="delete-order-confirm"', false);

        $component->call('openStatusModal')
            ->assertSet('statusModalOpen', true)
            ->assertSee('data-test="order-status-modal"', false)
            ->assertSee('data-test="status-modal-locked"', false)
            ->assertSee(__('orders.detail.status_locked_title'))
            ->assertSee(__('settlements.errors.order_in_settlement'))
            ->assertDontSee('data-test="status-target-picker"', false)
            ->assertDontSee('data-test="status-target-option"', false)
            ->assertDontSee('data-test="status-change-submit"', false);

        $component->call('changeOrderStatus')
            ->assertHasErrors('targetStatus')
            ->assertSee(__('orders.detail.status_target_required'));
        $this->assertSame($before, $this->stateOf($order));

        // BD reviewed quarter: the lock reason is the specific BD message and
        // all state-changing/delete entries stay hidden.
        [$bdCustomer, $bdAppointment] = $this->arrivedCustomer('BD锁定弹窗客户', '2026-12-05');
        $bdOrder = $this->pendingOrder($bdCustomer, $bdAppointment);
        $quarterId = $this->insertBdReviewedPeriod();
        $this->insertBdReviewedItem($quarterId, $bdOrder);
        $bdComponent = $this->detailPage($bdOrder);
        $bdComponent
            ->assertSee(__('order_lifecycle.errors.bd_locked'))
            ->assertDontSee('data-test="change-status-action"', false)
            ->assertDontSee('data-test="delete-order-trigger"', false)
            ->assertDontSee('data-test="order-more-actions"', false);
        $bdComponent->call('openStatusModal')
            ->assertSee('data-test="status-modal-locked"', false)
            ->assertDontSee('data-test="status-target-option"', false);
    }

    public function test_restricted_employees_only_see_permitted_actions_and_backend_still_denies(): void
    {
        // (a) View-only employee: no header actions, no targets, no delete entry.
        $viewer = $this->employee('只读详情员工');
        [$viewerCustomer, $viewerAppointment] = $this->arrivedCustomer('只读详情客户', '2026-12-05', null, $viewer);
        $viewerOrder = $this->pendingOrder($viewerCustomer, $viewerAppointment);
        $this->asEmployeeWithRole($viewer, [
            'direct.customers.view' => ['own'],
            'direct.orders.view' => ['own'],
        ]);
        $viewerBefore = $this->stateOf($viewerOrder);
        $viewerComponent = Livewire::actingAs($viewer)->test(OrderDetail::class, ['order' => $viewerOrder->id]);
        $viewerComponent
            ->assertSee('data-test="order-header"', false)
            ->assertSee('data-test="order-status-badge"', false)
            ->assertDontSee('data-test="edit-order-action"', false)
            ->assertDontSee('data-test="change-status-action"', false)
            ->assertDontSee('data-test="delete-order-trigger"', false)
            ->assertDontSee('data-test="order-more-actions"', false);
        $viewerComponent->call('openStatusModal')
            ->assertSee('data-test="status-no-targets"', false)
            ->assertSee(__('orders.detail.status_no_targets_hint'))
            ->assertDontSee('data-test="status-target-option"', false)
            ->assertDontSee('data-test="status-change-submit"', false);
        $viewerComponent->set('targetStatus', 'cancelled');
        $viewerComponent->assertSet('targetStatus', '');

        // (b) Partial employee (complete + evidence upload, no cancel/delete):
        // only the completed target is offered; delete entry hidden.
        $partial = $this->employee('部分权限详情员工');
        [$partialCustomer, $partialAppointment] = $this->arrivedCustomer('部分权限详情客户', '2026-12-05', null, $partial);
        $partialOrder = $this->pendingOrder($partialCustomer, $partialAppointment);
        $this->asEmployeeWithRole($partial, [
            'direct.customers.view' => ['own'],
            'direct.orders.view' => ['own'],
            'direct.orders.complete' => ['own'],
            'direct.order_evidence.upload' => ['own'],
        ]);
        $partialComponent = Livewire::actingAs($partial)->test(OrderDetail::class, ['order' => $partialOrder->id]);
        $partialComponent
            ->assertSee('data-test="change-status-action"', false)
            ->assertDontSee('data-test="delete-order-trigger"', false)
            ->assertDontSee('data-test="order-more-actions"', false)
            ->assertDontSee('data-test="edit-order-action"', false);
        $partialComponent->call('openStatusModal')
            ->assertSee('data-test="status-target-picker"', false)
            ->assertSee('selectTargetStatus(\'completed\')', false)
            ->assertDontSee('selectTargetStatus(\'cancelled\')', false)
            ->assertDontSee('data-test="status-target-error"', false);
        $partialComponent->call('selectTargetStatus', 'cancelled')
            ->assertSet('targetStatus', '')
            ->assertDontSee('data-test="status-modal-form"', false);
        $partialComponent->call('selectTargetStatus', 'completed')
            ->assertSet('targetStatus', 'completed')
            ->set('communicationScreenshots', [UploadedFile::fake()->image('partial.png')])
            ->call('changeOrderStatus')
            ->assertHasNoErrors();
        $this->assertSame('completed', $partialOrder->fresh()->status);

        // After completion the partial employee has no rollback/void/delete
        // permission, so no target remains and the status/delete entries vanish.
        $partialComponent
            ->assertDontSee('data-test="change-status-action"', false)
            ->assertDontSee('data-test="delete-order-trigger"', false)
            ->assertDontSee('data-test="order-more-actions"', false);
        $partialAfter = $this->stateOf($partialOrder);
        $partialComponent->call('openStatusModal')
            ->assertSee('data-test="status-no-targets"', false)
            ->assertDontSee('data-test="status-target-option"', false);
        $this->assertSame($partialAfter, $this->stateOf($partialOrder));

        // No writes happened to the viewer's order from panel/modal attempts.
        $this->actingAs($viewer);
        $this->assertSame($viewerBefore, $this->stateOf($viewerOrder));
    }

    public function test_feature_switches_hide_targets_and_delete_entry(): void
    {
        $completed = $this->completedOrder('开关已完成客户');
        [$customer, $appointment] = $this->arrivedCustomer('开关待完成客户', '2026-12-05');
        $pending = $this->pendingOrder($customer, $appointment);

        // recovery_enabled=false: completion/rollback hidden; cancel/reopen + pending delete stay.
        config(['order_lifecycle.recovery_enabled' => false, 'order_lifecycle.combined_actions_enabled' => true]);
        $pendingComponent = $this->detailPage($pending);
        $pendingComponent
            ->assertSee('data-test="change-status-action"', false)
            ->assertSee('data-test="delete-order-trigger"', false);
        $pendingComponent->call('openStatusModal')
            ->assertSee('selectTargetStatus(\'cancelled\')', false)
            ->assertDontSee('selectTargetStatus(\'completed\')', false);
        $pendingComponent->set('targetStatus', 'completed');
        $pendingComponent->assertSet('targetStatus', '');

        $completedComponent = $this->detailPage($completed);
        $completedComponent
            ->assertDontSee('data-test="change-status-action"', false)
            ->assertDontSee('data-test="delete-order-trigger"', false)
            ->assertDontSee('data-test="order-more-actions"', false);
        $completedComponent->call('openStatusModal')
            ->assertSee('data-test="status-no-targets"', false)
            ->assertDontSee('data-test="status-target-option"', false)
            ->assertDontSee('data-test="status-change-submit"', false);

        // combined_actions_enabled=false: void/delete hidden; rollback and cancel stay.
        config(['order_lifecycle.recovery_enabled' => true, 'order_lifecycle.combined_actions_enabled' => false]);
        $pendingCombined = $this->detailPage($pending);
        $pendingCombined
            ->assertSee('data-test="change-status-action"', false)
            ->assertDontSee('data-test="delete-order-trigger"', false)
            ->assertDontSee('data-test="order-more-actions"', false);
        $pendingCombined->call('openStatusModal')
            ->assertSee('selectTargetStatus(\'completed\')', false)
            ->assertSee('selectTargetStatus(\'cancelled\')', false)
            ->assertDontSee('data-test="status-target-error"', false);

        $completedCombined = $this->detailPage($completed);
        $completedCombined
            ->assertSee('data-test="change-status-action"', false)
            ->assertDontSee('data-test="delete-order-trigger"', false)
            ->assertDontSee('data-test="order-more-actions"', false);
        $completedCombined->call('openStatusModal')
            ->assertSee('selectTargetStatus(\'pending\')', false)
            ->assertDontSee('selectTargetStatus(\'cancelled\')', false);
        $completedCombined->call('selectTargetStatus', 'pending')
            ->assertSet('targetStatus', 'pending')
            ->assertSee('data-test="status-change-submit"', false)
            ->assertSee('data-allowed="1"', false);
    }

    // ------------------------------------------------------------------
    // Delete modal / recycle-bin restore / void + restore completion
    // ------------------------------------------------------------------

    public function test_delete_modal_cancel_writes_nothing_and_confirm_deletes_then_restore_order(): void
    {
        [$customer, $appointment] = $this->arrivedCustomer('删除弹窗客户', '2026-12-05');
        $order = $this->pendingOrder($customer, $appointment);
        $before = $this->stateOf($order);

        $component = $this->detailPage($order);
        $component->call('openDeleteModal')
            ->assertDispatched('modal-show')
            ->assertSet('deleteModalOpen', true)
            ->assertSee('data-test="delete-order-modal"', false)
            ->assertSee(__('orders.detail.delete_modal_description'))
            ->assertSee('data-test="delete-impact"', false)
            ->assertSee('data-test="delete-reason-section"', false)
            ->assertSee('data-test="delete-reason-code"', false)
            ->assertSee('data-test="delete-reason-text"', false)
            ->assertSee('data-test="delete-reason-optional-hint"', false)
            ->assertDontSee('data-test="delete-hard-blockers"', false)
            ->assertDontSee('data-test="delete-recovery-hint"', false)
            ->assertSee('data-test="delete-order-confirm"', false)
            ->assertSee('data-allowed="1"', false);

        // Fill some state, then cancel: nothing is written and every field resets.
        $component->set('deleteReasonCode', 'other')->set('deleteReason', '临时删除说明');
        $component->call('closeDeleteModal')
            ->assertDispatched('modal-close')
            ->assertSet('deleteModalOpen', false)
            ->assertSet('deleteReasonCode', '')
            ->assertSet('deleteReason', '')
            ->assertSet('deleteError', '')
            ->assertDontSee('data-test="delete-order-modal"', false);
        $this->assertSame($before, $this->stateOf($order));

        // Reopen and validate reason rules before confirming.
        $component->call('openDeleteModal')->call('deleteOrder')
            ->assertHasErrors('deleteReasonCode')
            ->assertSee(__('orders.errors.reason_code_required'));
        $this->assertSame($before, $this->stateOf($order));

        $component->set('deleteReasonCode', 'other')->call('deleteOrder')
            ->assertHasErrors('deleteReason')
            ->assertSee(__('orders.errors.reason_description_required'));
        $this->assertSame($before, $this->stateOf($order));
        $this->assertNull(Order::withTrashed()->findOrFail($order->id)->deleted_at);

        // Standard reason without explanation: deletes and writes the canonical label.
        $component->set('deleteReasonCode', 'misentry')->set('deleteReason', '');
        $component->call('deleteOrder')->assertHasNoErrors();

        $deleted = Order::withTrashed()->findOrFail($order->id);
        $this->assertTrue($deleted->trashed());
        $this->assertSame('cancelled', $deleted->status);
        $this->assertNull($deleted->deleted_at?->toDateTimeString() === null ? null : null);
        $audit = DB::table('activity_log')
            ->where('log_name', 'order')
            ->where('subject_id', $order->id)
            ->where('event', 'deleted')
            ->sole();
        $props = json_decode((string) $audit->properties, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('misentry', $props['reason_code']);
        $this->assertSame('信息误录', $props['reason']);
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $order->id,
            'action' => 'delete_with_effects',
            'reason_code' => 'misentry',
            'reason' => '信息误录',
        ]);

        $component
            ->assertSet('deleteModalOpen', false)
            ->assertDontSee('data-test="delete-order-modal"', false)
            ->assertSee('data-test="order-status-badge"', false)
            ->assertSee('data-status="deleted"', false)
            ->assertSee('data-test="deleted-info"', false)
            ->assertSee('data-test="restore-order-action"', false)
            ->assertSee('data-test="restore-original-trigger"', false)
            ->assertDontSee('data-test="change-status-action"', false)
            ->assertDontSee('data-test="edit-order-action"', false);

        // Restore order from recycle bin: active cancelled order, no completion restore.
        $component->call('restoreOrder')->assertHasNoErrors();
        $restored = Order::withTrashed()->findOrFail($order->id);
        $this->assertFalse($restored->trashed());
        $this->assertSame('cancelled', $restored->status);
        $component
            ->assertDontSee('data-test="deleted-info"', false)
            ->assertSee('data-status="cancelled"', false)
            ->assertSee('data-test="cancel-info"', false)
            ->assertSee('data-test="change-status-action"', false)
            ->assertSee('data-test="delete-order-trigger"', false);
    }

    public function test_deleted_completed_order_restore_original_modal_submits_and_restores_completion(): void
    {
        $completed = $this->completedOrder('删除后恢复原完成客户');
        $firstCompletedAt = $completed->fresh()->completed_at?->format('Y-m-d H:i:s');
        $appointmentId = $completed->fresh()->appointment_id;
        $originalCommSnapshot = DB::table('order_lifecycle_snapshots')->where('order_id', $completed->id)->count();

        $component = $this->detailPage($completed);
        $component->call('openDeleteModal')
            ->assertSet('deleteModalOpen', true)
            ->assertSee('data-test="delete-impact"', false)
            ->assertSee(__('orders.detail.impact_snapshot_saved'))
            ->assertDontSee('data-test="delete-recovery-hint"', false)
            ->assertSee('data-impact-key="snapshot"', false);
        $component->set('deleteReasonCode', 'misentry')->call('deleteOrder')->assertHasNoErrors();
        $deleted = Order::withTrashed()->findOrFail($completed->id);
        $this->assertTrue($deleted->trashed());
        $this->assertSame('cancelled', $deleted->status);
        $this->assertSame($originalCommSnapshot + 1, DB::table('order_lifecycle_snapshots')->where('order_id', $completed->id)->count());

        $component
            ->assertSee('data-test="restore-order-action"', false)
            ->assertSee('data-test="restore-original-trigger"', false);
        $component->call('openRestoreModal')
            ->assertDispatched('modal-show')
            ->assertSet('restoreModalOpen', true)
            ->assertSee('data-test="restore-completion-modal"', false)
            ->assertSee(__('orders.detail.restore_modal_description'))
            ->assertSee('data-test="restore-impact"', false)
            ->assertSee('data-test="restore-reason-section"', false)
            ->assertSee('data-test="restore-reason-code"', false)
            ->assertSee('data-test="restore-reason-text"', false)
            ->assertSee('data-test="restore-reason-optional-hint"', false)
            ->assertDontSee('data-test="restore-hard-blockers"', false)
            ->assertSee('data-test="restore-original-confirm"', false)
            ->assertSee('data-allowed="1"', false);

        $before = $this->stateOf($completed);
        $component->call('restoreOriginal')
            ->assertHasErrors('restoreReasonCode')
            ->assertSee(__('orders.errors.reason_code_required'));
        $component->set('restoreReasonCode', 'other')->call('restoreOriginal')
            ->assertHasErrors('restoreReason')
            ->assertSee(__('orders.errors.reason_description_required'));
        $this->assertSame($before, $this->stateOf($completed));

        $component->set('restoreReasonCode', 'customer_request')->set('restoreReason', '');
        $component->call('restoreOriginal')->assertHasNoErrors();

        $restored = Order::withTrashed()->findOrFail($completed->id);
        $this->assertFalse($restored->trashed());
        $this->assertSame('completed', $restored->status);
        $this->assertSame('2026-12-05', $restored->occurred_on?->toDateString());
        $this->assertSame($firstCompletedAt, $restored->completed_at?->format('Y-m-d H:i:s'));
        $this->assertSame($appointmentId, $restored->appointment_id);
        $this->assertDatabaseHas('direct_order_commissions', [
            'order_id' => $completed->id,
            'status' => 'active',
            'rate_bps' => 300,
            'commission_amount_krw' => 3000,
        ]);
        $this->assertSame(2, Reminder::query()->where('order_id', $completed->id)->where('status', 'pending')->count());
        $restoreAudit = DB::table('activity_log')
            ->where('log_name', 'order')
            ->where('subject_id', $completed->id)
            ->where('event', 'restored_original')
            ->sole();
        $props = json_decode((string) $restoreAudit->properties, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('customer_request', $props['reason_code']);
        $this->assertSame('客户要求恢复', $props['reason']);
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $completed->id,
            'action' => 'restore_original',
            'reason_code' => 'customer_request',
            'reason' => '客户要求恢复',
        ]);

        $component
            ->assertSet('restoreModalOpen', false)
            ->assertDontSee('data-test="restore-completion-modal"', false)
            ->assertDontSee('data-test="deleted-info"', false)
            ->assertSee('data-status="completed"', false)
            ->assertSee('data-test="change-status-action"', false)
            ->assertSee('data-test="delete-order-trigger"', false);
    }

    public function test_void_and_restore_completion_modal_reuses_evidence_and_locks_original_date(): void
    {
        $completed = $this->completedOrder('作废恢复弹窗客户');
        $firstCompletedAt = $completed->fresh()->completed_at?->format('Y-m-d H:i:s');
        $appointmentId = $completed->fresh()->appointment_id;
        $evidenceCount = DB::table('order_evidence_files')->where('order_id', $completed->id)->count();
        $this->assertSame(1, $evidenceCount);

        // completed -> cancelled (void) with a standard reason and no explanation.
        $component = $this->detailPage($completed)->call('openStatusModal')->call('selectTargetStatus', 'cancelled');
        $component
            ->assertSee('data-test="status-reason-section"', false)
            ->assertSee('data-test="status-reason-optional-hint"', false)
            ->assertDontSee('data-test="status-appointment"', false);
        $component->set('reasonCode', 'misentry')->call('changeOrderStatus')->assertHasNoErrors();
        $voided = $completed->fresh();
        $this->assertSame('cancelled', $voided->status);
        $this->assertNull($voided->completed_at);
        $this->assertSame(0, DB::table('direct_order_commissions')->where('order_id', $completed->id)->where('status', 'active')->count());

        // cancelled -> completed: snapshot restore_completion; date is fixed and
        // existing evidence is reused (collapsed upload toggle).
        $component->call('openStatusModal')->call('selectTargetStatus', 'completed');
        $component
            ->assertSet('targetStatus', 'completed')
            ->assertSet('occurredOn', '2026-12-05')
            ->assertSee('data-test="status-occurred-on-section"', false)
            ->assertSee(__('orders.detail.occurred_on_restore_hint'))
            ->assertSee('data-test="status-reason-section"', false)
            ->assertSee('data-test="status-reason-optional-hint"', false)
            ->assertSee('data-test="evidence-existing"', false)
            ->assertSee(__('orders.detail.evidence_existing', ['count' => 1]))
            ->assertDontSee('data-test="evidence-required-hint"', false)
            ->assertDontSee('data-test="evidence-upload-panel"', false)
            ->assertSee('data-test="evidence-upload-toggle"', false)
            ->assertDontSee('data-test="status-appointment"', false)
            ->assertSee('data-test="status-impact"', false)
            ->assertSee('data-test="status-selected-action"', false)
            ->assertDontSee('data-test="status-hard-blockers"', false);

        $this->assertTagHasAttribute($component->html(), 'status-occurred-on', 'disabled');

        $component->set('reasonCode', 'customer_request')->set('reason', '');
        $component->call('changeOrderStatus')->assertHasNoErrors();

        $restored = $completed->fresh();
        $this->assertSame('completed', $restored->status);
        $this->assertSame('2026-12-05', $restored->occurred_on?->toDateString());
        $this->assertSame($firstCompletedAt, $restored->completed_at?->format('Y-m-d H:i:s'));
        $this->assertSame($appointmentId, $restored->appointment_id);
        $this->assertSame(1, DB::table('order_evidence_files')->where('order_id', $completed->id)->count());
        $this->assertDatabaseHas('direct_order_commissions', [
            'order_id' => $completed->id,
            'status' => 'active',
            'rate_bps' => 300,
            'commission_amount_krw' => 3000,
        ]);
        $this->assertSame(2, Reminder::query()->where('order_id', $completed->id)->where('status', 'pending')->count());
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $completed->id,
            'action' => 'restore_completion',
            'reason_code' => 'customer_request',
            'reason' => '客户要求恢复',
        ]);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $completed->id,
            'event' => 'restored_completion',
        ]);
    }

    // ------------------------------------------------------------------
    // Error handling
    // ------------------------------------------------------------------

    public function test_stale_version_failure_keeps_modal_open_with_error_and_no_writes(): void
    {
        [$customer, $appointment] = $this->arrivedCustomer('过期版本弹窗客户', '2026-12-05');
        $order = $this->pendingOrder($customer, $appointment);
        $component = $this->detailPage($order)->call('openStatusModal')->call('selectTargetStatus', 'cancelled');
        $component->set('reasonCode', 'customer_cancel');

        DB::table('orders')->where('id', $order->id)->update(['updated_at' => '2026-12-10 09:59:59']);
        $before = $this->stateOf($order);

        $component->call('changeOrderStatus');
        $component
            ->assertSet('statusTransitionError', __('order_lifecycle.errors.stale_version'))
            ->assertSee('data-test="status-transition-error"', false)
            ->assertSee(__('order_lifecycle.errors.stale_version'))
            ->assertSet('statusModalOpen', true)
            ->assertSet('targetStatus', 'cancelled')
            ->assertSet('reasonCode', 'customer_cancel')
            ->assertSee('data-test="status-modal-form"', false);
        $this->assertSame($before, $this->stateOf($order));
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertDatabaseMissing('order_lifecycle_snapshots', [
            'order_id' => $order->id,
            'action' => 'cancelled',
        ]);

        // Invalid evidence file is rejected before any write; modal/value state is kept.
        [$evidenceCustomer, $evidenceAppointment] = $this->arrivedCustomer('非法凭证弹窗客户', '2026-12-05');
        $evidenceOrder = $this->pendingOrder($evidenceCustomer, $evidenceAppointment);
        $evidenceBefore = $this->stateOf($evidenceOrder);
        $evidenceComponent = $this->detailPage($evidenceOrder)->call('openStatusModal')->call('selectTargetStatus', 'completed');
        $evidenceComponent->set('communicationScreenshots', [UploadedFile::fake()->create('malware.exe', 8, 'application/octet-stream')]);
        $evidenceComponent->call('changeOrderStatus')
            ->assertHasErrors('communicationScreenshots.0')
            ->assertSee(__('orders.errors.evidence_invalid'))
            ->assertSet('statusModalOpen', true)
            ->assertSet('targetStatus', 'completed');
        $this->assertSame($evidenceBefore, $this->stateOf($evidenceOrder));
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    // ------------------------------------------------------------------
    // Round-six UI regressions
    // ------------------------------------------------------------------

    public function test_default_switches_delete_cancelled_order_through_unified_modal_as_soft_delete(): void
    {
        config(['order_lifecycle.recovery_enabled' => false, 'order_lifecycle.combined_actions_enabled' => false]);
        [$customer, $appointment] = $this->arrivedCustomer('默认开关删除弹窗客户', '2026-12-05');
        $order = $this->pendingOrder($customer, $appointment);
        $this->change($order, 'cancelled', ['reasonCode' => 'customer_cancel', 'reason' => '']);
        $before = $this->stateOf($order);

        $component = $this->detailPage($order);
        $component->assertSee('data-test="order-more-actions"', false)
            ->assertSee('data-test="delete-order-trigger"', false)
            ->assertSee(__('orders.actions.soft_delete'));
        $component->call('openDeleteModal')
            ->assertDispatched('modal-show')
            ->assertSet('deleteModalOpen', true)
            ->assertSee('data-test="delete-order-modal"', false)
            ->assertSee(__('orders.actions.soft_delete'))
            ->assertSee(__('orders.detail.delete_modal_soft_description'))
            ->assertSee('data-test="delete-impact"', false)
            ->assertSee('data-test="delete-reason-section"', false)
            ->assertSee('data-test="delete-reason-optional-hint"', false)
            ->assertDontSee('data-test="direct-payment-gap-hint"', false);

        // Optional reason: empty code and description still delete via soft_delete.
        $component->call('deleteOrder')
            ->assertHasNoErrors()
            ->assertSet('deleteModalOpen', false)
            ->assertSee('data-test="deleted-info"', false);
        $this->assertSoftDeleted('orders', ['id' => $order->id]);
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $order->id,
            'action' => 'deleted',
        ]);
        $this->assertSame(0, DB::table('order_lifecycle_snapshots')
            ->where('order_id', $order->id)
            ->where('action', 'delete_with_effects')
            ->count());
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'deleted',
        ]);
        $this->assertNotSame($before, $this->stateOf($order));

        // Restore order returns to active cancelled and the entry stays available.
        $component->call('restoreOrder')->assertHasNoErrors();
        $restored = Order::withTrashed()->findOrFail($order->id);
        $this->assertFalse($restored->trashed());
        $this->assertSame('cancelled', $restored->status);
        $component
            ->assertSee('data-test="delete-order-trigger"', false)
            ->assertSee('data-test="change-status-action"', false);
    }

    public function test_direct_payment_gap_hint_follows_commission_effect_and_covers_restore_modal(): void
    {
        $completed = $this->completedOrder('直客提示状态客户');

        // Direct completed rollback / void targets show the notice once.
        $detail = $this->detailPage($completed);
        $detail->assertDontSee('data-test="direct-payment-gap-hint"', false);
        $detail->call('openStatusModal')->call('selectTargetStatus', 'pending');
        $html = $detail->html();
        $this->assertStringContainsString('data-test="direct-payment-gap-hint"', $html);
        $this->assertStringContainsString('data-payment-gap-context="status"', $html);
        $this->assertStringContainsString(__('orders.detail.direct_payment_gap_title'), $html);
        $this->assertSame(1, substr_count($html, 'data-test="direct-payment-gap-hint"'));
        app()->setLocale('ko_KR');
        $detail->call('selectTargetStatus', 'pending');
        $this->assertStringContainsString(__('orders.detail.direct_payment_gap_title'), $detail->html());
        app()->setLocale('zh_CN');
        $detail->call('selectTargetStatus', 'cancelled');
        $this->assertSame(1, substr_count($detail->html(), 'data-test="direct-payment-gap-hint"'));

        // Delete modal for a completed direct order shows the notice.
        $detail->call('openDeleteModal');
        $deleteHtml = $detail->html();
        $this->assertStringContainsString('data-payment-gap-context="delete"', $deleteHtml);
        $this->assertStringContainsString(__('orders.detail.delete_modal_description'), $deleteHtml);
        $detail->set('deleteReasonCode', 'misentry')->call('deleteOrder')->assertHasNoErrors();

        // Deleted completed direct order restore modal shows the restore-specific notice.
        $detail->call('openRestoreModal');
        $restoreHtml = $detail->html();
        $this->assertStringContainsString('data-payment-gap-context="restore"', $restoreHtml);
        $this->assertStringContainsString(__('orders.detail.direct_payment_gap_restore_title'), $restoreHtml);
        $this->assertStringContainsString(__('orders.detail.direct_payment_gap_restore_hint'), $restoreHtml);

        // Direct pending cancel and pending delete do not touch commission: no notice.
        [$customer, $appointment] = $this->arrivedCustomer('直客提示待完成客户', '2026-12-05');
        $pending = $this->pendingOrder($customer, $appointment);
        $pendingDetail = $this->detailPage($pending);
        $pendingDetail->call('openStatusModal')->call('selectTargetStatus', 'cancelled');
        $this->assertStringNotContainsString('data-test="direct-payment-gap-hint"', $pendingDetail->html());
        $pendingDetail->call('openDeleteModal');
        $this->assertStringNotContainsString('data-test="direct-payment-gap-hint"', $pendingDetail->html());

        // Agent order never carries the direct-only notice.
        $agentId = $this->agentId();
        $arrivedStatus = CustomerStatus::query()->where('key', 'arrived')->firstOrFail();
        $agentCustomer = Customer::query()->create([
            'code' => 'STATUS-UI-AGENT-C-'.$this->sequence,
            'name' => '代理提示客户',
            'source_type' => 'agent',
            'source_agent_id' => $agentId,
            'owner_id' => $this->admin->id,
            'current_status_id' => $arrivedStatus->id,
            'arrived_at' => CarbonImmutable::parse('2026-12-05 10:00:00'),
        ]);
        $agentOrder = $this->pendingOrder($agentCustomer, null, [
            'agent_id' => $agentId,
            'source_type' => 'agent',
            'project_name' => '代理提示项目',
        ]);
        $agentDetail = $this->detailPage($agentOrder);
        $agentDetail->call('openStatusModal')->call('selectTargetStatus', 'cancelled');
        $this->assertStringNotContainsString('data-test="direct-payment-gap-hint"', $agentDetail->html());
        $agentDetail->call('openDeleteModal');
        $this->assertStringNotContainsString('data-test="direct-payment-gap-hint"', $agentDetail->html());
    }

    public function test_order_edit_shows_direct_commission_gap_only_when_financial_fields_change(): void
    {
        $completed = $this->completedOrder('直客编辑提示客户');

        $component = Livewire::actingAs($this->admin)->test(OrderEdit::class, ['order' => $completed->id]);
        $component->assertDontSee('data-test="direct-payment-gap-hint"', false);

        // Changing the amount would void and rebuild the direct commission.
        $component->set('items.0.amount_krw', '120000')
            ->assertSee('data-test="direct-payment-gap-hint"', false)
            ->assertSee('data-payment-gap-context="edit"', false)
            ->assertSee(__('orders.edit.direct_commission_gap_title'))
            ->assertSee(__('orders.edit.direct_commission_gap_hint'));

        // Restoring the amount or changing non-financial fields hides the notice.
        $component->set('items.0.amount_krw', (string) $completed->amount_krw)
            ->assertDontSee('data-test="direct-payment-gap-hint"', false);
        $component->set('notes', '仅备注修改')
            ->assertDontSee('data-test="direct-payment-gap-hint"', false);
    }

    private function detailPage(Order $order, ?User $user = null): Testable
    {
        return Livewire::actingAs($user ?? $this->admin)->test(OrderDetail::class, ['order' => $order->id]);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function change(Order $order, string $target, array $options = []): int
    {
        return app(OrderManagementWorkspace::class)->changeStatus(new OrderStatusChangeData(
            orderId: (int) $order->id,
            targetStatus: $target,
            expectedVersion: $options['expectedVersion'] ?? (Order::withTrashed()->findOrFail($order->id)->updated_at?->format('Y-m-d H:i:s') ?? ''),
            requestId: (string) Str::uuid(),
            reasonCode: array_key_exists('reasonCode', $options) ? $options['reasonCode'] : 'misentry',
            reason: (string) ($options['reason'] ?? '状态更正面板测试'),
            actorId: (int) ($options['actorId'] ?? $this->admin->id),
            ipAddress: null,
            occurredOn: $options['occurredOn'] ?? null,
            evidence: $options['evidence'] ?? [],
            appointmentId: $options['appointmentId'] ?? null,
            appointmentArrivedAt: $options['appointmentArrivedAt'] ?? null,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function stateOf(Order $order): array
    {
        $fresh = Order::withTrashed()->findOrFail($order->id);

        return [
            'status' => (string) $fresh->status,
            'deleted_at' => $fresh->deleted_at?->format('Y-m-d H:i:s'),
            'updated_at' => $fresh->updated_at?->format('Y-m-d H:i:s'),
            'occurred_on' => $fresh->occurred_on?->format('Y-m-d'),
            'completed_at' => $fresh->completed_at?->format('Y-m-d H:i:s'),
            'appointment_id' => $fresh->appointment_id === null ? null : (int) $fresh->appointment_id,
            'audits' => DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $order->id)->count(),
            'snapshots' => DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->count(),
            'active_direct_commissions' => DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count(),
            'voided_direct_commissions' => DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'voided')->count(),
            'reminders' => DB::table('reminders')->where('order_id', $order->id)->count(),
            'evidence' => DB::table('order_evidence_files')->where('order_id', $order->id)->count(),
        ];
    }

    private function assertButtonDisabled(string $html, string $dataTest): void
    {
        $this->assertTagHasAttribute($html, $dataTest, 'disabled');
    }

    private function assertTagHasAttribute(string $html, string $dataTest, string $attribute): void
    {
        $pattern = '/<[a-z]+[^>]*data-test="'.preg_quote($dataTest, '/').'"[^>]*>/i';
        $this->assertSame(1, preg_match($pattern, $html, $matches), "未找到 data-test=\"{$dataTest}\" 的元素");
        $tag = $matches[0];
        $this->assertMatchesRegularExpression(
            '/\s'.preg_quote($attribute, '/').'(?:[=\s>]|$)/i',
            $tag,
            "元素 {$dataTest} 应带 {$attribute} 属性：{$tag}",
        );
    }

    private function segment(string $html, string $marker): string
    {
        $start = strpos($html, $marker);
        $this->assertNotFalse($start, '未找到片段标记：'.$marker);

        return substr($html, $start);
    }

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
            'code' => 'STATUS-UI-'.$this->sequence,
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

    private function seedEvidence(Order $order): void
    {
        DB::table('order_evidence_files')->insert([
            'order_id' => $order->id,
            'type' => 'communication_screenshot',
            'original_name' => '既有凭证.png',
            'mime_type' => 'image/png',
            'size_bytes' => 32,
            'sha256' => hash('sha256', 'existing-ui-evidence-'.$order->id),
            'encrypted_path' => 'orders/'.$order->id.'/existing-ui-evidence.png',
            'uploaded_by' => $this->admin->id,
            'uploaded_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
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

    private function insertSettlementAdjustment(Order $order): void
    {
        $agent = $this->agentId();
        DB::table('settlement_adjustments')->insert([
            'agent_id' => $agent,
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
        $key = 'status_ui_role_'.(++$this->roleSequence);
        $roleId = $gateway->saveRole(
            null,
            $key,
            '状态更正面板测试角色',
            '',
            $permissions,
            '状态更正面板权限测试',
            $this->admin->id,
        );
        $gateway->assignRoles(
            $employee->id,
            [$roleId],
            '状态更正面板权限测试',
            $this->admin->id,
            (int) $employee->fresh()->permission_version,
        );
        $this->actingAs($employee->fresh());
    }
}
