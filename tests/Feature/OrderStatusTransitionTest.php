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
use App\Modules\Order\Application\Services\OrderReasonPolicy;
use App\Modules\Order\Application\Services\OrderStatusTransitionService;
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
 * Unified unsettled-order status transitions (ADR-0015 + ADR-0016).
 *
 * Round five contract:
 * - a normal first completion needs no reason; every other action requires a
 *   reason type, and the explanation is optional except for "other", real
 *   arrival backfill and financial-field corrections;
 * - rollback / void / delete of a completed order no longer require a real
 *   arrival record, but snapshot restore / reconfirmation still do;
 * - the panel exposes per-target visibility, hard blockers and supplementable
 *   inputs instead of a global "not executable" banner;
 * - delete shares the strict unsettled financial guard and completion-fact
 *   integrity checks with rollback / void;
 * - the six directions, permission matrix, feature switches, optimistic
 *   locking, idempotency and historical no-snapshot protections stay intact.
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
    // 1. Reason type and explanation rules
    // ------------------------------------------------------------------

    public function test_first_completion_needs_no_reason_and_writes_null_reason_audit(): void
    {
        $this->saveDirectRate();
        [$customer, $appointment] = $this->directArrivedCustomer('首次无原因客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);

        $panel = $this->panel($order->id, 'completed', '2026-12-05');
        $this->assertPanelInvariants($panel);
        $selected = $panel['selected_target'];
        $this->assertNotNull($selected);
        $this->assertSame('completed', $selected['status']);
        $this->assertSame('complete_existing', $selected['action']);
        $this->assertSame('never_completed', $selected['history_kind']);
        $this->assertTrue($selected['visible']);
        $this->assertTrue($selected['allowed']);
        $this->assertSame([], $selected['hard_blockers']);
        $this->assertTrue($selected['is_first_completion']);
        $this->assertFalse($selected['is_reconfirm']);
        $this->assertFalse($selected['reason_required'], '首次完成不要求原因类型');
        $this->assertFalse($selected['reason_description_required']);
        $this->assertFalse($selected['requires_appointment']);
        $this->assertTrue($selected['requires_evidence']);
        $this->assertTrue($selected['requires_occurred_on']);
        $this->assertTrue($selected['can_upload_evidence']);
        $this->assertContains('evidence_required', $selected['supplementable_blockers']);
        $this->assertContains('occurred_on_required', $selected['supplementable_blockers']);
        // With a valid linked arrival and requires_appointment=false the panel does
        // not load the arrival section or candidate list.
        $this->assertNull($panel['current_appointment']);
        $this->assertSame([], $panel['appointment_candidates']);
        $this->assertSame('cancel', $panel['targets']['cancelled']['action']);
        $this->assertTrue($panel['targets']['cancelled']['reason_required']);

        // Normal first completion: no reason type and no explanation at all.
        $returnedId = $this->change($order, 'completed', [
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reasonCode' => null,
            'reason' => '',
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

        $snapshot = DB::table('order_lifecycle_snapshots')
            ->where('order_id', $order->id)
            ->where('action', 'complete_existing')
            ->sole();
        $this->assertNull($snapshot->reason_code);
        $this->assertNull($snapshot->reason);

        $audit = DB::table('activity_log')
            ->where('log_name', 'order')
            ->where('subject_id', $order->id)
            ->where('event', 'completed_existing')
            ->sole();
        $props = $this->auditProperties($audit);
        $this->assertArrayHasKey('reason_code', $props);
        $this->assertNull($props['reason_code']);
        $this->assertSame('', $props['reason']);
        $this->assertSame(1, DB::table('orders')->count());
        $this->assertSame(1, DB::table('appointments')->count());
    }

    public function test_first_completion_accepts_optional_reason_and_validates_supplied_code(): void
    {
        $this->saveDirectRate();
        [$customer, $appointment] = $this->directArrivedCustomer('首次带原因客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);
        $before = $this->stateOf($order->id);

        // "other" always requires an explanation, even on first completion.
        try {
            $this->change($order, 'completed', [
                'occurredOn' => '2026-12-05',
                'evidence' => [$this->evidence()],
                'reasonCode' => 'other',
                'reason' => '',
            ]);
            $this->fail('首次完成选择“其他”也必须填写说明。');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.reason_description_required'), $exception->getMessage());
        }
        $this->assertSame($before, $this->stateOf($order->id));

        // An explicitly supplied code must still be valid for this action.
        try {
            $this->change($order, 'completed', [
                'occurredOn' => '2026-12-05',
                'evidence' => [$this->evidence()],
                'reasonCode' => 'not_a_reason',
                'reason' => '非法原因码',
            ]);
            $this->fail('首次完成携带非法原因码必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.invalid_reason_code'), $exception->getMessage());
        }
        $this->assertSame($before, $this->stateOf($order->id));

        // A standard code without explanation normalizes to the localized label.
        $this->change($order, 'completed', [
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reasonCode' => 'misentry',
            'reason' => '',
        ]);
        $this->assertSame('completed', $order->fresh()->status);
        $audit = DB::table('activity_log')
            ->where('log_name', 'order')
            ->where('subject_id', $order->id)
            ->where('event', 'completed_existing')
            ->sole();
        $props = $this->auditProperties($audit);
        $this->assertSame('misentry', $props['reason_code']);
        $this->assertSame('信息误录', $props['reason']);
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $order->id,
            'action' => 'complete_existing',
            'reason_code' => 'misentry',
            'reason' => '信息误录',
        ]);

        // "other" with an explanation succeeds and preserves the user's text.
        [$otherCustomer, $otherAppointment] = $this->directArrivedCustomer('首次其他原因客户', '2026-12-05');
        $otherOrder = $this->pendingDirectOrder($otherCustomer, $otherAppointment);
        $this->change($otherOrder, 'completed', [
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reasonCode' => 'other',
            'reason' => '  客服核对后通过统一入口完成  ',
        ]);
        $this->assertSame('completed', $otherOrder->fresh()->status);
        $otherAudit = DB::table('activity_log')
            ->where('log_name', 'order')
            ->where('subject_id', $otherOrder->id)
            ->where('event', 'completed_existing')
            ->sole();
        $otherProps = $this->auditProperties($otherAudit);
        $this->assertSame('other', $otherProps['reason_code']);
        $this->assertSame('客服核对后通过统一入口完成', $otherProps['reason']);
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $otherOrder->id,
            'action' => 'complete_existing',
            'reason_code' => 'other',
            'reason' => '客服核对后通过统一入口完成',
        ]);
    }

    public function test_standard_reason_without_description_uses_canonical_label_everywhere(): void
    {
        [$customer, $appointment] = $this->directArrivedCustomer('标准原因无说明客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);

        $cancelId = $this->change($order, 'cancelled', [
            'reasonCode' => 'customer_cancel',
            'reason' => '',
        ]);
        $this->assertSame($order->id, $cancelId);
        $cancelled = $order->fresh();
        $this->assertSame('cancelled', $cancelled->status);
        $this->assertSame('客户要求取消', $cancelled->cancellation_reason);

        $cancelSnapshot = DB::table('order_lifecycle_snapshots')
            ->where('order_id', $order->id)
            ->where('action', 'cancelled')
            ->sole();
        $this->assertSame('customer_cancel', $cancelSnapshot->reason_code);
        $this->assertSame('客户要求取消', $cancelSnapshot->reason);

        $cancelAudit = DB::table('activity_log')
            ->where('log_name', 'order')
            ->where('subject_id', $order->id)
            ->where('event', 'cancelled')
            ->sole();
        $cancelProps = $this->auditProperties($cancelAudit);
        $this->assertSame('customer_cancel', $cancelProps['reason_code']);
        $this->assertSame('客户要求取消', $cancelProps['reason']);

        $reopenId = $this->change($order, 'pending', [
            'reasonCode' => 'customer_request',
            'reason' => '',
        ]);
        $this->assertSame($order->id, $reopenId);
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $order->id,
            'action' => 'reopened',
            'reason_code' => 'customer_request',
            'reason' => '客户要求恢复',
        ]);
        $reopenAudit = DB::table('activity_log')
            ->where('log_name', 'order')
            ->where('subject_id', $order->id)
            ->where('event', 'reopened')
            ->sole();
        $reopenProps = $this->auditProperties($reopenAudit);
        $this->assertSame('customer_request', $reopenProps['reason_code']);
        $this->assertSame('客户要求恢复', $reopenProps['reason']);

        // Ordinary actions without a reason type are rejected with a specific
        // error before any write, even when an explanation is present.
        $otherOrder = $this->pendingDirectOrder(...$this->directArrivedCustomer('缺原因类型客户', '2026-12-05'));
        $before = $this->stateOf($otherOrder->id);
        try {
            $this->change($otherOrder, 'cancelled', ['reasonCode' => null, 'reason' => '只有说明没有类型']);
            $this->fail('取消订单缺少原因类型必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.reason_code_required'), $exception->getMessage());
        }
        $this->assertSame($before, $this->stateOf($otherOrder->id));
    }

    public function test_other_reason_requires_description_for_transitions_and_delete(): void
    {
        [$customer, $appointment] = $this->directArrivedCustomer('其他原因必填说明客户', '2026-12-05');
        $pending = $this->pendingDirectOrder($customer, $appointment);
        $beforePending = $this->stateOf($pending->id);

        try {
            $this->change($pending, 'cancelled', ['reasonCode' => 'other', 'reason' => '']);
            $this->fail('选择“其他”时取消必须填写说明。');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.reason_description_required'), $exception->getMessage());
        }
        $this->assertSame($beforePending, $this->stateOf($pending->id));

        try {
            $this->change($pending, 'cancelled', ['reasonCode' => 'other', 'reason' => '   ']);
            $this->fail('选择“其他”时空白说明必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.reason_description_required'), $exception->getMessage());
        }
        $this->assertSame($beforePending, $this->stateOf($pending->id));

        $this->change($pending, 'cancelled', ['reasonCode' => 'other', 'reason' => '  客户电话要求取消  ']);
        $this->assertSame('cancelled', $pending->fresh()->status);
        $this->assertSame('客户电话要求取消', $pending->fresh()->cancellation_reason);
        $audit = DB::table('activity_log')
            ->where('log_name', 'order')
            ->where('subject_id', $pending->id)
            ->where('event', 'cancelled')
            ->sole();
        $props = $this->auditProperties($audit);
        $this->assertSame('other', $props['reason_code']);
        $this->assertSame('客户电话要求取消', $props['reason']);

        // Delete is an ordinary action: missing code -> reason_code_required;
        // "other" without an explanation -> reason_description_required.
        $deleteCustomer = $this->directArrivedCustomer('其他原因删除客户', '2026-12-05');
        $deleteOrder = $this->pendingDirectOrder(...$deleteCustomer);
        $beforeDelete = $this->stateOf($deleteOrder->id);

        try {
            $this->deleteWithEffects($deleteOrder, ['reasonCode' => null, 'reason' => '只填说明']);
            $this->fail('删除订单缺少原因类型必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.reason_code_required'), $exception->getMessage());
        }
        $this->assertSame($beforeDelete, $this->stateOf($deleteOrder->id));

        try {
            $this->deleteWithEffects($deleteOrder, ['reasonCode' => 'other', 'reason' => '']);
            $this->fail('选择“其他”时删除必须填写说明。');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.reason_description_required'), $exception->getMessage());
        }
        $this->assertSame($beforeDelete, $this->stateOf($deleteOrder->id));
        $this->assertDatabaseMissing('order_lifecycle_snapshots', [
            'order_id' => $deleteOrder->id,
            'action' => 'delete_with_effects',
        ]);

        $this->deleteWithEffects($deleteOrder, ['reasonCode' => 'other', 'reason' => '测试误录订单清理']);
        $this->assertSoftDeleted('orders', ['id' => $deleteOrder->id]);
        $deleteAudit = DB::table('activity_log')
            ->where('log_name', 'order')
            ->where('subject_id', $deleteOrder->id)
            ->where('event', 'deleted')
            ->sole();
        $deleteProps = $this->auditProperties($deleteAudit);
        $this->assertSame('other', $deleteProps['reason_code']);
        $this->assertSame('测试误录订单清理', $deleteProps['reason']);
    }

    public function test_first_completion_reuses_existing_appointment_date_and_evidence(): void
    {
        $this->saveDirectRate();

        // (a) Order already carries a valid appointment, business date and evidence.
        [$customer, $appointment] = $this->directArrivedCustomer('复用资料客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment, ['occurred_on' => '2026-12-05']);
        $this->seedExistingEvidence($order);

        $panel = $this->panel($order->id, 'completed', '2026-12-05');
        $this->assertPanelInvariants($panel);
        $selected = $panel['selected_target'];
        $this->assertTrue($selected['allowed']);
        $this->assertFalse($selected['requires_appointment']);
        $this->assertFalse($selected['requires_evidence'], '已有凭证时无需重复上传');
        $this->assertFalse($selected['requires_occurred_on'], '已有消费日期时直接复用');
        $this->assertSame(1, $selected['evidence_count']);
        $this->assertSame('2026-12-05', $selected['summary']['occurred_on_expected'] ?? null);
        $this->assertNull($panel['current_appointment']);
        $this->assertSame([], $panel['appointment_candidates']);

        $this->change($order, 'completed', [
            'occurredOn' => null,
            'evidence' => [],
            'reasonCode' => null,
            'reason' => '',
        ]);
        $completed = $order->fresh();
        $this->assertSame('completed', $completed->status);
        $this->assertSame('2026-12-05', $completed->occurred_on?->toDateString());
        $this->assertSame($appointment->id, $completed->appointment_id);
        $this->assertSame(1, DB::table('order_evidence_files')->where('order_id', $order->id)->count());
        $this->assertSame(1, Appointment::query()->where('customer_id', $customer->id)->count());

        // (b) Order has no business date yet: the arrival day is used as the only
        // valid derivation, and existing evidence is not re-uploaded.
        [$secondCustomer, $secondAppointment] = $this->directArrivedCustomer('复用预约日期客户', '2026-12-05');
        $secondOrder = $this->pendingDirectOrder($secondCustomer, $secondAppointment, ['occurred_on' => null]);
        $this->seedExistingEvidence($secondOrder);

        $secondPanel = $this->panel($secondOrder->id, 'completed', '2026-12-05');
        $this->assertTrue($secondPanel['selected_target']['allowed']);
        $this->assertFalse($secondPanel['selected_target']['requires_evidence']);
        $this->assertTrue($secondPanel['selected_target']['requires_occurred_on']);
        $this->assertSame('2026-12-05', $secondPanel['selected_target']['summary']['occurred_on_expected'] ?? null);

        $this->change($secondOrder, 'completed', [
            'occurredOn' => null,
            'evidence' => [],
            'reasonCode' => null,
            'reason' => '',
        ]);
        $secondCompleted = $secondOrder->fresh();
        $this->assertSame('completed', $secondCompleted->status);
        $this->assertSame('2026-12-05', $secondCompleted->occurred_on?->toDateString());
        $this->assertSame($secondAppointment->id, $secondCompleted->appointment_id);
        $this->assertSame(1, DB::table('order_evidence_files')->where('order_id', $secondOrder->id)->count());
        $this->assertSame(1, Appointment::query()->where('customer_id', $secondCustomer->id)->count());
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $secondOrder->id)->where('status', 'active')->count());
    }

    public function test_pending_cancel_and_reopen_cycle_preserves_order_identity(): void
    {
        [$customer, $appointment] = $this->directArrivedCustomer('取消重开客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);

        $cancelPanel = $this->panel($order->id, 'cancelled');
        $this->assertPanelInvariants($cancelPanel);
        $selected = $cancelPanel['selected_target'];
        $this->assertSame('cancel', $selected['action']);
        $this->assertTrue($selected['visible']);
        $this->assertTrue($selected['allowed']);
        $this->assertNull($selected['history_kind']);
        $this->assertTrue($selected['reason_required']);
        $this->assertContains('customer_cancel', $selected['reason_codes']);
        $this->assertFalse($selected['requires_appointment']);
        $this->assertFalse($selected['requires_evidence']);
        $this->assertFalse($selected['requires_occurred_on']);
        $this->assertSame([], $selected['hard_blockers']);
        $this->assertSame([], $selected['supplementable_blockers']);

        $cancelId = $this->change($order, 'cancelled', [
            'reasonCode' => 'customer_cancel',
            'reason' => '',
        ]);
        $this->assertSame($order->id, $cancelId);
        $cancelled = $order->fresh();
        $this->assertSame('cancelled', $cancelled->status);
        $this->assertSame('2026-12-10 10:00:00', $cancelled->cancelled_at?->format('Y-m-d H:i:s'));
        $this->assertSame($this->admin->id, $cancelled->cancelled_by);
        $this->assertSame('客户要求取消', $cancelled->cancellation_reason);
        $this->assertNull($cancelled->occurred_on);
        $this->assertNull($cancelled->completed_at);
        $this->assertSame($appointment->id, $cancelled->appointment_id);
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $order->id,
            'action' => 'cancelled',
            'reason_code' => 'customer_cancel',
            'reason' => '客户要求取消',
        ]);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'cancelled',
        ]);
        $this->assertSame(0, DB::table('direct_order_commissions')->where('order_id', $order->id)->count());

        $reopenPanel = $this->panel($order->id, 'pending');
        $this->assertPanelInvariants($reopenPanel);
        $reopenSelected = $reopenPanel['selected_target'];
        $this->assertSame('reopen', $reopenSelected['action']);
        $this->assertTrue($reopenSelected['visible']);
        $this->assertTrue($reopenSelected['allowed']);
        $this->assertNull($reopenSelected['history_kind']);
        $this->assertTrue($reopenSelected['reason_required']);
        $this->assertContains('customer_request', $reopenSelected['reason_codes']);
        $this->assertSame([], $reopenSelected['hard_blockers']);

        $reopenId = $this->change($order, 'pending', [
            'reasonCode' => 'customer_request',
            'reason' => '',
        ]);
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
            'reason_code' => 'customer_request',
            'reason' => '客户要求恢复',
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
            'reasonCode' => null,
            'reason' => '',
        ]);
        $firstCompletedAt = $order->fresh()->completed_at?->format('Y-m-d H:i:s');
        $this->assertSame('2026-12-10 10:00:00', $firstCompletedAt);

        // completed -> pending: captures the first completion facts in a snapshot.
        $this->change($order, 'pending', ['reasonCode' => 'misentry', 'reason' => '误确认后回退']);
        $snapshot = DB::table('order_lifecycle_snapshots')
            ->where('order_id', $order->id)
            ->where('action', 'rollback_completed')
            ->sole();
        $this->assertNotNull($snapshot->snapshot);
        $this->assertSame('misentry', $snapshot->reason_code);
        $this->assertSame('误确认后回退', $snapshot->reason);

        $pendingPanel = $this->panel($order->id, 'completed', '2026-12-05');
        $this->assertPanelInvariants($pendingPanel);
        $selected = $pendingPanel['selected_target'];
        $this->assertSame('snapshot', $selected['history_kind']);
        // The unified pending -> completed entry always maps to complete_existing;
        // with an unconsumed snapshot the evaluator/gateway automatically run the
        // reconfirm path (order row action=reconfirmed, restore_completion permission).
        $this->assertSame('complete_existing', $selected['action']);
        $this->assertTrue($selected['allowed']);
        $this->assertTrue($selected['visible']);
        $this->assertTrue($selected['is_reconfirm']);
        $this->assertFalse($selected['is_first_completion']);
        $this->assertTrue($selected['reason_required']);
        $this->assertFalse($selected['financial_correction']);
        $this->assertFalse($selected['requires_appointment']);
        $this->assertFalse($selected['requires_evidence']);
        $this->assertSame([], $selected['hard_blockers']);

        // Pending -> completed with a snapshot reconfirms and preserves the first registration time.
        $this->change($order, 'completed', [
            'occurredOn' => '2026-12-05',
            'reasonCode' => 'misentry',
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
            'reason_code' => 'misentry',
            'reason' => '误回退，恢复原完成状态',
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
        $this->change($order, 'pending', ['reasonCode' => 'misentry', 'reason' => '再次回退用于更正']);
        DB::table('orders')->where('id', $order->id)->update(['notes' => '回退后编辑的备注']);

        $reconfirmPanel = $this->panel($order->id, 'completed', '2026-12-05');
        $this->assertPanelInvariants($reconfirmPanel);
        $reconfirmSelected = $reconfirmPanel['selected_target'];
        $this->assertSame('snapshot', $reconfirmSelected['history_kind']);
        $this->assertSame('complete_existing', $reconfirmSelected['action']);
        $this->assertTrue($reconfirmSelected['allowed']);
        $this->assertTrue($reconfirmSelected['is_reconfirm']);
        $this->assertFalse($reconfirmSelected['financial_correction'], '仅修改备注不属于财务字段更正');
        $this->assertFalse($reconfirmSelected['reason_description_required']);

        $this->change($order, 'completed', [
            'occurredOn' => '2026-12-05',
            'reasonCode' => 'misentry',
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

    public function test_reconfirm_with_financial_correction_requires_description(): void
    {
        $this->saveDirectRate();
        [$customer, $appointment] = $this->directArrivedCustomer('财务更正说明客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);

        $this->change($order, 'completed', [
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reasonCode' => null,
            'reason' => '',
        ]);
        $firstCompletedAt = $order->fresh()->completed_at?->format('Y-m-d H:i:s');
        $this->change($order, 'pending', ['reasonCode' => 'misentry', 'reason' => '回退以更正消费日期']);

        // Edit a financial field after rollback: the snapshot is stale and the
        // reconfirmation now changes financial data.
        DB::table('orders')->where('id', $order->id)->update(['occurred_on' => '2026-12-06']);

        $panel = $this->panel($order->id, 'completed');
        $this->assertPanelInvariants($panel);
        $selected = $panel['selected_target'];
        $this->assertSame('complete_existing', $selected['action']);
        $this->assertSame('snapshot', $selected['history_kind']);
        $this->assertTrue($selected['allowed']);
        $this->assertTrue($selected['is_reconfirm']);
        $this->assertTrue($selected['financial_correction']);
        $this->assertTrue($selected['reason_required']);
        $this->assertTrue($selected['reason_description_required']);
        $this->assertFalse($selected['requires_occurred_on'], '当前已有消费日期，无需重复填写');
        $this->assertFalse($selected['requires_appointment']);
        $this->assertFalse($selected['requires_evidence']);
        $this->assertSame([], $selected['hard_blockers']);

        $before = $this->stateOf($order->id);
        $snapshotRow = DB::table('order_lifecycle_snapshots')
            ->where('order_id', $order->id)
            ->where('action', 'rollback_completed')
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($snapshotRow);

        // Ordinary code without explanation is rejected for a financial correction.
        try {
            $this->change($order, 'completed', [
                'reasonCode' => 'misentry',
                'reason' => '',
            ]);
            $this->fail('财务字段更正必须填写说明。');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.reason_description_required'), $exception->getMessage());
        }
        $this->assertSame($before, $this->stateOf($order->id));
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(0, DB::table('order_lifecycle_snapshots')
            ->where('order_id', $order->id)
            ->where('restored_from_snapshot_id', $snapshotRow->id)
            ->count());

        try {
            $this->change($order, 'completed', [
                'reasonCode' => 'other',
                'reason' => '   ',
            ]);
            $this->fail('财务字段更正选择“其他”时空白说明必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.reason_description_required'), $exception->getMessage());
        }
        $this->assertSame($before, $this->stateOf($order->id));

        $this->change($order, 'completed', [
            'reasonCode' => 'misentry',
            'reason' => '  核对后更正消费日期  ',
        ]);
        $reconfirmed = $order->fresh();
        $this->assertSame('completed', $reconfirmed->status);
        $this->assertSame('2026-12-06', $reconfirmed->occurred_on?->toDateString());
        $this->assertSame('2026-12-06', $reconfirmed->completed_on?->toDateString());
        $this->assertSame($firstCompletedAt, $reconfirmed->completed_at?->format('Y-m-d H:i:s'), '更正财务字段仍保留首次登记时间');
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'reconfirmed',
        ]);
        $audit = DB::table('activity_log')
            ->where('log_name', 'order')
            ->where('subject_id', $order->id)
            ->where('event', 'reconfirmed')
            ->sole();
        $props = $this->auditProperties($audit);
        $this->assertSame('misentry', $props['reason_code']);
        $this->assertSame('核对后更正消费日期', $props['reason']);
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $order->id,
            'action' => 'reconfirmed',
            'restored_from_snapshot_id' => $snapshotRow->id,
            'reason_code' => 'misentry',
            'reason' => '核对后更正消费日期',
        ]);
        $this->assertDatabaseHas('direct_order_commissions', [
            'order_id' => $order->id,
            'status' => 'active',
            'rate_bps' => 300,
            'commission_amount_krw' => 3000,
        ]);
    }

    public function test_completed_void_and_restore_keep_first_completion_time_and_original_direct_rate(): void
    {
        $this->saveDirectRate(300, '2026-09-01');
        [$customer, $appointment] = $this->directArrivedCustomer('作废恢复费率客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);

        $this->change($order, 'completed', [
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reasonCode' => null,
            'reason' => '',
        ]);
        $firstCompletedAt = $order->fresh()->completed_at?->format('Y-m-d H:i:s');
        $this->assertSame(300, (int) DB::table('direct_order_commissions')->where('order_id', $order->id)->value('rate_bps'));

        // The rate effective afterwards must not replace the original direct rate
        // captured by the first registration.
        $this->saveDirectRate(500, '2026-12-01');

        $completedPanel = $this->panel($order->id);
        $this->assertPanelInvariants($completedPanel);
        $this->assertNull($completedPanel['selected_target']);
        $this->assertTrue($completedPanel['targets']['pending']['visible']);
        $this->assertTrue($completedPanel['targets']['pending']['allowed']);
        $this->assertSame('rollback_completed', $completedPanel['targets']['pending']['action']);
        $this->assertTrue($completedPanel['targets']['pending']['reason_required']);
        $this->assertContains('no_arrival', $completedPanel['targets']['pending']['reason_codes']);
        $this->assertTrue($completedPanel['targets']['cancelled']['visible']);
        $this->assertTrue($completedPanel['targets']['cancelled']['allowed']);
        $this->assertSame('void_completed', $completedPanel['targets']['cancelled']['action']);
        $this->assertContains('no_arrival', $completedPanel['targets']['cancelled']['reason_codes']);

        // completed -> cancelled (void) creates a restorable snapshot and undoes completion effects.
        $voidPanel = $this->panel($order->id, 'cancelled');
        $this->assertPanelInvariants($voidPanel);
        $this->assertSame('void_completed', $voidPanel['selected_target']['action']);
        $this->assertTrue($voidPanel['selected_target']['visible']);
        $this->assertTrue($voidPanel['selected_target']['allowed']);
        $this->assertTrue($voidPanel['selected_target']['reason_required']);
        $this->assertFalse($voidPanel['selected_target']['requires_appointment']);
        $this->assertFalse($voidPanel['selected_target']['requires_evidence']);
        $this->assertSame([], $voidPanel['selected_target']['hard_blockers']);

        $this->change($order, 'cancelled', ['reasonCode' => 'misentry', 'reason' => '客户取消后作废完成']);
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
        $this->assertSame('misentry', $voidSnapshot->reason_code);
        $this->assertSame('客户取消后作废完成', $voidSnapshot->reason);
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
        $this->assertPanelInvariants($restorePanel);
        $this->assertSame('snapshot', $restorePanel['selected_target']['history_kind']);
        $this->assertSame('restore_completion', $restorePanel['selected_target']['action']);
        $this->assertTrue($restorePanel['selected_target']['allowed']);
        $this->assertTrue($restorePanel['selected_target']['visible']);
        $this->assertTrue($restorePanel['selected_target']['reason_required']);
        $this->assertFalse($restorePanel['selected_target']['is_first_completion']);
        $this->assertFalse($restorePanel['selected_target']['is_reconfirm']);
        $this->assertFalse($restorePanel['selected_target']['financial_correction']);
        $this->assertFalse($restorePanel['selected_target']['requires_appointment']);
        $this->assertFalse($restorePanel['selected_target']['requires_evidence']);
        $this->assertSame([], $restorePanel['selected_target']['hard_blockers']);

        $restoreId = $this->change($order, 'completed', [
            'occurredOn' => '2026-12-05',
            'reasonCode' => 'customer_request',
            'reason' => '',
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
            'reason_code' => 'customer_request',
            'reason' => '客户要求恢复',
        ]);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'restored_completion',
        ]);
        $restoreAudit = DB::table('activity_log')
            ->where('log_name', 'order')
            ->where('subject_id', $order->id)
            ->where('event', 'restored_completion')
            ->sole();
        $restoreProps = $this->auditProperties($restoreAudit);
        $this->assertSame('customer_request', $restoreProps['reason_code']);
        $this->assertSame('客户要求恢复', $restoreProps['reason']);
        $this->assertSame(1, DB::table('orders')->count());
        $this->assertSame(1, DB::table('appointments')->count());
    }

    public function test_cancelled_first_completion_runs_in_one_step_without_reopen_or_snapshot(): void
    {
        $this->saveDirectRate();
        [$customer, $appointment] = $this->directArrivedCustomer('取消后首次完成客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);
        $this->change($order, 'cancelled', ['reasonCode' => 'customer_cancel', 'reason' => '']);

        $panel = $this->panel($order->id, 'completed', '2026-12-05');
        $this->assertPanelInvariants($panel);
        $selected = $panel['selected_target'];
        $this->assertSame('complete_existing', $selected['action']);
        $this->assertSame('never_completed', $selected['history_kind']);
        $this->assertTrue($selected['allowed']);
        $this->assertTrue($selected['is_first_completion']);
        $this->assertFalse($selected['reason_required'], '取消后首次完成同样无需原因');
        $this->assertFalse($selected['requires_appointment']);
        $this->assertTrue($selected['requires_evidence']);
        $this->assertTrue($selected['requires_occurred_on']);
        $this->assertSame([], $selected['hard_blockers']);

        $returnedId = $this->change($order, 'completed', [
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reasonCode' => null,
            'reason' => '',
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
        $audit = DB::table('activity_log')
            ->where('log_name', 'order')
            ->where('subject_id', $order->id)
            ->where('event', 'completed_existing')
            ->sole();
        $props = $this->auditProperties($audit);
        $this->assertNull($props['reason_code']);
        $this->assertSame('', $props['reason']);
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
        $this->assertDatabaseMissing('order_lifecycle_snapshots', [
            'order_id' => $order->id,
            'action' => 'reconfirmed',
        ]);
    }

    // ------------------------------------------------------------------
    // 2. Panel classification (visible / hard / supplementable / locked)
    // ------------------------------------------------------------------

    public function test_panel_without_target_returns_no_selection_and_avoids_candidate_queries(): void
    {
        $this->saveDirectRate();
        [$customer, $appointment] = $this->directArrivedCustomer('面板未选目标客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $panel = $this->panel($order->id);
        $queries = array_map(static fn (array $entry): string => (string) $entry['query'], DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertPanelInvariants($panel);
        $this->assertNull($panel['selected_target'], '未选目标时不返回 selected_target');
        $this->assertNull($panel['selected_status']);
        $this->assertTrue($panel['available']);
        $this->assertFalse($panel['trashed']);
        $this->assertSame('pending', $panel['current_status']);
        $this->assertFalse($panel['locked']);
        $this->assertSame([], $panel['locked_blockers']);
        $this->assertSame([], $panel['lock_facts']);
        $this->assertTrue($panel['can_change_status']);
        $this->assertSame(['completed', 'cancelled'], $panel['visible_targets']);
        $this->assertNull($panel['current_appointment'], '未选目标时不加载当前预约');
        $this->assertSame([], $panel['appointment_candidates'], '未选目标时不加载预约候选');
        $this->assertSame([], $this->candidateQueries($queries), '未选目标时不得查询预约候选');

        $this->assertTrue($panel['targets']['pending']['is_current']);
        $this->assertFalse($panel['targets']['pending']['visible']);
        $this->assertSame('completed', $panel['targets']['completed']['status']);
        $this->assertTrue($panel['targets']['completed']['visible']);
        $this->assertSame('cancelled', $panel['targets']['cancelled']['status']);
        $this->assertTrue($panel['targets']['cancelled']['visible']);

        // Selecting a target whose valid arrival is already linked does not need
        // candidate queries either; it only resolves the current visit by id.
        DB::enableQueryLog();
        DB::flushQueryLog();
        $selected = $this->panel($order->id, 'completed', '2026-12-05');
        $selectedQueries = array_map(static fn (array $entry): string => (string) $entry['query'], DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertPanelInvariants($selected);
        $this->assertNull($selected['current_appointment'], '已有有效到院且无需补录时不加载到院区');
        $this->assertSame([], $selected['appointment_candidates']);
        $this->assertSame([], $this->candidateQueries($selectedQueries));
    }

    public function test_panel_marks_supplementable_inputs_without_misleading_hard_blockers(): void
    {
        $this->saveDirectRate();

        // A pending order with an existing valid arrival but no evidence and no
        // business date: both inputs are supplementable, not "cannot complete".
        [$customer, $appointment] = $this->directArrivedCustomer('可补充输入客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment, ['occurred_on' => null]);
        $panel = $this->panel($order->id, 'completed', '2026-12-05');
        $this->assertPanelInvariants($panel);
        $selected = $panel['selected_target'];
        $this->assertTrue($selected['visible']);
        $this->assertTrue($selected['allowed'], '缺凭证/缺日期属于可补充输入，allowed 必须为 true');
        $this->assertSame([], $selected['hard_blockers']);
        $this->assertTrue($selected['requires_evidence']);
        $this->assertTrue($selected['requires_occurred_on']);
        $this->assertFalse($selected['requires_appointment']);
        $this->assertContains('evidence_required', $selected['supplementable_blockers']);
        $this->assertContains('occurred_on_required', $selected['supplementable_blockers']);
        $this->assertFalse($selected['reason_required'], '首次完成无需原因类型');

        // No arrival record at all: appointment is a supplementable input and the
        // candidate list is loaded for the selected target only.
        [$noArrivalCustomer, $noArrivalInitialAppointment] = $this->directArrivedCustomer('候选待补录客户', '2026-12-05');
        $noArrivalInitialAppointment->delete();
        $noArrivalOrder = $this->pendingDirectOrder($noArrivalCustomer, null, ['occurred_on' => null]);
        $noArrivalPanel = $this->panel($noArrivalOrder->id, 'completed', '2026-12-05');
        $this->assertPanelInvariants($noArrivalPanel);
        $noArrivalSelected = $noArrivalPanel['selected_target'];
        $this->assertTrue($noArrivalSelected['allowed']);
        $this->assertSame([], $noArrivalSelected['hard_blockers']);
        $this->assertTrue($noArrivalSelected['requires_appointment']);
        $this->assertTrue($noArrivalSelected['requires_evidence']);
        $this->assertTrue($noArrivalSelected['requires_occurred_on']);
        $this->assertContains('appointment_missing', $noArrivalSelected['supplementable_blockers']);
        $this->assertContains('evidence_required', $noArrivalSelected['supplementable_blockers']);
        $this->assertSame([], $noArrivalPanel['appointment_candidates']);
        $this->assertNull($noArrivalPanel['current_appointment']);

        // When a same-day arrived record exists, the selected panel lists it as a
        // candidate and still keeps allowed=true (no hard blockers).
        [, $candidateAppointment] = $this->addArrivedAppointment($noArrivalCustomer, '2026-12-05', $this->admin, '09:30:00');
        $candidatePanel = $this->panel($noArrivalOrder->id, 'completed', '2026-12-05');
        $this->assertPanelInvariants($candidatePanel);
        $this->assertTrue($candidatePanel['selected_target']['allowed']);
        $this->assertTrue($candidatePanel['selected_target']['requires_appointment']);
        $this->assertSame([], $candidatePanel['selected_target']['hard_blockers']);
        $this->assertCount(1, $candidatePanel['appointment_candidates']);
        $this->assertSame($candidateAppointment->id, $candidatePanel['appointment_candidates'][0]['id']);
        $this->assertNull($candidatePanel['current_appointment']);

        // A pending cancel target has no supplementable inputs and still requires
        // a reason type; the completion-only inputs never leak into it.
        $cancelTarget = $this->panel($order->id, 'cancelled')['selected_target'];
        $this->assertTrue($cancelTarget['allowed']);
        $this->assertFalse($cancelTarget['requires_appointment']);
        $this->assertFalse($cancelTarget['requires_evidence']);
        $this->assertFalse($cancelTarget['requires_occurred_on']);
        $this->assertSame([], $cancelTarget['supplementable_blockers']);
        $this->assertTrue($cancelTarget['reason_required']);
        $this->assertContains('customer_cancel', $cancelTarget['reason_codes']);
    }

    public function test_panel_marks_hard_business_exceptions_visible_but_not_allowed(): void
    {
        $this->saveDirectRate();

        // (a) A completed order whose active direct commission was lost cannot be
        // rolled back, voided or deleted: the target stays visible with a hard
        // blocker instead of silently disappearing or showing a global banner.
        $missingCommission = $this->completedDirectOrder('缺提成快照客户');
        DB::table('direct_order_commissions')->where('order_id', $missingCommission->id)->delete();
        foreach (['pending' => 'rollback_completed', 'cancelled' => 'void_completed'] as $target => $action) {
            $panel = $this->panel($missingCommission->id, $target);
            $this->assertPanelInvariants($panel);
            $selected = $panel['selected_target'];
            $this->assertTrue($selected['visible'], "{$action}: 硬性业务异常仍应可见");
            $this->assertFalse($selected['allowed']);
            $this->assertSame($action, $selected['action']);
            $this->assertNotSame([], $selected['hard_blockers']);
            $this->assertContains('commission_snapshot_invalid', array_column($selected['hard_blockers'], 'code'));
            $this->assertSame([], $selected['supplementable_blockers']);
            $this->assertFalse($selected['requires_appointment']);
            $this->assertFalse($selected['requires_evidence']);
            $this->assertFalse($selected['requires_occurred_on']);
        }
        $deletePanel = $this->deletePanel($missingCommission->id);
        $this->assertTrue($deletePanel['visible']);
        $this->assertFalse($deletePanel['allowed']);
        $this->assertContains('commission_snapshot_invalid', array_column($deletePanel['hard_blockers'], 'code'));
        $this->assertSame([], $deletePanel['supplementable_blockers']);

        $before = $this->stateOf($missingCommission->id);
        try {
            $this->change($missingCommission, 'pending', ['reasonCode' => 'misentry', 'reason' => '缺提成快照回退']);
            $this->fail('缺提成快照的回退必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.errors.commission_snapshot_invalid'), $exception->getMessage());
        }
        $this->assertSame($before, $this->stateOf($missingCommission->id));

        // (b) Missing first registration time is a hard blocker for rollback, void
        // and delete alike.
        $missingCompletedAt = $this->completedDirectOrder('缺首次登记时间客户');
        DB::table('orders')->where('id', $missingCompletedAt->id)->update(['completed_at' => null]);
        foreach (['pending', 'cancelled'] as $target) {
            $panel = $this->panel($missingCompletedAt->id, $target);
            $this->assertPanelInvariants($panel);
            $this->assertTrue($panel['selected_target']['visible']);
            $this->assertFalse($panel['selected_target']['allowed']);
            $this->assertContains('first_registration_time_missing', array_column($panel['selected_target']['hard_blockers'], 'code'));
        }
        $deletePanel = $this->deletePanel($missingCompletedAt->id);
        $this->assertTrue($deletePanel['visible']);
        $this->assertFalse($deletePanel['allowed']);
        $this->assertContains('first_registration_time_missing', array_column($deletePanel['hard_blockers'], 'code'));
        $beforeMissingTime = $this->stateOf($missingCompletedAt->id);
        try {
            $this->change($missingCompletedAt, 'pending', ['reasonCode' => 'misentry', 'reason' => '缺首次登记时间回退']);
            $this->fail('缺首次登记时间时回退必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.first_registration_time_missing'), $exception->getMessage());
        }
        $this->assertSame($beforeMissingTime, $this->stateOf($missingCompletedAt->id));

        // (c) Items total mismatch is a hard blocker for rollback, void and delete.
        $itemsMismatch = $this->completedDirectOrder('明细金额不一致客户');
        DB::table('order_items')->where('order_id', $itemsMismatch->id)->update(['amount_krw' => 90000]);
        foreach (['pending', 'cancelled'] as $target) {
            $panel = $this->panel($itemsMismatch->id, $target);
            $this->assertPanelInvariants($panel);
            $this->assertTrue($panel['selected_target']['visible']);
            $this->assertFalse($panel['selected_target']['allowed']);
            $this->assertContains('order_items_amount_mismatch', array_column($panel['selected_target']['hard_blockers'], 'code'));
        }
        $deletePanel = $this->deletePanel($itemsMismatch->id);
        $this->assertTrue($deletePanel['visible']);
        $this->assertFalse($deletePanel['allowed']);
        $this->assertContains('order_items_amount_mismatch', array_column($deletePanel['hard_blockers'], 'code'));
        $beforeItemsMismatch = $this->stateOf($itemsMismatch->id);
        try {
            $this->change($itemsMismatch, 'pending', ['reasonCode' => 'misentry', 'reason' => '明细金额不一致回退']);
            $this->fail('明细金额不一致时回退必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.order_items_amount_mismatch'), $exception->getMessage());
        }
        $this->assertSame($beforeItemsMismatch, $this->stateOf($itemsMismatch->id));

        // (d) A pending order whose items disagree with the amount cannot be
        // completed; the target is visible with a hard blocker.
        [$pendingCustomer, $pendingAppointment] = $this->directArrivedCustomer('待完成明细不一致客户', '2026-12-05');
        $pendingOrder = $this->pendingDirectOrder($pendingCustomer, $pendingAppointment);
        DB::table('order_items')->insert([
            'order_id' => $pendingOrder->id,
            'project_snapshot' => '错误金额明细',
            'quantity' => '1.000',
            'unit_price_krw' => 90000,
            'amount_krw' => 90000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $pendingPanel = $this->panel($pendingOrder->id, 'completed', '2026-12-05');
        $this->assertPanelInvariants($pendingPanel);
        $this->assertTrue($pendingPanel['selected_target']['visible']);
        $this->assertFalse($pendingPanel['selected_target']['allowed']);
        $this->assertContains('order_items_amount_mismatch', array_column($pendingPanel['selected_target']['hard_blockers'], 'code'));
        // Hard blockers do not hide the fact that evidence/date are also missing,
        // but they never move into the supplementable-only bucket.
        $this->assertSame([], array_values(array_intersect(
            array_column($pendingPanel['selected_target']['hard_blockers'], 'code'),
            $pendingPanel['selected_target']['supplementable_blockers'],
        )));
        $beforePending = $this->stateOf($pendingOrder->id);
        try {
            $this->change($pendingOrder, 'completed', [
                'occurredOn' => '2026-12-05',
                'evidence' => [$this->evidence()],
            ]);
            $this->fail('待完成订单明细金额不一致时完成必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.order_items_amount_mismatch'), $exception->getMessage());
        }
        $this->assertSame($beforePending, $this->stateOf($pendingOrder->id));

        // (e) Action-level hard blockers on a pending order: a first completion
        // for a customer who is not arrived is visible+blocked as well.
        $notArrived = $this->notArrivedCustomer('未到院客户');
        $notArrivedOrder = $this->pendingDirectOrder($notArrived, null);
        $notArrivedPanel = $this->panel($notArrivedOrder->id, 'completed', '2026-12-05');
        $this->assertPanelInvariants($notArrivedPanel);
        $this->assertTrue($notArrivedPanel['selected_target']['visible']);
        $this->assertFalse($notArrivedPanel['selected_target']['allowed']);
        $this->assertContains('customer_not_arrived', array_column($notArrivedPanel['selected_target']['hard_blockers'], 'code'));
    }

    public function test_panel_hides_unauthorized_targets_and_respects_feature_switches(): void
    {
        $this->saveDirectRate();
        [$customer, $appointment] = $this->directArrivedCustomer('权限可见性客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);

        // (a) View-only employee: nothing is offered, no target leaks as allowed.
        $viewer = $this->employee('只读面板员工');
        [$viewerCustomer, $viewerAppointment] = $this->directArrivedCustomer('只读面板客户', '2026-12-05', $viewer);
        $viewerOrder = $this->pendingDirectOrder($viewerCustomer, $viewerAppointment, ['owner_id' => $viewer->id]);
        $this->asEmployeeWithRole($viewer, [
            'direct.customers.view' => ['own'],
            'direct.orders.view' => ['own'],
        ]);
        $viewerPanel = $this->panel($viewerOrder->id);
        $this->assertPanelInvariants($viewerPanel);
        $this->assertSame([], $viewerPanel['visible_targets']);
        $this->assertFalse($viewerPanel['can_change_status']);
        $this->assertFalse($viewerPanel['targets']['completed']['visible']);
        $this->assertFalse($viewerPanel['targets']['cancelled']['visible']);
        $viewerSelected = $this->panel($viewerOrder->id, 'cancelled');
        $this->assertPanelInvariants($viewerSelected);
        $this->assertFalse($viewerSelected['selected_target']['visible']);
        $this->assertFalse($viewerSelected['selected_target']['allowed']);
        $this->assertContains('forbidden', array_column($viewerSelected['selected_target']['blockers'], 'code'));
        $this->assertSame([], $viewerSelected['selected_target']['hard_blockers']);
        $viewerDelete = $this->deletePanel($viewerOrder->id);
        $this->assertFalse($viewerDelete['visible']);
        $this->assertFalse($viewerDelete['allowed']);
        $this->assertSame([], $viewerDelete['hard_blockers']);

        // (b) Employee with completion permission but no cancel permission: only
        // the permitted target is offered, and the other target is hidden.
        $partial = $this->employee('部分权限员工');
        [$partialCustomer, $partialAppointment] = $this->directArrivedCustomer('部分权限客户', '2026-12-05', $partial);
        $partialOrder = $this->pendingDirectOrder($partialCustomer, $partialAppointment, ['owner_id' => $partial->id]);
        $this->asEmployeeWithRole($partial, [
            'direct.customers.view' => ['own'],
            'direct.orders.view' => ['own'],
            'direct.orders.complete' => ['own'],
            'direct.order_evidence.upload' => ['own'],
        ]);
        $partialPanel = $this->panel($partialOrder->id);
        $this->assertPanelInvariants($partialPanel);
        $this->assertSame(['completed'], $partialPanel['visible_targets']);
        $this->assertTrue($partialPanel['can_change_status']);
        $this->assertFalse($partialPanel['targets']['cancelled']['visible']);
        $this->assertTrue($partialPanel['targets']['completed']['allowed']);
        $partialCancelled = $this->panel($partialOrder->id, 'cancelled');
        $this->assertPanelInvariants($partialCancelled);
        $this->assertFalse($partialCancelled['selected_target']['visible']);
        $this->assertFalse($partialCancelled['selected_target']['allowed']);
        $this->assertContains('forbidden', array_column($partialCancelled['selected_target']['blockers'], 'code'));
        $partialDelete = $this->deletePanel($partialOrder->id);
        $this->assertFalse($partialDelete['visible'], '无删除权限时删除入口隐藏');

        // (c) recovery_enabled=false: completion/rollback hidden, cancel/reopen stay.
        $this->actingAs($this->admin);
        // Completed fixture is created while recovery is still enabled.
        $completed = $this->completedDirectOrder('开关回退客户');
        config(['order_lifecycle.recovery_enabled' => false, 'order_lifecycle.combined_actions_enabled' => true]);
        $pendingPanel = $this->panel($order->id, 'completed', '2026-12-05');
        $this->assertPanelInvariants($pendingPanel);
        $this->assertFalse($pendingPanel['selected_target']['visible']);
        $this->assertFalse($pendingPanel['selected_target']['allowed']);
        $this->assertContains('feature_disabled', array_column($pendingPanel['selected_target']['blockers'], 'code'));
        $this->assertSame('order_lifecycle.errors.lifecycle_recovery_disabled', $pendingPanel['selected_target']['blockers'][0]['message_key'] ?? null);
        $this->assertNotContains('completed', $pendingPanel['visible_targets']);
        $this->assertContains('cancelled', $pendingPanel['visible_targets']);
        $this->assertTrue($pendingPanel['can_change_status']);
        $this->assertTrue($this->deletePanel($order->id)['visible'], '待完成订单删除只受组合动作开关约束，不依赖恢复开关');
        $this->assertTrue($this->deletePanel($order->id)['allowed']);

        $completedPanel = $this->panel($completed->id);
        $this->assertPanelInvariants($completedPanel);
        $this->assertSame([], $completedPanel['visible_targets'], '恢复开关关闭时已完成订单无可用目标');
        $this->assertFalse($completedPanel['can_change_status']);
        $this->assertFalse($completedPanel['targets']['pending']['visible']);
        $this->assertFalse($completedPanel['targets']['cancelled']['visible']);
        $this->assertFalse($this->deletePanel($completed->id)['visible']);
        $beforeCompleted = $this->stateOf($completed->id);
        try {
            $this->change($completed, 'pending', ['reasonCode' => 'misentry', 'reason' => '恢复开关关闭时回退应被拒绝']);
            $this->fail('recovery_enabled=false 时回退必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.lifecycle_recovery_disabled'), $exception->getMessage());
        }
        $this->assertSame($beforeCompleted, $this->stateOf($completed->id));

        // (d) combined_actions_enabled=false: void/delete hidden, rollback stays.
        config(['order_lifecycle.recovery_enabled' => true, 'order_lifecycle.combined_actions_enabled' => false]);
        $voidPanel = $this->panel($completed->id, 'cancelled');
        $this->assertPanelInvariants($voidPanel);
        $this->assertFalse($voidPanel['selected_target']['visible']);
        $this->assertFalse($voidPanel['selected_target']['allowed']);
        $this->assertContains('feature_disabled', array_column($voidPanel['selected_target']['blockers'], 'code'));
        $this->assertSame('order_lifecycle.errors.lifecycle_combined_actions_disabled', $voidPanel['selected_target']['blockers'][0]['message_key'] ?? null);
        $this->assertSame(['pending'], $voidPanel['visible_targets']);
        $this->assertTrue($voidPanel['can_change_status']);
        $rollbackPanel = $this->panel($completed->id, 'pending');
        $this->assertPanelInvariants($rollbackPanel);
        $this->assertTrue($rollbackPanel['selected_target']['visible']);
        $this->assertTrue($rollbackPanel['selected_target']['allowed']);
        $this->assertFalse($this->deletePanel($completed->id)['visible'], '组合开关关闭时删除入口应隐藏');
        $beforeVoid = $this->stateOf($completed->id);
        try {
            $this->change($completed, 'cancelled', ['reasonCode' => 'misentry', 'reason' => '组合开关关闭时作废应被拒绝']);
            $this->fail('combined_actions_enabled=false 时作废必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.lifecycle_combined_actions_disabled'), $exception->getMessage());
        }
        $this->assertSame($beforeVoid, $this->stateOf($completed->id));
        $pendingCombined = $this->panel($order->id);
        $this->assertPanelInvariants($pendingCombined);
        $this->assertSame(['completed', 'cancelled'], $pendingCombined['visible_targets'], '取消/完成不依赖组合动作开关');
        $this->assertFalse($this->deletePanel($order->id)['visible']);
    }

    public function test_locked_panel_hides_every_target_and_exposes_specific_lock_facts(): void
    {
        $this->saveDirectRate();

        // (a) Settlement adjustment (monthly settlement reference) locks a pending order.
        [$customer, $appointment] = $this->directArrivedCustomer('结算锁定待取消', '2026-12-05');
        $pending = $this->pendingDirectOrder($customer, $appointment);
        $this->insertSettlementAdjustment($pending);

        $panel = $this->panel($pending->id, 'cancelled');
        $this->assertPanelInvariants($panel);
        $this->assertTrue($panel['locked']);
        $this->assertFalse($panel['can_change_status']);
        $this->assertSame([], $panel['visible_targets']);
        $this->assertSame(['order_in_settlement'], array_column($panel['locked_blockers'], 'code'));
        $this->assertNotSame([], $panel['lock_facts']['settlement_adjustments'] ?? []);
        $this->assertFalse($panel['targets']['completed']['visible']);
        $this->assertFalse($panel['targets']['cancelled']['visible']);
        $this->assertFalse($panel['selected_target']['visible']);
        $this->assertFalse($panel['selected_target']['allowed']);
        $this->assertSame([], $panel['selected_target']['hard_blockers'], '财务锁定通过全局 locked_blockers 暴露，不混入目标硬阻断');
        $this->assertSame([], $panel['selected_target']['supplementable_blockers']);

        $deletePanel = $this->deletePanel($pending->id);
        $this->assertTrue($deletePanel['locked']);
        $this->assertFalse($deletePanel['visible']);
        $this->assertFalse($deletePanel['allowed']);
        $this->assertSame(['order_in_settlement'], array_column($deletePanel['locked_blockers'], 'code'));
        $this->assertNotSame([], $deletePanel['lock_facts']['settlement_adjustments'] ?? []);

        $before = $this->stateOf($pending->id);
        try {
            $this->change($pending, 'cancelled', ['reasonCode' => 'misentry', 'reason' => '财务锁定下的转换应被拒绝']);
            $this->fail('结算引用必须阻断取消。');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.errors.order_in_settlement'), $exception->getMessage());
        }
        $this->assertSame($before, $this->stateOf($pending->id));
        try {
            $this->deleteWithEffects($pending, ['reasonCode' => 'misentry', 'reason' => '财务锁定下的删除应被拒绝']);
            $this->fail('结算引用必须阻断删除。');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.errors.order_in_settlement'), $exception->getMessage());
        }
        $this->assertSame($before, $this->stateOf($pending->id));

        // (b) BD reviewed quarter locks pending cancel, completed rollback and delete.
        $this->actingAs($this->admin);
        $bdPending = $this->pendingDirectOrder(...$this->directArrivedCustomer('BD锁定待取消', '2026-12-05'));
        $bdCompleted = $this->completedDirectOrder('BD锁定已完成');
        $quarterId = $this->insertBdReviewedPeriod();
        $this->insertBdReviewedItem($quarterId, $bdPending);
        $this->insertBdReviewedItem($quarterId, $bdCompleted);

        $bdPendingPanel = $this->panel($bdPending->id, 'cancelled');
        $this->assertPanelInvariants($bdPendingPanel);
        $this->assertTrue($bdPendingPanel['locked']);
        $this->assertFalse($bdPendingPanel['can_change_status']);
        $this->assertSame(['bd_locked'], array_column($bdPendingPanel['locked_blockers'], 'code'));
        $this->assertNotSame([], $bdPendingPanel['lock_facts']['bd_items'] ?? []);
        $this->assertFalse($bdPendingPanel['selected_target']['visible']);
        $this->assertFalse($bdPendingPanel['selected_target']['allowed']);
        $this->assertFalse($this->deletePanel($bdPending->id)['visible']);
        $this->assertTrue($this->deletePanel($bdPending->id)['locked']);

        $bdPendingBefore = $this->stateOf($bdPending->id);
        try {
            $this->change($bdPending, 'cancelled', ['reasonCode' => 'customer_cancel', 'reason' => 'BD 锁定下取消应被拒绝']);
            $this->fail('BD reviewed quarter 必须阻断取消。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.bd_locked'), $exception->getMessage());
        }
        $this->assertSame($bdPendingBefore, $this->stateOf($bdPending->id));

        $bdCompletedPanel = $this->panel($bdCompleted->id, 'pending');
        $this->assertPanelInvariants($bdCompletedPanel);
        $this->assertTrue($bdCompletedPanel['locked']);
        $this->assertFalse($bdCompletedPanel['can_change_status']);
        $this->assertSame(['bd_locked'], array_column($bdCompletedPanel['locked_blockers'], 'code'));
        $this->assertFalse($bdCompletedPanel['selected_target']['visible']);
        $this->assertFalse($bdCompletedPanel['selected_target']['allowed']);
        $bdCompletedBefore = $this->stateOf($bdCompleted->id);
        try {
            $this->change($bdCompleted, 'pending', ['reasonCode' => 'misentry', 'reason' => 'BD 锁定下回退应被拒绝']);
            $this->fail('BD reviewed quarter 必须阻断回退。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.bd_locked'), $exception->getMessage());
        }
        $this->assertSame($bdCompletedBefore, $this->stateOf($bdCompleted->id));

        // (c) Draft settlement items already reference the order commission and lock it.
        $agent = $this->agent();
        [$agentOrder, $commissionId] = $this->registerAgentCompleted($agent, '草稿月结锁定代理', '2026-12-05', 100000);
        $this->insertDraftSettlementItem($agent, $agentOrder, $commissionId);
        $draftPanel = $this->panel($agentOrder->id, 'pending');
        $this->assertPanelInvariants($draftPanel);
        $this->assertTrue($draftPanel['locked']);
        $this->assertFalse($draftPanel['can_change_status']);
        $this->assertSame('order_in_settlement', $draftPanel['locked_blockers'][0]['code'] ?? null);
        $this->assertFalse($draftPanel['selected_target']['visible']);
        $this->assertTrue($this->deletePanel($agentOrder->id)['locked']);
        $this->assertFalse($this->deletePanel($agentOrder->id)['visible']);
        $draftBefore = $this->stateOf($agentOrder->id);
        try {
            $this->change($agentOrder, 'pending', ['reasonCode' => 'misentry', 'reason' => '草稿月结明细已引用，回退应被拒绝']);
            $this->fail('草稿月结明细必须锁定订单转换。');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.errors.order_in_settlement'), $exception->getMessage());
        }
        $this->assertSame($draftBefore, $this->stateOf($agentOrder->id));
    }

    public function test_legacy_completion_audit_without_snapshot_requires_manual_review(): void
    {
        $this->saveDirectRate();
        [$customer, $appointment] = $this->directArrivedCustomer('历史无快照客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);
        $this->change($order, 'completed', [
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reasonCode' => null,
            'reason' => '',
        ]);
        $this->change($order, 'pending', ['reasonCode' => 'misentry', 'reason' => '回退完成以制造历史审计']);
        DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->delete();

        $pending = $order->fresh();
        $this->assertSame('pending', $pending->status);
        $this->assertNull($pending->completed_at);
        $this->assertSame(0, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count());
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'voided')->count());
        $completionAuditBefore = $this->completionAuditCount($order->id);
        $auditBefore = DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $order->id)->count();

        $panel = $this->panel($order->id, 'completed', '2026-12-05');
        $this->assertPanelInvariants($panel);
        $selected = $panel['selected_target'];
        $this->assertTrue($selected['visible'], '历史无快照是硬性业务异常，目标保持可见以便展示核查信息');
        $this->assertFalse($selected['allowed']);
        $this->assertSame('complete_existing', $selected['action']);
        $this->assertSame('legacy_audit_no_snapshot', $selected['history_kind']);
        $this->assertNotSame([], $selected['hard_blockers']);
        $this->assertContains('legacy_completion_manual_review', array_column($selected['hard_blockers'], 'code'));
        $this->assertSame([], $selected['supplementable_blockers']);
        $this->assertFalse($selected['requires_appointment']);
        $this->assertFalse($selected['requires_evidence']);
        $this->assertFalse($selected['requires_occurred_on']);
        $this->assertTrue($selected['reason_required']);

        $inspector = $selected['legacy_inspector'];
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
                'reasonCode' => 'other',
                'reason' => '历史无快照仍尝试完成',
            ]);
            $this->fail('历史无快照完成必须要求人工核查。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.legacy_completion_manual_review'), $exception->getMessage());
        }
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertNull($order->fresh()->completed_at);
        $this->assertSame(0, $this->completionAuditCount($order->id) - $completionAuditBefore);
        $this->assertSame($auditBefore, DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $order->id)->count());
        $this->assertSame(0, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count());

        // The same legacy order once cancelled must also be blocked instead of treated as a first completion.
        $this->change($order, 'cancelled', ['reasonCode' => 'customer_cancel', 'reason' => '历史无快照单取消']);
        $cancelled = $order->fresh();
        $this->assertSame('cancelled', $cancelled->status);
        $this->assertNull($cancelled->completed_at);
        $auditAfterCancel = DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $order->id)->count();
        $voidedBefore = DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'voided')->count();

        $cancelledPanel = $this->panel($order->id, 'completed', '2026-12-05');
        $this->assertPanelInvariants($cancelledPanel);
        $this->assertTrue($cancelledPanel['selected_target']['visible']);
        $this->assertFalse($cancelledPanel['selected_target']['allowed']);
        $this->assertNotSame([], $cancelledPanel['selected_target']['hard_blockers']);
        $this->assertContains('legacy_completion_manual_review', array_column($cancelledPanel['selected_target']['hard_blockers'], 'code'));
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
                'reasonCode' => 'other',
                'reason' => '历史无快照已取消仍尝试完成',
            ]);
            $this->fail('已取消的历史无快照完成必须要求人工核查。');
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
    // 3. Permission matrix (targets hidden; backend still rejects)
    // ------------------------------------------------------------------

    public function test_unprivileged_employee_is_denied_and_order_state_is_unchanged(): void
    {
        [$customer, $appointment] = $this->directArrivedCustomer('无权限客户', '2026-12-05');
        $employee = $this->employee('无权限员工');
        $order = $this->pendingDirectOrder($customer, $appointment, ['owner_id' => $employee->id]);
        $before = $this->stateOf($order->id);

        $this->actingAs($employee);
        try {
            $this->change($order, 'cancelled', ['actorId' => $employee->id, 'reasonCode' => 'customer_cancel', 'reason' => '无权限取消']);
            $this->fail('没有任何订单权限的员工不得更改状态。');
        } catch (ModelNotFoundException|AuthorizationException) {
            // Without customer/order view scope the order cannot even be loaded for
            // the current employee (404-style denial); either way the write is denied.
            // expected
        }
        $this->assertSame($before, $this->stateOf($order->id));

        // A viewer with only view scope can open the panel but every action is
        // hidden (visible=false, forbidden blocker) and the server rejects writes.
        $viewer = $this->employee('只读员工');
        [$viewerCustomer, $viewerAppointment] = $this->directArrivedCustomer('只读权限客户', '2026-12-05', $viewer);
        $viewerOrder = $this->pendingDirectOrder($viewerCustomer, $viewerAppointment, ['owner_id' => $viewer->id]);
        $this->asEmployeeWithRole($viewer, [
            'direct.customers.view' => ['own'],
            'direct.orders.view' => ['own'],
        ]);
        $viewerBefore = $this->stateOf($viewerOrder->id);

        $panel = $this->panel($viewerOrder->id, 'cancelled');
        $this->assertPanelInvariants($panel);
        $this->assertFalse($panel['selected_target']['visible']);
        $this->assertFalse($panel['selected_target']['allowed']);
        $this->assertSame([], $panel['visible_targets']);
        $this->assertFalse($panel['can_change_status']);
        $this->assertContains('forbidden', array_column($panel['selected_target']['blockers'], 'code'));

        try {
            $this->change($viewerOrder, 'cancelled', ['actorId' => $viewer->id, 'reasonCode' => 'customer_cancel', 'reason' => '只读员工尝试取消']);
            $this->fail('只读员工不得取消订单。');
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
        $order = $this->pendingDirectOrder($customer, $appointment, ['owner_id' => $employee->id]);
        $this->asEmployeeWithRole($employee, $this->directRolePermissions([
            'complete', 'cancel', 'reopen', 'rollback_completed', 'restore_completion',
        ]));

        // pending -> completed (first completion: complete + evidence upload).
        $panel = $this->panel($order->id, 'completed', '2026-12-05');
        $this->assertPanelInvariants($panel);
        $this->assertTrue($panel['selected_target']['visible']);
        $this->assertTrue($panel['selected_target']['allowed']);
        $this->assertTrue($panel['selected_target']['requires_evidence']);
        $this->assertContains('completed', $panel['visible_targets']);
        $this->change($order, 'completed', [
            'actorId' => $employee->id,
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reasonCode' => 'misentry',
            'reason' => '员工首次完成',
        ]);
        $this->assertSame('completed', $order->fresh()->status);

        // completed -> pending (rollback_completed).
        $rollbackPanel = $this->panel($order->id, 'pending');
        $this->assertPanelInvariants($rollbackPanel);
        $this->assertTrue($rollbackPanel['selected_target']['allowed']);
        $this->change($order, 'pending', ['actorId' => $employee->id, 'reasonCode' => 'misentry', 'reason' => '员工回退']);
        $this->assertSame('pending', $order->fresh()->status);

        // pending -> completed (reconfirm on unchanged snapshot; restore_completion permission).
        $reconfirmPanel = $this->panel($order->id, 'completed', '2026-12-05');
        $this->assertPanelInvariants($reconfirmPanel);
        $this->assertTrue($reconfirmPanel['selected_target']['allowed']);
        $this->assertTrue($reconfirmPanel['selected_target']['is_reconfirm']);
        $this->change($order, 'completed', [
            'actorId' => $employee->id,
            'occurredOn' => '2026-12-05',
            'reasonCode' => 'misentry',
            'reason' => '员工恢复完成',
        ]);
        $this->assertSame('completed', $order->fresh()->status);

        // completed -> cancelled (rollback_completed + cancel).
        $voidPanel = $this->panel($order->id, 'cancelled');
        $this->assertPanelInvariants($voidPanel);
        $this->assertTrue($voidPanel['selected_target']['allowed']);
        $this->change($order, 'cancelled', ['actorId' => $employee->id, 'reasonCode' => 'misentry', 'reason' => '员工作废完成']);
        $this->assertSame('cancelled', $order->fresh()->status);

        // cancelled -> completed (reopen + restore_completion).
        $restorePanel = $this->panel($order->id, 'completed', '2026-12-05');
        $this->assertPanelInvariants($restorePanel);
        $this->assertTrue($restorePanel['selected_target']['allowed']);
        $this->change($order, 'completed', [
            'actorId' => $employee->id,
            'occurredOn' => '2026-12-05',
            'reasonCode' => 'misentry',
            'reason' => '员工从取消恢复完成',
        ]);
        $this->assertSame('completed', $order->fresh()->status);

        // pending -> cancelled -> pending (cancel + reopen) on a second owned order.
        [$pendingCustomer, $pendingAppointment] = $this->directArrivedCustomer('直客取消重开权限客户', '2026-12-05', $employee);
        $pendingOrder = $this->pendingDirectOrder($pendingCustomer, $pendingAppointment, ['owner_id' => $employee->id]);
        $this->actingAs($employee->fresh());
        $this->change($pendingOrder, 'cancelled', ['actorId' => $employee->id, 'reasonCode' => 'customer_cancel', 'reason' => '员工取消']);
        $this->assertSame('cancelled', $pendingOrder->fresh()->status);
        $this->change($pendingOrder, 'pending', ['actorId' => $employee->id, 'reasonCode' => 'customer_request', 'reason' => '员工重开']);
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
        $completedPanel = $this->panel($order->id, 'completed', '2026-12-05');
        $this->assertPanelInvariants($completedPanel);
        $this->assertTrue($completedPanel['selected_target']['allowed']);
        $this->change($order, 'completed', [
            'actorId' => $employee->id,
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reasonCode' => 'misentry',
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
        $this->change($order, 'pending', ['actorId' => $employee->id, 'reasonCode' => 'misentry', 'reason' => '代理员工回退']);
        $this->assertSame('pending', $order->fresh()->status);
        $this->change($order, 'completed', [
            'actorId' => $employee->id,
            'occurredOn' => '2026-12-05',
            'reasonCode' => 'misentry',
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
        $this->change($secondOrder, 'cancelled', ['actorId' => $employee->id, 'reasonCode' => 'customer_cancel', 'reason' => '代理员工取消']);
        $this->assertSame('cancelled', $secondOrder->fresh()->status);
        $this->change($secondOrder, 'pending', ['actorId' => $employee->id, 'reasonCode' => 'customer_request', 'reason' => '代理员工重开']);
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
        $this->assertPanelInvariants($panel);
        $this->assertFalse($panel['selected_target']['visible']);
        $this->assertFalse($panel['selected_target']['allowed']);
        $this->assertSame([], $panel['visible_targets']);
        $this->assertContains('forbidden', array_column($panel['selected_target']['blockers'], 'code'));

        try {
            $this->change($directOrder, 'cancelled', ['actorId' => $directEmployee->id, 'reasonCode' => 'customer_cancel', 'reason' => '代理权限尝试取消直客订单']);
            $this->fail('离线权限不得授权直客订单转换。');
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
        $firstOrder = $this->pendingDirectOrder($customer, $appointment, ['owner_id' => $employee->id]);
        $this->change($firstOrder, 'cancelled', ['reasonCode' => 'customer_cancel', 'reason' => '先取消用于权限组合测试']);

        $cases = [
            'missing reopen' => ['complete'],
            'missing complete' => ['reopen'],
            'missing evidence upload' => ['complete', 'reopen'],
        ];
        foreach ($cases as $label => $actions) {
            $this->asEmployeeWithRole($employee, $this->directRolePermissions($actions, withEvidenceUpload: false));
            $panel = $this->panel($firstOrder->id, 'completed', '2026-12-05');
            $this->assertPanelInvariants($panel);
            $this->assertFalse($panel['selected_target']['visible'], '缺少权限组合时目标必须隐藏：'.$label);
            $this->assertFalse($panel['selected_target']['allowed'], '缺少权限组合时目标不得允许：'.$label);
            $this->assertContains('forbidden', array_column($panel['selected_target']['blockers'], 'code'), '权限组合：'.$label);
            $this->assertNotContains('completed', $panel['visible_targets'], '缺少权限组合时目标不得出现在可见目标：'.$label);
            $before = $this->stateOf($firstOrder->id);
            try {
                $this->change($firstOrder, 'completed', [
                    'actorId' => $employee->id,
                    'occurredOn' => '2026-12-05',
                    'evidence' => [$this->evidence()],
                    'reasonCode' => 'misentry',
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
        $panelNoEvidence = $this->panel($firstOrder->id, 'completed', '2026-12-05');
        $this->assertPanelInvariants($panelNoEvidence);
        $this->assertFalse($panelNoEvidence['selected_target']['visible']);
        $this->assertContains('forbidden', array_column($panelNoEvidence['selected_target']['blockers'], 'code'));
        $beforeNoEvidence = $this->stateOf($firstOrder->id);
        try {
            $this->change($firstOrder, 'completed', [
                'actorId' => $employee->id,
                'occurredOn' => '2026-12-05',
                'reasonCode' => 'misentry',
                'reason' => '无凭证且无上传权限',
            ]);
            $this->fail('无凭证上传权限的首次完成必须被拒绝。');
        } catch (AuthorizationException) {
            // expected
        }
        $this->assertSame($beforeNoEvidence, $this->stateOf($firstOrder->id));

        // All required permissions grant the one-step cancelled -> completed transition.
        $this->asEmployeeWithRole($employee, $this->directRolePermissions([
            'complete', 'reopen', 'cancel', 'rollback_completed', 'restore_completion',
        ]));
        $grantedPanel = $this->panel($firstOrder->id, 'completed', '2026-12-05');
        $this->assertPanelInvariants($grantedPanel);
        $this->assertTrue($grantedPanel['selected_target']['allowed']);
        $completed = $this->change($firstOrder, 'completed', [
            'actorId' => $employee->id,
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reasonCode' => null,
            'reason' => '',
        ]);
        $this->assertSame($firstOrder->id, $completed);
        $this->assertSame('completed', $firstOrder->fresh()->status);
        $this->assertSame(0, DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $firstOrder->id)->where('event', 'reopened')->count());

        // --- Snapshot restore from cancelled: restore_completion + reopen ---
        $this->actingAs($this->admin);
        $restoreEmployee = $this->employee('恢复完成权限员工');
        [$restoreCustomer, $restoreAppointment] = $this->directArrivedCustomer('恢复权限客户', '2026-12-05', $restoreEmployee);
        $restoreOrder = $this->pendingDirectOrder($restoreCustomer, $restoreAppointment, ['owner_id' => $restoreEmployee->id]);
        $this->change($restoreOrder, 'completed', [
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reasonCode' => null,
            'reason' => '',
        ]);
        $firstCompletedAt = $restoreOrder->fresh()->completed_at?->format('Y-m-d H:i:s');
        // completed -> cancelled uses void_completed codes (no_arrival/misentry/...).
        $this->change($restoreOrder, 'cancelled', ['reasonCode' => 'misentry', 'reason' => '作废以制造快照']);

        // complete + reopen is not enough when the unified entry selects restore_completion.
        $this->asEmployeeWithRole($restoreEmployee, $this->directRolePermissions([
            'complete', 'reopen', 'cancel', 'rollback_completed',
        ], withEvidenceUpload: false));
        $panelNoRestore = $this->panel($restoreOrder->id, 'completed', '2026-12-05');
        $this->assertPanelInvariants($panelNoRestore);
        $this->assertFalse($panelNoRestore['selected_target']['visible']);
        $this->assertFalse($panelNoRestore['selected_target']['allowed']);
        $this->assertContains('forbidden', array_column($panelNoRestore['selected_target']['blockers'], 'code'));
        $beforeRestore = $this->stateOf($restoreOrder->id);
        try {
            $this->change($restoreOrder, 'completed', [
                'actorId' => $restoreEmployee->id,
                'occurredOn' => '2026-12-05',
                'reasonCode' => 'misentry',
                'reason' => '缺少 restore_completion 权限',
            ]);
            $this->fail('恢复快照必须要求 restore_completion 权限，即使已授予 complete。');
        } catch (AuthorizationException) {
            // expected
        }
        $this->assertSame($beforeRestore, $this->stateOf($restoreOrder->id));

        // restore_completion without reopen is also rejected.
        $this->asEmployeeWithRole($restoreEmployee, $this->directRolePermissions([
            'restore_completion',
        ], withEvidenceUpload: false));
        $panelNoReopen = $this->panel($restoreOrder->id, 'completed', '2026-12-05');
        $this->assertPanelInvariants($panelNoReopen);
        $this->assertFalse($panelNoReopen['selected_target']['visible']);
        $this->assertContains('forbidden', array_column($panelNoReopen['selected_target']['blockers'], 'code'));
        $beforeRestoreNoReopen = $this->stateOf($restoreOrder->id);
        try {
            $this->change($restoreOrder, 'completed', [
                'actorId' => $restoreEmployee->id,
                'occurredOn' => '2026-12-05',
                'reasonCode' => 'misentry',
                'reason' => '缺少 reopen 权限',
            ]);
            $this->fail('取消后恢复完成必须要求 reopen 权限。');
        } catch (AuthorizationException) {
            // expected
        }
        $this->assertSame($beforeRestoreNoReopen, $this->stateOf($restoreOrder->id));

        // restore_completion + reopen is sufficient for the snapshot restore path.
        $this->asEmployeeWithRole($restoreEmployee, $this->directRolePermissions([
            'restore_completion', 'reopen', 'complete', 'cancel', 'rollback_completed',
        ], withEvidenceUpload: false));
        $restoreGranted = $this->panel($restoreOrder->id, 'completed', '2026-12-05');
        $this->assertPanelInvariants($restoreGranted);
        $this->assertTrue($restoreGranted['selected_target']['allowed']);
        $this->assertSame('restore_completion', $restoreGranted['selected_target']['action']);
        $this->change($restoreOrder, 'completed', [
            'actorId' => $restoreEmployee->id,
            'occurredOn' => '2026-12-05',
            'reasonCode' => 'customer_request',
            'reason' => '权限齐备后恢复完成',
        ]);
        $restored = $restoreOrder->fresh();
        $this->assertSame('completed', $restored->status);
        $this->assertSame($firstCompletedAt, $restored->completed_at?->format('Y-m-d H:i:s'));
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $restoreOrder->id)->where('status', 'active')->count());
    }

    // ------------------------------------------------------------------
    // 4. Historical no-arrival orders (#340-like) and real arrival backfill
    // ------------------------------------------------------------------

    public function test_no_arrival_340_like_fixture_rolls_back_and_reconfirms_only_with_real_arrival_and_evidence(): void
    {
        $fixture = $this->noArrivalHistoricalOrder('无到院历史回退单');
        $order = $fixture['order'];
        $customer = $fixture['customer'];
        $this->assertNoArrivalFixture($fixture);

        // pending/cancelled targets are executable and require no arrival input.
        foreach (['pending' => 'rollback_completed', 'cancelled' => 'void_completed'] as $target => $action) {
            $panel = $this->panel($order->id, $target);
            $this->assertPanelInvariants($panel);
            $selected = $panel['selected_target'];
            $this->assertSame($action, $selected['action']);
            $this->assertTrue($selected['visible']);
            $this->assertTrue($selected['allowed'], '无到院历史单回退/作废必须允许');
            $this->assertFalse($selected['requires_appointment']);
            $this->assertFalse($selected['requires_evidence']);
            $this->assertFalse($selected['requires_occurred_on']);
            $this->assertFalse($selected['is_reconfirm']);
            $this->assertFalse($selected['is_first_completion']);
            $this->assertSame([], $selected['hard_blockers']);
            $this->assertSame([], $selected['supplementable_blockers']);
            $this->assertTrue($selected['reason_required']);
            $this->assertContains('no_arrival', $selected['reason_codes']);
        }

        $firstCompletedAt = $order->fresh()->completed_at?->format('Y-m-d H:i:s');
        $firstCompletedAtIso = $order->fresh()->completed_at?->toIso8601String();
        $arrivedAtBefore = $customer->fresh()->arrived_at?->toDateTimeString();
        $this->assertSame('2026-12-01 08:00:00', $arrivedAtBefore);
        $appointmentsBefore = Appointment::query()->count();
        $this->assertSame(0, $appointmentsBefore);

        // Rollback with the ordinary "no_arrival" reason and no explanation.
        $this->change($order, 'pending', ['reasonCode' => 'no_arrival', 'reason' => '']);
        $rolledBack = $order->fresh();
        $this->assertSame('pending', $rolledBack->status);
        $this->assertNull($rolledBack->completed_at);
        $this->assertNull($rolledBack->completed_on);
        $this->assertNull($rolledBack->occurred_on);
        $this->assertNull($rolledBack->appointment_id);
        $this->assertSame(0, DB::table('direct_order_commissions')->where('order_id', $order->id)->count());
        $this->assertSame(0, DB::table('order_commissions')->where('order_id', $order->id)->count());
        $this->assertSame(0, Reminder::query()->where('order_id', $order->id)->where('status', 'pending')->count());

        $rollbackSnapshot = DB::table('order_lifecycle_snapshots')
            ->where('order_id', $order->id)
            ->where('action', 'rollback_completed')
            ->sole();
        $this->assertSame('no_arrival', $rollbackSnapshot->reason_code);
        $this->assertSame('未实际到院', $rollbackSnapshot->reason);
        $payload = json_decode((string) $rollbackSnapshot->snapshot, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('completed', $payload['original_status'] ?? null);
        $this->assertArrayHasKey('appointment_id', $payload['order']);
        $this->assertNull($payload['order']['appointment_id']);
        $this->assertArrayHasKey('appointment', $payload);
        $this->assertNull($payload['appointment']);
        $this->assertSame(3500000, (int) ($payload['order']['amount_krw'] ?? 0));
        $this->assertCount(2, $payload['items'] ?? []);
        $this->assertSame(201250, (int) ($payload['financial']['order_commission']['amount_krw'] ?? 0));
        $this->assertSame(575, (int) ($payload['financial']['order_commission']['rate_bps'] ?? 0));

        $rollbackAudit = DB::table('activity_log')
            ->where('log_name', 'order')
            ->where('subject_id', $order->id)
            ->where('event', 'completion_rolled_back')
            ->sole();
        $rollbackProps = $this->auditProperties($rollbackAudit);
        $this->assertSame('no_arrival', $rollbackProps['reason_code']);
        $this->assertSame('未实际到院', $rollbackProps['reason']);

        // No fake appointment was created and the customer's last arrival was untouched.
        $this->assertSame(0, Appointment::query()->count());
        $this->assertSame($arrivedAtBefore, $customer->fresh()->arrived_at?->toDateTimeString());

        // Reconfirmation still requires a real arrival and evidence: both are
        // supplementable inputs on the complete_existing reconfirm path.
        $reconfirmPanel = $this->panel($order->id, 'completed', '2026-12-05');
        $this->assertPanelInvariants($reconfirmPanel);
        $selected = $reconfirmPanel['selected_target'];
        $this->assertSame('complete_existing', $selected['action']);
        $this->assertSame('snapshot', $selected['history_kind']);
        $this->assertTrue($selected['visible']);
        $this->assertTrue($selected['allowed']);
        $this->assertTrue($selected['is_reconfirm']);
        $this->assertTrue($selected['requires_appointment'], '重确认缺少到院记录必须要求补录/关联');
        $this->assertTrue($selected['requires_evidence'], '重确认缺少凭证必须要求补传');
        $this->assertFalse($selected['requires_occurred_on'], '原消费日期可从快照复用');
        $this->assertContains('appointment_missing', $selected['supplementable_blockers']);
        $this->assertContains('evidence_required', $selected['supplementable_blockers']);
        $this->assertSame([], $selected['hard_blockers']);
        $this->assertTrue($selected['reason_required']);
        $this->assertFalse($selected['financial_correction']);
        $this->assertSame([], $reconfirmPanel['appointment_candidates']);
        $this->assertNull($reconfirmPanel['current_appointment']);

        // (a) No arrival supplied at all -> appointment_missing.
        $beforeReconfirm = $this->stateOf($order->id);
        try {
            $this->change($order, 'completed', ['reasonCode' => 'misentry', 'reason' => '']);
            $this->fail('重确认缺少真实到院必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.appointment_missing'), $exception->getMessage());
        }
        $this->assertSame($beforeReconfirm, $this->stateOf($order->id));

        // (b) Backfilling a real arrival requires an explanation.
        try {
            $this->change($order, 'completed', [
                'appointmentArrivedAt' => CarbonImmutable::parse('2026-12-05 10:00:00', 'Asia/Shanghai'),
                'reasonCode' => 'misentry',
                'reason' => '',
            ]);
            $this->fail('补录真实到院必须填写说明。');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.reason_description_required'), $exception->getMessage());
        }
        $this->assertSame($beforeReconfirm, $this->stateOf($order->id));

        // (c) Real arrival supplied but no evidence -> rolled back atomically,
        // including the freshly backfilled appointment.
        $auditBeforeEvidence = DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $order->id)->count();
        try {
            $this->change($order, 'completed', [
                'appointmentArrivedAt' => CarbonImmutable::parse('2026-12-05 10:00:00', 'Asia/Shanghai'),
                'reasonCode' => 'misentry',
                'reason' => '核对聊天记录后补录真实到院',
            ]);
            $this->fail('重确认缺少凭证必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.order_evidence_required'), $exception->getMessage());
        }
        $this->assertSame($beforeReconfirm, $this->stateOf($order->id));
        $this->assertSame(0, Appointment::query()->count(), '失败的重确认不得留下补录的预约');
        $this->assertSame($auditBeforeEvidence, DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $order->id)->count());
        $this->assertSame($arrivedAtBefore, $customer->fresh()->arrived_at?->toDateTimeString());

        // (d) Real arrival backfill + evidence + explanation restores the original
        // completion, preserving the first registration time and original 575 bps rate.
        $this->change($order, 'completed', [
            'appointmentArrivedAt' => CarbonImmutable::parse('2026-12-05 10:00:00', 'Asia/Shanghai'),
            'evidence' => [$this->evidence('补录凭证.png')],
            'reasonCode' => 'misentry',
            'reason' => '核对聊天记录后补录真实到院与凭证',
        ]);
        $restored = $order->fresh();
        $this->assertSame('completed', $restored->status);
        $this->assertSame('2026-12-05', $restored->occurred_on?->toDateString());
        $this->assertSame($firstCompletedAt, $restored->completed_at?->format('Y-m-d H:i:s'));
        $this->assertNotNull($restored->appointment_id);
        $this->assertSame(1, Appointment::query()->where('customer_id', $customer->id)->count());
        $createdAppointment = Appointment::query()->where('customer_id', $customer->id)->sole();
        $this->assertSame((int) $createdAppointment->id, (int) $restored->appointment_id);
        $this->assertSame('2026-12-05', $createdAppointment->arrived_at?->setTimezone('Asia/Shanghai')->toDateString());
        $this->assertSame('10:00', $createdAppointment->arrived_at?->setTimezone('Asia/Shanghai')->format('H:i'));
        $this->assertSame($arrivedAtBefore, $customer->fresh()->arrived_at?->toDateTimeString(), '客户最近到院不得被占用或改写');
        $this->assertSame(1, DB::table('order_evidence_files')->where('order_id', $order->id)->count());
        $this->assertDatabaseHas('order_commissions', [
            'order_id' => $order->id,
            'agent_id' => $fixture['agent']->id,
            'rate_bps' => 575,
            'amount_krw' => 201250,
        ]);
        $this->assertSame(1, DB::table('order_commissions')->where('order_id', $order->id)->count());
        // Agent orders do not schedule post-treatment reminders; the direct-order
        // reminder assertions live in the direct-order tests.
        $this->assertSame(0, Reminder::query()->where('order_id', $order->id)->where('status', 'pending')->count());
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $order->id,
            'action' => 'reconfirmed',
            'restored_from_snapshot_id' => $rollbackSnapshot->id,
            'reason_code' => 'misentry',
            'reason' => '核对聊天记录后补录真实到院与凭证',
        ]);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'reconfirmed',
        ]);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'appointment_backfilled',
        ]);
        $reconfirmAudit = DB::table('activity_log')
            ->where('log_name', 'order')
            ->where('subject_id', $order->id)
            ->where('event', 'reconfirmed')
            ->sole();
        $reconfirmProps = $this->auditProperties($reconfirmAudit);
        $this->assertSame('misentry', $reconfirmProps['reason_code']);
        $this->assertSame('核对聊天记录后补录真实到院与凭证', $reconfirmProps['reason']);
        $this->assertSame('2026-12-10 10:00:00', $firstCompletedAt);
        $this->assertNotSame('', $firstCompletedAtIso);
    }

    public function test_no_arrival_340_like_fixture_voids_and_reconfirms_only_with_real_arrival_and_evidence(): void
    {
        $fixture = $this->noArrivalHistoricalOrder('无到院历史作废单');
        $order = $fixture['order'];
        $customer = $fixture['customer'];
        $this->assertNoArrivalFixture($fixture);

        $firstCompletedAt = $order->fresh()->completed_at?->format('Y-m-d H:i:s');
        $arrivedAtBefore = $customer->fresh()->arrived_at?->toDateTimeString();

        // Void (completed -> cancelled) with no_arrival; no explanation required.
        $this->change($order, 'cancelled', ['reasonCode' => 'no_arrival', 'reason' => '']);
        $voided = $order->fresh();
        $this->assertSame('cancelled', $voided->status);
        $this->assertNull($voided->deleted_at, '作废不是删除');
        $this->assertNull($voided->completed_at);
        $this->assertNull($voided->occurred_on);
        $this->assertNull($voided->appointment_id);
        $this->assertSame(0, Appointment::query()->count());
        $this->assertSame($arrivedAtBefore, $customer->fresh()->arrived_at?->toDateTimeString());
        $this->assertSame(0, Reminder::query()->where('order_id', $order->id)->where('status', 'pending')->count());

        $voidSnapshot = DB::table('order_lifecycle_snapshots')
            ->where('order_id', $order->id)
            ->where('action', 'void_completed')
            ->sole();
        $this->assertSame('no_arrival', $voidSnapshot->reason_code);
        $this->assertSame('未实际到院', $voidSnapshot->reason);
        $payload = json_decode((string) $voidSnapshot->snapshot, true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('appointment_id', $payload['order']);
        $this->assertNull($payload['order']['appointment_id']);
        $this->assertArrayHasKey('appointment', $payload);
        $this->assertNull($payload['appointment']);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'voided',
        ]);
        $voidAudit = DB::table('activity_log')
            ->where('log_name', 'order')
            ->where('subject_id', $order->id)
            ->where('event', 'voided')
            ->sole();
        $voidProps = $this->auditProperties($voidAudit);
        $this->assertSame('no_arrival', $voidProps['reason_code']);
        $this->assertSame('未实际到院', $voidProps['reason']);

        // Restore/reconfirm still needs a real arrival and evidence.
        $panel = $this->panel($order->id, 'completed', '2026-12-05');
        $this->assertPanelInvariants($panel);
        $selected = $panel['selected_target'];
        $this->assertSame('complete_existing', $selected['action']);
        $this->assertSame('snapshot', $selected['history_kind']);
        $this->assertTrue($selected['allowed']);
        $this->assertTrue($selected['is_reconfirm']);
        $this->assertTrue($selected['requires_appointment']);
        $this->assertTrue($selected['requires_evidence']);
        $this->assertFalse($selected['requires_occurred_on']);
        $this->assertContains('appointment_missing', $selected['supplementable_blockers']);
        $this->assertContains('evidence_required', $selected['supplementable_blockers']);
        $this->assertSame([], $selected['hard_blockers']);
        $this->assertTrue($selected['reason_required']);
        $this->assertFalse($selected['financial_correction']);

        $beforeReconfirm = $this->stateOf($order->id);
        try {
            $this->change($order, 'completed', ['reasonCode' => 'misentry', 'reason' => '']);
            $this->fail('作废后重确认缺少真实到院必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.appointment_missing'), $exception->getMessage());
        }
        $this->assertSame($beforeReconfirm, $this->stateOf($order->id));

        try {
            $this->change($order, 'completed', [
                'appointmentArrivedAt' => CarbonImmutable::parse('2026-12-05 10:00:00', 'Asia/Shanghai'),
                'reasonCode' => 'misentry',
                'reason' => '',
            ]);
            $this->fail('作废后补录到院重确认必须填写说明。');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.reason_description_required'), $exception->getMessage());
        }
        $this->assertSame($beforeReconfirm, $this->stateOf($order->id));

        try {
            $this->change($order, 'completed', [
                'appointmentArrivedAt' => CarbonImmutable::parse('2026-12-05 10:00:00', 'Asia/Shanghai'),
                'reasonCode' => 'misentry',
                'reason' => '核对后补录真实到院并恢复',
            ]);
            $this->fail('作废后重确认缺少凭证必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.order_evidence_required'), $exception->getMessage());
        }
        $this->assertSame($beforeReconfirm, $this->stateOf($order->id));
        $this->assertSame(0, Appointment::query()->count(), '失败的重确认不得留下补录的预约');
        $this->assertSame($arrivedAtBefore, $customer->fresh()->arrived_at?->toDateTimeString());

        $this->change($order, 'completed', [
            'appointmentArrivedAt' => CarbonImmutable::parse('2026-12-05 10:00:00', 'Asia/Shanghai'),
            'evidence' => [$this->evidence('补录凭证.png')],
            'reasonCode' => 'misentry',
            'reason' => '核对后补录真实到院与凭证',
        ]);
        $restored = $order->fresh();
        $this->assertSame('completed', $restored->status);
        $this->assertSame('2026-12-05', $restored->occurred_on?->toDateString());
        $this->assertSame($firstCompletedAt, $restored->completed_at?->format('Y-m-d H:i:s'));
        $this->assertNotNull($restored->appointment_id);
        $this->assertSame(1, Appointment::query()->where('customer_id', $customer->id)->count());
        $this->assertSame($arrivedAtBefore, $customer->fresh()->arrived_at?->toDateTimeString());
        $this->assertSame(1, DB::table('order_evidence_files')->where('order_id', $order->id)->count());
        $this->assertDatabaseHas('order_commissions', [
            'order_id' => $order->id,
            'agent_id' => $fixture['agent']->id,
            'rate_bps' => 575,
            'amount_krw' => 201250,
        ]);
        $this->assertSame(0, Reminder::query()->where('order_id', $order->id)->where('status', 'pending')->count(), '代理订单不产生术后提醒');
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $order->id,
            'action' => 'reconfirmed',
            'restored_from_snapshot_id' => $voidSnapshot->id,
            'reason_code' => 'misentry',
            'reason' => '核对后补录真实到院与凭证',
        ]);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'reconfirmed',
        ]);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'appointment_backfilled',
        ]);
    }

    public function test_no_arrival_340_like_fixture_delete_requires_recovery_appointment_and_restores_via_reconfirm(): void
    {
        $fixture = $this->noArrivalHistoricalOrder('无到院历史删除单');
        $order = $fixture['order'];
        $customer = $fixture['customer'];
        $this->assertNoArrivalFixture($fixture);

        $firstCompletedAt = $order->fresh()->completed_at?->format('Y-m-d H:i:s');
        $arrivedAtBefore = $customer->fresh()->arrived_at?->toDateTimeString();

        // Delete is an independent confirmation with its own reason policy and a
        // clear recovery hint when the completed order has no real arrival.
        $deletePanel = $this->deletePanel($order->id);
        $this->assertTrue($deletePanel['visible']);
        $this->assertTrue($deletePanel['allowed']);
        $this->assertFalse($deletePanel['locked']);
        $this->assertSame([], $deletePanel['locked_blockers']);
        $this->assertSame([], $deletePanel['hard_blockers']);
        $this->assertSame([], $deletePanel['supplementable_blockers']);
        $this->assertTrue($deletePanel['reason_required']);
        $this->assertContains('no_arrival', $deletePanel['reason_codes']);
        $this->assertFalse($deletePanel['reason_description_required']);
        $this->assertTrue($deletePanel['requires_recovery_appointment']);
        $this->assertSame('completed', $deletePanel['before_status']);
        $impactKeys = array_column($deletePanel['impact'], 'key');
        $this->assertContains('status', $impactKeys);
        $this->assertContains('commission', $impactKeys);
        $this->assertContains('snapshot', $impactKeys, '无到院历史单删除必须提示恢复需补到院/凭证');
        $recoveryImpact = collect($deletePanel['impact'])->firstWhere('key', 'snapshot');
        $this->assertSame(__('orders.detail.impact_recovery_appointment'), $recoveryImpact['value'] ?? null);
        $commissionImpact = collect($deletePanel['impact'])->firstWhere('key', 'commission');
        $this->assertStringContainsString(number_format(201250), (string) ($commissionImpact['value'] ?? ''));

        // Confirm delete with the ordinary "no_arrival" reason, no explanation.
        $this->deleteWithEffects($order, ['reasonCode' => 'no_arrival', 'reason' => '']);
        $deleted = Order::withTrashed()->findOrFail($order->id);
        $this->assertTrue($deleted->trashed());
        $this->assertSame('cancelled', $deleted->status);
        $this->assertNull($deleted->appointment_id);
        $this->assertNull($deleted->occurred_on);
        $this->assertNull($deleted->completed_at);
        $this->assertSame(0, Appointment::query()->count(), '删除无到院历史单不得自动创建虚假预约');
        $this->assertSame($arrivedAtBefore, $customer->fresh()->arrived_at?->toDateTimeString());
        $this->assertSame(0, DB::table('order_commissions')->where('order_id', $order->id)->count());
        $this->assertSame(0, Reminder::query()->where('order_id', $order->id)->where('status', 'pending')->count());

        $deleteSnapshot = DB::table('order_lifecycle_snapshots')
            ->where('order_id', $order->id)
            ->where('action', 'delete_with_effects')
            ->sole();
        $this->assertSame('no_arrival', $deleteSnapshot->reason_code);
        $this->assertSame('未实际到院', $deleteSnapshot->reason);
        $payload = json_decode((string) $deleteSnapshot->snapshot, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('completed', $payload['original_status'] ?? null);
        $this->assertArrayHasKey('appointment_id', $payload['order']);
        $this->assertNull($payload['order']['appointment_id']);
        $this->assertArrayHasKey('appointment', $payload);
        $this->assertNull($payload['appointment']);
        $this->assertSame(3500000, (int) ($payload['order']['amount_krw'] ?? 0));
        $deleteAudit = DB::table('activity_log')
            ->where('log_name', 'order')
            ->where('subject_id', $order->id)
            ->where('event', 'deleted')
            ->sole();
        $deleteProps = $this->auditProperties($deleteAudit);
        $this->assertSame('no_arrival', $deleteProps['reason_code']);
        $this->assertSame('未实际到院', $deleteProps['reason']);

        // Restore-original preview: hard blockers remain visible and cannot be submitted.
        $restorePanel = $this->restorePanel($order->id);
        $this->assertTrue($restorePanel['available']);
        $this->assertTrue($restorePanel['visible']);
        $this->assertFalse($restorePanel['allowed']);
        $this->assertFalse($restorePanel['locked']);
        $this->assertTrue($restorePanel['requires_appointment']);
        $this->assertTrue($restorePanel['reason_required']);
        $this->assertContains('customer_request', $restorePanel['reason_codes']);
        $restoreBlockerCodes = array_column($restorePanel['hard_blockers'], 'code');
        $this->assertContains('evidence_required', $restoreBlockerCodes);
        $this->assertContains('appointment_missing', $restoreBlockerCodes);
        $this->assertNotSame([], $restorePanel['impact']);

        // Direct restore-original with a fresh appointment + evidence cannot satisfy
        // the hard evidence blocker in the same request (evidence must pre-exist),
        // and the failed attempt must not leave a backfilled appointment behind.
        $beforeRestoreAttempt = $this->stateOf($order->id);
        try {
            $this->restoreCompletion($order, [
                'appointmentArrivedAt' => CarbonImmutable::parse('2026-12-05 10:00:00', 'Asia/Shanghai'),
                'evidence' => [$this->evidence('恢复凭证.png')],
                'reasonCode' => 'misentry',
                'reason' => '尝试直接恢复原完成状态',
            ]);
            $this->fail('无凭证的已删除历史单直接恢复原完成状态必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.order_evidence_required'), $exception->getMessage());
        }
        $this->assertSame($beforeRestoreAttempt, $this->stateOf($order->id));
        $this->assertSame(0, Appointment::query()->count());
        $this->assertSame($arrivedAtBefore, $customer->fresh()->arrived_at?->toDateTimeString());

        // Official recovery path: restore from recycle bin -> reopen -> reconfirm
        // with a real arrival and evidence; the original completion facts return.
        $this->actingAs($this->admin);
        $restoreId = $this->workspace()->restore(
            $order->id,
            $this->admin->id,
            null,
            $this->version($order->id),
            (string) Str::uuid(),
        );
        $this->assertSame($order->id, $restoreId);
        $restoredFromTrash = Order::withTrashed()->findOrFail($order->id);
        $this->assertFalse($restoredFromTrash->trashed());
        $this->assertSame('cancelled', $restoredFromTrash->status);
        $this->assertNull($restoredFromTrash->occurred_on);
        $this->assertNull($restoredFromTrash->appointment_id);
        $this->assertFalse($this->restorePanel($order->id)['available'], '非删除订单不提供恢复原完成状态入口');
        $this->assertFalse($this->restorePanel($order->id)['visible']);

        $panel = $this->panel($order->id, 'completed', '2026-12-05');
        $this->assertPanelInvariants($panel);
        $selected = $panel['selected_target'];
        $this->assertSame('complete_existing', $selected['action']);
        $this->assertSame('snapshot', $selected['history_kind']);
        $this->assertTrue($selected['visible']);
        $this->assertTrue($selected['allowed']);
        $this->assertTrue($selected['is_reconfirm']);
        $this->assertTrue($selected['requires_appointment']);
        $this->assertTrue($selected['requires_evidence']);
        $this->assertFalse($selected['requires_occurred_on']);
        $this->assertSame([], $selected['hard_blockers']);
        $this->assertSame([], $panel['appointment_candidates']);

        $beforeReconfirm = $this->stateOf($order->id);
        try {
            $this->change($order, 'completed', ['reasonCode' => 'misentry', 'reason' => '']);
            $this->fail('恢复后重确认缺少真实到院必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.appointment_missing'), $exception->getMessage());
        }
        $this->assertSame($beforeReconfirm, $this->stateOf($order->id));

        try {
            $this->change($order, 'completed', [
                'appointmentArrivedAt' => CarbonImmutable::parse('2026-12-05 10:00:00', 'Asia/Shanghai'),
                'reasonCode' => 'misentry',
                'reason' => '',
            ]);
            $this->fail('补录真实到院必须填写说明。');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.reason_description_required'), $exception->getMessage());
        }
        $this->assertSame($beforeReconfirm, $this->stateOf($order->id));

        try {
            $this->change($order, 'completed', [
                'appointmentArrivedAt' => CarbonImmutable::parse('2026-12-05 10:00:00', 'Asia/Shanghai'),
                'reasonCode' => 'misentry',
                'reason' => '补录真实到院后恢复完成',
            ]);
            $this->fail('缺少凭证的重确认必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.order_evidence_required'), $exception->getMessage());
        }
        $this->assertSame($beforeReconfirm, $this->stateOf($order->id));
        $this->assertSame(0, Appointment::query()->count());

        $this->change($order, 'completed', [
            'appointmentArrivedAt' => CarbonImmutable::parse('2026-12-05 10:00:00', 'Asia/Shanghai'),
            'evidence' => [$this->evidence('补录凭证.png')],
            'reasonCode' => 'misentry',
            'reason' => '核对后补录真实到院与凭证',
        ]);
        $restored = $order->fresh();
        $this->assertSame('completed', $restored->status);
        $this->assertSame('2026-12-05', $restored->occurred_on?->toDateString());
        $this->assertSame($firstCompletedAt, $restored->completed_at?->format('Y-m-d H:i:s'));
        $this->assertNotNull($restored->appointment_id);
        $this->assertSame(1, Appointment::query()->where('customer_id', $customer->id)->count());
        $this->assertSame($arrivedAtBefore, $customer->fresh()->arrived_at?->toDateTimeString());
        $this->assertSame(1, DB::table('order_evidence_files')->where('order_id', $order->id)->count());
        $this->assertDatabaseHas('order_commissions', [
            'order_id' => $order->id,
            'agent_id' => $fixture['agent']->id,
            'rate_bps' => 575,
            'amount_krw' => 201250,
        ]);
        $this->assertSame(0, Reminder::query()->where('order_id', $order->id)->where('status', 'pending')->count(), '代理订单不产生术后提醒');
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
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'appointment_backfilled',
        ]);
    }

    public function test_no_arrival_legacy_completion_ignores_customer_arrived_at_and_backfills_real_arrival(): void
    {
        $this->saveDirectRate();
        [$customer, $initialAppointment] = $this->directArrivedCustomer('无预约历史客户', '2026-12-05', null, '2026-12-03');
        $order = $this->pendingDirectOrder($customer, null, ['occurred_on' => null]);
        DB::table('appointments')->where('customer_id', $customer->id)->delete();
        $arrivedAtBefore = $customer->fresh()->arrived_at?->toDateTimeString();
        $this->assertSame('2026-12-03 10:00:00', $arrivedAtBefore);
        $this->assertSame(0, DB::table('appointments')->where('customer_id', $customer->id)->count());

        // The customer profile's arrived_at alone must never become a candidate or completion date.
        $panel = $this->panel($order->id, 'completed', '2026-12-05');
        $this->assertPanelInvariants($panel);
        $selected = $panel['selected_target'];
        $this->assertTrue($selected['allowed']);
        $this->assertTrue($selected['requires_appointment']);
        $this->assertTrue($selected['requires_evidence']);
        $this->assertTrue($selected['requires_occurred_on']);
        $this->assertContains('appointment_missing', $selected['supplementable_blockers']);
        $this->assertSame([], $selected['hard_blockers']);
        $this->assertSame([], $panel['appointment_candidates']);
        $this->assertNull($panel['current_appointment']);
        $this->assertNull($selected['summary']['occurred_on_expected'] ?? null);
        $this->assertSame([], $this->workspace()->statusAppointmentCandidates($order->id, '2026-12-05'));
        $this->assertSame([], $this->workspace()->statusAppointmentCandidates($order->id, '2026-12-03'));

        // No arrival supplied: rejected before creating anything.
        $before = $this->stateOf($order->id);
        try {
            $this->change($order, 'completed', [
                'occurredOn' => '2026-12-05',
                'evidence' => [$this->evidence()],
                'reasonCode' => 'misentry',
                'reason' => '未补录到院直接完成',
            ]);
            $this->fail('无预约历史单未补录到院不得完成。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.appointment_missing'), $exception->getMessage());
        }
        $this->assertSame($before, $this->stateOf($order->id));
        $this->assertSame(0, DB::table('appointments')->where('customer_id', $customer->id)->count());

        // Backfilling a real arrival requires an explanation.
        try {
            $this->change($order, 'completed', [
                'occurredOn' => '2026-12-05',
                'appointmentArrivedAt' => CarbonImmutable::parse('2026-12-05 10:00:00', 'Asia/Shanghai'),
                'evidence' => [$this->evidence()],
                'reasonCode' => 'misentry',
                'reason' => '',
            ]);
            $this->fail('补录真实到院必须填写说明。');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.reason_description_required'), $exception->getMessage());
        }
        $this->assertSame($before, $this->stateOf($order->id));

        $returnedId = $this->change($order, 'completed', [
            'occurredOn' => '2026-12-05',
            'appointmentArrivedAt' => CarbonImmutable::parse('2026-12-05 10:00:00', 'Asia/Shanghai'),
            'evidence' => [$this->evidence()],
            'reasonCode' => 'misentry',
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
        $this->assertSame('10:00', $created->arrived_at?->setTimezone('Asia/Shanghai')->format('H:i'));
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
        $this->assertSame($arrivedAtBefore, $customer->fresh()->arrived_at?->toDateTimeString(), '客户档案最近到院不得被覆盖或占用');
        $this->assertSame('treatment_completed', $customer->fresh()->currentStatus?->key);
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count());
    }

    public function test_unique_arrival_candidate_filters_by_date_and_derives_business_date(): void
    {
        $this->saveDirectRate();
        // Customer profile was updated on 12-05, but the only real arrival record
        // is 12-04; the panel must recommend the arrival record, never the profile.
        [$customer, $appointment] = $this->directArrivedCustomer('唯一到院匹配客户', '2026-12-04', null, '2026-12-05');
        $order = $this->pendingDirectOrder($customer, null, ['occurred_on' => null]);

        $panel = $this->panel($order->id, 'completed', '2026-12-04');
        $this->assertPanelInvariants($panel);
        $selected = $panel['selected_target'];
        $this->assertTrue($selected['allowed']);
        $this->assertTrue($selected['requires_appointment']);
        $this->assertSame([], $selected['hard_blockers']);
        $this->assertCount(1, $panel['appointment_candidates']);
        $candidate = $panel['appointment_candidates'][0];
        $this->assertSame($appointment->id, $candidate['id']);
        $this->assertSame('2026-12-04', $candidate['occurred_on']);
        $this->assertFalse($candidate['is_current']);
        // Filtering by the customer's profile date yields no candidates.
        $this->assertSame([], $this->panel($order->id, 'completed', '2026-12-05')['appointment_candidates']);
        $this->assertSame([], $this->workspace()->statusAppointmentCandidates($order->id, '2026-12-05'));

        // Selecting the unique candidate and leaving occurredOn empty derives the
        // business date from the real arrival; the profile date is not used.
        $this->change($order, 'completed', [
            'occurredOn' => null,
            'appointmentId' => $appointment->id,
            'evidence' => [$this->evidence()],
            'reasonCode' => null,
            'reason' => '',
        ]);
        $completed = $order->fresh();
        $this->assertSame('completed', $completed->status);
        $this->assertSame('2026-12-04', $completed->occurred_on?->toDateString());
        $this->assertSame($appointment->id, $completed->appointment_id);
        $this->assertSame('2026-12-05', $customer->fresh()->arrived_at?->toDateString());
        $this->assertSame(1, Appointment::query()->where('customer_id', $customer->id)->count());
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'appointment_associated',
        ]);
    }

    public function test_multiple_same_day_arrivals_are_listed_never_auto_selected_and_selection_completes(): void
    {
        $this->saveDirectRate();
        [$customer, $firstAppointment] = $this->directArrivedCustomer('多到院候选客户', '2026-12-05');
        [, $secondAppointment] = $this->addArrivedAppointment($customer, '2026-12-05', $this->admin, '09:00:00');
        $order = $this->pendingDirectOrder($customer, null, ['occurred_on' => null]);
        $this->assertSame(2, DB::table('appointments')->where('customer_id', $customer->id)->count());

        $panel = $this->panel($order->id, 'completed', '2026-12-05');
        $this->assertPanelInvariants($panel);
        $selected = $panel['selected_target'];
        $this->assertTrue($selected['allowed']);
        $this->assertTrue($selected['requires_appointment']);
        $this->assertSame([], $selected['hard_blockers']);
        $this->assertNull($panel['current_appointment']);
        $this->assertNull($selected['summary']['appointment'] ?? null);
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
                'reasonCode' => 'misentry',
                'reason' => '未选择到院候选直接完成',
            ]);
            $this->fail('同一天多个到院候选必须显式选择。');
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
            'reasonCode' => 'misentry',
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
        [$customer] = $this->directArrivedCustomer('未来到院客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, null, ['occurred_on' => null]);
        DB::table('appointments')->where('customer_id', $customer->id)->delete();
        $before = $this->stateOf($order->id);

        try {
            $this->change($order, 'completed', [
                'occurredOn' => '2026-12-11',
                'appointmentArrivedAt' => CarbonImmutable::parse('2026-12-11 10:00:00', 'Asia/Shanghai'),
                'evidence' => [$this->evidence()],
                'reasonCode' => 'misentry',
                'reason' => '未来到院时间不应被接受',
            ]);
            $this->fail('未来到院时间必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.legacy_arrival_invalid'), $exception->getMessage());
        }
        $this->assertSame($before, $this->stateOf($order->id));

        try {
            $this->change($order, 'completed', [
                'occurredOn' => '2026-12-06',
                'appointmentArrivedAt' => CarbonImmutable::parse('2026-12-05 10:00:00', 'Asia/Shanghai'),
                'evidence' => [$this->evidence()],
                'reasonCode' => 'misentry',
                'reason' => '到院日期与消费日期不一致',
            ]);
            $this->fail('到院日期与消费日期不一致必须被拒绝。');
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
                'reasonCode' => 'misentry',
                'reason' => '未来消费日期应被拒绝',
            ]);
            $this->fail('未来消费日期必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.business_date_in_future'), $exception->getMessage());
        }
        $this->assertSame($futureBefore, $this->stateOf($futureOrder->id));
    }

    public function test_restore_completion_requires_real_arrival_but_backfills_when_evidence_exists(): void
    {
        // Completed order with evidence but no real arrival: after void the changed
        // facts are empty and evidence exists, so the unified entry selects the
        // snapshot restore_completion path, which still demands a real arrival.
        $fixture = $this->noArrivalHistoricalOrder('有凭证缺到院恢复单');
        $order = $fixture['order'];
        $customer = $fixture['customer'];
        $this->seedExistingEvidence($order);
        $firstCompletedAt = $order->fresh()->completed_at?->format('Y-m-d H:i:s');
        $arrivedAtBefore = $customer->fresh()->arrived_at?->toDateTimeString();

        $this->change($order, 'cancelled', ['reasonCode' => 'no_arrival', 'reason' => '']);

        $panel = $this->panel($order->id, 'completed', '2026-12-05');
        $this->assertPanelInvariants($panel);
        $selected = $panel['selected_target'];
        $this->assertSame('restore_completion', $selected['action'], '有凭证且无差异时走快照恢复路径');
        $this->assertSame('snapshot', $selected['history_kind']);
        $this->assertTrue($selected['allowed']);
        $this->assertFalse($selected['is_reconfirm']);
        $this->assertTrue($selected['requires_appointment'], '快照恢复缺少到院记录仍阻断');
        $this->assertFalse($selected['requires_evidence'], '已有凭证无需补传');
        $this->assertContains('appointment_missing', $selected['supplementable_blockers']);
        $this->assertSame([], $selected['hard_blockers']);
        $this->assertTrue($selected['reason_required']);
        $this->assertFalse($selected['financial_correction']);
        $this->assertSame([], $panel['appointment_candidates']);
        $this->assertNull($panel['current_appointment']);

        // Without an arrival the restore is rejected before any write.
        $before = $this->stateOf($order->id);
        try {
            $this->change($order, 'completed', ['reasonCode' => 'misentry', 'reason' => '']);
            $this->fail('快照恢复缺少真实到院必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.appointment_missing'), $exception->getMessage());
        }
        $this->assertSame($before, $this->stateOf($order->id));
        $this->assertSame(0, Appointment::query()->count());

        // Backfill without explanation is rejected.
        try {
            $this->change($order, 'completed', [
                'appointmentArrivedAt' => CarbonImmutable::parse('2026-12-05 10:00:00', 'Asia/Shanghai'),
                'reasonCode' => 'misentry',
                'reason' => '',
            ]);
            $this->fail('快照恢复补录真实到院必须填写说明。');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.reason_description_required'), $exception->getMessage());
        }
        $this->assertSame($before, $this->stateOf($order->id));

        // Real arrival backfill + explanation restores the original snapshot.
        $this->change($order, 'completed', [
            'appointmentArrivedAt' => CarbonImmutable::parse('2026-12-05 10:00:00', 'Asia/Shanghai'),
            'reasonCode' => 'misentry',
            'reason' => '核对后补录真实到院时间',
        ]);
        $restored = $order->fresh();
        $this->assertSame('completed', $restored->status);
        $this->assertSame('2026-12-05', $restored->occurred_on?->toDateString());
        $this->assertSame($firstCompletedAt, $restored->completed_at?->format('Y-m-d H:i:s'));
        $this->assertNotNull($restored->appointment_id);
        $this->assertSame(1, Appointment::query()->where('customer_id', $customer->id)->count());
        $this->assertSame($arrivedAtBefore, $customer->fresh()->arrived_at?->toDateTimeString());
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $order->id,
            'action' => 'restore_completion',
            'reason_code' => 'misentry',
            'reason' => '核对后补录真实到院时间',
        ]);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'restored_completion',
        ]);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'appointment_backfilled',
        ]);
        $this->assertDatabaseHas('order_commissions', [
            'order_id' => $order->id,
            'agent_id' => $fixture['agent']->id,
            'rate_bps' => 575,
            'amount_krw' => 201250,
        ]);
    }

    public function test_restore_completion_without_evidence_is_blocked_and_reconfirm_requires_evidence(): void
    {
        $this->saveDirectRate();
        [$customer, $appointment] = $this->directArrivedCustomer('恢复缺凭证客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);
        $this->change($order, 'completed', [
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reasonCode' => null,
            'reason' => '',
        ]);
        $firstCompletedAt = $order->fresh()->completed_at?->format('Y-m-d H:i:s');
        $this->change($order, 'cancelled', ['reasonCode' => 'misentry', 'reason' => '']);

        // Historical evidence is gone: the standalone restore preview is hard-blocked.
        DB::table('order_evidence_files')->where('order_id', $order->id)->delete();
        $preview = $this->workspace()->previewAction($order->id, 'restore_completion');
        $this->assertFalse($preview['allowed']);
        $this->assertContains('evidence_required', array_column($preview['blockers'], 'code'));

        // The unified panel falls back to reconfirm (complete_existing), where
        // evidence is a supplementable input; the appointment is still linked.
        $panel = $this->panel($order->id, 'completed', '2026-12-05');
        $this->assertPanelInvariants($panel);
        $selected = $panel['selected_target'];
        $this->assertSame('complete_existing', $selected['action']);
        $this->assertTrue($selected['allowed']);
        $this->assertTrue($selected['is_reconfirm']);
        $this->assertTrue($selected['requires_evidence']);
        $this->assertFalse($selected['requires_appointment']);
        $this->assertFalse($selected['requires_occurred_on']);
        $this->assertContains('evidence_required', $selected['supplementable_blockers']);
        $this->assertSame([], $selected['hard_blockers']);

        $before = $this->stateOf($order->id);
        try {
            $this->change($order, 'completed', ['reasonCode' => 'misentry', 'reason' => '缺少凭证仍尝试恢复']);
            $this->fail('缺少凭证的重确认必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.order_evidence_required'), $exception->getMessage());
        }
        $this->assertSame($before, $this->stateOf($order->id));

        // Supplying evidence in the reconfirm request restores the completion.
        $this->change($order, 'completed', [
            'evidence' => [$this->evidence('补传凭证.png')],
            'reasonCode' => 'misentry',
            'reason' => '补传凭证后重新确认',
        ]);
        $restored = $order->fresh();
        $this->assertSame('completed', $restored->status);
        $this->assertSame('2026-12-05', $restored->occurred_on?->toDateString());
        $this->assertSame($firstCompletedAt, $restored->completed_at?->format('Y-m-d H:i:s'));
        $this->assertSame($appointment->id, $restored->appointment_id);
        $this->assertSame(1, DB::table('order_evidence_files')->where('order_id', $order->id)->count());
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $order->id,
            'action' => 'reconfirmed',
            'reason_code' => 'misentry',
            'reason' => '补传凭证后重新确认',
        ]);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'reconfirmed',
        ]);
    }

    public function test_cancelled_completion_failure_is_atomic_and_retry_succeeds(): void
    {
        $this->saveDirectRate();
        [$customer, $appointment] = $this->directArrivedCustomer('一步失败原子性客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);
        $this->change($order, 'completed', [
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reasonCode' => null,
            'reason' => '',
        ]);
        $firstCompletedAt = $order->fresh()->completed_at?->format('Y-m-d H:i:s');
        // completed -> cancelled is a void: use a void-compatible reason code.
        $this->change($order, 'cancelled', ['reasonCode' => 'misentry', 'reason' => '作废后尝试一步恢复']);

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
                'reasonCode' => 'misentry',
                'reason' => '错误预约应回滚',
            ]);
            $this->fail('错误预约必须使取消后完成失败。');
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
                'reasonCode' => 'misentry',
                'reason' => '错误消费日期应回滚',
            ]);
            $this->fail('未来消费日期必须使取消后完成失败。');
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
            'reasonCode' => 'misentry',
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
    // 5. Idempotency and optimistic locking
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
            'reasonCode' => null,
            'reason' => '',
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

        // Replay the exact same first-completion request: same id, no duplicate writes.
        $replayId = $this->change($order, 'completed', $firstPayload);
        $this->assertSame($order->id, $replayId);
        $this->assertSame($afterFirst, $this->stateOf($order->id));

        // Rollback with a request id and replay it.
        $rollbackRequest = (string) Str::uuid();
        $rollbackVersion = $this->version($order->id);
        $rollbackPayload = [
            'expectedVersion' => $rollbackVersion,
            'requestId' => $rollbackRequest,
            'reasonCode' => 'misentry',
            'reason' => '回退幂等请求',
        ];
        $this->change($order, 'pending', $rollbackPayload);
        $afterRollback = $this->stateOf($order->id);
        $this->assertSame('pending', $afterRollback['status']);
        $this->assertSame(0, $afterRollback['active_direct_commissions']);
        $this->assertSame(1, $afterRollback['voided_direct_commissions']);

        $this->change($order, 'pending', $rollbackPayload);
        $this->assertSame($afterRollback, $this->stateOf($order->id));

        // Restore (reconfirm) with a request id and replay it.
        $restoreRequest = (string) Str::uuid();
        $restoreVersion = $this->version($order->id);
        $restorePayload = [
            'expectedVersion' => $restoreVersion,
            'requestId' => $restoreRequest,
            'occurredOn' => '2026-12-05',
            'reasonCode' => 'misentry',
            'reason' => '恢复幂等请求',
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

    public function test_same_request_with_different_payload_throws_idempotency_conflict(): void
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
            'reasonCode' => 'misentry',
            'reason' => '幂等冲突基准请求',
        ];
        $this->change($order, 'completed', $payload);
        $afterCompletion = $this->stateOf($order->id);

        // Same request id with a different occurredOn.
        try {
            $this->change($order, 'completed', [
                ...$payload,
                'occurredOn' => '2026-12-06',
            ]);
            $this->fail('同一请求标识携带不同消费日期必须报幂等冲突。');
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
            $this->fail('同一请求标识携带不同预约载荷必须报幂等冲突。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.idempotency_conflict'), $exception->getMessage());
        }
        $this->assertSame($afterCompletion, $this->stateOf($order->id));

        // Same request id with a different reason code/explanation is a conflict too.
        try {
            $this->change($order, 'completed', [
                ...$payload,
                'reasonCode' => 'wrong_link',
                'reason' => '换成另一个原因',
            ]);
            $this->fail('同一请求标识携带不同原因必须报幂等冲突。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.idempotency_conflict'), $exception->getMessage());
        }
        $this->assertSame($afterCompletion, $this->stateOf($order->id));

        // Reusing the same request id for another action is also a conflict.
        try {
            $this->change($order, 'cancelled', [
                'expectedVersion' => $version,
                'requestId' => $requestId,
                'reasonCode' => 'misentry',
                'reason' => '幂等冲突基准请求',
            ]);
            $this->fail('同一请求标识复用于其他动作必须报幂等冲突。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.idempotency_conflict'), $exception->getMessage());
        }
        $this->assertSame($afterCompletion, $this->stateOf($order->id));
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count());
    }

    public function test_idempotent_replays_cover_first_completion_code_financial_reconfirm_and_delete(): void
    {
        $this->saveDirectRate();

        // (a) First completion that supplied an old reason code replays by that code.
        [$customer, $appointment] = $this->directArrivedCustomer('旧原因码首次完成幂等客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);
        $firstRequest = (string) Str::uuid();
        $payload = [
            'expectedVersion' => $this->version($order->id),
            'requestId' => $firstRequest,
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reasonCode' => 'misentry',
            'reason' => '首次完成带旧原因码',
        ];
        $this->change($order, 'completed', $payload);
        $afterFirst = $this->stateOf($order->id);
        $this->assertSame('completed', $afterFirst['status']);
        $this->change($order, 'completed', $payload);
        $this->assertSame($afterFirst, $this->stateOf($order->id));
        $this->assertSame(1, DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->where('action', 'complete_existing')->count());

        // (b) Reconfirm with a financial-field correction replays with the same description.
        $this->change($order, 'pending', ['reasonCode' => 'misentry', 'reason' => '回退以更正消费日期']);
        DB::table('orders')->where('id', $order->id)->update(['occurred_on' => '2026-12-06']);
        $reconfirmRequest = (string) Str::uuid();
        $reconfirmPayload = [
            'expectedVersion' => $this->version($order->id),
            'requestId' => $reconfirmRequest,
            'reasonCode' => 'misentry',
            'reason' => '核对后更正消费日期',
        ];
        $this->change($order, 'completed', $reconfirmPayload);
        $afterReconfirm = $this->stateOf($order->id);
        $this->assertSame('completed', $afterReconfirm['status']);
        $this->assertSame(1, DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $order->id)->where('event', 'reconfirmed')->count());
        $this->change($order, 'completed', $reconfirmPayload);
        $this->assertSame($afterReconfirm, $this->stateOf($order->id));
        $this->assertSame(1, DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $order->id)->where('event', 'reconfirmed')->count());
        $this->assertSame(1, DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->where('action', 'reconfirmed')->count());
        $this->assertSame(1, DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->whereNotNull('restored_from_snapshot_id')->count());
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count());
        $this->assertSame(2, Reminder::query()->where('order_id', $order->id)->where('status', 'pending')->count());

        // A reconfirm replay that changes the correction description is a conflict.
        try {
            $this->change($order, 'completed', [
                ...$reconfirmPayload,
                'reason' => '不同的更正说明',
            ]);
            $this->fail('重确认重放携带不同说明必须报幂等冲突。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.idempotency_conflict'), $exception->getMessage());
        }
        $this->assertSame($afterReconfirm, $this->stateOf($order->id));

        // (c) Deleting a completed no-arrival order with no_arrival replays cleanly.
        $fixture = $this->noArrivalHistoricalOrder('无到院历史删除幂等单');
        $deleteOrder = $fixture['order'];
        $deleteRequest = (string) Str::uuid();
        $deletePayload = [
            'expectedVersion' => $this->version($deleteOrder->id),
            'requestId' => $deleteRequest,
            'reasonCode' => 'no_arrival',
            'reason' => '',
        ];
        $this->deleteWithEffects($deleteOrder, $deletePayload);
        $afterDelete = $this->stateOf($deleteOrder->id);
        $this->assertTrue(Order::withTrashed()->findOrFail($deleteOrder->id)->trashed());
        $this->assertSame(1, $afterDelete['snapshots']);
        $this->assertSame(1, DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $deleteOrder->id)->where('event', 'deleted')->count());

        $this->deleteWithEffects($deleteOrder, $deletePayload);
        $this->assertSame($afterDelete, $this->stateOf($deleteOrder->id));
        $this->assertSame(1, $afterDelete['snapshots']);
        $this->assertSame(1, DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $deleteOrder->id)->where('event', 'deleted')->count());

        // Same delete request id with a different reason is an idempotency conflict.
        try {
            $this->deleteWithEffects($deleteOrder, [
                ...$deletePayload,
                'reasonCode' => 'misentry',
                'reason' => '换了原因',
            ]);
            $this->fail('删除重放携带不同原因必须报幂等冲突。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.idempotency_conflict'), $exception->getMessage());
        }
        $this->assertSame($afterDelete, $this->stateOf($deleteOrder->id));

        // A brand new request id on an already deleted order is not a replay: the
        // gateway rejects it as an invalid state without touching the order.
        try {
            $this->deleteWithEffects($deleteOrder, [
                'expectedVersion' => $this->version($deleteOrder->id),
                'requestId' => (string) Str::uuid(),
                'reasonCode' => 'no_arrival',
                'reason' => '',
            ]);
            $this->fail('已删除订单使用新请求标识再次删除必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.invalid_state'), $exception->getMessage());
        }
        $this->assertSame($afterDelete, $this->stateOf($deleteOrder->id));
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
                'reasonCode' => 'misentry',
                'reason' => '旧版本回退尝试',
            ]);
            $this->fail('旧版本必须拒绝回退。');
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
                'reasonCode' => 'customer_cancel',
                'reason' => '旧版本取消尝试',
            ]);
            $this->fail('旧版本必须拒绝取消。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.stale_version'), $exception->getMessage());
        }
        $this->assertSame($beforeCancel, $this->stateOf($pending->id));

        // Delete uses the same optimistic lock.
        try {
            $this->deleteWithEffects($pending, [
                'expectedVersion' => $staleVersion,
                'reasonCode' => 'misentry',
                'reason' => '旧版本删除尝试',
            ]);
            $this->fail('旧版本必须拒绝删除。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.stale_version'), $exception->getMessage());
        }
        $this->assertSame($beforeCancel, $this->stateOf($pending->id));
        $this->assertDatabaseMissing('order_lifecycle_snapshots', [
            'order_id' => $pending->id,
            'action' => 'delete_with_effects',
        ]);
        $this->assertNull(Order::withTrashed()->findOrFail($pending->id)->deleted_at);

        $completedBeforeDelete = $this->stateOf($completed->id);
        try {
            $this->deleteWithEffects($completed, [
                'expectedVersion' => $staleVersion,
                'reasonCode' => 'no_arrival',
                'reason' => '旧版本删除已完成单尝试',
            ]);
            $this->fail('旧版本必须拒绝删除已完成订单。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.stale_version'), $exception->getMessage());
        }
        $this->assertSame($completedBeforeDelete, $this->stateOf($completed->id));
    }

    // ------------------------------------------------------------------
    // 6. Staged feature switches
    // ------------------------------------------------------------------

    public function test_recovery_flag_disables_completion_rollback_and_completed_delete_but_cancel_reopen_work(): void
    {
        $this->saveDirectRate();
        $completed = $this->completedDirectOrder('开关回退客户');
        [$customer, $appointment] = $this->directArrivedCustomer('开关取消客户', '2026-12-05');
        $pending = $this->pendingDirectOrder($customer, $appointment);
        [$deleteCustomer, $deleteAppointment] = $this->directArrivedCustomer('开关删除待完成客户', '2026-12-05');
        $deletablePending = $this->pendingDirectOrder($deleteCustomer, $deleteAppointment);
        config([
            'order_lifecycle.recovery_enabled' => false,
            'order_lifecycle.combined_actions_enabled' => true,
        ]);

        // pending -> completed is rejected with feature_disabled.
        $pendingPanel = $this->panel($pending->id, 'completed', '2026-12-05');
        $this->assertPanelInvariants($pendingPanel);
        $this->assertFalse($pendingPanel['selected_target']['visible']);
        $this->assertFalse($pendingPanel['selected_target']['allowed']);
        $this->assertContains('feature_disabled', array_column($pendingPanel['selected_target']['blockers'], 'code'));
        $this->assertSame('order_lifecycle.errors.lifecycle_recovery_disabled', $pendingPanel['selected_target']['blockers'][0]['message_key'] ?? null);
        $this->assertNotContains('completed', $pendingPanel['visible_targets']);
        $beforePending = $this->stateOf($pending->id);
        try {
            $this->change($pending, 'completed', [
                'occurredOn' => '2026-12-05',
                'evidence' => [$this->evidence()],
                'reasonCode' => 'misentry',
                'reason' => '恢复开关关闭时完成应被拒绝',
            ]);
            $this->fail('recovery_enabled=false 时完成必须被禁用。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.lifecycle_recovery_disabled'), $exception->getMessage());
        }
        $this->assertSame($beforePending, $this->stateOf($pending->id));

        // completed -> pending / completed -> cancelled / completed delete are rejected.
        $beforeCompleted = $this->stateOf($completed->id);
        foreach ([
            ['pending', '恢复开关关闭时回退应被拒绝'],
            ['cancelled', '恢复开关关闭时作废应被拒绝'],
        ] as [$target, $reason]) {
            $panel = $this->panel($completed->id, $target);
            $this->assertPanelInvariants($panel);
            $this->assertFalse($panel['selected_target']['visible']);
            $this->assertContains('feature_disabled', array_column($panel['selected_target']['blockers'], 'code'));
            $this->assertSame('order_lifecycle.errors.lifecycle_recovery_disabled', $panel['selected_target']['blockers'][0]['message_key'] ?? null);
            try {
                $this->change($completed, $target, ['reasonCode' => 'misentry', 'reason' => $reason]);
                $this->fail('recovery_enabled=false 时必须禁用 completed -> '.$target);
            } catch (DomainException $exception) {
                $this->assertSame(__('order_lifecycle.errors.lifecycle_recovery_disabled'), $exception->getMessage());
            }
            $this->assertSame($beforeCompleted, $this->stateOf($completed->id));
        }
        $this->assertFalse($this->deletePanel($completed->id)['visible']);
        try {
            $this->deleteWithEffects($completed, ['reasonCode' => 'no_arrival', 'reason' => '']);
            $this->fail('recovery_enabled=false 时必须禁用已完成订单删除。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.lifecycle_recovery_disabled'), $exception->getMessage());
        }
        $this->assertSame($beforeCompleted, $this->stateOf($completed->id));

        // cancel/reopen do not depend on the recovery switch.
        $this->change($pending, 'cancelled', ['reasonCode' => 'customer_cancel', 'reason' => '恢复开关关闭仍可取消']);
        $this->assertSame('cancelled', $pending->fresh()->status);
        $this->change($pending, 'pending', ['reasonCode' => 'customer_request', 'reason' => '恢复开关关闭仍可重开']);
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

        // Deleting a pending order only depends on the combined-actions switch.
        $deletePanel = $this->deletePanel($deletablePending->id);
        $this->assertTrue($deletePanel['visible']);
        $this->assertTrue($deletePanel['allowed']);
        $this->deleteWithEffects($deletablePending, ['reasonCode' => 'misentry', 'reason' => '']);
        $this->assertSoftDeleted('orders', ['id' => $deletablePending->id]);
    }

    public function test_combined_actions_flag_disables_void_and_delete_but_rollback_cancel_reopen_work(): void
    {
        $this->saveDirectRate();
        $completed = $this->completedDirectOrder('组合开关作废客户');
        [$customer, $appointment] = $this->directArrivedCustomer('组合开关取消客户', '2026-12-05');
        $pending = $this->pendingDirectOrder($customer, $appointment);
        [$deleteCustomer, $deleteAppointment] = $this->directArrivedCustomer('组合开关删除客户', '2026-12-05');
        $deletablePending = $this->pendingDirectOrder($deleteCustomer, $deleteAppointment);
        config([
            'order_lifecycle.recovery_enabled' => true,
            'order_lifecycle.combined_actions_enabled' => false,
        ]);

        $voidPanel = $this->panel($completed->id, 'cancelled');
        $this->assertPanelInvariants($voidPanel);
        $this->assertFalse($voidPanel['selected_target']['visible']);
        $this->assertFalse($voidPanel['selected_target']['allowed']);
        $this->assertContains('feature_disabled', array_column($voidPanel['selected_target']['blockers'], 'code'));
        $this->assertSame('order_lifecycle.errors.lifecycle_combined_actions_disabled', $voidPanel['selected_target']['blockers'][0]['message_key'] ?? null);
        $this->assertSame(['pending'], $voidPanel['visible_targets']);
        $beforeCompleted = $this->stateOf($completed->id);
        try {
            $this->change($completed, 'cancelled', ['reasonCode' => 'misentry', 'reason' => '组合开关关闭时作废应被拒绝']);
            $this->fail('combined_actions_enabled=false 时作废必须被禁用。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.lifecycle_combined_actions_disabled'), $exception->getMessage());
        }
        $this->assertSame($beforeCompleted, $this->stateOf($completed->id));

        // Delete (completed and pending) is governed by the combined-actions switch.
        $this->assertFalse($this->deletePanel($completed->id)['visible']);
        $this->assertFalse($this->deletePanel($deletablePending->id)['visible']);
        try {
            $this->deleteWithEffects($completed, ['reasonCode' => 'no_arrival', 'reason' => '']);
            $this->fail('combined_actions_enabled=false 时必须禁用已完成订单删除。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.lifecycle_combined_actions_disabled'), $exception->getMessage());
        }
        $this->assertSame($beforeCompleted, $this->stateOf($completed->id));
        $beforeDelete = $this->stateOf($deletablePending->id);
        try {
            $this->deleteWithEffects($deletablePending, ['reasonCode' => 'misentry', 'reason' => '']);
            $this->fail('combined_actions_enabled=false 时必须禁用待完成订单删除。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.lifecycle_combined_actions_disabled'), $exception->getMessage());
        }
        $this->assertSame($beforeDelete, $this->stateOf($deletablePending->id));

        // Rollback is governed by the recovery switch only and remains available.
        $rollbackPanel = $this->panel($completed->id, 'pending');
        $this->assertPanelInvariants($rollbackPanel);
        $this->assertTrue($rollbackPanel['selected_target']['visible']);
        $this->assertTrue($rollbackPanel['selected_target']['allowed']);
        $this->assertSame('rollback_completed', $rollbackPanel['selected_target']['action']);
        $this->change($completed, 'pending', ['reasonCode' => 'misentry', 'reason' => '组合开关关闭仍可回退']);
        $this->assertSame('pending', $completed->fresh()->status);

        // cancel/reopen remain available.
        $this->change($pending, 'cancelled', ['reasonCode' => 'customer_cancel', 'reason' => '组合开关关闭仍可取消']);
        $this->assertSame('cancelled', $pending->fresh()->status);
        $this->change($pending, 'pending', ['reasonCode' => 'customer_request', 'reason' => '组合开关关闭仍可重开']);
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
    // 7. Delete shares the unified financial / completion-fact protection
    // ------------------------------------------------------------------

    public function test_delete_with_effects_protects_completed_order_financial_and_completion_facts(): void
    {
        $this->saveDirectRate();
        $cases = [];

        // Missing active direct commission snapshot.
        $missingCommission = $this->completedDirectOrder('删除缺提成客户');
        DB::table('direct_order_commissions')->where('order_id', $missingCommission->id)->delete();
        $cases[] = [
            'order' => $missingCommission,
            'expected_code' => 'commission_snapshot_invalid',
            'expected_message' => __('settlements.errors.commission_snapshot_invalid'),
        ];

        // Inconsistent active direct commission amount.
        $inconsistentCommission = $this->completedDirectOrder('删除提成不一致客户');
        DB::table('direct_order_commissions')->where('order_id', $inconsistentCommission->id)->update(['commission_amount_krw' => 2900]);
        $cases[] = [
            'order' => $inconsistentCommission,
            'expected_code' => 'commission_snapshot_invalid',
            'expected_message' => __('settlements.errors.commission_snapshot_invalid'),
        ];

        // Missing first registration time.
        $missingCompletedAt = $this->completedDirectOrder('删除缺登记时间客户');
        DB::table('orders')->where('id', $missingCompletedAt->id)->update(['completed_at' => null]);
        $cases[] = [
            'order' => $missingCompletedAt,
            'expected_code' => 'first_registration_time_missing',
            'expected_message' => __('order_lifecycle.errors.first_registration_time_missing'),
        ];

        // Items total disagrees with the order amount.
        $itemsMismatch = $this->completedDirectOrder('删除明细不一致客户');
        DB::table('order_items')->where('order_id', $itemsMismatch->id)->update(['amount_krw' => 90000]);
        $cases[] = [
            'order' => $itemsMismatch,
            'expected_code' => 'order_items_amount_mismatch',
            'expected_message' => __('orders.errors.order_items_amount_mismatch'),
        ];

        // Agent commission snapshot inconsistent with the order amount/rate.
        $agent = $this->agent();
        [$agentOrder] = $this->registerAgentCompleted($agent, '删除代理提成异常客户', '2026-12-05', 100000);
        DB::table('order_commissions')->where('order_id', $agentOrder->id)->update(['amount_krw' => 9000]);
        $cases[] = [
            'order' => $agentOrder,
            'expected_code' => 'commission_snapshot_invalid',
            'expected_message' => __('settlements.errors.commission_snapshot_invalid'),
        ];

        foreach ($cases as $index => $case) {
            $order = $case['order'];
            $before = $this->stateOf($order->id);
            $deletePanel = $this->deletePanel($order->id);
            $this->assertTrue($deletePanel['visible'], "case {$index}: 硬性异常删除面板仍应可见");
            $this->assertFalse($deletePanel['allowed'], "case {$index}: 硬性异常不得允许删除");
            $this->assertContains($case['expected_code'], array_column($deletePanel['hard_blockers'], 'code'), "case {$index}");
            $this->assertSame([], $deletePanel['supplementable_blockers'], "case {$index}");
            $this->assertFalse($deletePanel['locked'], "case {$index}: 属目标硬阻断而非全局财务锁定");

            try {
                $this->deleteWithEffects($order, ['reasonCode' => 'misentry', 'reason' => '删除保护测试']);
                $this->fail("case {$index}: 删除必须先通过统一财务/完成事实保护。");
            } catch (DomainException $exception) {
                $this->assertSame($case['expected_message'], $exception->getMessage(), "case {$index}");
            }
            $this->assertSame($before, $this->stateOf($order->id), "case {$index}: 被拒绝的删除不得写入");
            $this->assertNull(Order::withTrashed()->findOrFail($order->id)->deleted_at);
        }
    }

    public function test_delete_pending_and_cancelled_cannot_bypass_commission_or_item_integrity(): void
    {
        $this->saveDirectRate();

        // (a) Pending order whose items disagree with the amount cannot be deleted.
        [$customer, $appointment] = $this->directArrivedCustomer('待完成删除明细异常客户', '2026-12-05');
        $pendingMismatch = $this->pendingDirectOrder($customer, $appointment);
        DB::table('order_items')->insert([
            'order_id' => $pendingMismatch->id,
            'project_snapshot' => '错误金额明细',
            'quantity' => '1.000',
            'unit_price_krw' => 90000,
            'amount_krw' => 90000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $panel = $this->deletePanel($pendingMismatch->id);
        $this->assertTrue($panel['visible']);
        $this->assertFalse($panel['allowed']);
        $this->assertContains('order_items_amount_mismatch', array_column($panel['hard_blockers'], 'code'));
        $before = $this->stateOf($pendingMismatch->id);
        try {
            $this->deleteWithEffects($pendingMismatch, ['reasonCode' => 'misentry', 'reason' => '明细异常仍尝试删除']);
            $this->fail('待完成订单明细金额不一致时删除必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.order_items_amount_mismatch'), $exception->getMessage());
        }
        $this->assertSame($before, $this->stateOf($pendingMismatch->id));
        $this->assertNull(Order::withTrashed()->findOrFail($pendingMismatch->id)->deleted_at);

        // (b) Pending direct order with an anomalous active direct commission.
        [$activeCustomer, $activeAppointment] = $this->directArrivedCustomer('待完成删除提成异常客户', '2026-12-05');
        $pendingActiveCommission = $this->pendingDirectOrder($activeCustomer, $activeAppointment);
        $this->insertDirectCommission($pendingActiveCommission);
        $panel = $this->deletePanel($pendingActiveCommission->id);
        $this->assertTrue($panel['visible']);
        $this->assertFalse($panel['allowed']);
        $this->assertContains('commission_snapshot_invalid', array_column($panel['hard_blockers'], 'code'));
        $before = $this->stateOf($pendingActiveCommission->id);
        try {
            $this->deleteWithEffects($pendingActiveCommission, ['reasonCode' => 'misentry', 'reason' => '提成异常仍尝试删除']);
            $this->fail('待完成直客订单存在有效提成时删除必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.errors.commission_snapshot_invalid'), $exception->getMessage());
        }
        $this->assertSame($before, $this->stateOf($pendingActiveCommission->id));

        // (c) Pending agent order carrying an orphan order_commission row.
        $agent = $this->agent();
        [$agentCustomer, $agentAppointment] = $this->agentArrivedCustomer('待完成删除代理提成异常客户', '2026-12-05', $agent);
        $pendingAgentCommission = $this->pendingAgentOrder($agentCustomer, $agentAppointment, $agent);
        DB::table('order_commissions')->insert([
            'order_id' => $pendingAgentCommission->id,
            'agent_id' => $agent->id,
            'rate_bps' => 1000,
            'amount_krw' => 10000,
            'rule_snapshot' => json_encode(['rule_source' => 'runtime'], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $panel = $this->deletePanel($pendingAgentCommission->id);
        $this->assertTrue($panel['visible']);
        $this->assertFalse($panel['allowed']);
        $this->assertContains('commission_snapshot_invalid', array_column($panel['hard_blockers'], 'code'));
        $before = $this->stateOf($pendingAgentCommission->id);
        try {
            $this->deleteWithEffects($pendingAgentCommission, ['reasonCode' => 'misentry', 'reason' => '代理提成异常仍尝试删除']);
            $this->fail('待完成代理订单存在提成行时删除必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.errors.commission_snapshot_invalid'), $exception->getMessage());
        }
        $this->assertSame($before, $this->stateOf($pendingAgentCommission->id));

        // (d) Cancelled order with mismatched items cannot be deleted.
        [$cancelledCustomer, $cancelledAppointment] = $this->directArrivedCustomer('已取消删除明细异常客户', '2026-12-05');
        $cancelledMismatch = $this->pendingDirectOrder($cancelledCustomer, $cancelledAppointment);
        DB::table('order_items')->insert([
            'order_id' => $cancelledMismatch->id,
            'project_snapshot' => '取消前明细',
            'quantity' => '1.000',
            'unit_price_krw' => 100000,
            'amount_krw' => 100000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->change($cancelledMismatch, 'cancelled', ['reasonCode' => 'customer_cancel', 'reason' => '']);
        DB::table('order_items')->where('order_id', $cancelledMismatch->id)->update(['amount_krw' => 90000]);
        $panel = $this->deletePanel($cancelledMismatch->id);
        $this->assertTrue($panel['visible']);
        $this->assertFalse($panel['allowed']);
        $this->assertContains('order_items_amount_mismatch', array_column($panel['hard_blockers'], 'code'));
        $before = $this->stateOf($cancelledMismatch->id);
        try {
            $this->deleteWithEffects($cancelledMismatch, ['reasonCode' => 'misentry', 'reason' => '明细异常仍尝试删除']);
            $this->fail('已取消订单明细金额不一致时删除必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.order_items_amount_mismatch'), $exception->getMessage());
        }
        $this->assertSame($before, $this->stateOf($cancelledMismatch->id));

        // (e) Cancelled order with an anomalous active direct commission cannot be deleted.
        [$anomalyCustomer, $anomalyAppointment] = $this->directArrivedCustomer('已取消删除提成异常客户', '2026-12-05');
        $cancelledAnomaly = $this->pendingDirectOrder($anomalyCustomer, $anomalyAppointment);
        $this->change($cancelledAnomaly, 'cancelled', ['reasonCode' => 'customer_cancel', 'reason' => '']);
        $this->insertDirectCommission($cancelledAnomaly);
        $panel = $this->deletePanel($cancelledAnomaly->id);
        $this->assertTrue($panel['visible']);
        $this->assertFalse($panel['allowed']);
        $this->assertContains('commission_snapshot_invalid', array_column($panel['hard_blockers'], 'code'));
        $before = $this->stateOf($cancelledAnomaly->id);
        try {
            $this->deleteWithEffects($cancelledAnomaly, ['reasonCode' => 'misentry', 'reason' => '提成异常仍尝试删除']);
            $this->fail('已取消直客订单存在有效提成时删除必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.errors.commission_snapshot_invalid'), $exception->getMessage());
        }
        $this->assertSame($before, $this->stateOf($cancelledAnomaly->id));

        // (f) A cancelled order that only carries a voided direct commission is
        // safe to delete: voided rows do not count as an active anomaly.
        $voidedCustomer = $this->directArrivedCustomer('作废后删除客户', '2026-12-05');
        $voidedOrder = $this->pendingDirectOrder(...$voidedCustomer);
        $this->change($voidedOrder, 'completed', [
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reasonCode' => null,
            'reason' => '',
        ]);
        $this->change($voidedOrder, 'cancelled', ['reasonCode' => 'misentry', 'reason' => '']);
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $voidedOrder->id)->where('status', 'voided')->count());
        $voidedDeletePanel = $this->deletePanel($voidedOrder->id);
        $this->assertTrue($voidedDeletePanel['visible']);
        $this->assertTrue($voidedDeletePanel['allowed']);
        $this->deleteWithEffects($voidedOrder, ['reasonCode' => 'no_arrival', 'reason' => '']);
        $this->assertSoftDeleted('orders', ['id' => $voidedOrder->id]);
        $this->assertSame('cancelled', Order::withTrashed()->findOrFail($voidedOrder->id)->status);

        // (g) A zero-amount pending order with no items is not blocked by the
        // item-integrity rule (nothing to disagree with).
        [$zeroCustomer, $zeroAppointment] = $this->directArrivedCustomer('零金额待完成删除客户', '2026-12-05');
        $zeroOrder = $this->pendingDirectOrder($zeroCustomer, $zeroAppointment, ['amount_krw' => 0]);
        $zeroPanel = $this->deletePanel($zeroOrder->id);
        $this->assertTrue($zeroPanel['visible']);
        $this->assertTrue($zeroPanel['allowed']);
        $this->assertSame([], $zeroPanel['hard_blockers']);
        $this->deleteWithEffects($zeroOrder, ['reasonCode' => 'misentry', 'reason' => '']);
        $this->assertSoftDeleted('orders', ['id' => $zeroOrder->id]);
        $this->assertSame('cancelled', Order::withTrashed()->findOrFail($zeroOrder->id)->status);
    }

    public function test_delete_and_restore_completed_order_with_real_arrival_keeps_completion_facts(): void
    {
        $this->saveDirectRate();
        [$customer, $appointment] = $this->directArrivedCustomer('删除恢复完整事实客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);
        $this->change($order, 'completed', [
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reasonCode' => null,
            'reason' => '',
        ]);
        $firstCompletedAt = $order->fresh()->completed_at?->format('Y-m-d H:i:s');

        $deletePanel = $this->deletePanel($order->id);
        $this->assertTrue($deletePanel['visible']);
        $this->assertTrue($deletePanel['allowed']);
        $this->assertFalse($deletePanel['requires_recovery_appointment']);
        $this->assertSame('completed', $deletePanel['before_status']);
        $recoveryImpact = collect($deletePanel['impact'])->firstWhere('key', 'snapshot');
        $this->assertSame(__('orders.detail.impact_snapshot_saved'), $recoveryImpact['value'] ?? null);
        $this->assertContains('commission', array_column($deletePanel['impact'], 'key'));
        $this->assertContains('reminders', array_column($deletePanel['impact'], 'key'));

        $this->deleteWithEffects($order, ['reasonCode' => 'misentry', 'reason' => '误录订单删除']);
        $deleted = Order::withTrashed()->findOrFail($order->id);
        $this->assertTrue($deleted->trashed());
        $this->assertSame('cancelled', $deleted->status);
        $this->assertNull($deleted->occurred_on);
        $this->assertNull($deleted->completed_at);
        $this->assertSame($appointment->id, $deleted->appointment_id);
        $this->assertSame(0, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'active')->count());
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $order->id)->where('status', 'voided')->count());
        $this->assertSame(0, Reminder::query()->where('order_id', $order->id)->where('status', 'pending')->count());
        $this->assertSame(1, DB::table('order_evidence_files')->where('order_id', $order->id)->count(), '删除不销毁业务凭证');
        $deleteSnapshot = DB::table('order_lifecycle_snapshots')
            ->where('order_id', $order->id)
            ->where('action', 'delete_with_effects')
            ->sole();
        $payload = json_decode((string) $deleteSnapshot->snapshot, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($appointment->id, (int) ($payload['order']['appointment_id'] ?? 0));
        $this->assertSame($appointment->id, (int) ($payload['appointment']['id'] ?? 0));
        $this->assertSame('misentry', $deleteSnapshot->reason_code);
        $this->assertSame('误录订单删除', $deleteSnapshot->reason);

        // Recycle-bin restore-original preview is executable with real arrival and evidence.
        $restorePanel = $this->restorePanel($order->id);
        $this->assertTrue($restorePanel['available']);
        $this->assertTrue($restorePanel['visible']);
        $this->assertTrue($restorePanel['allowed']);
        $this->assertFalse($restorePanel['locked']);
        $this->assertFalse($restorePanel['requires_appointment']);
        $this->assertTrue($restorePanel['reason_required']);
        $this->assertContains('customer_request', $restorePanel['reason_codes']);
        $this->assertSame([], $restorePanel['hard_blockers']);

        $this->restoreCompletion($order, [
            'reasonCode' => 'customer_request',
            'reason' => '',
        ]);
        $restored = Order::withTrashed()->findOrFail($order->id);
        $this->assertFalse($restored->trashed());
        $this->assertSame('completed', $restored->status);
        $this->assertSame('2026-12-05', $restored->occurred_on?->toDateString());
        $this->assertSame($firstCompletedAt, $restored->completed_at?->format('Y-m-d H:i:s'));
        $this->assertSame($appointment->id, $restored->appointment_id);
        $this->assertSame('completed', $appointment->fresh()->status);
        $this->assertDatabaseHas('direct_order_commissions', [
            'order_id' => $order->id,
            'status' => 'active',
            'rate_bps' => 300,
            'commission_amount_krw' => 3000,
        ]);
        $this->assertSame(2, Reminder::query()->where('order_id', $order->id)->where('status', 'pending')->count());
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $order->id,
            'action' => 'restore_original',
            'restored_from_snapshot_id' => $deleteSnapshot->id,
            'reason_code' => 'customer_request',
            'reason' => '客户要求恢复',
        ]);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'restored_original',
        ]);
        $this->assertFalse($this->restorePanel($order->id)['available']);

        // Deleting a pending order creates no restorable completion snapshot; the
        // recycle bin only restores it as an active cancelled order.
        [$pendingCustomer, $pendingAppointment] = $this->directArrivedCustomer('删除待完成不可恢复原完成客户', '2026-12-05');
        $pendingOrder = $this->pendingDirectOrder($pendingCustomer, $pendingAppointment);
        $this->deleteWithEffects($pendingOrder, ['reasonCode' => 'misentry', 'reason' => '']);
        $deletedPending = Order::withTrashed()->findOrFail($pendingOrder->id);
        $this->assertTrue($deletedPending->trashed());
        $this->assertSame('cancelled', $deletedPending->status);
        $pendingRestorePanel = $this->restorePanel($pendingOrder->id);
        $this->assertTrue($pendingRestorePanel['available']);
        $this->assertTrue($pendingRestorePanel['visible']);
        $this->assertFalse($pendingRestorePanel['allowed']);
        $this->assertContains('snapshot_unavailable', array_column($pendingRestorePanel['hard_blockers'], 'code'));
        $this->assertFalse($pendingRestorePanel['requires_appointment']);

        $this->actingAs($this->admin);
        $restoreId = $this->workspace()->restore(
            $pendingOrder->id,
            $this->admin->id,
            null,
            $this->version($pendingOrder->id),
            (string) Str::uuid(),
        );
        $this->assertSame($pendingOrder->id, $restoreId);
        $restoredPending = Order::withTrashed()->findOrFail($pendingOrder->id);
        $this->assertFalse($restoredPending->trashed());
        $this->assertSame('cancelled', $restoredPending->status);
        $this->assertFalse($this->restorePanel($pendingOrder->id)['available']);
    }

    // ------------------------------------------------------------------
    // 8. Round-six compatibility and consistency regressions
    // ------------------------------------------------------------------

    public function test_default_flags_use_legacy_soft_delete_for_cancelled_orders_through_unified_modal(): void
    {
        [$customer, $appointment] = $this->directArrivedCustomer('默认开关删除客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);
        $this->change($order, 'cancelled', ['reasonCode' => 'customer_cancel', 'reason' => '']);
        [$pendingCustomer, $pendingAppointment] = $this->directArrivedCustomer('默认开关待完成客户', '2026-12-05');
        $pending = $this->pendingDirectOrder($pendingCustomer, $pendingAppointment);

        // Stage 0 (false/false): only cancelled orders can be deleted, via soft_delete.
        config(['order_lifecycle.recovery_enabled' => false, 'order_lifecycle.combined_actions_enabled' => false]);
        $panel = $this->deletePanel($order->id);
        $this->assertTrue($panel['visible']);
        $this->assertTrue($panel['allowed']);
        $this->assertSame('soft_delete', $panel['action']);
        $this->assertFalse($panel['reason_required']);
        $this->assertSame(OrderReasonPolicy::codesFor('soft_delete'), $panel['reason_codes']);
        $this->assertSame([], $panel['hard_blockers']);
        $this->assertNotContains('commission', array_column($panel['impact'], 'key'));
        $this->assertNotContains('reminders', array_column($panel['impact'], 'key'));
        $this->assertNotContains('snapshot', array_column($panel['impact'], 'key'));
        $this->assertFalse($this->deletePanel($pending->id)['visible']);

        // Stage 1 (true/false): cancelled order keeps the legacy delete entry too.
        config(['order_lifecycle.recovery_enabled' => true, 'order_lifecycle.combined_actions_enabled' => false]);
        $this->assertSame('soft_delete', $this->deletePanel($order->id)['action']);
        $this->assertFalse($this->deletePanel($pending->id)['visible']);

        // Stage 0 execution through the unified delete entry.
        config(['order_lifecycle.recovery_enabled' => false, 'order_lifecycle.combined_actions_enabled' => false]);
        $requestId = (string) Str::uuid();
        $data = new OrderActionData(
            orderId: (int) $order->id,
            expectedVersion: $this->version((int) $order->id),
            requestId: $requestId,
            reasonCode: null,
            reason: '',
            actorId: (int) $this->admin->id,
            ipAddress: null,
        );
        $this->workspace()->deleteOrder($data);
        $deleted = Order::withTrashed()->findOrFail($order->id);
        $this->assertTrue($deleted->trashed());
        $this->assertSame('cancelled', $deleted->status);
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $order->id,
            'operation_id' => $requestId,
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
        $snapshotCount = DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->count();

        // A retry of the completed delete request replays without new writes.
        $this->assertSame($order->id, $this->workspace()->deleteOrder($data));
        $this->assertSame(1, DB::table('activity_log')
            ->where('log_name', 'order')
            ->where('subject_id', $order->id)
            ->where('event', 'deleted')
            ->count());
        $this->assertSame($snapshotCount, DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->count());

        // Restoring returns to active cancelled; stage 2 resolves to delete_with_effects.
        $this->workspace()->restore($order->id, (int) $this->admin->id, null, $this->version($order->id), (string) Str::uuid());
        config(['order_lifecycle.recovery_enabled' => true, 'order_lifecycle.combined_actions_enabled' => true]);
        $stageTwoPanel = $this->deletePanel($order->id);
        $this->assertTrue($stageTwoPanel['visible']);
        $this->assertSame('delete_with_effects', $stageTwoPanel['action']);
        $this->assertTrue($stageTwoPanel['reason_required']);
        $this->assertSame(OrderReasonPolicy::codesFor('delete_with_effects'), $stageTwoPanel['reason_codes']);
    }

    public function test_cross_action_request_id_reuse_is_rejected_as_idempotency_conflict(): void
    {
        $this->saveDirectRate();
        $completed = $this->completedDirectOrder('跨动作幂等完成的客户');
        $requestId = (string) Str::uuid();
        $expected = $this->version((int) $completed->id);
        $data = new OrderActionData(
            orderId: (int) $completed->id,
            expectedVersion: $expected,
            requestId: $requestId,
            reasonCode: 'misentry',
            reason: '',
            actorId: (int) $this->admin->id,
            ipAddress: null,
        );
        $this->workspace()->voidCompleted($data);
        $before = $this->stateOf((int) $completed->id);
        try {
            $this->workspace()->deleteWithEffects($data);
            $this->fail('作废成功后复用同一 requestId 执行删除必须返回幂等冲突。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.idempotency_conflict'), $exception->getMessage());
        }
        $this->assertSame($before, $this->stateOf((int) $completed->id));

        // cancel -> reopen with identical reason payload and request id.
        [$customer, $appointment] = $this->directArrivedCustomer('跨动作取消重开客户', '2026-12-05');
        $pending = $this->pendingDirectOrder($customer, $appointment);
        $expectedPending = $this->version((int) $pending->id);
        $requestId2 = (string) Str::uuid();
        $this->change($pending, 'cancelled', [
            'requestId' => $requestId2,
            'expectedVersion' => $expectedPending,
            'reasonCode' => 'misentry',
            'reason' => '',
        ]);
        $beforePending = $this->stateOf((int) $pending->id);
        try {
            $this->change($pending, 'pending', [
                'requestId' => $requestId2,
                'expectedVersion' => $expectedPending,
                'reasonCode' => 'misentry',
                'reason' => '',
            ]);
            $this->fail('取消成功后复用同一 requestId 重新打开必须返回幂等冲突。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.idempotency_conflict'), $exception->getMessage());
        }
        $this->assertSame($beforePending, $this->stateOf((int) $pending->id));

        // Legacy soft_delete -> restore with identical (empty) reason payload.
        config(['order_lifecycle.recovery_enabled' => false, 'order_lifecycle.combined_actions_enabled' => false]);
        [$legacyCustomer, $legacyAppointment] = $this->directArrivedCustomer('跨动作软删除恢复客户', '2026-12-05');
        $legacy = $this->pendingDirectOrder($legacyCustomer, $legacyAppointment);
        $this->change($legacy, 'cancelled', ['reasonCode' => 'customer_cancel', 'reason' => '']);
        $legacyVersion = $this->version((int) $legacy->id);
        $legacyRequestId = (string) Str::uuid();
        $this->workspace()->softDelete((int) $legacy->id, (int) $this->admin->id, '', null, $legacyVersion, $legacyRequestId, null);
        $beforeLegacy = $this->stateOf((int) $legacy->id);
        try {
            $this->workspace()->restore((int) $legacy->id, (int) $this->admin->id, null, $legacyVersion, $legacyRequestId);
            $this->fail('软删除成功后复用同一 requestId 恢复必须返回幂等冲突。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.idempotency_conflict'), $exception->getMessage());
        }
        $this->assertSame($beforeLegacy, $this->stateOf((int) $legacy->id));

        // A soft_delete operation id reused by a combined delete is also a conflict.
        [$crossCustomer, $crossAppointment] = $this->directArrivedCustomer('跨动作软删组合删客户', '2026-12-05');
        $cross = $this->pendingDirectOrder($crossCustomer, $crossAppointment);
        $this->change($cross, 'cancelled', ['reasonCode' => 'customer_cancel', 'reason' => '']);
        $crossVersion = $this->version((int) $cross->id);
        $crossRequestId = (string) Str::uuid();
        $this->workspace()->softDelete((int) $cross->id, (int) $this->admin->id, '', null, $crossVersion, $crossRequestId, null);
        $beforeCross = $this->stateOf((int) $cross->id);
        try {
            $this->workspace()->deleteWithEffects(new OrderActionData(
                orderId: (int) $cross->id,
                expectedVersion: $crossVersion,
                requestId: $crossRequestId,
                reasonCode: 'misentry',
                reason: '',
                actorId: (int) $this->admin->id,
                ipAddress: null,
            ));
            $this->fail('软删除成功后复用同一 requestId 执行组合删除必须返回幂等冲突。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.idempotency_conflict'), $exception->getMessage());
        }
        $this->assertSame($beforeCross, $this->stateOf((int) $cross->id));
    }

    public function test_delete_feature_switch_matrix_covers_stage_one_and_nonstandard_combination(): void
    {
        $this->saveDirectRate();

        // Stage 1 (recovery=true, combined=false): cancelled soft_delete executes;
        // pending/completed delete entries stay hidden.
        config(['order_lifecycle.recovery_enabled' => true, 'order_lifecycle.combined_actions_enabled' => false]);
        $completed = $this->completedDirectOrder('阶段一已完成客户');
        [$cancelCustomer, $cancelAppointment] = $this->directArrivedCustomer('阶段一删除客户', '2026-12-05');
        $cancelled = $this->pendingDirectOrder($cancelCustomer, $cancelAppointment);
        $this->change($cancelled, 'cancelled', ['reasonCode' => 'customer_cancel', 'reason' => '']);
        [$pendingCustomer, $pendingAppointment] = $this->directArrivedCustomer('阶段一待完成客户', '2026-12-05');
        $pending = $this->pendingDirectOrder($pendingCustomer, $pendingAppointment);

        $cancelledPanel = $this->deletePanel((int) $cancelled->id);
        $this->assertTrue($cancelledPanel['visible']);
        $this->assertSame('soft_delete', $cancelledPanel['action']);
        $this->assertFalse($this->deletePanel((int) $completed->id)['visible']);
        $this->assertFalse($this->deletePanel((int) $pending->id)['visible']);
        $this->workspace()->deleteOrder(new OrderActionData(
            orderId: (int) $cancelled->id,
            expectedVersion: $this->version((int) $cancelled->id),
            requestId: (string) Str::uuid(),
            reasonCode: null,
            reason: '',
            actorId: (int) $this->admin->id,
            ipAddress: null,
        ));
        $this->assertSoftDeleted('orders', ['id' => $cancelled->id]);
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $cancelled->id,
            'action' => 'deleted',
        ]);

        // Non-standard (recovery=false, combined=true): pending/cancelled use
        // delete_with_effects, completed stays hidden and write-rejected.
        config(['order_lifecycle.recovery_enabled' => false, 'order_lifecycle.combined_actions_enabled' => true]);
        [$stageTwoCustomer, $stageTwoAppointment] = $this->directArrivedCustomer('非标准删除客户', '2026-12-05');
        $stageTwo = $this->pendingDirectOrder($stageTwoCustomer, $stageTwoAppointment);
        $this->change($stageTwo, 'cancelled', ['reasonCode' => 'customer_cancel', 'reason' => '']);
        $this->assertSame('delete_with_effects', $this->deletePanel((int) $stageTwo->id)['action']);
        $this->assertSame('delete_with_effects', $this->deletePanel((int) $pending->id)['action']);
        $this->assertTrue($this->deletePanel((int) $pending->id)['allowed']);
        $this->assertFalse($this->deletePanel((int) $completed->id)['visible']);
        $beforeCompleted = $this->stateOf((int) $completed->id);
        try {
            $this->deleteWithEffects($completed, ['reasonCode' => 'misentry', 'reason' => '']);
            $this->fail('非标准组合下已完成订单删除必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.lifecycle_recovery_disabled'), $exception->getMessage());
        }
        $this->assertSame($beforeCompleted, $this->stateOf((int) $completed->id));
        $this->workspace()->deleteOrder(new OrderActionData(
            orderId: (int) $stageTwo->id,
            expectedVersion: $this->version((int) $stageTwo->id),
            requestId: (string) Str::uuid(),
            reasonCode: 'misentry',
            reason: '',
            actorId: (int) $this->admin->id,
            ipAddress: null,
        ));
        $this->assertSoftDeleted('orders', ['id' => $stageTwo->id]);
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $stageTwo->id,
            'action' => 'delete_with_effects',
        ]);
    }

    public function test_legacy_soft_delete_shares_cancelled_delete_financial_protection(): void
    {
        config(['order_lifecycle.recovery_enabled' => false, 'order_lifecycle.combined_actions_enabled' => false]);

        // Cancelled order whose items disagree with the order amount.
        [$itemCustomer, $itemAppointment] = $this->directArrivedCustomer('旧删除明细异常客户', '2026-12-05');
        $mismatch = $this->pendingDirectOrder($itemCustomer, $itemAppointment);
        DB::table('order_items')->insert([
            'order_id' => $mismatch->id,
            'project_snapshot' => '旧删除明细',
            'quantity' => '1.000',
            'unit_price_krw' => 100000,
            'amount_krw' => 100000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->change($mismatch, 'cancelled', ['reasonCode' => 'customer_cancel', 'reason' => '']);
        DB::table('order_items')->where('order_id', $mismatch->id)->update(['amount_krw' => 90000]);
        $panel = $this->deletePanel((int) $mismatch->id);
        $this->assertTrue($panel['visible']);
        $this->assertFalse($panel['allowed']);
        $this->assertContains('order_items_amount_mismatch', array_column($panel['hard_blockers'], 'code'));
        $before = $this->stateOf((int) $mismatch->id);
        try {
            $this->workspace()->softDelete((int) $mismatch->id, (int) $this->admin->id, '', null, $this->version((int) $mismatch->id), (string) Str::uuid(), 'misentry');
            $this->fail('已取消订单明细金额不一致时旧删除必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.order_items_amount_mismatch'), $exception->getMessage());
        }
        $this->assertSame($before, $this->stateOf((int) $mismatch->id));

        // Cancelled direct order carrying an anomalous active direct commission.
        [$commissionCustomer, $commissionAppointment] = $this->directArrivedCustomer('旧删除提成异常客户', '2026-12-05');
        $anomaly = $this->pendingDirectOrder($commissionCustomer, $commissionAppointment);
        $this->change($anomaly, 'cancelled', ['reasonCode' => 'customer_cancel', 'reason' => '']);
        $this->insertDirectCommission($anomaly);
        $panel = $this->deletePanel((int) $anomaly->id);
        $this->assertTrue($panel['visible']);
        $this->assertFalse($panel['allowed']);
        $this->assertContains('commission_snapshot_invalid', array_column($panel['hard_blockers'], 'code'));
        $before = $this->stateOf((int) $anomaly->id);
        try {
            $this->workspace()->softDelete((int) $anomaly->id, (int) $this->admin->id, '', null, $this->version((int) $anomaly->id), (string) Str::uuid(), 'misentry');
            $this->fail('已取消直客订单存在有效提成时旧删除必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.errors.commission_snapshot_invalid'), $exception->getMessage());
        }
        $this->assertSame($before, $this->stateOf((int) $anomaly->id));

        // Cancelled agent order carrying an orphan order_commission row.
        $agent = $this->agent();
        [$agentCustomer, $agentAppointment] = $this->agentArrivedCustomer('旧删除代理提成异常客户', '2026-12-05', $agent);
        $agentOrder = $this->pendingAgentOrder($agentCustomer, $agentAppointment, $agent);
        $this->change($agentOrder, 'cancelled', ['reasonCode' => 'customer_cancel', 'reason' => '']);
        DB::table('order_commissions')->insert([
            'order_id' => $agentOrder->id,
            'agent_id' => $agent->id,
            'rate_bps' => 1000,
            'amount_krw' => 10000,
            'rule_snapshot' => json_encode(['rule_source' => 'runtime'], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $agentPanel = $this->deletePanel((int) $agentOrder->id);
        $this->assertTrue($agentPanel['visible']);
        $this->assertFalse($agentPanel['allowed']);
        $this->assertContains('commission_snapshot_invalid', array_column($agentPanel['hard_blockers'], 'code'));
        $beforeAgent = $this->stateOf((int) $agentOrder->id);
        try {
            $this->workspace()->softDelete((int) $agentOrder->id, (int) $this->admin->id, '', null, $this->version((int) $agentOrder->id), (string) Str::uuid(), 'misentry');
            $this->fail('已取消代理订单存在提成行时旧删除必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.errors.commission_snapshot_invalid'), $exception->getMessage());
        }
        $this->assertSame($beforeAgent, $this->stateOf((int) $agentOrder->id));

        // A clean cancelled order with no items still deletes through legacy soft_delete.
        [$okCustomer, $okAppointment] = $this->directArrivedCustomer('旧删除正常客户', '2026-12-05');
        $ok = $this->pendingDirectOrder($okCustomer, $okAppointment);
        $this->change($ok, 'cancelled', ['reasonCode' => 'customer_cancel', 'reason' => '']);
        $this->workspace()->softDelete((int) $ok->id, (int) $this->admin->id, '', null, $this->version((int) $ok->id), (string) Str::uuid(), 'misentry');
        $this->assertSoftDeleted('orders', ['id' => $ok->id]);
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $ok->id,
            'action' => 'deleted',
            'reason_code' => 'misentry',
        ]);

        // Zero-amount and voided-commission cancelled orders are allowed.
        [$zeroCustomer, $zeroAppointment] = $this->directArrivedCustomer('旧删除零金额客户', '2026-12-05');
        $zero = $this->pendingDirectOrder($zeroCustomer, $zeroAppointment, ['amount_krw' => 0]);
        $this->change($zero, 'cancelled', ['reasonCode' => 'customer_cancel', 'reason' => '']);
        $this->workspace()->softDelete((int) $zero->id, (int) $this->admin->id, '', null, $this->version((int) $zero->id), (string) Str::uuid(), 'misentry');
        $this->assertSoftDeleted('orders', ['id' => $zero->id]);

        config(['order_lifecycle.recovery_enabled' => true, 'order_lifecycle.combined_actions_enabled' => true]);
        $this->saveDirectRate();
        $voidedOrder = $this->completedDirectOrder('旧删除作废提成客户');
        $this->change($voidedOrder, 'cancelled', ['reasonCode' => 'misentry', 'reason' => '']);
        config(['order_lifecycle.recovery_enabled' => false, 'order_lifecycle.combined_actions_enabled' => false]);
        $voidedPanel = $this->deletePanel((int) $voidedOrder->id);
        $this->assertTrue($voidedPanel['visible']);
        $this->assertTrue($voidedPanel['allowed']);
        $this->assertFalse($voidedPanel['direct_commission_affected']);
        $this->workspace()->softDelete((int) $voidedOrder->id, (int) $this->admin->id, '', null, $this->version((int) $voidedOrder->id), (string) Str::uuid(), 'misentry');
        $this->assertSoftDeleted('orders', ['id' => $voidedOrder->id]);
    }

    public function test_idempotent_replay_survives_locale_switch_and_accepts_legacy_canonical_hash(): void
    {
        $this->saveDirectRate();
        app()->setLocale('zh_CN');
        [$customer, $appointment] = $this->directArrivedCustomer('跨语言幂等客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);
        $requestId = (string) Str::uuid();
        $expected = $this->version((int) $order->id);
        $payload = fn (): OrderStatusChangeData => new OrderStatusChangeData(
            orderId: (int) $order->id,
            targetStatus: 'cancelled',
            expectedVersion: $expected,
            requestId: $requestId,
            reasonCode: 'misentry',
            reason: '',
            actorId: (int) $this->admin->id,
            ipAddress: null,
        );

        $this->workspace()->changeStatus($payload());
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $order->id,
            'operation_id' => $requestId,
            'reason_code' => 'misentry',
            'reason' => '信息误录',
        ]);
        $snapshotCount = DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->count();
        app()->setLocale('ko_KR');
        $this->assertSame($order->id, $this->workspace()->changeStatus($payload()));
        $this->assertSame($snapshotCount, DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->count());
        app()->setLocale('zh_CN');
        $this->assertSame($order->id, $this->workspace()->changeStatus($payload()));

        // Reverse direction: created in Korean, replayed in Chinese.
        [$reverseCustomer, $reverseAppointment] = $this->directArrivedCustomer('韩文创建中文重放客户', '2026-12-05');
        $reverse = $this->pendingDirectOrder($reverseCustomer, $reverseAppointment);
        $reverseRequestId = (string) Str::uuid();
        $reverseExpected = $this->version((int) $reverse->id);
        $reversePayload = new OrderStatusChangeData(
            orderId: (int) $reverse->id,
            targetStatus: 'cancelled',
            expectedVersion: $reverseExpected,
            requestId: $reverseRequestId,
            reasonCode: 'misentry',
            reason: '',
            actorId: (int) $this->admin->id,
            ipAddress: null,
        );
        app()->setLocale('ko_KR');
        $this->workspace()->changeStatus($reversePayload);
        app()->setLocale('zh_CN');
        $this->assertSame($reverse->id, $this->workspace()->changeStatus($reversePayload));
        $this->assertSame(1, DB::table('order_lifecycle_snapshots')->where('order_id', $reverse->id)->count());

        // Explicit user text stays part of the request identity across locales.
        [$textCustomer, $textAppointment] = $this->directArrivedCustomer('跨语言自定义说明客户', '2026-12-05');
        $textOrder = $this->pendingDirectOrder($textCustomer, $textAppointment);
        $textRequestId = (string) Str::uuid();
        $textExpected = $this->version((int) $textOrder->id);
        app()->setLocale('zh_CN');
        $textData = fn (string $reason): OrderStatusChangeData => new OrderStatusChangeData(
            orderId: (int) $textOrder->id,
            targetStatus: 'cancelled',
            expectedVersion: $textExpected,
            requestId: $textRequestId,
            reasonCode: 'misentry',
            reason: $reason,
            actorId: (int) $this->admin->id,
            ipAddress: null,
        );
        $this->workspace()->changeStatus($textData('客户电话说明'));
        app()->setLocale('ko_KR');
        $this->assertSame($textOrder->id, $this->workspace()->changeStatus($textData('客户电话说明')));
        try {
            $this->workspace()->changeStatus($textData('换了一段说明'));
            $this->fail('自定义说明变更后重放必须冲突。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.idempotency_conflict'), $exception->getMessage());
        }

        // Legacy rows hashed with the first-locale canonical label still replay.
        [$legacyCustomer, $legacyAppointment] = $this->directArrivedCustomer('旧摘要兼容客户', '2026-12-05');
        $legacy = $this->pendingDirectOrder($legacyCustomer, $legacyAppointment);
        $legacyRequestId = (string) Str::uuid();
        $legacyVersion = $this->version((int) $legacy->id);
        $legacyHash = hash('sha256', json_encode([
            'action' => 'cancelled',
            'order_id' => (int) $legacy->id,
            'expected_version' => $legacyVersion,
            'actor_id' => (int) $this->admin->id,
            'reason_code' => 'misentry',
            'reason' => '信息误录',
            'extra' => [],
        ], JSON_THROW_ON_ERROR));
        DB::table('order_lifecycle_snapshots')->insert([
            'order_id' => $legacy->id,
            'operation_id' => $legacyRequestId,
            'action' => 'cancelled',
            'payload_hash' => $legacyHash,
            'before_status' => 'pending',
            'before_record_status' => 'active',
            'before_deleted_at' => null,
            'before_version' => $legacyVersion,
            'after_version' => $legacyVersion,
            'snapshot' => null,
            'provenance' => 'runtime',
            'restored_from_snapshot_id' => null,
            'actor_id' => $this->admin->id,
            'reason_code' => 'misentry',
            'reason' => '信息误录',
            'ip_address' => null,
            'created_at' => now(),
        ]);
        DB::table('orders')->where('id', $legacy->id)->update([
            'status' => 'cancelled',
            'cancelled_at' => now(),
            'cancelled_by' => $this->admin->id,
            'cancellation_reason' => '信息误录',
        ]);
        app()->setLocale('ko_KR');
        $legacyPayload = new OrderStatusChangeData(
            orderId: (int) $legacy->id,
            targetStatus: 'cancelled',
            expectedVersion: $legacyVersion,
            requestId: $legacyRequestId,
            reasonCode: 'misentry',
            reason: '',
            actorId: (int) $this->admin->id,
            ipAddress: null,
        );
        $this->assertSame($legacy->id, $this->workspace()->changeStatus($legacyPayload));
        $this->assertSame(1, DB::table('order_lifecycle_snapshots')->where('order_id', $legacy->id)->count());
    }

    public function test_direct_commission_affected_flags_mark_only_commission_changing_targets(): void
    {
        $this->saveDirectRate();
        $completed = $this->completedDirectOrder('直客提示标记完成客户');
        $rollbackPanel = $this->panel((int) $completed->id, 'pending');
        $this->assertTrue($rollbackPanel['selected_target']['direct_commission_affected']);
        $voidPanel = $this->panel((int) $completed->id, 'cancelled');
        $this->assertTrue($voidPanel['selected_target']['direct_commission_affected']);
        $deletePanel = $this->deletePanel((int) $completed->id);
        $this->assertTrue($deletePanel['direct_commission_affected']);

        $this->deleteWithEffects($completed, ['reasonCode' => 'misentry', 'reason' => '']);
        $restorePanel = $this->restorePanel((int) $completed->id);
        $this->assertTrue($restorePanel['visible']);
        $this->assertTrue($restorePanel['direct_commission_affected']);

        // Direct pending/cancelled targets that do not touch commission stay unmarked.
        [$pendingCustomer, $pendingAppointment] = $this->directArrivedCustomer('直客提示标记待完成客户', '2026-12-05');
        $pending = $this->pendingDirectOrder($pendingCustomer, $pendingAppointment);
        $cancelPanel = $this->panel((int) $pending->id, 'cancelled');
        $this->assertFalse($cancelPanel['selected_target']['direct_commission_affected']);
        $this->assertFalse($this->deletePanel((int) $pending->id)['direct_commission_affected']);

        // Agent completed orders never carry the direct-only notice flag.
        $agent = $this->agent();
        [$agentCustomer, $agentAppointment] = $this->agentArrivedCustomer('代理提示标记客户', '2026-12-05', $agent);
        $agentOrder = $this->pendingAgentOrder($agentCustomer, $agentAppointment, $agent);
        $this->change($agentOrder, 'completed', [
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reasonCode' => null,
            'reason' => '',
        ]);
        $agentRollback = $this->panel((int) $agentOrder->id, 'pending');
        $this->assertFalse($agentRollback['selected_target']['direct_commission_affected']);
        $agentDelete = $this->deletePanel((int) $agentOrder->id);
        $this->assertFalse($agentDelete['direct_commission_affected']);
    }

    // ------------------------------------------------------------------
    // Helpers: transitions and state assertions
    // ------------------------------------------------------------------

    private function workspace(): OrderManagementWorkspace
    {
        return app(OrderManagementWorkspace::class);
    }

    private function transitionService(): OrderStatusTransitionService
    {
        return app(OrderStatusTransitionService::class);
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

    /**
     * @return array<string, mixed>
     */
    private function deletePanel(int $orderId): array
    {
        return $this->transitionService()->deletePanel($orderId);
    }

    /**
     * @return array<string, mixed>
     */
    private function restorePanel(int $orderId): array
    {
        return $this->transitionService()->restorePanel($orderId);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function deleteWithEffects(Order $order, array $options = []): int
    {
        return $this->workspace()->deleteWithEffects(new OrderActionData(
            orderId: (int) $order->id,
            expectedVersion: $options['expectedVersion'] ?? $this->version((int) $order->id),
            requestId: $options['requestId'] ?? (string) Str::uuid(),
            reasonCode: array_key_exists('reasonCode', $options) ? $options['reasonCode'] : 'misentry',
            reason: (string) ($options['reason'] ?? '删除测试'),
            actorId: (int) ($options['actorId'] ?? $this->admin->id),
            ipAddress: null,
        ));
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function restoreCompletion(Order $order, array $options = []): int
    {
        return $this->workspace()->restoreCompletion(new OrderActionData(
            orderId: (int) $order->id,
            expectedVersion: $options['expectedVersion'] ?? $this->version((int) $order->id),
            requestId: $options['requestId'] ?? (string) Str::uuid(),
            reasonCode: array_key_exists('reasonCode', $options) ? $options['reasonCode'] : 'misentry',
            reason: (string) ($options['reason'] ?? '恢复原完成状态'),
            actorId: (int) ($options['actorId'] ?? $this->admin->id),
            ipAddress: null,
            occurredOn: $options['occurredOn'] ?? null,
            evidence: $options['evidence'] ?? [],
            appointmentId: array_key_exists('appointmentId', $options) ? $options['appointmentId'] : null,
            appointmentArrivedAt: $options['appointmentArrivedAt'] ?? null,
        ));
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
            'deleted_at' => $order->deleted_at?->format('Y-m-d H:i:s'),
            'updated_at' => $order->updated_at?->format('Y-m-d H:i:s'),
            'occurred_on' => $order->occurred_on?->format('Y-m-d'),
            'completed_on' => $order->completed_on?->format('Y-m-d'),
            'completed_at' => $order->completed_at?->format('Y-m-d H:i:s'),
            'cancelled_at' => $order->cancelled_at?->format('Y-m-d H:i:s'),
            'cancellation_reason' => $order->cancellation_reason,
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

    /**
     * @return array<string, mixed>
     */
    private function auditProperties(object $audit): array
    {
        $raw = $audit->properties ?? null;
        if (is_string($raw)) {
            return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        }

        return is_array($raw) ? $raw : [];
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

    /**
     * Assert the panel contract invariants that must hold for every target.
     *
     * @param  array<string, mixed>  $panel
     */
    private function assertPanelInvariants(array $panel): void
    {
        $this->assertIsArray($panel['targets']);
        $visible = [];
        foreach (['pending', 'completed', 'cancelled'] as $status) {
            $this->assertArrayHasKey($status, $panel['targets'], "targets 缺少 {$status}");
            $target = $panel['targets'][$status];
            $this->assertSame($status, $target['status']);
            foreach ([
                'visible', 'allowed', 'reason_required', 'reason_description_required',
                'requires_appointment', 'requires_evidence', 'requires_occurred_on',
            ] as $key) {
                $this->assertArrayHasKey($key, $target, "target {$status} 缺少 {$key}");
                $this->assertIsBool($target[$key], "target {$status}.{$key} 必须是布尔值");
            }
            $this->assertIsArray($target['hard_blockers']);
            $this->assertIsArray($target['supplementable_blockers']);
            $this->assertIsArray($target['reason_codes']);

            if (($target['is_current'] ?? false) === true) {
                $this->assertFalse($target['visible']);
                $this->assertFalse($target['allowed']);
                $this->assertSame([], $target['hard_blockers']);
                $this->assertSame([], $target['supplementable_blockers']);
                $this->assertFalse($target['reason_required']);
                $this->assertSame([], $target['reason_codes']);

                continue;
            }

            if ($target['visible'] === true) {
                $visible[] = $status;
                $this->assertSame(
                    $target['hard_blockers'] === [],
                    $target['allowed'],
                    "target {$status}: allowed 必须等价于 hard_blockers 为空",
                );
                $this->assertFalse(
                    $target['allowed'] === true && $target['hard_blockers'] !== [],
                    "target {$status}: allowed=true 不得同时 hard_blockers 非空",
                );
                $this->assertSame([], array_values(array_intersect(
                    array_column($target['hard_blockers'], 'code'),
                    $target['supplementable_blockers'],
                )), "target {$status}: hard 与 supplementable 不得重叠");
            } else {
                $this->assertFalse($target['allowed']);
                $this->assertSame([], $target['hard_blockers']);
            }
        }

        $this->assertSame($visible, $panel['visible_targets'], 'visible_targets 必须与 target.visible 一致');
        $this->assertIsBool($panel['locked']);
        $this->assertIsBool($panel['can_change_status']);
        if ($panel['locked'] === true) {
            $this->assertFalse($panel['can_change_status']);
            $this->assertSame([], $panel['visible_targets']);
            $this->assertNotSame([], $panel['locked_blockers']);
        } else {
            $this->assertSame([], $panel['locked_blockers']);
            $this->assertSame(
                $panel['visible_targets'] !== [],
                $panel['can_change_status'],
                'can_change_status 必须等价于存在可见目标',
            );
        }

        if ($panel['selected_target'] === null) {
            $this->assertTrue(
                $panel['selected_status'] === null
                    || (($panel['targets'][$panel['selected_status']]['is_current'] ?? false) === true),
                'selected_target 仅在未选目标或选择当前状态时为 null',
            );
        } else {
            $this->assertIsArray($panel['selected_target']);
            $selectedStatus = $panel['selected_status'];
            $this->assertIsString($selectedStatus);
            $this->assertSame($selectedStatus, $panel['selected_target']['status']);
            $this->assertSame($panel['targets'][$selectedStatus]['visible'], $panel['selected_target']['visible']);
            $this->assertSame($panel['targets'][$selectedStatus]['allowed'], $panel['selected_target']['allowed']);
            $this->assertFalse(
                $panel['selected_target']['allowed'] === true && $panel['selected_target']['hard_blockers'] !== [],
                'selected_target: allowed=true 不得同时 hard_blockers 非空',
            );
        }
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
    private function directArrivedCustomer(string $name, string $arrivedOn = '2026-12-05', ?User $owner = null, ?string $customerArrivedOn = null): array
    {
        $this->sequence++;
        $owner ??= $this->admin;
        $channelId = (int) DB::table('direct_customer_channels')->where('code', 'wechat')->value('id');
        if ($channelId === 0) {
            $channelId = (int) DB::table('direct_customer_channels')->value('id');
        }
        $arrivedStatus = CustomerStatus::query()->where('key', 'arrived')->firstOrFail();
        $profileDate = $customerArrivedOn ?? $arrivedOn;
        $customer = Customer::query()->create([
            'code' => 'STATUS-D-'.$this->sequence,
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

    private function notArrivedCustomer(string $name): Customer
    {
        $this->sequence++;
        $channelId = (int) DB::table('direct_customer_channels')->where('code', 'wechat')->value('id');
        if ($channelId === 0) {
            $channelId = (int) DB::table('direct_customer_channels')->value('id');
        }
        $bookedStatus = CustomerStatus::query()->where('key', 'booked')->firstOrFail();

        return Customer::query()->create([
            'code' => 'STATUS-N-'.$this->sequence,
            'name' => $name,
            'source_type' => 'direct',
            'direct_channel_id' => $channelId,
            'owner_id' => $this->admin->id,
            'current_status_id' => $bookedStatus->id,
            'arrived_at' => null,
        ]);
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
     * @return array{0: Appointment|null, 1: Appointment}
     */
    private function addArrivedAppointment(Customer $customer, string $arrivedOn, ?User $owner = null, string $time = '09:00:00'): array
    {
        $existing = Appointment::query()->where('customer_id', $customer->id)->orderBy('id')->first();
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
            'reasonCode' => 'misentry',
            'reason' => '首次完成用于测试夹具',
        ]);

        return $order->fresh();
    }

    private function seedExistingEvidence(Order $order, string $originalName = '既有凭证.png'): void
    {
        DB::table('order_evidence_files')->insert([
            'order_id' => $order->id,
            'type' => 'communication_screenshot',
            'original_name' => $originalName,
            'mime_type' => 'image/png',
            'size_bytes' => 32,
            'sha256' => hash('sha256', 'existing-evidence-'.$order->id),
            'encrypted_path' => 'orders/'.$order->id.'/existing-evidence.png',
            'uploaded_by' => $this->admin->id,
            'uploaded_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Fake active direct commission used to prove delete cannot bypass the
     * pending/cancelled commission anomaly check.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function insertDirectCommission(Order $order, array $overrides = []): int
    {
        $ownerId = (int) ($overrides['owner_id'] ?? $this->admin->id);
        $rate = (int) ($overrides['rate_bps'] ?? 300);
        $orderAmount = (int) ($overrides['order_amount_krw'] ?? (int) $order->amount_krw);
        $commission = (int) ($overrides['commission_amount_krw'] ?? (int) round($orderAmount * $rate / 10000));
        $status = (string) ($overrides['status'] ?? 'active');

        return (int) DB::table('direct_order_commissions')->insertGetId([
            'order_id' => $order->id,
            'owner_id' => $ownerId,
            'rate_bps' => $rate,
            'order_amount_krw' => $orderAmount,
            'commission_amount_krw' => $commission,
            'completed_at' => CarbonImmutable::parse('2026-10-01 12:00:00', 'Asia/Shanghai'),
            'status' => $status,
            'rule_snapshot' => json_encode([
                'owner_id_at_completion' => $ownerId,
                'rate_bps' => $rate,
                'order_amount_krw' => $orderAmount,
                'commission_amount_krw' => $commission,
                'completed_at' => '2026-10-01T12:00:00+08:00',
            ], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * #340-like historical completed order: completed with real dates, amount
     * 3,500,000 KRW (items 3,000,000 + 500,000), agent commission 575 bps =
     * 201,250 KRW with a self-consistent rule snapshot, no real arrival record,
     * no evidence, no lifecycle snapshots and no settlement/BD references.
     *
     * @return array{order: Order, customer: Customer, agent: Agent}
     */
    private function noArrivalHistoricalOrder(string $name = '无到院历史单'): array
    {
        $this->sequence++;
        $typeId = (int) AgentTypeCode::query()->where('code', 'JG')->value('id');
        $agent = Agent::query()->create([
            'agent_type_code_id' => $typeId,
            'code' => 'HIST-AGENT-'.$this->sequence,
            'name' => $name.'代理商',
            'cooperation_started_on' => '2026-01-01',
            'cooperation_status' => 'active',
        ]);
        $system = PolicySystem::query()->firstOrCreate(['name' => '历史无到院测试政策'], ['is_active' => true]);
        $grade = PolicyGrade::query()->firstOrCreate(
            ['policy_system_id' => $system->id, 'name' => '历史无到院测试等级'],
            ['sort_order' => 1, 'is_active' => true],
        );
        AgentGradeAssignment::query()->firstOrCreate(
            ['agent_id' => $agent->id, 'effective_month' => '2026-01-01'],
            ['policy_grade_id' => $grade->id, 'reason' => '历史无到院测试'],
        );
        CommissionRule::query()->firstOrCreate(
            ['policy_grade_id' => $grade->id, 'institution_id' => $this->institution->id, 'effective_month' => '2026-01-01'],
            ['rate_bps' => 575, 'is_active' => true],
        );

        $arrivedStatus = CustomerStatus::query()->where('key', 'arrived')->firstOrFail();
        $customer = Customer::query()->create([
            'code' => 'HIST-CUST-'.$this->sequence,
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
            source: 'status_transition_test',
            evidence: [],
            requireArrived: false,
            requireEvidence: false,
        ));

        return [
            'order' => Order::query()->findOrFail($orderId),
            'customer' => $customer->fresh(),
            'agent' => $agent,
        ];
    }

    /**
     * @param  array{order: Order, customer: Customer, agent: Agent}  $fixture
     */
    private function assertNoArrivalFixture(array $fixture): void
    {
        $order = Order::withTrashed()->findOrFail($fixture['order']->id);
        $customer = $fixture['customer']->fresh();
        $agent = $fixture['agent'];

        $this->assertSame('completed', $order->status);
        $this->assertNotNull($order->completed_at);
        $this->assertNull($order->appointment_id);
        $this->assertSame(3500000, (int) $order->amount_krw);
        $this->assertSame('2026-12-05', $order->occurred_on?->toDateString());

        $items = DB::table('order_items')->where('order_id', $order->id)->orderBy('id')->get();
        $this->assertCount(2, $items);
        $this->assertSame([3000000, 500000], $items->pluck('amount_krw')->map(static fn (mixed $v): int => (int) $v)->all());

        $commission = DB::table('order_commissions')->where('order_id', $order->id)->sole();
        $this->assertSame((int) $agent->id, (int) $commission->agent_id);
        $this->assertSame(575, (int) $commission->rate_bps);
        $this->assertSame(201250, (int) $commission->amount_krw);
        $rule = json_decode((string) $commission->rule_snapshot, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(575, (int) ($rule['rate_bps'] ?? 0));
        $this->assertSame(3500000, (int) ($rule['order_amount_krw'] ?? 0));
        $this->assertSame(201250, (int) ($rule['commission_amount_krw'] ?? 0));
        $this->assertSame((int) $agent->id, (int) data_get($rule, 'agent.id'));
        $this->assertNotSame('', (string) ($rule['rule_source'] ?? ''));

        $this->assertSame(0, Appointment::query()->where('customer_id', $customer->id)->count());
        $this->assertSame(0, DB::table('order_evidence_files')->where('order_id', $order->id)->count());
        $this->assertSame(0, DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->count());
        $this->assertSame(0, DB::table('settlement_items')->where('order_commission_id', $commission->id)->count());
        $this->assertSame(0, DB::table('settlement_adjustments')->where('source_order_id', $order->id)->count());
        $this->assertSame(0, DB::table('bd_quarterly_commission_items')->where('order_id', $order->id)->count());
        $this->assertSame('2026-12-01 08:00:00', $customer->arrived_at?->toDateTimeString());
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
