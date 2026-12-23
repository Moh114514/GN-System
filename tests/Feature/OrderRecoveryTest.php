<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentGradeAssignment;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\Agent\Infrastructure\Models\PolicyGrade;
use App\Modules\Agent\Infrastructure\Models\PolicySystem;
use App\Modules\Config\Infrastructure\Models\Institution;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Customer\Infrastructure\Models\CustomerStatus;
use App\Modules\Order\Application\Contracts\OrderLifecycleGateway;
use App\Modules\Order\Application\Data\CompletedOrderItemData;
use App\Modules\Order\Application\Data\CompletedOrderRegistrationData;
use App\Modules\Order\Application\Data\OrderActionData;
use App\Modules\Order\Application\Data\OrderEvidenceUploadData;
use App\Modules\Order\Application\Data\OrderUpdateData;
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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class OrderRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Institution $institution;

    private int $sequence = 0;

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
        parent::tearDown();
    }

    public function test_direct_rollback_and_restore_preserve_identity_first_time_date_and_rate(): void
    {
        $this->saveDirectRate(300, '2026-11-20');
        [$customer, $appointment] = $this->directCustomer('回退恢复直客', '2026-12-05');
        $orderId = $this->registerDirect($customer, $appointment, 100000, '2026-12-05');
        $order = Order::query()->findOrFail($orderId);
        $firstCompletedAt = $order->completed_at?->format('Y-m-d H:i:s');
        $this->assertNotNull($firstCompletedAt);
        $this->assertDatabaseHas('direct_order_commissions', ['order_id' => $orderId, 'status' => 'active', 'rate_bps' => 300, 'commission_amount_krw' => 3000]);
        $this->assertSame(2, Reminder::query()->where('order_id', $orderId)->where('status', 'pending')->count());
        $auditBefore = DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $orderId)->count();

        // --- rollback with snapshot ---
        $rollbackRequest = (string) Str::uuid();
        $version = $this->version($orderId);
        $gateway = app(OrderLifecycleGateway::class);
        $gateway->rollbackCompleted($orderId, $this->admin->id, '误回退客户订单', null, $version, $rollbackRequest, 'misentry');

        $rolledBack = Order::query()->findOrFail($orderId);
        $this->assertSame('pending', $rolledBack->status);
        $this->assertNull($rolledBack->occurred_on);
        $this->assertNull($rolledBack->completed_on);
        $this->assertNull($rolledBack->completed_at);
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $orderId)->where('status', 'voided')->count());
        $this->assertSame(0, DB::table('direct_order_commissions')->where('order_id', $orderId)->where('status', 'active')->count());
        $this->assertSame(2, Reminder::query()->where('order_id', $orderId)->where('status', 'cancelled')->count());
        $snapshot = DB::table('order_lifecycle_snapshots')->where('order_id', $orderId)->where('action', 'rollback_completed')->sole();
        $snapshotPayload = json_decode((string) $snapshot->snapshot, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($rollbackRequest, $snapshot->operation_id);
        $this->assertSame('completed', $snapshotPayload['original_status']);
        $this->assertSame('2026-12-05', $snapshotPayload['order']['occurred_on']);
        // post_state is the state after rollback, used to detect later edits;
        // the original consumption date stays in snapshot.order and the audit.
        $this->assertNull($snapshotPayload['post_state']['occurred_on'] ?? null);
        $this->assertSame(1, count($snapshotPayload['financial']['direct_commission']['active']));
        $this->assertSame('2026-12-10 10:00:00', $snapshotPayload['order']['completed_at'] !== null ? CarbonImmutable::parse($snapshotPayload['order']['completed_at'])->format('Y-m-d H:i:s') : null);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'order', 'subject_id' => $orderId, 'event' => 'completion_rolled_back']);
        $rollbackAudit = DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $orderId)->where('event', 'completion_rolled_back')->latest('id')->first();
        $rollbackProperties = json_decode((string) $rollbackAudit->properties, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('2026-12-05', $rollbackProperties['before']['occurred_on']);
        $this->assertSame($rollbackRequest, $rollbackProperties['operation_id']);
        $this->assertSame('completed', $rollbackProperties['before']['status']);
        $this->assertSame(1, DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $orderId)->where('event', 'completion_rolled_back')->count());

        // --- restore on the same order id ---
        $restoreRequest = (string) Str::uuid();
        $restoreVersion = $this->version($orderId);
        $gateway->restoreCompletion(new OrderActionData(
            orderId: $orderId,
            expectedVersion: $restoreVersion,
            requestId: $restoreRequest,
            reasonCode: 'misentry',
            reason: '核对凭证后恢复原完成状态',
            actorId: $this->admin->id,
            ipAddress: null,
        ));

        $restored = Order::query()->findOrFail($orderId);
        $this->assertSame(1, Order::query()->whereKey($orderId)->count());
        $this->assertSame('completed', $restored->status);
        $this->assertSame('2026-12-05', $restored->occurred_on?->format('Y-m-d'));
        $this->assertSame('2026-12-05', $restored->completed_on?->format('Y-m-d'));
        $this->assertSame($firstCompletedAt, $restored->completed_at?->format('Y-m-d H:i:s'));
        $this->assertSame('datetime', $restored->completion_precision);
        $this->assertSame('2026-12-05', $restored->appointment_id !== null ? Appointment::query()->findOrFail($restored->appointment_id)->arrived_at?->format('Y-m-d') : null);
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $orderId)->where('status', 'active')->count());
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $orderId)->where('status', 'voided')->count());
        $this->assertDatabaseHas('direct_order_commissions', ['order_id' => $orderId, 'status' => 'active', 'rate_bps' => 300, 'commission_amount_krw' => 3000]);
        $this->assertSame(2, Reminder::query()->where('order_id', $orderId)->where('status', 'pending')->count());
        $restoreRow = DB::table('order_lifecycle_snapshots')->where('operation_id', $restoreRequest)->sole();
        $this->assertSame('restore_completion', $restoreRow->action);
        $this->assertSame((int) $snapshot->id, (int) $restoreRow->restored_from_snapshot_id);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'order', 'subject_id' => $orderId, 'event' => 'restored_completion']);

        // --- same request replays without writing again ---
        $auditAfterRestore = DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $orderId)->count();
        $commissionAfterRestore = DB::table('direct_order_commissions')->where('order_id', $orderId)->count();
        $replayed = $gateway->restoreCompletion(new OrderActionData(
            orderId: $orderId,
            expectedVersion: $restoreVersion,
            requestId: $restoreRequest,
            reasonCode: 'misentry',
            reason: '核对凭证后恢复原完成状态',
            actorId: $this->admin->id,
            ipAddress: null,
        ));
        $this->assertSame($orderId, $replayed);
        $this->assertSame($auditAfterRestore, DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $orderId)->count());
        $this->assertSame($commissionAfterRestore, DB::table('direct_order_commissions')->where('order_id', $orderId)->count());

        // --- same key with different payload is rejected ---
        try {
            $gateway->restoreCompletion(new OrderActionData(
                orderId: $orderId,
                expectedVersion: $this->version($orderId),
                requestId: $restoreRequest,
                reasonCode: 'misentry',
                reason: '不同原因',
                actorId: $this->admin->id,
                ipAddress: null,
            ));
            $this->fail('Reusing a request key with a different payload must be rejected.');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.idempotency_conflict'), $exception->getMessage());
        }
    }

    public function test_rollback_is_idempotent_and_rejects_same_key_with_different_payload(): void
    {
        $this->saveDirectRate(300, '2026-11-20');
        [$customer, $appointment] = $this->directCustomer('回退幂等直客', '2026-12-05');
        $orderId = $this->registerDirect($customer, $appointment, 100000, '2026-12-05');
        $gateway = app(OrderLifecycleGateway::class);
        $requestId = (string) Str::uuid();
        $version = $this->version($orderId);
        $gateway->rollbackCompleted($orderId, $this->admin->id, '重复回退', null, $version, $requestId, 'test');
        $afterFirst = [
            'snapshots' => DB::table('order_lifecycle_snapshots')->count(),
            'audits' => DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $orderId)->count(),
            'commissions' => DB::table('direct_order_commissions')->where('order_id', $orderId)->count(),
            'reminders' => Reminder::query()->where('order_id', $orderId)->count(),
        ];
        $replayed = $gateway->rollbackCompleted($orderId, $this->admin->id, '重复回退', null, $version, $requestId, 'test');
        $this->assertSame($orderId, $replayed);
        $this->assertSame($afterFirst, [
            'snapshots' => DB::table('order_lifecycle_snapshots')->count(),
            'audits' => DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $orderId)->count(),
            'commissions' => DB::table('direct_order_commissions')->where('order_id', $orderId)->count(),
            'reminders' => Reminder::query()->where('order_id', $orderId)->count(),
        ]);
        try {
            $gateway->rollbackCompleted($orderId, $this->admin->id, '另一个原因', null, $version, $requestId, 'test');
            $this->fail('Reusing a request key with a different payload must be rejected.');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.idempotency_conflict'), $exception->getMessage());
        }
    }

    public function test_stale_version_is_rejected_and_does_not_write(): void
    {
        $this->saveDirectRate(300, '2026-11-20');
        [$customer, $appointment] = $this->directCustomer('版本校验直客', '2026-12-05');
        $orderId = $this->registerDirect($customer, $appointment, 100000, '2026-12-05');
        $gateway = app(OrderLifecycleGateway::class);
        try {
            $gateway->rollbackCompleted($orderId, $this->admin->id, '旧版本回退', null, '2000-01-01 00:00:00', (string) Str::uuid(), 'test');
            $this->fail('A stale version must be rejected.');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.stale_version'), $exception->getMessage());
        }
        $this->assertSame('completed', Order::query()->findOrFail($orderId)->status);
        $this->assertSame(0, DB::table('order_lifecycle_snapshots')->where('order_id', $orderId)->count());
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $orderId)->where('status', 'active')->count());
    }

    public function test_edited_pending_order_requires_reconfirm_and_preserves_first_registration_time(): void
    {
        $this->saveDirectRate(300, '2026-11-20');
        [$customer, $appointment] = $this->directCustomer('重新确认直客', '2026-12-05');
        $orderId = $this->registerDirect($customer, $appointment, 100000, '2026-12-05');
        $order = Order::query()->findOrFail($orderId);
        $firstCompletedAt = $order->completed_at?->format('Y-m-d H:i:s');
        $gateway = app(OrderLifecycleGateway::class);
        $gateway->rollbackCompleted($orderId, $this->admin->id, '误回退', null, $this->version($orderId), (string) Str::uuid(), 'misentry');

        // Editing the pending order after rollback is allowed and must block blind restore.
        $workspace = app(OrderManagementWorkspace::class);
        $current = Order::query()->findOrFail($orderId);
        $workspace->updatePending(new OrderUpdateData(
            orderId: $orderId,
            institutionId: (int) $current->institution_id,
            agentId: null,
            projectName: '确认项目',
            amountKrw: 200000,
            translatorName: null,
            notes: null,
            treatmentProjectId: null,
            translatorLanguageId: null,
            translatorLanguageName: null,
            occurredOn: null,
            items: [[
                'project_name' => '确认项目',
                'treatment_project_id' => null,
                'specification' => null,
                'quantity' => '1',
                'unit_price_krw' => 200000,
                'amount_krw' => 200000,
                'notes' => null,
            ]],
            reason: '回退后更正金额',
            expectedUpdatedAt: $this->version($orderId),
            requestId: (string) Str::uuid(),
            reasonCode: 'misentry',
        ), (int) $this->admin->id, null);
        $this->assertSame(200000, (int) Order::query()->findOrFail($orderId)->amount_krw);
        $this->assertSame(0, DB::table('order_lifecycle_snapshots')->where('order_id', $orderId)->whereNotNull('restored_from_snapshot_id')->count());

        $preview = $workspace->previewAction($orderId, 'complete_existing');
        $this->assertTrue($preview['allowed']);
        $this->assertTrue($preview['summary']['requires_correct']);
        $this->assertContains('amount_krw', $preview['snapshot']['diff']['changed_fields']);
        $this->assertSame(100000, $preview['snapshot']['diff']['amount_krw']['original']);
        $this->assertSame(200000, $preview['snapshot']['diff']['amount_krw']['current']);

        // Blind restore is refused because the order changed after rollback.
        try {
            $gateway->restoreCompletion(new OrderActionData(
                orderId: $orderId,
                expectedVersion: $this->version($orderId),
                requestId: (string) Str::uuid(),
                reasonCode: 'misentry',
                reason: '尝试直接恢复',
                actorId: $this->admin->id,
                ipAddress: null,
            ));
            $this->fail('An edited rolled-back order must require reconfirmation.');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.reconfirmation_required'), $exception->getMessage());
        }
        $this->assertSame('pending', Order::query()->findOrFail($orderId)->status);

        // Reconfirm takes the original first-registration time and original rate.
        $gateway->completeExisting(new OrderActionData(
            orderId: $orderId,
            expectedVersion: $this->version($orderId),
            requestId: (string) Str::uuid(),
            reasonCode: 'misentry',
            reason: '核对后重新确认完成',
            actorId: $this->admin->id,
            ipAddress: null,
        ));
        $reconfirmed = Order::query()->findOrFail($orderId);
        $this->assertSame('completed', $reconfirmed->status);
        $this->assertSame(200000, (int) $reconfirmed->amount_krw);
        $this->assertSame('2026-12-05', $reconfirmed->occurred_on?->format('Y-m-d'));
        $this->assertSame($firstCompletedAt, $reconfirmed->completed_at?->format('Y-m-d H:i:s'));
        $this->assertDatabaseHas('direct_order_commissions', ['order_id' => $orderId, 'status' => 'active', 'rate_bps' => 300, 'commission_amount_krw' => 6000]);
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $orderId)->where('status', 'active')->count());
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $orderId)->where('status', 'voided')->count());
        $this->assertDatabaseHas('activity_log', ['log_name' => 'order', 'subject_id' => $orderId, 'event' => 'reconfirmed']);
        $this->assertSame(1, DB::table('order_lifecycle_snapshots')->where('order_id', $orderId)->where('action', 'reconfirmed')->whereNotNull('restored_from_snapshot_id')->count());
    }

    public function test_first_completion_requires_arrival_evidence_and_rate_without_partial_writes(): void
    {
        $this->saveDirectRate(300, '2026-11-20');
        [$customer, $appointment] = $this->directCustomer('首次确认直客', '2026-12-05');
        $order = Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institution->id,
            'appointment_id' => $appointment->id,
            'source_type' => 'direct',
            'agent_id' => null,
            'project_name' => '待确认项目',
            'amount_krw' => 100000,
            'status' => 'pending',
            'owner_id' => $this->admin->id,
        ]);
        $gateway = app(OrderLifecycleGateway::class);

        // 1) Missing occurred_on is derived from the linked arrival date; the
        //    missing evidence still rejects the request without partial writes.
        try {
            $gateway->completeExisting(new OrderActionData(
                orderId: (int) $order->id,
                expectedVersion: $this->version((int) $order->id),
                requestId: (string) Str::uuid(),
                reasonCode: 'other',
                reason: '确认完成',
                actorId: $this->admin->id,
                ipAddress: null,
            ));
            $this->fail('First completion still requires evidence after deriving occurred_on from the arrival date.');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.order_evidence_required'), $exception->getMessage());
        }
        $this->assertSame('pending', Order::query()->findOrFail($order->id)->status);
        $this->assertSame(0, DB::table('direct_order_commissions')->where('order_id', $order->id)->count());
        $this->assertSame(0, Reminder::query()->where('order_id', $order->id)->count());
        $this->assertSame(0, DB::table('order_evidence_files')->where('order_id', $order->id)->count());
        $this->assertSame(0, DB::table('order_lifecycle_snapshots')->where('order_id', $order->id)->count());

        // 2) Occurred date must match the arrival date on first completion.
        try {
            $gateway->completeExisting(new OrderActionData(
                orderId: (int) $order->id,
                expectedVersion: $this->version((int) $order->id),
                requestId: (string) Str::uuid(),
                reasonCode: 'other',
                reason: '确认完成',
                actorId: $this->admin->id,
                ipAddress: null,
                occurredOn: '2026-12-06',
                evidence: [new OrderEvidenceUploadData('communication_screenshot', '凭证.png', 'image/png', 'evidence-bytes')],
            ));
            $this->fail('First completion must match the arrival date.');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.occurred_on_arrival_mismatch'), $exception->getMessage());
        }
        $this->assertSame(0, DB::table('order_evidence_files')->where('order_id', $order->id)->count());

        // 3) Arrival date without evidence: rejected and stored file is cleaned up.
        try {
            $gateway->completeExisting(new OrderActionData(
                orderId: (int) $order->id,
                expectedVersion: $this->version((int) $order->id),
                requestId: (string) Str::uuid(),
                reasonCode: 'other',
                reason: '确认完成',
                actorId: $this->admin->id,
                ipAddress: null,
                occurredOn: '2026-12-05',
            ));
            $this->fail('First completion requires at least one evidence file.');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.order_evidence_required'), $exception->getMessage());
        }
        $this->assertSame(0, DB::table('order_evidence_files')->where('order_id', $order->id)->count());

        // 4) Valid first completion without an explicit occurred_on: the
        //    consumption date is derived from the linked arrival date.
        $gateway->completeExisting(new OrderActionData(
            orderId: (int) $order->id,
            expectedVersion: $this->version((int) $order->id),
            requestId: (string) Str::uuid(),
            reasonCode: 'other',
            reason: '补录到院后确认完成',
            actorId: $this->admin->id,
            ipAddress: null,
            evidence: [new OrderEvidenceUploadData('communication_screenshot', '凭证.png', 'image/png', 'evidence-bytes')],
        ));
        $completed = Order::query()->findOrFail($order->id);
        $this->assertSame('completed', $completed->status);
        $this->assertSame('2026-12-05', $completed->occurred_on?->format('Y-m-d'));
        $this->assertSame('2026-12-05', $completed->completed_on?->format('Y-m-d'));
        $this->assertSame('datetime', $completed->completion_precision);
        $this->assertSame(1, DB::table('order_evidence_files')->where('order_id', $order->id)->count());
        $this->assertDatabaseHas('direct_order_commissions', ['order_id' => $order->id, 'status' => 'active', 'rate_bps' => 300, 'commission_amount_krw' => 3000]);
        $this->assertSame(2, Reminder::query()->where('order_id', $order->id)->where('status', 'pending')->count());
        $this->assertDatabaseHas('activity_log', ['log_name' => 'order', 'subject_id' => $order->id, 'event' => 'completed_existing']);
        $this->assertDatabaseHas('order_lifecycle_snapshots', ['order_id' => $order->id, 'action' => 'complete_existing']);
    }

    public function test_void_delete_and_restore_original_matrix_keeps_one_snapshot_and_default_restore_stays_cancelled(): void
    {
        $this->saveDirectRate(300, '2026-11-20');
        $gateway = app(OrderLifecycleGateway::class);

        // A) delete a completed order in one submit, then restore -> reopen -> restore completion.
        [$customerA, $appointmentA] = $this->directCustomer('误录删除直客', '2026-12-05');
        $orderA = $this->registerDirect($customerA, $appointmentA, 100000, '2026-12-05');
        $gateway->deleteWithEffects($this->actionData($orderA, '误录订单，整单删除'));
        $deletedA = Order::withTrashed()->findOrFail($orderA);
        $this->assertTrue($deletedA->trashed());
        $this->assertSame('cancelled', $deletedA->status);
        $this->assertNull($deletedA->occurred_on);
        $this->assertSame('误录订单，整单删除', $deletedA->deletion_reason);
        $this->assertSame('误录订单，整单删除', $deletedA->cancellation_reason);
        $this->assertSame(0, DB::table('direct_order_commissions')->where('order_id', $orderA)->where('status', 'active')->count());
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $orderA)->where('status', 'voided')->count());
        $deleteSnapshot = DB::table('order_lifecycle_snapshots')->where('order_id', $orderA)->where('action', 'delete_with_effects')->sole();
        $this->assertSame('completed', json_decode((string) $deleteSnapshot->snapshot, true, 512, JSON_THROW_ON_ERROR)['original_status']);
        $deleteAudit = DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $orderA)->where('event', 'deleted')->latest('id')->first();
        $deleteProperties = json_decode((string) $deleteAudit->properties, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('completed', $deleteProperties['previous_status']);
        $this->assertTrue($deleteProperties['rolled_back']);
        $this->assertTrue($deleteProperties['cancelled']);

        // Restoring the original completion directly from the recycle bin consumes the snapshot once.
        $gateway->restoreCompletion($this->actionData($orderA, '核对后恢复原完成状态'));
        $restoredOriginal = Order::query()->findOrFail($orderA);
        $this->assertSame('completed', $restoredOriginal->status);
        $this->assertSame('2026-12-05', $restoredOriginal->occurred_on?->format('Y-m-d'));
        $this->assertNull($restoredOriginal->deleted_at);
        $restoreRow = DB::table('order_lifecycle_snapshots')->where('order_id', $orderA)->where('action', 'restore_original')->sole();
        $this->assertSame((int) $deleteSnapshot->id, (int) $restoreRow->restored_from_snapshot_id);
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $orderA)->where('status', 'active')->count());

        // B) void -> stays cancelled with snapshot -> delete cancelled -> restore -> restore completion.
        [$customerB, $appointmentB] = $this->directCustomer('作废直客', '2026-12-05');
        $orderB = $this->registerDirect($customerB, $appointmentB, 100000, '2026-12-05');
        $gateway->voidCompleted($this->actionData($orderB, '作废订单'));
        $voided = Order::query()->findOrFail($orderB);
        $this->assertSame('cancelled', $voided->status);
        $this->assertNull($voided->occurred_on);
        $this->assertNull($voided->deleted_at);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'order', 'subject_id' => $orderB, 'event' => 'voided']);
        $voidSnapshot = DB::table('order_lifecycle_snapshots')->where('order_id', $orderB)->where('action', 'void_completed')->sole();
        $gateway->deleteWithEffects($this->actionData($orderB, '作废后移入回收站'));
        $deletedB = Order::withTrashed()->findOrFail($orderB);
        $this->assertTrue($deletedB->trashed());
        $this->assertSame('cancelled', $deletedB->status);
        // The void snapshot stays the only completion snapshot; deleting an
        // already-cancelled order records an operation row without a new snapshot.
        $this->assertSame(0, DB::table('order_lifecycle_snapshots')->where('order_id', $orderB)->where('action', 'delete_with_effects')->whereNotNull('snapshot')->count());
        $this->assertSame(1, DB::table('order_lifecycle_snapshots')->where('order_id', $orderB)->whereNotNull('snapshot')->count());
        $gateway->restore($orderB, $this->admin->id, null, $this->version($orderB, true), (string) Str::uuid());
        $restoredDefault = Order::query()->findOrFail($orderB);
        $this->assertSame('cancelled', $restoredDefault->status);
        $this->assertNull($restoredDefault->deleted_at);
        $this->assertSame(0, DB::table('order_lifecycle_snapshots')->where('order_id', $orderB)->whereNotNull('restored_from_snapshot_id')->count());
        $this->assertSame(0, DB::table('direct_order_commissions')->where('order_id', $orderB)->where('status', 'active')->count());
        $gateway->reopen($orderB, $this->admin->id, '恢复原完成状态前重新打开', null, $this->version($orderB), (string) Str::uuid());
        $this->assertSame('pending', Order::query()->findOrFail($orderB)->status);
        $gateway->restoreCompletion($this->actionData($orderB, '恢复作废前完成状态'));
        $restoredB = Order::query()->findOrFail($orderB);
        $this->assertSame('completed', $restoredB->status);
        $this->assertSame('2026-12-05', $restoredB->occurred_on?->format('Y-m-d'));
        $this->assertSame((int) $voidSnapshot->id, (int) DB::table('order_lifecycle_snapshots')->where('order_id', $orderB)->where('action', 'restore_completion')->sole()->restored_from_snapshot_id);
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $orderB)->where('status', 'active')->count());

        // C) pending order deleted without a completion snapshot: restore keeps cancelled, reopen makes pending.
        [$customerC, $appointmentC] = $this->directCustomer('待完成删除直客', '2026-12-05');
        $orderC = Order::query()->create([
            'customer_id' => $customerC->id,
            'institution_id' => $this->institution->id,
            'appointment_id' => $appointmentC->id,
            'source_type' => 'direct',
            'agent_id' => null,
            'project_name' => '待完成项目',
            'amount_krw' => 100000,
            'status' => 'pending',
            'owner_id' => $this->admin->id,
        ]);
        $gateway->deleteWithEffects($this->actionData((int) $orderC->id, '取消并移入回收站'));
        $deletedC = Order::withTrashed()->findOrFail($orderC->id);
        $this->assertTrue($deletedC->trashed());
        $this->assertSame('cancelled', $deletedC->status);
        // Deleting a pending order records an operation row but no completion snapshot.
        $this->assertSame(0, DB::table('order_lifecycle_snapshots')->where('order_id', $orderC->id)->whereIn('action', ['rollback_completed', 'void_completed', 'delete_with_effects'])->whereNotNull('snapshot')->count());
        $deletedCAudit = DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $orderC->id)->where('event', 'deleted')->latest('id')->first();
        $deletedCProperties = json_decode((string) $deletedCAudit->properties, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('pending', $deletedCProperties['previous_status']);
        $this->assertFalse($deletedCProperties['rolled_back']);
        $gateway->restore((int) $orderC->id, $this->admin->id, null, $this->version((int) $orderC->id, true), (string) Str::uuid());
        $this->assertSame('cancelled', Order::query()->findOrFail($orderC->id)->status);
        $gateway->reopen((int) $orderC->id, $this->admin->id, '重新打开待完成订单', null, $this->version((int) $orderC->id), (string) Str::uuid());
        $gateway->completeExisting($this->actionData((int) $orderC->id, '补充凭证后确认完成', '2026-12-05', [new OrderEvidenceUploadData('settlement_receipt', '小票.png', 'image/png', 'receipt-bytes')]));
        $completedC = Order::query()->findOrFail($orderC->id);
        $this->assertSame('completed', $completedC->status);
        $this->assertSame('2026-12-05', $completedC->occurred_on?->format('Y-m-d'));
        $this->assertSame(1, DB::table('direct_order_commissions')->where('order_id', $orderC->id)->where('status', 'active')->count());
    }

    public function test_financial_locks_block_rollback_for_settlement_and_bd_locked_orders(): void
    {
        $agent = $this->agent();
        [$settledOrder, $settledCommission] = $this->registerAgentOrder($agent, '结算锁定代理商', '2026-12-05', 100000);
        $settlementId = DB::table('settlements')->insertGetId([
            'agent_id' => $agent->id,
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'status' => 'pending_review',
            'total_consumption_krw' => 100000,
            'total_commission_krw' => 10000,
            'payout_amount_cny_fen' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('settlement_items')->insert([
            'settlement_id' => $settlementId,
            'order_commission_id' => $settledCommission,
            'consumption_krw' => 100000,
            'commission_krw' => 10000,
            'rule_snapshot' => json_encode(['order' => ['id' => $settledOrder]], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $gateway = app(OrderLifecycleGateway::class);
        try {
            $gateway->rollbackCompleted($settledOrder, $this->admin->id, '尝试回退已入月结订单', null, $this->version($settledOrder), (string) Str::uuid(), 'test');
            $this->fail('An order referenced by settlement items must not be rolled back.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.errors.order_in_settlement'), $exception->getMessage());
        }
        $this->assertSame('completed', Order::query()->findOrFail($settledOrder)->status);
        $this->assertNotNull(OrderCommission::query()->where('order_id', $settledOrder)->first());
        $this->assertSame(0, DB::table('order_lifecycle_snapshots')->where('order_id', $settledOrder)->count());

        // BD reviewed/confirmed quarter item blocks rollback/void/delete.
        [$bdOrder, $bdCommission] = $this->registerAgentOrder($agent, 'BD锁定代理商', '2026-12-05', 100000);
        $quarterId = DB::table('bd_quarterly_commissions')->insertGetId([
            'quarter_start' => '2026-10-01',
            'quarter_end' => '2026-12-31',
            'status' => 'reviewed',
            'currency' => 'KRW',
            'total_basis_krw' => 100000,
            'total_adjustment_krw' => 0,
            'total_commission_krw' => 10000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('bd_quarterly_commission_items')->insert([
            'quarterly_commission_id' => $quarterId,
            'order_id' => $bdOrder,
            'occurred_on' => '2026-12-05',
            'basis_krw' => 100000,
            'rate_bps' => 1000,
            'commission_krw' => 10000,
            'currency' => 'KRW',
            'attribution_snapshot' => json_encode([], JSON_THROW_ON_ERROR),
            'rule_snapshot' => json_encode([], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        foreach ([
            fn () => $gateway->rollbackCompleted($bdOrder, $this->admin->id, '尝试回退BD锁定订单', null, $this->version($bdOrder), (string) Str::uuid(), 'test'),
            fn () => $gateway->voidCompleted($this->actionData($bdOrder, '尝试作废BD锁定订单')),
            fn () => $gateway->deleteWithEffects($this->actionData($bdOrder, '尝试删除BD锁定订单')),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('A BD locked order must not be rolled back, voided or deleted.');
            } catch (DomainException $exception) {
                $this->assertSame(__('order_lifecycle.errors.bd_locked'), $exception->getMessage());
            }
        }
        $this->assertSame('completed', Order::query()->findOrFail($bdOrder)->status);
        $this->assertNotNull(OrderCommission::query()->where('order_id', $bdOrder)->first());
        $this->assertSame(0, DB::table('order_lifecycle_snapshots')->where('order_id', $bdOrder)->count());
    }

    public function test_agent_rollback_and_restore_rebuilds_commission_from_snapshot(): void
    {
        $agent = $this->agent();
        [$orderId, $commissionId] = $this->registerAgentOrder($agent, '代理商恢复客户', '2026-12-05', 100000);
        $order = Order::query()->findOrFail($orderId);
        $firstCompletedAt = $order->completed_at?->format('Y-m-d H:i:s');
        $this->assertDatabaseHas('order_commissions', ['order_id' => $orderId, 'agent_id' => $agent->id, 'rate_bps' => 1000, 'amount_krw' => 10000]);
        $gateway = app(OrderLifecycleGateway::class);
        $gateway->rollbackCompleted($orderId, $this->admin->id, '误回退代理商订单', null, $this->version($orderId), (string) Str::uuid(), 'misentry');
        $this->assertSame(0, DB::table('order_commissions')->where('order_id', $orderId)->count());
        $snapshot = DB::table('order_lifecycle_snapshots')->where('order_id', $orderId)->where('action', 'rollback_completed')->sole();
        $payload = json_decode((string) $snapshot->snapshot, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1000, (int) $payload['financial']['order_commission']['rate_bps']);
        $this->assertSame(10000, (int) $payload['financial']['order_commission']['amount_krw']);
        $this->assertSame($commissionId, (int) $payload['financial']['order_commission']['id']);

        $gateway->restoreCompletion(new OrderActionData(
            orderId: $orderId,
            expectedVersion: $this->version($orderId),
            requestId: (string) Str::uuid(),
            reasonCode: 'misentry',
            reason: '核对后恢复代理商订单',
            actorId: $this->admin->id,
            ipAddress: null,
        ));
        $restored = Order::query()->findOrFail($orderId);
        $this->assertSame('completed', $restored->status);
        $this->assertSame('2026-12-05', $restored->occurred_on?->format('Y-m-d'));
        $this->assertSame($firstCompletedAt, $restored->completed_at?->format('Y-m-d H:i:s'));
        $this->assertDatabaseHas('order_commissions', ['order_id' => $orderId, 'agent_id' => $agent->id, 'rate_bps' => 1000, 'amount_krw' => 10000]);
        $this->assertSame(1, DB::table('order_commissions')->where('order_id', $orderId)->count());
        $this->assertDatabaseHas('activity_log', ['log_name' => 'order', 'subject_id' => $orderId, 'event' => 'restored_completion']);
    }

    public function test_bd_reviewed_confirmed_or_adjusted_order_blocks_financial_correction_but_allows_non_financial_edit(): void
    {
        $agent = $this->agent();
        [$orderId] = $this->registerAgentOrder($agent, 'BD保护代理商', '2026-12-05', 100000);
        $workspace = app(OrderManagementWorkspace::class);
        $edit = function (int $amount, ?string $notes = null) use ($orderId, $agent, $workspace): void {
            $workspace->updatePending(new OrderUpdateData(
                orderId: $orderId,
                institutionId: (int) $this->institution->id,
                agentId: (int) $agent->id,
                projectName: '代理商项目',
                amountKrw: $amount,
                translatorName: null,
                notes: $notes,
                treatmentProjectId: null,
                translatorLanguageId: null,
                translatorLanguageName: null,
                occurredOn: CarbonImmutable::parse('2026-12-05'),
                items: [[
                    'project_name' => '代理商项目',
                    'treatment_project_id' => null,
                    'specification' => null,
                    'quantity' => '1',
                    'unit_price_krw' => $amount,
                    'amount_krw' => $amount,
                    'notes' => null,
                ]],
                reason: 'BD 保护更正测试',
                expectedUpdatedAt: $this->version($orderId),
                requestId: (string) Str::uuid(),
                reasonCode: 'misentry',
            ), (int) $this->admin->id, null);
        };
        $blocked = function (int $amount) use ($edit): void {
            try {
                $edit($amount);
                $this->fail('A BD-locked order must reject financial corrections.');
            } catch (DomainException $exception) {
                $this->assertSame(__('order_lifecycle.errors.bd_locked'), $exception->getMessage());
            }
        };

        $periodId = (int) DB::table('bd_quarterly_commissions')->insertGetId([
            'quarter_start' => '2026-10-01',
            'quarter_end' => '2026-12-31',
            'status' => 'reviewed',
            'currency' => 'KRW',
            'total_basis_krw' => 100000,
            'total_adjustment_krw' => 0,
            'total_commission_krw' => 10000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('bd_quarterly_commission_items')->insert([
            'quarterly_commission_id' => $periodId,
            'order_id' => $orderId,
            'occurred_on' => '2026-12-05',
            'basis_krw' => 100000,
            'rate_bps' => 1000,
            'commission_krw' => 10000,
            'currency' => 'KRW',
            'attribution_snapshot' => json_encode([], JSON_THROW_ON_ERROR),
            'rule_snapshot' => json_encode([], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Non-financial fields remain editable while the BD quarter is locked.
        $edit(100000, '备注允许修改');
        $this->assertSame('备注允许修改', Order::query()->findOrFail($orderId)->notes);
        $this->assertSame(100000, (int) Order::query()->findOrFail($orderId)->amount_krw);
        $this->assertSame(0, DB::table('bd_commission_adjustments')->where('source_order_id', $orderId)->count());

        $blocked(200000);
        $this->assertSame(100000, (int) Order::query()->findOrFail($orderId)->amount_krw);
        $this->assertSame('备注允许修改', Order::query()->findOrFail($orderId)->notes);

        DB::table('bd_quarterly_commissions')->where('id', $periodId)->update(['status' => 'confirmed', 'updated_at' => now()]);
        $blocked(200000);
        $this->assertSame(100000, (int) Order::query()->findOrFail($orderId)->amount_krw);

        DB::table('bd_quarterly_commissions')->where('id', $periodId)->update(['status' => 'generated', 'updated_at' => now()]);
        DB::table('bd_commission_adjustments')->insert([
            'quarterly_commission_id' => $periodId,
            'bd_user_id' => null,
            'amount_krw' => -1000,
            'currency' => 'KRW',
            'source' => 'manual',
            'source_order_id' => $orderId,
            'source_quarterly_commission_id' => $periodId,
            'reason' => '手工调整后禁止自动更正',
            'created_by' => $this->admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $blocked(200000);
        $this->assertSame(100000, (int) Order::query()->findOrFail($orderId)->amount_krw);
        $this->assertSame(1, DB::table('bd_commission_adjustments')->where('source_order_id', $orderId)->count());
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    private function actionData(int $orderId, string $reason, ?string $occurredOn = null, array $evidence = []): OrderActionData
    {
        return new OrderActionData(
            orderId: $orderId,
            expectedVersion: $this->version($orderId, Order::withTrashed()->findOrFail($orderId)->trashed()),
            requestId: (string) Str::uuid(),
            reasonCode: 'misentry',
            reason: $reason,
            actorId: $this->admin->id,
            ipAddress: null,
            occurredOn: $occurredOn,
            evidence: $evidence,
        );
    }

    private function version(int $orderId, bool $withTrashed = false): string
    {
        $order = ($withTrashed ? Order::withTrashed() : Order::query())->findOrFail($orderId);

        return $order->updated_at?->format('Y-m-d H:i:s') ?? '';
    }

    private function saveDirectRate(int $rateBps, string $effectiveFrom): void
    {
        app(DirectCommissionConfigurationGateway::class)->saveRate(
            rateBps: $rateBps,
            effectiveFrom: CarbonImmutable::parse($effectiveFrom),
            effectiveUntil: null,
            reason: '生命周期测试费率',
            actorId: $this->admin->id,
            ipAddress: null,
        );
    }

    /** @return array{0: Customer, 1: Appointment} */
    private function directCustomer(string $name, string $arrivedOn): array
    {
        $this->sequence++;
        $channelId = (int) DB::table('direct_customer_channels')->where('code', 'wechat')->value('id');
        if ($channelId === 0) {
            $channelId = (int) DB::table('direct_customer_channels')->value('id');
        }
        $arrivedStatus = CustomerStatus::query()->where('key', 'arrived')->firstOrFail();
        $customer = Customer::query()->create([
            'code' => 'LIFE-D-'.$this->sequence,
            'name' => $name,
            'source_type' => 'direct',
            'direct_channel_id' => $channelId,
            'owner_id' => $this->admin->id,
            'current_status_id' => $arrivedStatus->id,
            'arrived_at' => CarbonImmutable::parse($arrivedOn.' 10:00:00'),
        ]);
        $appointment = Appointment::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institution->id,
            'owner_id' => $this->admin->id,
            'status' => 'arrived',
            'arrived_at' => CarbonImmutable::parse($arrivedOn.' 10:00:00'),
            'scheduled_at' => CarbonImmutable::parse($arrivedOn.' 10:00:00'),
        ]);

        return [$customer, $appointment];
    }

    private function registerDirect(Customer $customer, Appointment $appointment, int $amount, string $occurredOn): int
    {
        return app(CompletedOrderRegistrar::class)->register(new CompletedOrderRegistrationData(
            customerId: (int) $customer->id,
            institutionId: $this->institution->id,
            agentId: null,
            items: [new CompletedOrderItemData('皮肤管理', $amount)],
            occurredOn: CarbonImmutable::parse($occurredOn),
            actorId: $this->admin->id,
            ipAddress: null,
            ownerId: null,
            source: 'lifecycle_test',
            evidence: [new OrderEvidenceUploadData('communication_screenshot', '凭证.png', 'image/png', 'evidence-bytes')],
            requireArrived: true,
            requireEvidence: true,
            appointmentId: (int) $appointment->id,
        ));
    }

    private function agent(): Agent
    {
        $typeId = (int) AgentTypeCode::query()->where('code', 'JG')->value('id');
        $agent = Agent::query()->create([
            'agent_type_code_id' => $typeId,
            'code' => 'LIFE-AGENT',
            'name' => '生命周期测试代理商',
            'cooperation_started_on' => '2026-01-01',
            'cooperation_status' => 'active',
        ]);
        $system = PolicySystem::query()->firstOrCreate(['name' => '生命周期测试政策'], ['is_active' => true]);
        $grade = PolicyGrade::query()->firstOrCreate(
            ['policy_system_id' => $system->id, 'name' => '生命周期测试等级'],
            ['sort_order' => 1, 'is_active' => true],
        );
        AgentGradeAssignment::query()->firstOrCreate(
            ['agent_id' => $agent->id, 'effective_month' => '2026-01-01'],
            ['policy_grade_id' => $grade->id, 'reason' => '生命周期测试'],
        );
        CommissionRule::query()->firstOrCreate(
            ['policy_grade_id' => $grade->id, 'institution_id' => $this->institution->id, 'effective_month' => '2026-01-01'],
            ['rate_bps' => 1000, 'is_active' => true],
        );

        return $agent;
    }

    /** @return array{0: int, 1: int} */
    private function registerAgentOrder(Agent $agent, string $name, string $occurredOn, int $amount): array
    {
        $this->sequence++;
        $arrivedStatus = CustomerStatus::query()->where('key', 'arrived')->firstOrFail();
        $customer = Customer::query()->create([
            'code' => 'LIFE-A-'.$this->sequence,
            'name' => $name,
            'source_type' => 'agent',
            'source_agent_id' => $agent->id,
            'owner_id' => $this->admin->id,
            'current_status_id' => $arrivedStatus->id,
            'arrived_at' => CarbonImmutable::parse($occurredOn.' 10:00:00'),
        ]);
        $appointment = Appointment::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institution->id,
            'owner_id' => $this->admin->id,
            'status' => 'arrived',
            'arrived_at' => CarbonImmutable::parse($occurredOn.' 10:00:00'),
            'scheduled_at' => CarbonImmutable::parse($occurredOn.' 10:00:00'),
        ]);
        $orderId = app(CompletedOrderRegistrar::class)->register(new CompletedOrderRegistrationData(
            customerId: (int) $customer->id,
            institutionId: $this->institution->id,
            agentId: (int) $agent->id,
            items: [new CompletedOrderItemData('代理商项目', $amount)],
            occurredOn: CarbonImmutable::parse($occurredOn),
            actorId: $this->admin->id,
            ipAddress: null,
            ownerId: $this->admin->id,
            source: 'lifecycle_test',
            evidence: [new OrderEvidenceUploadData('communication_screenshot', '凭证.png', 'image/png', 'evidence-bytes')],
            requireArrived: true,
            requireEvidence: true,
            appointmentId: (int) $appointment->id,
        ));
        $commissionId = (int) OrderCommission::query()->where('order_id', $orderId)->value('id');

        return [$orderId, $commissionId];
    }
}
