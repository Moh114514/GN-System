<?php

namespace Tests\Feature;

use App\Infrastructure\Reporting\ReportDataVersion;
use App\Models\User;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentGradeAssignment;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\Agent\Infrastructure\Models\PolicyGrade;
use App\Modules\Agent\Infrastructure\Models\PolicySystem;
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
use App\Modules\Settlement\Application\Contracts\DirectCommissionConfigurationGateway;
use App\Modules\Settlement\Infrastructure\Models\CommissionRule;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * R7-03: historical status-change request replay target validation.
 *
 * A request id is bound to one recorded lifecycle operation (stored action and
 * the target status it represented). Replaying an existing request must
 * validate the requested target against the recorded operation before any new
 * transition planning, and the gateway must allow a recorded replay to pass
 * reason/classification checks that depend on the order's current lifecycle
 * state instead of the original one.
 *
 * Every replay and conflict case snapshots all observable side effects
 * (order status/version/deleted_at, lifecycle snapshots, audits, direct and
 * agent commissions, BD/settlement references, appointments, reminders,
 * evidence and the reporting data version) to prove no duplicate writes.
 */
final class OrderLifecycleReplayTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Institution $institution;

    private int $sequence = 0;

    private ?Agent $agent = null;

    protected function setUp(): void
    {
        parent::setUp();
        // Isolate the shared report data version from the container Redis cache
        // so replay/conflict version assertions are deterministic.
        Cache::setDefaultDriver('array');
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
    // I01: recorded target mismatch
    // ------------------------------------------------------------------

    public function test_i01_changing_the_target_of_a_recorded_cancel_request_conflicts_without_writes(): void
    {
        [$customer, $appointment] = $this->directArrivedCustomer('I01 取消重开客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);
        $cancelVersion = $this->version($order->id);
        $cancelRequest = (string) Str::uuid();

        $this->change($order, 'cancelled', [
            'expectedVersion' => $cancelVersion,
            'requestId' => $cancelRequest,
            'reasonCode' => 'customer_cancel',
            'reason' => '',
        ]);
        $this->change($order, 'pending', [
            'reasonCode' => 'customer_request',
            'reason' => '',
        ]);
        $before = $this->stateOf($order->id);
        $reportBefore = $this->reportVersion();
        $this->assertSame('pending', $before['status']);

        // Reuse R1 but request target pending: the recorded operation maps to
        // target cancelled, so this is an idempotency conflict, not a retry.
        try {
            $this->change($order, 'pending', [
                'expectedVersion' => $cancelVersion,
                'requestId' => $cancelRequest,
                'reasonCode' => 'customer_cancel',
                'reason' => '',
            ]);
            $this->fail('历史取消请求修改目标状态必须返回幂等冲突。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.idempotency_conflict'), $exception->getMessage());
        }

        $after = $this->stateOf($order->id);
        $this->assertSame($before, $after);
        $this->assertSame($reportBefore, $this->reportVersion(), '冲突请求不得触发表报缓存版本失效。');
        $this->assertSame('pending', $after['status']);
        $this->assertSame(2, $after['snapshots']);
        $this->assertSame(2, $after['audits']);
    }

    // ------------------------------------------------------------------
    // I02: legal replay of an original cancel after a later reopen
    // ------------------------------------------------------------------

    public function test_i02_replaying_original_cancel_after_reopen_keeps_pending_without_writes(): void
    {
        [$customer, $appointment] = $this->directArrivedCustomer('I02 取消重放客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);
        $cancelVersion = $this->version($order->id);
        $cancelRequest = (string) Str::uuid();
        $cancelReason = '客户来电要求取消';

        $this->change($order, 'cancelled', [
            'expectedVersion' => $cancelVersion,
            'requestId' => $cancelRequest,
            'reasonCode' => 'customer_cancel',
            'reason' => $cancelReason,
        ]);
        $this->change($order, 'pending', [
            'reasonCode' => 'customer_request',
            'reason' => '',
        ]);
        $before = $this->stateOf($order->id);
        $reportBefore = $this->reportVersion();
        $this->assertSame('pending', $before['status']);
        $this->assertNull($before['cancelled_at']);
        $this->assertNull($before['cancellation_reason']);
        $this->assertSame(2, $before['snapshots']);
        $this->assertSame(2, $before['audits']);

        // Replay the original cancel request (original version/reason/actor)
        // after the reopen: it must hit the recorded operation and keep pending.
        $returned = $this->change($order, 'cancelled', [
            'expectedVersion' => $cancelVersion,
            'requestId' => $cancelRequest,
            'reasonCode' => 'customer_cancel',
            'reason' => $cancelReason,
            'actorId' => (int) $this->admin->id,
        ]);
        $this->assertSame($order->id, $returned);

        $after = $this->stateOf($order->id);
        $this->assertSame($before, $after);
        $this->assertSame($reportBefore, $this->reportVersion(), '合法重放不得触发表报缓存版本失效。');
        $this->assertSame('pending', $after['status']);
        $this->assertNull($after['cancellation_reason']);
        $this->assertSame('pending', $order->fresh()->status);
    }

    // ------------------------------------------------------------------
    // I03: legal replay of a reason-less first completion after rollback
    // ------------------------------------------------------------------

    public function test_i03_replaying_first_completion_after_rollback_keeps_pending_without_writes(): void
    {
        $this->saveDirectRate();
        [$customer, $appointment] = $this->directArrivedCustomer('I03 首完成重放客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);
        $completeVersion = $this->version($order->id);
        $completeRequest = (string) Str::uuid();
        $completePayload = [
            'expectedVersion' => $completeVersion,
            'requestId' => $completeRequest,
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reasonCode' => null,
            'reason' => '',
        ];

        $this->change($order, 'completed', $completePayload);
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame(1, DB::table('order_lifecycle_snapshots')
            ->where('order_id', $order->id)
            ->where('action', 'complete_existing')
            ->count());

        $this->change($order, 'pending', [
            'requestId' => (string) Str::uuid(),
            'reasonCode' => 'misentry',
            'reason' => '回退以重放原始首次完成请求',
        ]);
        $before = $this->stateOf($order->id);
        $reportBefore = $this->reportVersion();
        $this->assertSame('pending', $before['status']);
        $this->assertSame(2, $before['snapshots']);
        $this->assertSame(2, $before['audits']);
        $this->assertSame(0, $before['active_direct_commissions']);
        $this->assertSame(1, $before['voided_direct_commissions']);
        $this->assertSame(0, $before['order_commissions']);
        $this->assertSame(1, $before['evidence']);
        $this->assertSame(0, $before['pending_reminders']);

        // Replay the original reason-less first completion request after the
        // rollback: it must not complete again or overwrite the later pending state.
        $returned = $this->change($order, 'completed', $completePayload);
        $this->assertSame($order->id, $returned);

        $after = $this->stateOf($order->id);
        $this->assertSame($before, $after);
        $this->assertSame($reportBefore, $this->reportVersion(), '合法重放不得触发表报缓存版本失效。');
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(1, DB::table('order_lifecycle_snapshots')
            ->where('order_id', $order->id)
            ->where('action', 'complete_existing')
            ->count());
        $this->assertSame(1, DB::table('activity_log')
            ->where('log_name', 'order')
            ->where('subject_id', $order->id)
            ->where('event', 'completed_existing')
            ->count());
        $this->assertSame(1, DB::table('order_evidence_files')->where('order_id', $order->id)->count());
    }

    // ------------------------------------------------------------------
    // I04: rollback request reused with a different target after reconfirm
    // ------------------------------------------------------------------

    public function test_i04_reusing_rollback_request_after_reconfirm_with_changed_target_conflicts_without_writes(): void
    {
        $this->saveDirectRate();
        $completed = $this->completedDirectOrder('I04 回退重放客户');
        $rollbackVersion = $this->version($completed->id);
        $rollbackRequest = (string) Str::uuid();
        $rollbackReason = '回退后重新确认重放测试';

        $this->change($completed, 'pending', [
            'expectedVersion' => $rollbackVersion,
            'requestId' => $rollbackRequest,
            'reasonCode' => 'misentry',
            'reason' => $rollbackReason,
        ]);
        $this->change($completed, 'completed', [
            'occurredOn' => '2026-12-05',
            'reasonCode' => 'misentry',
            'reason' => '重新确认重放测试',
        ]);
        $before = $this->stateOf($completed->id);
        $reportBefore = $this->reportVersion();
        $this->assertSame('completed', $before['status']);
        $this->assertSame(3, $before['snapshots']);
        $this->assertSame(1, $before['active_direct_commissions']);

        // Reuse R2's rollback request but change the target to completed: the
        // recorded rollback maps to target pending and must conflict.
        try {
            $this->change($completed, 'completed', [
                'expectedVersion' => $rollbackVersion,
                'requestId' => $rollbackRequest,
                'reasonCode' => 'misentry',
                'reason' => $rollbackReason,
            ]);
            $this->fail('复用回退请求并修改目标状态必须返回幂等冲突。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.idempotency_conflict'), $exception->getMessage());
        }

        $after = $this->stateOf($completed->id);
        $this->assertSame($before, $after);
        $this->assertSame($reportBefore, $this->reportVersion(), '冲突请求不得触发表报缓存版本失效。');
        $this->assertSame('completed', $completed->fresh()->status);
        $this->assertSame(1, $after['active_direct_commissions']);
    }

    // ------------------------------------------------------------------
    // I05: legal replay of an original void after restore completion
    // ------------------------------------------------------------------

    public function test_i05_replaying_original_void_after_restore_keeps_completed_without_writes(): void
    {
        $agent = $this->agent();
        [$order] = $this->registerAgentCompleted($agent, 'I05 作废重放代理客户', '2026-12-05', 100000);
        $voidVersion = $this->version($order->id);
        $voidRequest = (string) Str::uuid();
        $voidPayload = [
            'expectedVersion' => $voidVersion,
            'requestId' => $voidRequest,
            'reasonCode' => 'misentry',
            'reason' => '作废已完成代理订单用于重放测试',
        ];

        $this->change($order, 'cancelled', $voidPayload);
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame(0, DB::table('order_commissions')->where('order_id', $order->id)->count());
        $this->assertSame(1, DB::table('order_lifecycle_snapshots')
            ->where('order_id', $order->id)
            ->where('action', 'void_completed')
            ->count());

        $this->change($order, 'completed', [
            'expectedVersion' => $this->version($order->id),
            'requestId' => (string) Str::uuid(),
            'occurredOn' => '2026-12-05',
            'reasonCode' => 'customer_request',
            'reason' => '',
        ]);
        $before = $this->stateOf($order->id);
        $reportBefore = $this->reportVersion();
        $this->assertSame('completed', $before['status']);
        $this->assertSame(1, $before['order_commissions']);
        $this->assertSame(2, $before['snapshots']);
        $this->assertSame(1, $before['evidence']);
        $this->assertSame(1, count($before['order_commission_rows']));

        // Replay the original void request (original version/reason/actor) after
        // restore completion: the order stays completed and commissions stay intact.
        $returned = $this->change($order, 'cancelled', $voidPayload);
        $this->assertSame($order->id, $returned);

        $after = $this->stateOf($order->id);
        $this->assertSame($before, $after);
        $this->assertSame($reportBefore, $this->reportVersion(), '合法重放不得触发表报缓存版本失效。');
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame(1, DB::table('order_commissions')->where('order_id', $order->id)->count());
    }

    // ------------------------------------------------------------------
    // I06: same target, different action reusing a request id
    // ------------------------------------------------------------------

    public function test_i06_reusing_restore_original_request_for_restore_completion_with_same_target_conflicts(): void
    {
        $this->saveDirectRate();
        $completed = $this->completedDirectOrder('I06 恢复原完成重放客户');
        $this->deleteWithEffects($completed, [
            'requestId' => (string) Str::uuid(),
            'reasonCode' => 'misentry',
            'reason' => '删除已完成订单用于恢复原完成重放',
        ]);
        $deleted = Order::withTrashed()->findOrFail($completed->id);
        $this->assertTrue($deleted->trashed());
        $this->assertSame('cancelled', $deleted->status);

        $restoreVersion = $this->version($completed->id);
        $restoreRequest = (string) Str::uuid();
        $this->assertSame($completed->id, $this->restoreCompletion($completed, [
            'expectedVersion' => $restoreVersion,
            'requestId' => $restoreRequest,
            'reasonCode' => 'customer_request',
            'reason' => '',
        ]));
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $completed->id,
            'operation_id' => $restoreRequest,
            'action' => 'restore_original',
        ]);
        $restored = Order::withTrashed()->findOrFail($completed->id);
        $this->assertFalse($restored->trashed());
        $this->assertSame('completed', $restored->status);

        // Move the order to another source state: target "completed" now means
        // restore_completion, a different action from the recorded restore_original.
        $this->change($completed, 'cancelled', [
            'reasonCode' => 'misentry',
            'reason' => '作废后测试同目标不同动作复用',
        ]);
        $before = $this->stateOf($completed->id);
        $reportBefore = $this->reportVersion();
        $this->assertSame('cancelled', $before['status']);
        $this->assertSame(4, $before['snapshots']);

        // Reuse the restore_original request (same target completed, original
        // payload) through changeStatus: restore_original is not a changeStatus
        // replay action, so the mapping must conflict instead of letting the
        // gateway treat it as a restore_completion replay.
        try {
            $this->change($completed, 'completed', [
                'expectedVersion' => $restoreVersion,
                'requestId' => $restoreRequest,
                'reasonCode' => 'customer_request',
                'reason' => '',
            ]);
            $this->fail('复用恢复原完成请求执行恢复完成动作必须返回幂等冲突。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.idempotency_conflict'), $exception->getMessage());
        }

        $after = $this->stateOf($completed->id);
        $this->assertSame($before, $after);
        $this->assertSame($reportBefore, $this->reportVersion(), '冲突请求不得触发表报缓存版本失效。');
        $this->assertSame('cancelled', $completed->fresh()->status);
        $this->assertSame(0, DB::table('direct_order_commissions')
            ->where('order_id', $completed->id)
            ->where('status', 'active')
            ->count());
    }

    // ------------------------------------------------------------------
    // I07: legal replay survives locale switches
    // ------------------------------------------------------------------

    public function test_i07_same_request_replays_across_locales_without_writes(): void
    {
        // zh_CN submit, ko_KR replay: a cancel request that already saw a later
        // reopen keeps pending and preserves the first-locale audit text.
        app()->setLocale('zh_CN');
        [$customer, $appointment] = $this->directArrivedCustomer('I07 中文提交韩文重放客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);
        $cancelVersion = $this->version($order->id);
        $cancelRequest = (string) Str::uuid();
        $this->change($order, 'cancelled', [
            'expectedVersion' => $cancelVersion,
            'requestId' => $cancelRequest,
            'reasonCode' => 'misentry',
            'reason' => '',
        ]);
        $this->assertSame('信息误录', DB::table('order_lifecycle_snapshots')
            ->where('order_id', $order->id)
            ->where('action', 'cancelled')
            ->value('reason'));
        $this->change($order, 'pending', [
            'reasonCode' => 'customer_request',
            'reason' => '',
        ]);
        $beforeZh = $this->stateOf($order->id);
        $reportZh = $this->reportVersion();

        app()->setLocale('ko_KR');
        $this->assertSame($order->id, $this->change($order, 'cancelled', [
            'expectedVersion' => $cancelVersion,
            'requestId' => $cancelRequest,
            'reasonCode' => 'misentry',
            'reason' => '',
        ]));
        $this->assertSame($beforeZh, $this->stateOf($order->id));
        $this->assertSame($reportZh, $this->reportVersion());
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame('信息误录', DB::table('order_lifecycle_snapshots')
            ->where('order_id', $order->id)
            ->where('action', 'cancelled')
            ->value('reason'));

        // ko_KR submit, zh_CN replay: reverse cancel direction.
        app()->setLocale('ko_KR');
        [$reverseCustomer, $reverseAppointment] = $this->directArrivedCustomer('I07 韩文提交中文重放客户', '2026-12-05');
        $reverse = $this->pendingDirectOrder($reverseCustomer, $reverseAppointment);
        $reverseVersion = $this->version($reverse->id);
        $reverseRequest = (string) Str::uuid();
        $this->change($reverse, 'cancelled', [
            'expectedVersion' => $reverseVersion,
            'requestId' => $reverseRequest,
            'reasonCode' => 'misentry',
            'reason' => '',
        ]);
        $koReason = (string) DB::table('order_lifecycle_snapshots')
            ->where('order_id', $reverse->id)
            ->where('action', 'cancelled')
            ->value('reason');
        $this->assertNotSame('', $koReason);
        $beforeKo = $this->stateOf($reverse->id);
        $reportKo = $this->reportVersion();

        app()->setLocale('zh_CN');
        $this->assertSame($reverse->id, $this->change($reverse, 'cancelled', [
            'expectedVersion' => $reverseVersion,
            'requestId' => $reverseRequest,
            'reasonCode' => 'misentry',
            'reason' => '',
        ]));
        $this->assertSame($beforeKo, $this->stateOf($reverse->id));
        $this->assertSame($reportKo, $this->reportVersion());
        $this->assertSame('cancelled', $reverse->fresh()->status);
        $this->assertSame($koReason, DB::table('order_lifecycle_snapshots')
            ->where('order_id', $reverse->id)
            ->where('action', 'cancelled')
            ->value('reason'));

        // ko_KR submit, zh_CN replay: reason-less first completion.
        $this->saveDirectRate();
        app()->setLocale('ko_KR');
        [$completeCustomer, $completeAppointment] = $this->directArrivedCustomer('I07 韩文完成中文重放客户', '2026-12-05');
        $completeOrder = $this->pendingDirectOrder($completeCustomer, $completeAppointment);
        $completeVersion = $this->version($completeOrder->id);
        $completeRequest = (string) Str::uuid();
        $completePayload = [
            'expectedVersion' => $completeVersion,
            'requestId' => $completeRequest,
            'occurredOn' => '2026-12-05',
            'evidence' => [$this->evidence()],
            'reasonCode' => null,
            'reason' => '',
        ];
        $this->change($completeOrder, 'completed', $completePayload);
        $beforeComplete = $this->stateOf($completeOrder->id);
        $reportComplete = $this->reportVersion();

        app()->setLocale('zh_CN');
        $this->assertSame($completeOrder->id, $this->change($completeOrder, 'completed', $completePayload));
        $this->assertSame($beforeComplete, $this->stateOf($completeOrder->id));
        $this->assertSame($reportComplete, $this->reportVersion());
        $this->assertSame('completed', $completeOrder->fresh()->status);
        $this->assertSame(2, $beforeComplete['pending_reminders']);
    }

    // ------------------------------------------------------------------
    // I08: different operator reusing a request id
    // ------------------------------------------------------------------

    public function test_i08_reusing_a_request_id_from_another_operator_is_rejected_without_writes(): void
    {
        [$customer, $appointment] = $this->directArrivedCustomer('I08 跨操作人重放客户', '2026-12-05');
        $order = $this->pendingDirectOrder($customer, $appointment);
        $cancelVersion = $this->version($order->id);
        $cancelRequest = (string) Str::uuid();
        $payload = [
            'expectedVersion' => $cancelVersion,
            'requestId' => $cancelRequest,
            'reasonCode' => 'customer_cancel',
            'reason' => '客户来电要求取消',
        ];
        $this->change($order, 'cancelled', $payload);
        $before = $this->stateOf($order->id);
        $reportBefore = $this->reportVersion();

        $otherAdmin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->actingAs($otherAdmin);

        try {
            $this->change($order, 'cancelled', [
                ...$payload,
                'actorId' => (int) $otherAdmin->id,
            ]);
            $this->fail('不同操作人复用 requestId 必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.idempotency_conflict'), $exception->getMessage());
        }
        $this->assertSame($before, $this->stateOf($order->id));

        // A forged actor id is rejected before replay/write as well.
        try {
            $this->change($order, 'cancelled', [
                ...$payload,
                'actorId' => (int) $this->admin->id,
            ]);
            $this->fail('伪造原操作人身份的重放必须被拒绝。');
        } catch (AuthorizationException) {
            // Expected: the authenticated actor does not match the supplied actor id.
        }
        $this->assertSame($before, $this->stateOf($order->id));
        $this->assertSame($reportBefore, $this->reportVersion(), '被拒绝的重放不得触发表报缓存版本失效。');
        $this->assertSame(1, DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->count());
        $this->assertSame('cancelled', $order->fresh()->status);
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
     * Snapshot of every observable business side effect used to prove a
     * rejected or replayed transition wrote no business rows.
     *
     * The report cache version is asserted separately: neither conflicts nor
     * legal replays may trigger an extra cache invalidation; the gateway only
     * bumps the data version after a real write. With CACHE_STORE isolated to
     * the array driver in setUp(), bumpAfterCommit() is observable.
     *
     * @return array<string, mixed>
     */
    private function stateOf(int $orderId): array
    {
        $order = Order::withTrashed()->findOrFail($orderId);
        $customer = Customer::query()->find($order->customer_id);
        $orderCommissionIds = DB::table('order_commissions')
            ->where('order_id', $orderId)
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        return [
            'status' => (string) $order->status,
            'record_status' => (string) $order->record_status,
            'deleted_at' => $order->deleted_at?->format('Y-m-d H:i:s'),
            'updated_at' => $order->updated_at?->format('Y-m-d H:i:s'),
            'occurred_on' => $order->occurred_on?->format('Y-m-d'),
            'completed_on' => $order->completed_on?->format('Y-m-d'),
            'completed_at' => $order->completed_at?->format('Y-m-d H:i:s'),
            'cancelled_at' => $order->cancelled_at?->format('Y-m-d H:i:s'),
            'cancelled_by' => $order->cancelled_by === null ? null : (int) $order->cancelled_by,
            'cancellation_reason' => $order->cancellation_reason,
            'appointment_id' => $order->appointment_id === null ? null : (int) $order->appointment_id,
            'owner_id' => $order->owner_id === null ? null : (int) $order->owner_id,
            'customer_status' => $customer?->currentStatus?->key,
            'appointment_rows' => Appointment::query()
                ->where('customer_id', $order->customer_id)
                ->orderBy('id')
                ->get()
                ->map(static fn (Appointment $appointment): array => [
                    'id' => (int) $appointment->id,
                    'status' => (string) $appointment->status,
                    'arrived_at' => $appointment->arrived_at?->format('Y-m-d H:i:s'),
                    'updated_at' => $appointment->updated_at?->format('Y-m-d H:i:s'),
                ])
                ->all(),
            'snapshots' => DB::table('order_lifecycle_snapshots')->where('order_id', $orderId)->count(),
            'snapshot_rows' => DB::table('order_lifecycle_snapshots')
                ->where('order_id', $orderId)
                ->orderBy('id')
                ->get([
                    'id', 'action', 'operation_id', 'payload_hash', 'before_status', 'before_version',
                    'after_version', 'actor_id', 'reason_code', 'reason', 'restored_from_snapshot_id',
                ])
                ->map(static fn (object $row): array => [
                    'id' => (int) $row->id,
                    'action' => (string) $row->action,
                    'operation_id' => (string) $row->operation_id,
                    'payload_hash' => (string) $row->payload_hash,
                    'before_status' => (string) $row->before_status,
                    'before_version' => (string) $row->before_version,
                    'after_version' => (string) $row->after_version,
                    'actor_id' => $row->actor_id === null ? null : (int) $row->actor_id,
                    'reason_code' => $row->reason_code === null ? null : (string) $row->reason_code,
                    'reason' => $row->reason === null ? null : (string) $row->reason,
                    'restored_from_snapshot_id' => $row->restored_from_snapshot_id === null ? null : (int) $row->restored_from_snapshot_id,
                ])
                ->all(),
            'audits' => DB::table('activity_log')
                ->where('log_name', 'order')
                ->where('subject_id', $orderId)
                ->count(),
            'audit_events' => DB::table('activity_log')
                ->where('log_name', 'order')
                ->where('subject_id', $orderId)
                ->orderBy('id')
                ->pluck('event')
                ->map(static fn (mixed $event): string => (string) $event)
                ->all(),
            'active_direct_commissions' => DB::table('direct_order_commissions')
                ->where('order_id', $orderId)
                ->where('status', 'active')
                ->count(),
            'voided_direct_commissions' => DB::table('direct_order_commissions')
                ->where('order_id', $orderId)
                ->where('status', 'voided')
                ->count(),
            'direct_commission_rows' => DB::table('direct_order_commissions')
                ->where('order_id', $orderId)
                ->orderBy('id')
                ->get(['id', 'status', 'owner_id', 'rate_bps', 'order_amount_krw', 'commission_amount_krw'])
                ->map(static fn (object $row): array => [
                    'id' => (int) $row->id,
                    'status' => (string) $row->status,
                    'owner_id' => (int) $row->owner_id,
                    'rate_bps' => (int) $row->rate_bps,
                    'order_amount_krw' => (int) $row->order_amount_krw,
                    'commission_amount_krw' => (int) $row->commission_amount_krw,
                ])
                ->all(),
            'order_commissions' => DB::table('order_commissions')->where('order_id', $orderId)->count(),
            'order_commission_rows' => DB::table('order_commissions')
                ->where('order_id', $orderId)
                ->orderBy('id')
                ->get(['id', 'agent_id', 'rate_bps', 'amount_krw'])
                ->map(static fn (object $row): array => [
                    'id' => (int) $row->id,
                    'agent_id' => (int) $row->agent_id,
                    'rate_bps' => (int) $row->rate_bps,
                    'amount_krw' => (int) $row->amount_krw,
                ])
                ->all(),
            'reminders' => DB::table('reminders')->where('order_id', $orderId)->count(),
            'pending_reminders' => DB::table('reminders')
                ->where('order_id', $orderId)
                ->where('status', 'pending')
                ->count(),
            'cancelled_reminders' => DB::table('reminders')
                ->where('order_id', $orderId)
                ->where('status', 'cancelled')
                ->count(),
            'reminder_events' => DB::table('reminder_events')
                ->join('reminders', 'reminders.id', '=', 'reminder_events.reminder_id')
                ->where('reminders.order_id', $orderId)
                ->count(),
            'evidence' => DB::table('order_evidence_files')->where('order_id', $orderId)->count(),
            'storage_files' => count(Storage::disk('local')->allFiles()),
            'bd_items' => DB::table('bd_quarterly_commission_items')->where('order_id', $orderId)->count(),
            'bd_adjustments' => DB::table('bd_commission_adjustments')->where('source_order_id', $orderId)->count(),
            'settlement_items' => DB::table('settlement_items')
                ->whereIn('order_commission_id', $orderCommissionIds === [] ? [0] : $orderCommissionIds)
                ->count(),
            'settlement_adjustments' => DB::table('settlement_adjustments')->where('source_order_id', $orderId)->count(),
            'orders' => DB::table('orders')->count(),
            'appointments' => DB::table('appointments')->count(),
        ];
    }

    private function reportVersion(): int
    {
        return ReportDataVersion::current();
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
            'code' => 'REPLAY-D-'.$this->sequence,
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
            'code' => 'REPLAY-A-'.$this->sequence,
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

    /**
     * @return array{0: Order, 1: int}
     */
    private function registerAgentCompleted(Agent $agent, string $name, string $occurredOn, int $amount): array
    {
        $this->sequence++;
        [$customer, $appointment] = $this->agentArrivedCustomer($name, $occurredOn, $agent);
        $orderId = app(CompletedOrderRegistrar::class)->register(new CompletedOrderRegistrationData(
            customerId: (int) $customer->id,
            institutionId: (int) $this->institution->id,
            agentId: (int) $agent->id,
            items: [new CompletedOrderItemData('代理商项目', $amount)],
            occurredOn: CarbonImmutable::parse($occurredOn),
            actorId: (int) $this->admin->id,
            ipAddress: null,
            ownerId: (int) $this->admin->id,
            source: 'status_transition_test',
            evidence: [new OrderEvidenceUploadData('communication_screenshot', '凭证.png', 'image/png', 'evidence-bytes')],
            requireArrived: true,
            requireEvidence: true,
            appointmentId: (int) $appointment->id,
        ));
        $commissionId = (int) DB::table('order_commissions')->where('order_id', $orderId)->value('id');

        return [Order::query()->findOrFail($orderId), $commissionId];
    }

    private function agent(): Agent
    {
        if ($this->agent !== null) {
            return $this->agent;
        }
        $typeId = (int) AgentTypeCode::query()->where('code', 'JG')->value('id');
        $agent = Agent::query()->create([
            'agent_type_code_id' => $typeId,
            'code' => 'REPLAY-AGENT',
            'name' => '重放测试代理商',
            'cooperation_started_on' => '2026-01-01',
            'cooperation_status' => 'active',
        ]);
        $system = PolicySystem::query()->firstOrCreate(['name' => '重放测试政策'], ['is_active' => true]);
        $grade = PolicyGrade::query()->firstOrCreate(
            ['policy_system_id' => $system->id, 'name' => '重放测试等级'],
            ['sort_order' => 1, 'is_active' => true],
        );
        AgentGradeAssignment::query()->firstOrCreate(
            ['agent_id' => $agent->id, 'effective_month' => '2026-01-01'],
            ['policy_grade_id' => $grade->id, 'reason' => '重放测试'],
        );
        CommissionRule::query()->firstOrCreate(
            ['policy_grade_id' => $grade->id, 'institution_id' => $this->institution->id, 'effective_month' => '2026-01-01'],
            ['rate_bps' => 1000, 'is_active' => true],
        );

        return $this->agent = $agent;
    }
}
