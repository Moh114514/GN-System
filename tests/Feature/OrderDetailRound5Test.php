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
use App\Modules\Order\Application\Data\OrderActionData;
use App\Modules\Order\Application\Data\OrderEvidenceUploadData;
use App\Modules\Order\Application\Data\OrderStatusChangeData;
use App\Modules\Order\Application\Services\CompletedOrderRegistrar;
use App\Modules\Order\Application\Services\OrderManagementWorkspace;
use App\Modules\Order\Infrastructure\Models\Appointment;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Order\Presentation\Livewire\OrderDetail;
use App\Modules\Settlement\Application\Contracts\DirectCommissionConfigurationGateway;
use App\Modules\Settlement\Infrastructure\Models\CommissionRule;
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
 * Fifth-round acceptance on the real order detail page (ADR-0016):
 * #340-like no-arrival history, modal-only void/delete/recovery, no writes on
 * cancel/close, idempotent double-submit guard, role visibility and Livewire
 * query-count budget.
 */
final class OrderDetailRound5Test extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Institution $institution;

    private int $sequence = 0;

    private int $roleSequence = 0;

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
        app(DirectCommissionConfigurationGateway::class)->saveRate(
            rateBps: 300,
            effectiveFrom: CarbonImmutable::parse('2026-11-20'),
            effectiveUntil: null,
            reason: '第五轮验收测试费率',
            actorId: $this->admin->id,
            ipAddress: null,
        );
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        Carbon::setTestNow();
        app()->setLocale((string) config('app.locale'));
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // 1-3. Initial #340-like page: no misleading banners, no legacy actions,
    // delete is not a primary header button.
    // ------------------------------------------------------------------

    public function test_340_like_initial_page_hides_misleading_blockers_and_legacy_actions(): void
    {
        $fixture = $this->noArrivalHistoricalOrder('无到院历史验收单');
        $order = $fixture['order'];
        $before = $this->stateOf($order);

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
            ->assertSee('data-status="completed"', false)
            ->assertSee('data-test="settlement-badge"', false)
            ->assertSee('data-settlement-state="awaiting_settlement"', false)
            ->assertSee('data-test="lock-badge"', false)
            ->assertSee('data-locked="0"', false)
            ->assertSee(__('orders.detail.lock_badge_unlocked'))
            // Business facts first: info, items, amount and consumption date.
            ->assertSee('data-test="order-info"', false)
            ->assertSee('data-test="order-items"', false)
            ->assertSee('data-test="order-item-row"', false)
            ->assertSee('3,500,000')
            ->assertSee('3,000,000')
            ->assertSee('500,000')
            ->assertSee('data-test="order-amount"', false)
            ->assertSee('data-test="order-occurred-on"', false)
            ->assertSee('2026-12-05')
            ->assertSee('data-test="order-completed-at"', false)
            ->assertSee(__('orders.detail.completed_time'))
            ->assertSee('data-test="completion-precision"', false)
            ->assertSee('data-test="agent-commission-card"', false)
            ->assertSee('201,250')
            ->assertSee('5.75%')
            ->assertSee('data-test="order-audit"', false)
            // No legacy action card / status editor / reason box / preview / blockers aggregate.
            ->assertDontSee('data-test="order-actions"', false)
            ->assertDontSee('data-test="status-editor"', false)
            ->assertDontSee('data-test="complete-panel"', false)
            ->assertDontSee('data-test="action-preview"', false)
            ->assertDontSee('data-test="action-blockers"', false)
            ->assertDontSee('data-test="status-transition-panel"', false)
            ->assertDontSee('data-test="order-status-modal"', false)
            ->assertDontSee('data-test="delete-order-modal"', false)
            ->assertDontSee('data-test="status-reason-section"', false)
            ->assertDontSee('data-test="status-reason-code"', false)
            ->assertDontSee('data-test="status-appointment"', false)
            ->assertDontSee('data-test="status-evidence"', false)
            ->assertDontSee('data-test="status-impact"', false)
            ->assertDontSee('data-test="communication-screenshots"', false)
            // No global "cannot complete / cannot recover / missing arrival / missing evidence" banner.
            ->assertDontSee(__('orders.detail.actions_title'))
            ->assertDontSee(__('orders.detail.pending_first_hint'))
            ->assertDontSee(__('orders.detail.complete_panel_title'))
            ->assertDontSee(__('orders.detail.status_locked_title'))
            ->assertDontSee(__('orders.detail.status_hard_blockers_title'))
            ->assertDontSee(__('orders.detail.status_legacy_inspector_title'))
            ->assertDontSee(__('order_lifecycle.errors.appointment_missing'))
            ->assertDontSee(__('order_lifecycle.errors.evidence_required'))
            ->assertDontSee(__('orders.errors.order_evidence_required'))
            ->assertDontSee(__('order_lifecycle.errors.legacy_completion_manual_review'))
            ->assertDontSee(__('orders.detail.status_target_picker_hint'))
            ->assertDontSee(__('orders.detail.status_submit'));

        // Delete is inside the more-actions menu, after the header primary actions.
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

        // Rendering the page is read-only.
        $this->assertSame($before, $this->stateOf($order));
        $this->assertSame(0, Appointment::query()->where('customer_id', $fixture['customer']->id)->count());
    }

    // ------------------------------------------------------------------
    // 4 / 8. #340-like no-arrival order can be voided via the modal and
    // reconfirmed only with a real arrival + evidence.
    // ------------------------------------------------------------------

    public function test_340_like_order_can_be_voided_and_reconfirmed_only_with_real_arrival_and_evidence(): void
    {
        $fixture = $this->noArrivalHistoricalOrder('无到院历史作废验收单');
        $order = $fixture['order'];
        $customer = $fixture['customer'];
        $firstCompletedAt = $order->fresh()->completed_at?->format('Y-m-d H:i:s');
        $arrivedAtBefore = $customer->fresh()->arrived_at?->toDateTimeString();

        $component = $this->detailPage($order)->call('openStatusModal')->call('selectTargetStatus', 'cancelled');
        // The void target is directly executable without any arrival or evidence input.
        $component
            ->assertSet('targetStatus', 'cancelled')
            ->assertSee('data-test="status-selected-target"', false)
            ->assertDontSee('data-test="status-hard-blockers"', false)
            ->assertSee('data-test="status-reason-section"', false)
            ->assertSee('data-test="status-reason-code"', false)
            ->assertDontSee('data-test="status-appointment"', false)
            ->assertDontSee('data-test="status-evidence"', false)
            ->assertDontSee('data-test="status-occurred-on-section"', false)
            ->assertSee('data-test="status-impact"', false)
            ->assertSee('data-impact-key="commission"', false)
            ->assertSee('data-impact-key="recovery"', false)
            ->assertSee(__('orders.detail.impact_recovery_appointment'))
            ->assertSee('data-test="status-change-submit"', false)
            ->assertSee('data-allowed="1"', false);

        // "other" needs an explanation; "no_arrival" without explanation is enough.
        $component->set('reasonCode', 'other')->call('changeOrderStatus')
            ->assertHasErrors('reason')
            ->assertSee(__('orders.errors.reason_description_required'));
        $this->assertSame('completed', $order->fresh()->status);

        $component->set('reasonCode', 'no_arrival')->set('reason', '')->call('changeOrderStatus')->assertHasNoErrors();
        $voided = $order->fresh();
        $this->assertSame('cancelled', $voided->status);
        $this->assertNull($voided->completed_at);
        $this->assertNull($voided->occurred_on);
        $this->assertNull($voided->appointment_id);
        $this->assertSame(0, Appointment::query()->count());
        $this->assertSame($arrivedAtBefore, $customer->fresh()->arrived_at?->toDateTimeString());
        $this->assertSame(0, DB::table('order_commissions')->where('order_id', $order->id)->count());
        $voidAudit = DB::table('activity_log')
            ->where('log_name', 'order')
            ->where('subject_id', $order->id)
            ->where('event', 'voided')
            ->sole();
        $voidProps = json_decode((string) $voidAudit->properties, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('no_arrival', $voidProps['reason_code']);
        $this->assertSame('未实际到院', $voidProps['reason']);
        $voidSnapshot = DB::table('order_lifecycle_snapshots')
            ->where('order_id', $order->id)
            ->where('action', 'void_completed')
            ->sole();
        $payload = json_decode((string) $voidSnapshot->snapshot, true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('appointment_id', $payload['order']);
        $this->assertNull($payload['order']['appointment_id']);
        $this->assertArrayHasKey('appointment', $payload);
        $this->assertNull($payload['appointment']);
        $this->assertSame('no_arrival', $voidSnapshot->reason_code);

        // Reconfirm: no real arrival and no evidence yet -> editable inputs are
        // offered (allowed=true) and submitting reports the missing facts.
        $component->call('openStatusModal')->call('selectTargetStatus', 'completed');
        $component
            ->assertSet('targetStatus', 'completed')
            ->assertSet('occurredOn', '2026-12-05')
            ->assertSee('data-test="status-selected-target"', false)
            ->assertDontSee('data-test="status-hard-blockers"', false)
            ->assertSee('data-test="status-appointment"', false)
            ->assertSee('data-test="appointment-no-match"', false)
            ->assertSee(__('orders.detail.appointment_no_match'))
            ->assertSee('data-test="appointment-arrived-at"', false)
            ->assertSee('data-test="status-evidence"', false)
            ->assertSee('data-test="evidence-required-hint"', false)
            ->assertSee(__('orders.detail.evidence_required_hint'))
            ->assertSee('data-test="status-reason-section"', false)
            ->assertSee('data-test="status-reason-code"', false)
            ->assertSee('data-test="status-change-submit"', false)
            ->assertSee('data-allowed="1"', false);

        $appointmentsBefore = Appointment::query()->count();
        $auditBefore = DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $order->id)->count();
        $component->call('changeOrderStatus')
            ->assertHasErrors(['appointment', 'evidence'])
            ->assertSee(__('order_lifecycle.errors.appointment_missing'))
            ->assertSee(__('orders.errors.order_evidence_required'));
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame($appointmentsBefore, Appointment::query()->count());
        $this->assertSame($auditBefore, DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $order->id)->count());

        // Real arrival backfill requires an explanation; evidence is still missing.
        $component->set('appointmentArrivedAt', '2026-12-05T10:00');
        $component
            ->assertSet('occurredOn', '2026-12-05')
            ->assertSee('data-test="status-reason-required-hint"', false)
            ->assertSee(__('orders.detail.status_reason_required_hint'));
        $component->set('reasonCode', 'misentry')->set('reason', '')->call('changeOrderStatus')
            ->assertHasErrors('reason')
            ->assertSee(__('orders.errors.reason_description_required'));
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame($appointmentsBefore, Appointment::query()->count());

        $component->set('reason', '核对聊天记录后补录真实到院与凭证');
        $component->call('changeOrderStatus')
            ->assertHasErrors('evidence')
            ->assertSee(__('orders.errors.order_evidence_required'));
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame($appointmentsBefore, Appointment::query()->count(), '失败提交不得留下补录的预约');

        // Providing both the real arrival and the evidence restores the original completion.
        $component->set('communicationScreenshots', [UploadedFile::fake()->image('round5-void-arrival.png')]);
        $component->call('changeOrderStatus')->assertHasNoErrors();

        $restored = $order->fresh();
        $this->assertSame('completed', $restored->status);
        $this->assertSame('2026-12-05', $restored->occurred_on?->toDateString());
        $this->assertSame($firstCompletedAt, $restored->completed_at?->format('Y-m-d H:i:s'));
        $this->assertNotNull($restored->appointment_id);
        $this->assertSame(1, Appointment::query()->where('customer_id', $customer->id)->count());
        $created = Appointment::query()->where('customer_id', $customer->id)->sole();
        $this->assertSame((int) $created->id, (int) $restored->appointment_id);
        $this->assertSame('2026-12-05', $created->arrived_at?->setTimezone('Asia/Shanghai')->toDateString());
        $this->assertSame($arrivedAtBefore, $customer->fresh()->arrived_at?->toDateTimeString(), '客户最近到院不得被占用');
        $this->assertSame(1, DB::table('order_evidence_files')->where('order_id', $order->id)->count());
        $this->assertDatabaseHas('order_commissions', [
            'order_id' => $order->id,
            'agent_id' => $fixture['agent']->id,
            'rate_bps' => 575,
            'amount_krw' => 201250,
        ]);
        $this->assertSame(1, DB::table('order_commissions')->where('order_id', $order->id)->count());
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $order->id,
            'action' => 'reconfirmed',
            'restored_from_snapshot_id' => $voidSnapshot->id,
            'reason_code' => 'misentry',
            'reason' => '核对聊天记录后补录真实到院与凭证',
        ]);
        $reconfirmAudit = DB::table('activity_log')
            ->where('log_name', 'order')
            ->where('subject_id', $order->id)
            ->where('event', 'reconfirmed')
            ->sole();
        $reconfirmProps = json_decode((string) $reconfirmAudit->properties, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('misentry', $reconfirmProps['reason_code']);
        $this->assertSame('核对聊天记录后补录真实到院与凭证', $reconfirmProps['reason']);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'appointment_backfilled',
        ]);
        $component->assertSet('statusModalOpen', false)->assertDontSee('data-test="order-status-modal"', false);
    }

    // ------------------------------------------------------------------
    // 4 / 9. #340-like delete modal: recovery hint, delete, restore-original
    // hard block, recycle-bin restore and reconfirm recovery path.
    // ------------------------------------------------------------------

    public function test_340_like_delete_modal_shows_recovery_hint_and_restore_original_is_hard_blocked(): void
    {
        $fixture = $this->noArrivalHistoricalOrder('无到院历史删除验收单');
        $order = $fixture['order'];
        $customer = $fixture['customer'];
        $firstCompletedAt = $order->fresh()->completed_at?->format('Y-m-d H:i:s');
        $arrivedAtBefore = $customer->fresh()->arrived_at?->toDateTimeString();

        $component = $this->detailPage($order);
        $component->call('openDeleteModal')
            ->assertDispatched('modal-show')
            ->assertSet('deleteModalOpen', true)
            ->assertSee('data-test="delete-order-modal"', false)
            ->assertDontSee('data-test="delete-hard-blockers"', false)
            ->assertSee('data-test="delete-impact"', false)
            ->assertSee('data-test="delete-recovery-hint" data-impact-key="snapshot"', false)
            ->assertSee(__('orders.detail.delete_recovery_appointment_hint'))
            ->assertSee(__('orders.detail.impact_commission_void', ['amount' => number_format(201250)]))
            ->assertDontSee(__('orders.detail.impact_recovery_appointment'))
            ->assertSee('data-test="delete-reason-section"', false)
            ->assertSee('data-test="delete-reason-code"', false)
            ->assertSee('data-test="delete-reason-optional-hint"', false)
            ->assertDontSee('data-test="delete-reason-required-hint"', false)
            ->assertSee('data-test="delete-order-confirm"', false)
            ->assertSee('data-allowed="1"', false);

        // Delete with no_arrival and no explanation; no fake arrival is created.
        $component->set('deleteReasonCode', 'no_arrival')->set('deleteReason', '');
        $component->call('deleteOrder')->assertHasNoErrors();

        $deleted = Order::withTrashed()->findOrFail($order->id);
        $this->assertTrue($deleted->trashed());
        $this->assertSame('cancelled', $deleted->status);
        $this->assertNull($deleted->appointment_id);
        $this->assertSame(0, Appointment::query()->count());
        $this->assertSame($arrivedAtBefore, $customer->fresh()->arrived_at?->toDateTimeString());
        $this->assertSame(0, DB::table('order_commissions')->where('order_id', $order->id)->count());
        $deleteAudit = DB::table('activity_log')
            ->where('log_name', 'order')
            ->where('subject_id', $order->id)
            ->where('event', 'deleted')
            ->sole();
        $deleteProps = json_decode((string) $deleteAudit->properties, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('no_arrival', $deleteProps['reason_code']);
        $this->assertSame('未实际到院', $deleteProps['reason']);
        $deleteSnapshot = DB::table('order_lifecycle_snapshots')
            ->where('order_id', $order->id)
            ->where('action', 'delete_with_effects')
            ->sole();
        $payload = json_decode((string) $deleteSnapshot->snapshot, true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('appointment_id', $payload['order']);
        $this->assertNull($payload['order']['appointment_id']);
        $this->assertArrayHasKey('appointment', $payload);
        $this->assertNull($payload['appointment']);
        $this->assertSame('no_arrival', $deleteSnapshot->reason_code);

        // Deleted page: recovery entries appear; restore-original modal reports the
        // hard blockers (missing real arrival + evidence) and cannot submit.
        $component
            ->assertSee('data-test="deleted-info"', false)
            ->assertSee('data-test="restore-order-action"', false)
            ->assertSee('data-test="restore-original-trigger"', false)
            ->assertDontSee('data-test="change-status-action"', false);

        $stateAfterDelete = $this->stateOf($order);
        $component->call('openRestoreModal')
            ->assertDispatched('modal-show')
            ->assertSet('restoreModalOpen', true)
            ->assertSee('data-test="restore-completion-modal"', false)
            ->assertSee('data-test="restore-hard-blockers"', false)
            ->assertSee(__('orders.errors.order_evidence_required'))
            ->assertSee(__('order_lifecycle.errors.appointment_missing'))
            ->assertDontSee('data-test="restore-reason-section"', false)
            ->assertDontSee('data-test="restore-reason-code"', false)
            ->assertSee('data-test="restore-impact"', false)
            ->assertSee('data-test="restore-original-confirm"', false)
            ->assertSee('data-allowed="0"', false);
        $this->assertTagHasAttribute($component->html(), 'restore-original-confirm', 'disabled');

        $component->call('restoreOriginal')
            ->assertHasErrors('restore')
            ->assertSee('data-test="restore-error"', false);
        $this->assertSame($stateAfterDelete, $this->stateOf($order));
        $this->assertSame(0, Appointment::query()->count(), '被拒绝的恢复原完成不得留下虚假预约');
        $this->assertTrue(Order::withTrashed()->findOrFail($order->id)->trashed());

        // Close/cancel of the restore modal writes nothing either.
        $component->call('closeRestoreModal')
            ->assertDispatched('modal-close')
            ->assertSet('restoreModalOpen', false)
            ->assertSet('restoreReasonCode', '')
            ->assertSet('restoreReason', '')
            ->assertSet('restoreError', '')
            ->assertDontSee('data-test="restore-completion-modal"', false);
        $this->assertSame($stateAfterDelete, $this->stateOf($order));

        // Official recovery path: restore from recycle bin -> reopen stays cancelled,
        // then the status modal reconfirms with a real arrival + evidence.
        $component->call('restoreOrder')->assertHasNoErrors();
        $restoredOrder = Order::withTrashed()->findOrFail($order->id);
        $this->assertFalse($restoredOrder->trashed());
        $this->assertSame('cancelled', $restoredOrder->status);
        $this->assertNull($restoredOrder->appointment_id);
        $component
            ->assertDontSee('data-test="deleted-info"', false)
            ->assertSee('data-test="change-status-action"', false)
            ->assertDontSee('data-test="restore-original-trigger"', false);

        $component->call('openStatusModal')->call('selectTargetStatus', 'completed');
        $component
            ->assertSet('targetStatus', 'completed')
            ->assertSee('data-test="status-appointment"', false)
            ->assertSee('data-test="appointment-no-match"', false)
            ->assertSee('data-test="status-evidence"', false)
            ->assertSee('data-test="evidence-required-hint"', false)
            ->assertDontSee('data-test="status-hard-blockers"', false)
            ->assertSee('data-test="status-change-submit"', false)
            ->assertSee('data-allowed="1"', false);

        $component->set('appointmentArrivedAt', '2026-12-05T10:00');
        $component->set('reasonCode', 'misentry');
        $component->set('reason', '核对后补录真实到院与凭证');
        $component->set('communicationScreenshots', [UploadedFile::fake()->image('round5-delete-arrival.png')]);
        $component->call('changeOrderStatus')->assertHasNoErrors();

        $completed = $order->fresh();
        $this->assertSame('completed', $completed->status);
        $this->assertSame('2026-12-05', $completed->occurred_on?->toDateString());
        $this->assertSame($firstCompletedAt, $completed->completed_at?->format('Y-m-d H:i:s'));
        $this->assertNotNull($completed->appointment_id);
        $this->assertSame(1, Appointment::query()->where('customer_id', $customer->id)->count());
        $this->assertSame($arrivedAtBefore, $customer->fresh()->arrived_at?->toDateTimeString());
        $this->assertSame(1, DB::table('order_evidence_files')->where('order_id', $order->id)->count());
        $this->assertDatabaseHas('order_commissions', [
            'order_id' => $order->id,
            'agent_id' => $fixture['agent']->id,
            'rate_bps' => 575,
            'amount_krw' => 201250,
        ]);
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $order->id,
            'action' => 'reconfirmed',
            'restored_from_snapshot_id' => $deleteSnapshot->id,
            'reason_code' => 'misentry',
            'reason' => '核对后补录真实到院与凭证',
        ]);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'reconfirmed',
        ]);
    }

    // ------------------------------------------------------------------
    // 9. Opening / closing modal candidates never writes any side effect.
    // ------------------------------------------------------------------

    public function test_opening_and_cancelling_modals_does_not_write_any_side_effect(): void
    {
        $fixture = $this->noArrivalHistoricalOrder('无写入验收单');
        $order = $fixture['order'];
        $before = $this->stateOf($order);
        $requestId = null;

        $component = $this->detailPage($order);
        $requestId = $component->get('requestId');
        $this->assertNotSame('', $requestId);

        // Status modal: open, select target, type values, close.
        $component->call('openStatusModal')->call('selectTargetStatus', 'cancelled');
        $component->set('reasonCode', 'other')->set('reason', '不会提交的说明');
        $component->call('closeStatusModal')
            ->assertDispatched('modal-close')
            ->assertSet('targetStatus', '')
            ->assertSet('reasonCode', '')
            ->assertSet('reason', '');
        $this->assertSame($before, $this->stateOf($order));

        // Second target with arrival + evidence filled in, then closed via reset hook.
        $component->call('openStatusModal')->call('selectTargetStatus', 'completed');
        $component->set('appointmentArrivedAt', '2026-12-05T10:00');
        $component->set('reason', '补录说明但不提交');
        $component->set('communicationScreenshots', [UploadedFile::fake()->image('not-submitted.png')]);
        $component->call('resetStatusForm');
        $component
            ->assertSet('statusModalOpen', false)
            ->assertSet('appointmentArrivedAt', '')
            ->assertSet('communicationScreenshots', [])
            ->assertSet('showEvidenceUpload', false)
            ->assertDontSee('data-test="order-status-modal"', false);
        $this->assertSame($before, $this->stateOf($order));
        $this->assertSame(0, Appointment::query()->count());

        // Delete modal: open, type values, close.
        $component->call('openDeleteModal')->assertSet('deleteModalOpen', true);
        $component->set('deleteReasonCode', 'other')->set('deleteReason', '不会提交的删除说明');
        $component->call('closeDeleteModal')
            ->assertSet('deleteModalOpen', false)
            ->assertSet('deleteReasonCode', '')
            ->assertSet('deleteReason', '');
        $this->assertSame($before, $this->stateOf($order));
        $this->assertNull(Order::withTrashed()->findOrFail($order->id)->deleted_at);

        // Cancelling did not rotate the request id either.
        $this->assertSame($requestId, $component->get('requestId'));
    }

    // ------------------------------------------------------------------
    // 10. UI double-submit guard + backend idempotency (same request id).
    // ------------------------------------------------------------------

    public function test_double_submit_is_guarded_by_reset_and_rotated_request_id(): void
    {
        $fixture = $this->noArrivalHistoricalOrder('重复提交验收单');
        $order = $fixture['order'];

        // First void submit succeeds and rotates the request id.
        $component = $this->detailPage($order)->call('openStatusModal')->call('selectTargetStatus', 'cancelled');
        $firstRequestId = $component->get('requestId');
        $firstExpectedVersion = $component->get('expectedVersion');
        $component->set('reasonCode', 'no_arrival')->set('reason', '');
        $component->call('changeOrderStatus')->assertHasNoErrors();
        $afterFirst = $this->stateOf($order);
        $this->assertSame(1, $afterFirst['snapshots']);
        $this->assertNotSame($firstRequestId, $component->get('requestId'));
        $component->assertSet('statusModalOpen', false);

        // A second click without selecting a target cannot write anything again.
        $component->call('changeOrderStatus')->assertHasErrors('targetStatus');
        $this->assertSame($afterFirst, $this->stateOf($order));

        // Backend replay with the very same request id is idempotent even though
        // the order already moved to cancelled: no duplicate audit/snapshot.
        $workspace = app(OrderManagementWorkspace::class);
        $versionBeforeReplay = $this->version($order->id);
        $replay = new OrderStatusChangeData(
            orderId: $order->id,
            targetStatus: 'cancelled',
            expectedVersion: $firstExpectedVersion,
            requestId: $firstRequestId,
            reasonCode: 'no_arrival',
            reason: '',
            actorId: $this->admin->id,
            ipAddress: null,
        );
        $this->assertSame($order->id, $workspace->changeStatus($replay));
        $this->assertSame($afterFirst, $this->stateOf($order));
        $this->assertSame($versionBeforeReplay, $this->version($order->id));

        // Delete: first confirmation writes once; a repeated click reports the
        // action is unavailable and does not duplicate audit/snapshot.
        $order->refresh();
        $component = $this->detailPage($order)->call('openDeleteModal');
        $deleteRequestId = $component->get('requestId');
        $component->set('deleteReasonCode', 'no_arrival')->set('deleteReason', '');
        $component->call('deleteOrder')->assertHasNoErrors();
        $afterDelete = $this->stateOf($order);
        $this->assertTrue(Order::withTrashed()->findOrFail($order->id)->trashed());
        $this->assertNotSame($deleteRequestId, $component->get('requestId'));

        $component->call('deleteOrder');
        $component->assertSet('deleteError', __('orders.detail.action_unavailable'));
        $this->assertSame($afterDelete, $this->stateOf($order));
        $this->assertSame(1, DB::table('activity_log')
            ->where('log_name', 'order')
            ->where('subject_id', $order->id)
            ->where('event', 'deleted')
            ->count());
    }

    // ------------------------------------------------------------------
    // 13. Delete/recovery visibility follows the real role permissions.
    // ------------------------------------------------------------------

    public function test_delete_entry_visibility_follows_role_permissions(): void
    {
        $employee = $this->employee('删除权限角色员工');
        [$pendingCustomer, $pendingAppointment] = $this->arrivedCustomer('待完成删除权限客户', '2026-12-05', null, $employee);
        $pendingOrder = $this->pendingOrder($pendingCustomer, $pendingAppointment);
        [$completedCustomer, $completedAppointment] = $this->arrivedCustomer('已完成删除权限客户', '2026-12-05', null, $employee);
        $completedOrder = $this->pendingOrder($completedCustomer, $completedAppointment);
        $this->change($completedOrder, 'completed', [
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reasonCode' => null,
            'reason' => '',
        ]);
        $completedOrder->refresh();

        // Role with view + cancel + delete but WITHOUT rollback_completed:
        // pending delete is allowed (cancel+delete), completed delete and all
        // completed-order status targets are hidden.
        $this->asEmployeeWithRole($employee, [
            'direct.customers.view' => ['own'],
            'direct.orders.view' => ['own'],
            'direct.orders.cancel' => ['own'],
            'direct.orders.delete' => ['own'],
        ]);

        $pendingComponent = Livewire::actingAs($employee)->test(OrderDetail::class, ['order' => $pendingOrder->id]);
        $pendingComponent
            ->assertSee('data-test="change-status-action"', false)
            ->assertSee('data-test="order-more-actions"', false)
            ->assertSee('data-test="delete-order-trigger"', false);
        $pendingComponent->call('openDeleteModal')
            ->assertSet('deleteModalOpen', true)
            ->assertSee('data-test="delete-order-modal"', false)
            ->assertSee('data-test="delete-reason-code"', false);
        $pendingComponent->call('closeDeleteModal');

        $completedComponent = Livewire::actingAs($employee)->test(OrderDetail::class, ['order' => $completedOrder->id]);
        $completedComponent
            ->assertDontSee('data-test="change-status-action"', false)
            ->assertDontSee('data-test="delete-order-trigger"', false)
            ->assertDontSee('data-test="order-more-actions"', false);
        $completedComponent->call('openStatusModal')
            ->assertSee('data-test="status-no-targets"', false)
            ->assertDontSee('data-test="status-target-option"', false);
        $completedComponent->call('openDeleteModal')
            ->assertSet('deleteModalOpen', false)
            ->assertDontSee('data-test="delete-order-modal"', false);

        $completedBefore = $this->stateOf($completedOrder);
        $pendingBefore = $this->stateOf($pendingOrder);

        // The employee can still delete the pending order (cancel + delete granted).
        $pendingComponent->call('openDeleteModal');
        $pendingComponent->set('deleteReasonCode', 'misentry')->set('deleteReason', '');
        $pendingComponent->call('deleteOrder')->assertHasNoErrors();
        $this->assertTrue(Order::withTrashed()->findOrFail($pendingOrder->id)->trashed());

        // The completed order was untouched by every hidden/denied entry.
        $this->assertSame($completedBefore, $this->stateOf($completedOrder));
        $this->assertNull(Order::withTrashed()->findOrFail($completedOrder->id)->deleted_at);
        $this->assertSame('completed', $completedOrder->fresh()->status);
        $this->assertSame($pendingBefore['status'], 'pending');
    }

    // ------------------------------------------------------------------
    // 14. Query-count budget: initial renders and interaction requests stay
    // far below the old action-aggregation page, panel candidates are only
    // queried when the selected target needs an arrival.
    // ------------------------------------------------------------------

    public function test_query_counts_stay_within_budget_and_candidates_are_only_queried_when_needed(): void
    {
        // (a) Pending order with a linked arrival: initial render, open modal,
        // select completed, switch to cancelled.
        [$customer, $appointment] = $this->arrivedCustomer('查询预算待完成客户', '2026-12-05');
        $pending = $this->pendingOrder($customer, $appointment);
        $pendingInitial = $this->measureQueries(fn () => $this->detailPage($pending));
        $this->assertLessThanOrEqual(290, $pendingInitial['count'], 'pending 初始渲染查询数');
        $this->assertSame([], $this->candidateQueries($pendingInitial['queries']), '未选目标时不得查询到院候选');

        // Follow-up Livewire requests are measured without the initial mount.
        $pendingModal = $this->measureRequest($pending, static fn ($c) => $c->call('openStatusModal'));
        $this->assertLessThanOrEqual(230, $pendingModal['count'], 'pending 打开弹窗查询数');

        $selectCompleted = $this->measureRequest($pending, static fn ($c) => $c->call('selectTargetStatus', 'completed'));
        $this->assertLessThanOrEqual(230, $selectCompleted['count'], 'pending 选择已完成目标查询数');
        $this->assertSame([], $this->candidateQueries($selectCompleted['queries']), '已有有效关联到院时不需要候选查询');

        $switchCancelled = $this->measureRequest($pending, static fn ($c) => $c->call('selectTargetStatus', 'cancelled'));
        $this->assertLessThanOrEqual(230, $switchCancelled['count'], 'pending 切换取消目标查询数');
        $this->assertSame([], $this->candidateQueries($switchCancelled['queries']));

        // (b) Completed order: initial render stays under budget; each follow-up
        // request runs the panel's two previews + delete preview only once.
        $completed = $this->completedOrder('查询预算已完成客户');
        $completedInitial = $this->measureQueries(fn () => $this->detailPage($completed));
        $this->assertLessThanOrEqual(300, $completedInitial['count'], 'completed 初始渲染查询数');
        $this->assertSame([], $this->candidateQueries($completedInitial['queries']));
        $completedModal = $this->measureRequest($completed, static fn ($c) => $c->call('openStatusModal'));
        $this->assertLessThanOrEqual(260, $completedModal['count'], 'completed 打开弹窗查询数');
        $this->assertSame([], $this->candidateQueries($completedModal['queries']));

        // (c) Locked order: no previews/delete panel are computed; tiny budget.
        [$lockedCustomer, $lockedAppointment] = $this->arrivedCustomer('查询预算锁定客户', '2026-12-05');
        $locked = $this->pendingOrder($lockedCustomer, $lockedAppointment);
        DB::table('settlement_adjustments')->insert([
            'agent_id' => $this->agentId(),
            'source_order_id' => $locked->id,
            'order_commission_id' => null,
            'original_settlement_id' => null,
            'target_settlement_id' => null,
            'adjustment_key' => 'round5-budget-lock-'.$locked->id,
            'eligible_period_start' => '2026-12-01',
            'consumption_delta_krw' => 0,
            'commission_delta_krw' => 0,
            'reason' => '查询预算锁定',
            'created_by' => $this->admin->id,
            'snapshot' => '{}',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $lockedInitial = $this->measureQueries(fn () => $this->detailPage($locked));
        $this->assertLessThanOrEqual(130, $lockedInitial['count'], 'locked 初始渲染查询数');
        $lockedModal = $this->measureRequest($locked, static fn ($c) => $c->call('openStatusModal'));
        $this->assertLessThanOrEqual(130, $lockedModal['count'], 'locked 打开弹窗查询数');
        $this->assertSame([], $this->candidateQueries($lockedModal['queries']));

        // (d) Deleted order with a restorable completion snapshot: initial
        // render + restore modal are bounded; no candidate query is needed.
        $deletable = $this->completedOrder('查询预算删除客户');
        app(OrderManagementWorkspace::class)->deleteWithEffects(new OrderActionData(
            orderId: (int) $deletable->id,
            expectedVersion: (string) $deletable->fresh()->updated_at?->format('Y-m-d H:i:s'),
            requestId: (string) Str::uuid(),
            reasonCode: 'misentry',
            reason: '',
            actorId: $this->admin->id,
            ipAddress: null,
        ));
        $deletedInitial = $this->measureQueries(fn () => $this->detailPage($deletable));
        $this->assertLessThanOrEqual(130, $deletedInitial['count'], 'deleted 初始渲染查询数');
        $this->assertSame([], $this->candidateQueries($deletedInitial['queries']));
        $deletedRestore = $this->measureRequest($deletable, static fn ($c) => $c->call('openRestoreModal'));
        $this->assertLessThanOrEqual(230, $deletedRestore['count'], 'deleted 打开恢复弹窗查询数');
        $this->assertSame([], $this->candidateQueries($deletedRestore['queries']));

        // (e) No-arrival pending order: initial render must not query candidates;
        // selecting the completion target queries candidates once for that request.
        [$noArrivalCustomer] = $this->arrivedCustomer('查询预算无到院客户', '2026-12-05');
        DB::table('appointments')->where('customer_id', $noArrivalCustomer->id)->delete();
        $noArrival = $this->pendingOrder($noArrivalCustomer, null, ['occurred_on' => null]);
        $noArrivalInitial = $this->measureQueries(fn () => $this->detailPage($noArrival));
        $this->assertLessThanOrEqual(320, $noArrivalInitial['count'], '无到院 pending 初始渲染查询数');
        $this->assertSame([], $this->candidateQueries($noArrivalInitial['queries']), '初始渲染不得查询到院候选');

        $noArrivalSelect = $this->measureRequest($noArrival, static fn ($c) => $c->call('selectTargetStatus', 'completed'));
        $this->assertLessThanOrEqual(280, $noArrivalSelect['count'], '无到院 pending 选择已完成目标查询数');
        $this->assertCount(1, $this->candidateQueries($noArrivalSelect['queries']), '选择缺到院目标时每次请求只查询一次候选');

        // Query budgets are far below the legacy page: the legacy detail(default
        // actions) alone ran 12 previews + snapshot preview (~160 queries) before
        // the page even computed the panel; our initial page stays under 320 total.
    }

    // ------------------------------------------------------------------
    // Helpers: query measurement
    // ------------------------------------------------------------------

    /**
     * @return array{count: int, queries: list<string>}
     */
    private function measureQueries(callable $callback): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $callback();
        } finally {
            $entries = DB::getQueryLog();
            DB::disableQueryLog();
        }

        return [
            'count' => count($entries),
            'queries' => array_map(static fn (array $entry): string => (string) $entry['query'], $entries),
        ];
    }

    /**
     * Measure the queries of one follow-up Livewire request (mount excluded).
     *
     * @return array{count: int, queries: list<string>}
     */
    private function measureRequest(Order $order, callable $action, ?User $user = null): array
    {
        $component = Livewire::actingAs($user ?? $this->admin)->test(OrderDetail::class, ['order' => $order->id]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $action($component);
        } finally {
            $entries = DB::getQueryLog();
            DB::disableQueryLog();
        }

        return [
            'count' => count($entries),
            'queries' => array_map(static fn (array $entry): string => (string) $entry['query'], $entries),
        ];
    }

    /**
     * @param  list<string>  $queries
     * @return list<string>
     */
    private function candidateQueries(array $queries): array
    {
        return array_values(array_filter($queries, static function (string $sql): bool {
            return str_contains($sql, 'from "appointments"')
                && str_contains($sql, '"institution_id" =')
                && str_contains($sql, '"status" in');
        }));
    }

    // ------------------------------------------------------------------
    // Helpers: page/state
    // ------------------------------------------------------------------

    private function detailPage(Order $order, ?User $user = null): Testable
    {
        return Livewire::actingAs($user ?? $this->admin)->test(OrderDetail::class, ['order' => $order->id]);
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

    private function version(int $orderId): string
    {
        return Order::withTrashed()->findOrFail($orderId)->updated_at?->format('Y-m-d H:i:s') ?? '';
    }

    /**
     * @return array<string, mixed>
     */
    private function stateOf(Order $order): array
    {
        $fresh = Order::withTrashed()->findOrFail($order->id);

        return [
            'status' => (string) $fresh->status,
            'record_status' => (string) $fresh->record_status,
            'deleted_at' => $fresh->deleted_at?->format('Y-m-d H:i:s'),
            'updated_at' => $fresh->updated_at?->format('Y-m-d H:i:s'),
            'occurred_on' => $fresh->occurred_on?->format('Y-m-d'),
            'completed_at' => $fresh->completed_at?->format('Y-m-d H:i:s'),
            'appointment_id' => $fresh->appointment_id === null ? null : (int) $fresh->appointment_id,
            'audits' => DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $order->id)->count(),
            'snapshots' => DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->count(),
            'order_commissions' => DB::table('order_commissions')->where('order_id', $order->id)->count(),
            'active_direct_commissions' => DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count(),
            'voided_direct_commissions' => DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'voided')->count(),
            'reminders' => DB::table('reminders')->where('order_id', $order->id)->count(),
            'evidence' => DB::table('order_evidence_files')->where('order_id', $order->id)->count(),
            'appointments' => Appointment::query()->count(),
            'orders' => DB::table('orders')->count(),
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function change(Order $order, string $target, array $options = []): int
    {
        return app(OrderManagementWorkspace::class)->changeStatus(new OrderStatusChangeData(
            orderId: (int) $order->id,
            targetStatus: $target,
            expectedVersion: $options['expectedVersion'] ?? $this->version((int) $order->id),
            requestId: (string) Str::uuid(),
            reasonCode: array_key_exists('reasonCode', $options) ? $options['reasonCode'] : 'misentry',
            reason: (string) ($options['reason'] ?? '第五轮验收测试'),
            actorId: (int) ($options['actorId'] ?? $this->admin->id),
            ipAddress: null,
            occurredOn: $options['occurredOn'] ?? null,
            evidence: $options['evidence'] ?? [],
            appointmentId: $options['appointmentId'] ?? null,
            appointmentArrivedAt: $options['appointmentArrivedAt'] ?? null,
        ));
    }

    // ------------------------------------------------------------------
    // Helpers: fixtures
    // ------------------------------------------------------------------

    private function evidence(): OrderEvidenceUploadData
    {
        return new OrderEvidenceUploadData(
            type: 'communication_screenshot',
            originalName: 'proof.png',
            mimeType: 'image/png',
            contents: 'proof-image-bytes',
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
            'code' => 'ROUND5-UI-'.$this->sequence,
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

    /**
     * #340-like completed history: 3,500,000 KRW (items 3,000,000 + 500,000),
     * agent commission 575 bps = 201,250 KRW with a self-consistent rule
     * snapshot, real completed_at, no appointment, no evidence, no snapshots.
     *
     * @return array{order: Order, customer: Customer, agent: Agent}
     */
    private function noArrivalHistoricalOrder(string $name = '无到院历史单'): array
    {
        $this->sequence++;
        $typeId = (int) AgentTypeCode::query()->where('code', 'JG')->value('id');
        $agent = Agent::query()->create([
            'agent_type_code_id' => $typeId,
            'code' => 'ROUND5-HIST-AGENT-'.$this->sequence,
            'name' => $name.'代理商',
            'cooperation_started_on' => '2026-01-01',
            'cooperation_status' => 'active',
        ]);
        $system = PolicySystem::query()->firstOrCreate(['name' => '第五轮无到院测试政策'], ['is_active' => true]);
        $grade = PolicyGrade::query()->firstOrCreate(
            ['policy_system_id' => $system->id, 'name' => '第五轮无到院测试等级'],
            ['sort_order' => 1, 'is_active' => true],
        );
        AgentGradeAssignment::query()->firstOrCreate(
            ['agent_id' => $agent->id, 'effective_month' => '2026-01-01'],
            ['policy_grade_id' => $grade->id, 'reason' => '第五轮无到院测试'],
        );
        CommissionRule::query()->firstOrCreate(
            ['policy_grade_id' => $grade->id, 'institution_id' => $this->institution->id, 'effective_month' => '2026-01-01'],
            ['rate_bps' => 575, 'is_active' => true],
        );

        $arrivedStatus = CustomerStatus::query()->where('key', 'arrived')->firstOrFail();
        $customer = Customer::query()->create([
            'code' => 'ROUND5-HIST-CUST-'.$this->sequence,
            'name' => $name.'客户',
            'source_type' => 'agent',
            'source_agent_id' => $agent->id,
            'owner_id' => $this->admin->id,
            'current_status_id' => $arrivedStatus->id,
            'arrived_at' => CarbonImmutable::parse('2026-12-01 08:00:00'),
        ]);

        $orderId = app(CompletedOrderRegistrar::class)->register(new CompletedOrderRegistrationData(
            customerId: (int) $customer->id,
            institutionId: (int) $this->institution->id,
            agentId: (int) $agent->id,
            items: [
                new CompletedOrderItemData('皮肤管理', 3000000),
                new CompletedOrderItemData('仪器护理', 500000),
            ],
            occurredOn: CarbonImmutable::parse('2026-12-05'),
            actorId: $this->admin->id,
            ipAddress: null,
            ownerId: $this->admin->id,
            source: 'round5_acceptance_test',
            evidence: [],
            requireArrived: false,
            requireEvidence: false,
        ));

        $order = Order::query()->findOrFail($orderId);
        $this->assertSame('completed', $order->status);
        $this->assertNotNull($order->completed_at);
        $this->assertSame(3500000, (int) $order->amount_krw);
        $this->assertNull($order->appointment_id);
        $commission = DB::table('order_commissions')->where('order_id', $order->id)->sole();
        $this->assertSame(575, (int) $commission->rate_bps);
        $this->assertSame(201250, (int) $commission->amount_krw);
        $this->assertSame(0, DB::table('order_evidence_files')->where('order_id', $order->id)->count());
        $this->assertSame(0, DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->count());
        $this->assertSame(0, Appointment::query()->where('customer_id', $customer->id)->count());

        return ['order' => $order, 'customer' => $customer->fresh(), 'agent' => $agent];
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
        $key = 'round5_role_'.(++$this->roleSequence);
        $roleId = $gateway->saveRole(
            null,
            $key,
            '第五轮验收角色',
            '',
            $permissions,
            '第五轮验收权限测试',
            $this->admin->id,
        );
        $gateway->assignRoles(
            $employee->id,
            [$roleId],
            '第五轮验收权限测试',
            $this->admin->id,
            (int) $employee->fresh()->permission_version,
        );
        $this->actingAs($employee->fresh());
    }

    private function agentId(): int
    {
        $typeId = (int) AgentTypeCode::query()->where('code', 'JG')->value('id');

        return (int) Agent::query()->create([
            'agent_type_code_id' => $typeId,
            'code' => 'ROUND5-BUDGET-AGENT-'.$this->sequence,
            'name' => '查询预算代理商',
            'cooperation_started_on' => '2026-01-01',
            'cooperation_status' => 'active',
        ])->id;
    }
}
