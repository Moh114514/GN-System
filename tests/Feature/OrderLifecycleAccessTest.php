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
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class OrderLifecycleAccessTest extends TestCase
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
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_actions_require_permissions_and_forged_actor_is_rejected(): void
    {
        config(['order_lifecycle.recovery_enabled' => true, 'order_lifecycle.combined_actions_enabled' => true]);
        $employee = User::factory()->create(['name' => '客服甲']);
        $other = User::factory()->create(['name' => '客服乙']);
        $agent = $this->agent();
        [$orderId, $pendingId] = $this->registerAgentOrdersFor($agent, $employee);
        $workspace = app(OrderManagementWorkspace::class);
        $gateway = app(OrderLifecycleGateway::class);

        // Employee owns the customer and can view the order (offline.orders.view own) but has no action grant.
        $this->actingAs($employee);
        $preview = $workspace->previewAction($orderId, 'rollback_completed');
        $this->assertFalse($preview['allowed']);
        $this->assertSame('forbidden', $preview['reason_code']);
        $this->assertContains('forbidden', array_column($preview['blockers'], 'code'));
        $this->assertContains('offline.orders.rollback_completed', $preview['summary']['requires_permissions']);

        foreach (['rollback_completed', 'void_completed', 'delete_with_effects', 'complete_existing'] as $action) {
            $preview = $workspace->previewAction($action === 'complete_existing' ? $pendingId : $orderId, $action);
            $this->assertFalse($preview['allowed'], $action);
            $this->assertSame('forbidden', $preview['reason_code'], $action);
        }

        try {
            $gateway->rollbackCompleted($orderId, $employee->id, '越权回退', null, $this->version($orderId), (string) Str::uuid(), 'test');
            $this->fail('A user without rollback_completed must be rejected.');
        } catch (AuthorizationException) {
            // expected
        }
        $this->assertSame('completed', Order::query()->findOrFail($orderId)->status);
        $this->assertSame(0, DB::table('order_lifecycle_snapshots')->where('order_id', $orderId)->count());

        try {
            $gateway->cancel($pendingId, $employee->id, '越权取消', null, $this->version($pendingId), (string) Str::uuid(), 'test');
            $this->fail('A user without cancel must be rejected.');
        } catch (AuthorizationException) {
            // expected
        }
        $this->assertSame('pending', Order::query()->findOrFail($pendingId)->status);

        // Forging another actor id in the payload is rejected before any write.
        try {
            $gateway->cancel($pendingId, $this->admin->id, '伪造操作人', null, $this->version($pendingId), (string) Str::uuid(), 'test');
            $this->fail('Actor id must match the authenticated user.');
        } catch (AuthorizationException) {
            // expected
        }
        $this->assertSame('pending', Order::query()->findOrFail($pendingId)->status);

        // Out-of-scope employee gets a 404 from preview.
        $this->actingAs($other);
        try {
            $workspace->previewAction($orderId, 'rollback_completed');
            $this->fail('An out-of-scope employee must not preview the order.');
        } catch (ModelNotFoundException) {
            // expected
        }
    }

    public function test_feature_flags_disable_actions_while_legacy_actions_stay_available(): void
    {
        config(['order_lifecycle.recovery_enabled' => false, 'order_lifecycle.combined_actions_enabled' => false]);
        $this->actingAs($this->admin);
        $this->saveDirectRate(300, '2026-11-20');
        [$customer, $appointment] = $this->directCustomer('开关测试直客', '2026-12-05');
        $completedId = $this->registerDirect($customer, $appointment, 100000, '2026-12-05');
        $pending = $this->pendingOrder($customer, $appointment);
        $workspace = app(OrderManagementWorkspace::class);
        $gateway = app(OrderLifecycleGateway::class);

        foreach ([
            'rollback_completed' => $completedId,
            'void_completed' => $completedId,
            'delete_with_effects' => $completedId,
            'complete_existing' => (int) $pending->id,
        ] as $action => $orderId) {
            $preview = $workspace->previewAction($orderId, $action);
            $this->assertFalse($preview['allowed'], $action);
            $this->assertSame('feature_disabled', $preview['reason_code'], $action);
            $this->assertSame('feature_disabled', $preview['blockers'][0]['code'], $action);
        }
        $this->assertSame('order_lifecycle.errors.lifecycle_recovery_disabled', $workspace->previewAction($completedId, 'rollback_completed')['blockers'][0]['message_key']);
        $this->assertSame('order_lifecycle.errors.lifecycle_combined_actions_disabled', $workspace->previewAction($completedId, 'void_completed')['blockers'][0]['message_key']);

        try {
            $gateway->rollbackCompleted($completedId, $this->admin->id, '关闭时回退', null, $this->version($completedId), (string) Str::uuid(), 'test');
            $this->fail('Rollback must be refused while recovery is disabled.');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.lifecycle_recovery_disabled'), $exception->getMessage());
        }
        $this->assertSame('completed', Order::query()->findOrFail($completedId)->status);
        $this->assertSame(0, DB::table('order_lifecycle_snapshots')->where('order_id', $completedId)->count());

        try {
            $gateway->completeExisting(new OrderActionData((int) $pending->id, $this->version((int) $pending->id), (string) Str::uuid(), 'other', '确认完成', $this->admin->id, null, '2026-12-05', [new OrderEvidenceUploadData('communication_screenshot', '凭证.png', 'image/png', 'bytes')]));
            $this->fail('completeExisting must be refused while recovery is disabled.');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.lifecycle_recovery_disabled'), $exception->getMessage());
        }
        foreach ([
            fn () => $gateway->voidCompleted(new OrderActionData($completedId, $this->version($completedId), (string) Str::uuid(), 'test', '作废', $this->admin->id, null)),
            fn () => $gateway->deleteWithEffects(new OrderActionData($completedId, $this->version($completedId), (string) Str::uuid(), 'test', '删除', $this->admin->id, null)),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('Combined actions must be refused while disabled.');
            } catch (DomainException $exception) {
                $this->assertSame(__('order_lifecycle.errors.lifecycle_combined_actions_disabled'), $exception->getMessage());
            }
        }
        $this->assertSame('completed', Order::query()->findOrFail($completedId)->status);

        // Legacy single-step actions remain available without flags.
        $legacyPending = $this->pendingOrder($customer, $appointment);
        $legacyId = (int) $legacyPending->id;
        $this->actingAs($this->admin);
        $gateway->cancel($legacyId, $this->admin->id, '普通取消', null, $this->version($legacyId), (string) Str::uuid(), 'test');
        $this->assertSame('cancelled', Order::query()->findOrFail($legacyId)->status);
        $gateway->reopen($legacyId, $this->admin->id, '重新打开', null, $this->version($legacyId), (string) Str::uuid(), 'test');
        $this->assertSame('pending', Order::query()->findOrFail($legacyId)->status);
        $gateway->cancel($legacyId, $this->admin->id, '再次取消', null, $this->version($legacyId), (string) Str::uuid(), 'test');
        $gateway->softDelete($legacyId, $this->admin->id, '移入回收站', null, $this->version($legacyId), (string) Str::uuid(), 'test');
        $this->assertTrue(Order::withTrashed()->findOrFail($legacyId)->trashed());
        $gateway->restore($legacyId, $this->admin->id, null, $this->version($legacyId, true), (string) Str::uuid());
        $this->assertSame('cancelled', Order::query()->findOrFail($legacyId)->status);
    }

    public function test_detail_and_preview_expose_the_action_contract(): void
    {
        config(['order_lifecycle.recovery_enabled' => true, 'order_lifecycle.combined_actions_enabled' => true]);
        $this->actingAs($this->admin);
        $this->saveDirectRate(300, '2026-11-20');
        [$customer, $appointment] = $this->directCustomer('契约测试直客', '2026-12-05');
        $orderId = $this->registerDirect($customer, $appointment, 100000, '2026-12-05');
        $workspace = app(OrderManagementWorkspace::class);
        $expectedActions = ['rollback_completed', 'void_completed', 'delete_with_effects', 'complete_existing', 'restore_completion', 'restore_original', 'cancel', 'reopen', 'soft_delete', 'restore'];

        $detail = $workspace->detail($orderId);
        $this->assertSame($this->version($orderId), $detail['version']);
        $this->assertSame(1, $detail['evidence_count']);
        $this->assertEqualsCanonicalizing($expectedActions, array_keys($detail['actions']));
        foreach ($detail['actions'] as $action => $entry) {
            $this->assertArrayHasKey('allowed', $entry, $action);
            $this->assertArrayHasKey('reason_code', $entry, $action);
            $this->assertArrayHasKey('blockers', $entry, $action);
            $this->assertArrayHasKey('summary', $entry, $action);
        }
        $this->assertSame(['available', 'operation_id', 'original_status', 'captured_at', 'diff'], array_keys($detail['snapshot']));
        $this->assertFalse($detail['snapshot']['available']);
        $this->assertTrue($detail['actions']['rollback_completed']['allowed']);
        $this->assertSame('direct', $detail['actions']['rollback_completed']['summary']['commission']['source']);
        // Rollback removes the active commission, so the preview delta is negative.
        $this->assertSame(-3000, $detail['actions']['rollback_completed']['summary']['commission_delta_krw']);
        $this->assertSame('invalid_state', $detail['actions']['restore_completion']['reason_code']);
        $this->assertTrue($detail['actions']['void_completed']['allowed']);
        $this->assertTrue($detail['actions']['delete_with_effects']['allowed']);
        $this->assertSame('invalid_state', $detail['actions']['cancel']['reason_code']);
        $this->assertTrue($detail['can_rollback_completed']);

        $rollback = $workspace->previewAction($orderId, 'rollback_completed');
        $this->assertSame('rollback_completed', $rollback['action']);
        $this->assertSame($orderId, $rollback['order_id']);
        $this->assertTrue($rollback['allowed']);
        $this->assertSame(-3000, $rollback['summary']['commission_delta_krw']);

        app(OrderLifecycleGateway::class)->rollbackCompleted($orderId, $this->admin->id, '契约测试回退', null, $this->version($orderId), (string) Str::uuid(), 'test');
        $detailAfterRollback = $workspace->detail($orderId);
        $this->assertTrue($detailAfterRollback['snapshot']['available']);
        $this->assertSame('completed', $detailAfterRollback['snapshot']['original_status']);
        $this->assertSame([], $detailAfterRollback['snapshot']['diff']['changed_fields']);
        $this->assertTrue($detailAfterRollback['actions']['restore_completion']['allowed']);
        $this->assertTrue($detailAfterRollback['actions']['complete_existing']['allowed']);
        $this->assertSame('invalid_state', $detailAfterRollback['actions']['rollback_completed']['reason_code']);
        $this->assertSame('invalid_state', $detailAfterRollback['actions']['reopen']['reason_code']);
        $restorePreview = $workspace->previewAction($orderId, 'restore_completion');
        $this->assertSame('restore_completion', $restorePreview['action']);
        $this->assertTrue($restorePreview['allowed']);
        $this->assertSame('2026-12-05', $restorePreview['summary']['occurred_on_expected']);
        $this->assertSame(3000, $restorePreview['summary']['expected_commission_krw']);

        // Deleting the rolled-back pending order keeps the snapshot and allows restore_original.
        app(OrderLifecycleGateway::class)->deleteWithEffects(new OrderActionData(
            orderId: $orderId,
            expectedVersion: $this->version($orderId),
            requestId: (string) Str::uuid(),
            reasonCode: 'misentry',
            reason: '回退后整单删除',
            actorId: $this->admin->id,
            ipAddress: null,
        ));
        $trashedDetail = $workspace->detail($orderId);
        $this->assertTrue($trashedDetail['actions']['restore_original']['allowed']);
        $this->assertTrue($trashedDetail['actions']['restore']['allowed']);
        $this->assertSame('invalid_state', $workspace->previewAction($orderId, 'restore_completion')['reason_code']);
        $originalPreview = $workspace->previewAction($orderId, 'restore_original');
        $this->assertSame('restore_original', $originalPreview['action']);
        $this->assertTrue($originalPreview['allowed']);
        $this->assertTrue($originalPreview['snapshot']['available']);
    }

    // ------------------------------------------------------------------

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
            reason: '访问测试费率',
            actorId: $this->admin->id,
            ipAddress: null,
        );
    }

    private function agent(): Agent
    {
        $typeId = (int) AgentTypeCode::query()->where('code', 'JG')->value('id');
        $agent = Agent::query()->create([
            'agent_type_code_id' => $typeId,
            'code' => 'LIFE-ACCESS-AGENT',
            'name' => '访问测试代理商',
            'cooperation_started_on' => '2026-01-01',
            'cooperation_status' => 'active',
        ]);
        $system = PolicySystem::query()->firstOrCreate(['name' => '访问测试政策'], ['is_active' => true]);
        $grade = PolicyGrade::query()->firstOrCreate(
            ['policy_system_id' => $system->id, 'name' => '访问测试等级'],
            ['sort_order' => 1, 'is_active' => true],
        );
        AgentGradeAssignment::query()->firstOrCreate(
            ['agent_id' => $agent->id, 'effective_month' => '2026-01-01'],
            ['policy_grade_id' => $grade->id, 'reason' => '访问测试'],
        );
        CommissionRule::query()->firstOrCreate(
            ['policy_grade_id' => $grade->id, 'institution_id' => $this->institution->id, 'effective_month' => '2026-01-01'],
            ['rate_bps' => 1000, 'is_active' => true],
        );

        return $agent;
    }

    /** @return array{0: int, 1: int} */
    private function registerAgentOrdersFor(Agent $agent, User $owner): array
    {
        $arrivedStatus = CustomerStatus::query()->where('key', 'arrived')->firstOrFail();
        $customer = Customer::query()->create([
            'code' => 'LIFE-ACC-001',
            'name' => '访问测试客户',
            'source_type' => 'agent',
            'source_agent_id' => $agent->id,
            'owner_id' => $owner->id,
            'current_status_id' => $arrivedStatus->id,
            'arrived_at' => CarbonImmutable::parse('2026-12-05 10:00:00'),
        ]);
        $appointment = Appointment::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institution->id,
            'owner_id' => $owner->id,
            'status' => 'arrived',
            'arrived_at' => CarbonImmutable::parse('2026-12-05 10:00:00'),
            'scheduled_at' => CarbonImmutable::parse('2026-12-05 10:00:00'),
        ]);
        $completedId = app(CompletedOrderRegistrar::class)->register(new CompletedOrderRegistrationData(
            customerId: (int) $customer->id,
            institutionId: $this->institution->id,
            agentId: (int) $agent->id,
            items: [new CompletedOrderItemData('代理商项目', 100000)],
            occurredOn: CarbonImmutable::parse('2026-12-05'),
            actorId: $this->admin->id,
            ipAddress: null,
            ownerId: $owner->id,
            source: 'lifecycle_test',
            evidence: [new OrderEvidenceUploadData('communication_screenshot', '凭证.png', 'image/png', 'bytes')],
            requireArrived: true,
            requireEvidence: true,
            appointmentId: (int) $appointment->id,
        ));
        $pending = Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institution->id,
            'appointment_id' => $appointment->id,
            'source_type' => 'agent',
            'agent_id' => $agent->id,
            'project_name' => '待完成代理商项目',
            'amount_krw' => 50000,
            'status' => 'pending',
            'owner_id' => $owner->id,
        ]);

        return [$completedId, (int) $pending->id];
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
            'code' => 'LIFE-ACC-D-'.$this->sequence,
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
            evidence: [new OrderEvidenceUploadData('communication_screenshot', '凭证.png', 'image/png', 'bytes')],
            requireArrived: true,
            requireEvidence: true,
            appointmentId: (int) $appointment->id,
        ));
    }

    private function pendingOrder(Customer $customer, Appointment $appointment): Order
    {
        return Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institution->id,
            'appointment_id' => $appointment->id,
            'source_type' => $customer->source_type,
            'agent_id' => null,
            'project_name' => '待完成项目',
            'amount_krw' => 100000,
            'status' => 'pending',
            'owner_id' => $this->admin->id,
        ]);
    }
}
