<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Contracts\UserManagementGateway;
use App\Modules\Auth\Application\Data\AccessContext;
use App\Modules\Auth\Domain\UserRole;
use App\Modules\Config\Infrastructure\Models\Institution;
use App\Modules\Customer\Application\Contracts\CustomerOrderReferenceReader;
use App\Modules\Customer\Application\Data\CustomerProfileData;
use App\Modules\Customer\Application\Services\CustomerProfileManager;
use App\Modules\Customer\Application\Services\CustomerTransferManager;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Customer\Infrastructure\Models\CustomerStatus;
use App\Modules\Order\Application\Contracts\DailyOrderGateway;
use App\Modules\Order\Application\Contracts\OrderLifecycleGateway;
use App\Modules\Order\Application\Data\CompletedOrderItemData;
use App\Modules\Order\Application\Data\CompletedOrderRegistrationData;
use App\Modules\Order\Application\Data\DailyOrderData;
use App\Modules\Order\Application\Data\OrderUpdateData;
use App\Modules\Order\Application\Services\CompletedOrderRegistrar;
use App\Modules\Order\Application\Services\CustomerOrderRegistrationWorkspace;
use App\Modules\Order\Application\Services\DailyOrderWorkspace;
use App\Modules\Order\Application\Services\OrderManagementWorkspace;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Report\Application\Services\InstitutionMonthlySalesService;
use App\Modules\Report\Application\Services\ReportSearch;
use App\Modules\Settlement\Application\Contracts\DirectCommissionConfigurationGateway;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DirectCustomerOrderCommissionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $manager;

    private User $otherManager;

    private Institution $institution;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $this->admin = User::factory()->superAdmin()->withTwoFactor()->create(['name' => '直客提成超管']);
        $this->manager = User::factory()->create(['name' => '直客负责人 A', 'role' => UserRole::DirectCustomerManager]);
        $this->otherManager = User::factory()->create(['name' => '直客负责人 B', 'role' => UserRole::DirectCustomerManager]);
        $this->institution = Institution::query()->firstOrFail();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_completed_direct_order_uses_customer_owner_and_preserves_owner_and_rate_snapshots(): void
    {
        $this->actingAs($this->admin);
        $this->saveRate(300, '2026-09-20');
        $customerId = $this->createArrivedCustomer($this->manager, '直客提成客户 A', '2026-09-20');

        $firstOrderId = $this->register($customerId, 100000, '2026-09-20');
        $this->assertDatabaseHas('orders', [
            'id' => $firstOrderId,
            'source_type' => 'direct',
            'agent_id' => null,
            'owner_id' => $this->manager->id,
        ]);
        $firstCommission = DB::table('direct_order_commissions')->where('order_id', $firstOrderId)->first();
        $this->assertNotNull($firstCommission);
        $this->assertSame($this->manager->id, (int) $firstCommission->owner_id);
        $this->assertSame(300, (int) $firstCommission->rate_bps);
        $this->assertSame(3000, (int) $firstCommission->commission_amount_krw);

        app(CustomerTransferManager::class)->direct($customerId, $this->otherManager->id, '负责人交接', $this->admin, null);
        $this->resetAsArrived($customerId, '2026-09-21');
        $this->saveRate(500, '2026-09-21');
        $secondOrderId = $this->register($customerId, 200000, '2026-09-21');

        $this->assertDatabaseHas('direct_order_commissions', [
            'order_id' => $firstOrderId,
            'owner_id' => $this->manager->id,
            'rate_bps' => 300,
            'commission_amount_krw' => 3000,
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('direct_order_commissions', [
            'order_id' => $secondOrderId,
            'owner_id' => $this->otherManager->id,
            'rate_bps' => 500,
            'commission_amount_krw' => 10000,
            'status' => 'active',
        ]);
    }

    public function test_direct_team_overview_aggregates_monthly_sales_and_scopes_owner_drilldown(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-30 12:00:00', 'Asia/Shanghai'));
        $this->actingAs($this->admin);
        $this->saveRate(300, '2026-09-01');
        $firstCustomer = $this->createArrivedCustomer($this->manager, '线上团队客户 A', '2026-09-10');
        $this->register($firstCustomer, 100000, '2026-09-10');
        $secondCustomer = $this->createArrivedCustomer($this->otherManager, '线上团队客户 B', '2026-09-11');
        $this->register($secondCustomer, 200000, '2026-09-11');

        $this->get(route('direct-team-overview.index', ['month' => '2026-09']))
            ->assertOk()
            ->assertSee('线上团队概览')
            ->assertSee('直客负责人 A')
            ->assertSee('直客负责人 B')
            ->assertSee('300,000')
            ->assertSee('2')
            ->assertSee('href="'.e(route('orders.index', [
                'sourceTypeFilter' => 'direct',
                'ownerIdFilter' => $this->manager->id,
                'statusFilter' => 'completed',
                'dateField' => 'occurred_on',
                'dateFrom' => '2026-09-01',
                'dateTo' => '2026-09-30',
            ])).'"', false)
            ->assertSee('返回客户管理')
            ->assertSee('href="'.route('direct-customers.index').'"', false);

        $this->actingAs($this->manager)->get(route('direct-team-overview.index', ['month' => '2026-09']))
            ->assertOk()
            ->assertSee('直客负责人 A')
            ->assertDontSee('直客负责人 B')
            ->assertSee('100,000');

        $this->get(route('direct-team-overview.index', ['month' => '2026-09', 'ownerId' => $this->otherManager->id]))
            ->assertNotFound();
    }

    public function test_direct_commission_monthly_summary_uses_snapshots_and_is_scoped_to_manager(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-20 12:00:00', 'Asia/Shanghai'));
        $this->actingAs($this->admin);
        $this->saveRate(300, '2026-09-01');
        $firstCustomer = $this->createArrivedCustomer($this->manager, '提成汇总客户 A1', '2026-09-10');
        $this->register($firstCustomer, 100000, '2026-09-10');
        $this->saveRate(500, '2026-09-21');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-25 12:00:00', 'Asia/Shanghai'));
        $secondCustomer = $this->createArrivedCustomer($this->manager, '提成汇总客户 A2', '2026-09-11');
        $this->register($secondCustomer, 200000, '2026-09-11');
        $otherCustomer = $this->createArrivedCustomer($this->otherManager, '提成汇总客户 B', '2026-09-12');
        $this->register($otherCustomer, 400000, '2026-09-12');

        $this->get(route('direct-commissions.index', ['month' => '2026-09']))
            ->assertOk()
            ->assertSee('负责人月度业绩')
            ->assertSee('多档')
            ->assertSee('直客负责人 A')
            ->assertSee('直客负责人 B')
            ->assertSee('700,000')
            ->assertSee('33,000')
            ->assertSee('订单提成明细')
            ->assertSee('href="'.route('direct-customers.index').'"', false);

        $this->actingAs($this->manager)->get(route('direct-commissions.index', ['month' => '2026-09']))
            ->assertOk()
            ->assertSee('直客负责人 A')
            ->assertDontSee('直客负责人 B')
            ->assertSee('300,000')
            ->assertSee('13,000')
            ->assertDontSee('400,000');

        $this->get(route('direct-commissions.index', ['month' => '2026-09', 'ownerId' => $this->otherManager->id]))
            ->assertNotFound();
    }

    public function test_direct_commission_is_voided_when_completed_order_is_rolled_back(): void
    {
        config(['order_lifecycle.recovery_enabled' => true]);
        $this->actingAs($this->admin);
        $this->saveRate(300, '2026-09-20');
        $customerId = $this->createArrivedCustomer($this->manager, '直客回退客户', '2026-09-20');
        $appointmentId = (int) DB::table('appointments')->where('customer_id', $customerId)->value('id');
        $orderId = $this->register($customerId, 100000, '2026-09-20', $appointmentId);

        app(OrderLifecycleGateway::class)
            ->rollbackCompleted($orderId, $this->admin->id, '金额复核', null, null, null, 'misentry');

        $this->assertDatabaseHas('direct_order_commissions', [
            'order_id' => $orderId,
            'status' => 'voided',
            'void_reason' => '金额复核',
        ]);
        $this->assertDatabaseHas('orders', ['id' => $orderId, 'status' => 'pending']);
    }

    public function test_actual_completion_time_selects_the_direct_commission_rate(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-23 14:30:00', 'Asia/Shanghai'));
        $this->actingAs($this->admin);
        $this->saveRate(300, '2026-09-20');
        $this->saveRate(500, '2026-09-22');
        $customerId = $this->createArrivedCustomer($this->manager, '按完成时点费率客户', '2026-09-20');

        $orderId = $this->register($customerId, 100000, '2026-09-20');

        $order = Order::query()->findOrFail($orderId);
        $this->assertSame('2026-09-20', $order->occurred_on->toDateString());
        $this->assertSame('2026-09-23 14:30:00', $order->completed_at?->format('Y-m-d H:i:s'));
        $this->assertSame('datetime', $order->completion_precision);
        $this->assertDatabaseHas('direct_order_commissions', [
            'order_id' => $orderId,
            'rate_bps' => 500,
            'commission_amount_krw' => 5000,
        ]);
    }

    public function test_direct_commission_preflight_uses_registration_time_instead_of_arrival_date(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-23 14:30:00', 'Asia/Shanghai'));
        $this->actingAs($this->admin);
        $this->saveRate(300, '2026-09-20');
        $this->saveRate(500, '2026-09-22');
        $customerId = $this->createArrivedCustomer($this->manager, '跨月登记费率预检查客户', '2026-09-20');

        $preview = app(CustomerOrderRegistrationWorkspace::class)->commissionPreview($customerId, $this->institution->id);

        $this->assertSame('direct', $preview['source_type']);
        $this->assertSame(500, $preview['rate_bps']);
        $this->assertSame('2026-09-22', $preview['effective_month']);
    }

    public function test_correcting_business_date_preserves_first_registration_time_for_direct_commission(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-23 14:30:00', 'Asia/Shanghai'));
        $this->actingAs($this->admin);
        $this->saveRate(300, '2026-09-20');
        $this->saveRate(500, '2026-09-22');
        $customerId = $this->createArrivedCustomer($this->manager, '业务日期更正客户', '2026-09-20');
        $orderId = $this->register($customerId, 100000, '2026-09-20');
        $order = Order::query()->findOrFail($orderId);
        $firstRegisteredAt = $order->completed_at?->format('Y-m-d H:i:s');

        app(OrderLifecycleGateway::class)->updatePending(new OrderUpdateData(
            orderId: $orderId,
            institutionId: (int) $order->institution_id,
            agentId: null,
            projectName: (string) $order->project_name,
            amountKrw: 200000,
            translatorName: $order->translator_name,
            notes: $order->notes,
            treatmentProjectId: null,
            translatorLanguageId: null,
            translatorLanguageName: null,
            occurredOn: CarbonImmutable::parse('2026-09-21'),
            items: [[
                'project_name' => (string) $order->project_name,
                'quantity' => '1',
                'unit_price_krw' => 200000,
                'amount_krw' => 200000,
            ]],
            reason: '更正消费日期与金额',
            expectedUpdatedAt: $order->updated_at?->format('Y-m-d H:i:s.u'),
        ), $this->admin->id, null);

        $order->refresh();
        $commission = DB::table('direct_order_commissions')
            ->where('order_id', $orderId)
            ->where('status', 'active')
            ->first();
        $this->assertSame('2026-09-21', $order->occurred_on?->toDateString());
        $this->assertSame($firstRegisteredAt, $order->completed_at?->format('Y-m-d H:i:s'));
        $this->assertNotNull($commission);
        $this->assertSame(500, (int) $commission->rate_bps);
        $this->assertSame(10000, (int) $commission->commission_amount_krw);
        $this->assertSame($this->manager->id, (int) $commission->owner_id);
    }

    public function test_order_correction_rejects_a_future_business_date(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-23 14:30:00', 'Asia/Shanghai'));
        $this->actingAs($this->admin);
        $this->saveRate(300, '2026-09-20');
        $customerId = $this->createArrivedCustomer($this->manager, '未来业务日期更正客户', '2026-09-20');
        $orderId = $this->register($customerId, 100000, '2026-09-20');
        $order = Order::query()->findOrFail($orderId);
        $items = $order->items()->orderBy('id')->get();

        try {
            app(OrderLifecycleGateway::class)->updatePending(new OrderUpdateData(
                orderId: $orderId,
                institutionId: $this->institution->id,
                agentId: null,
                projectName: $order->project_name,
                amountKrw: (int) $order->amount_krw,
                translatorName: $order->translator_name,
                notes: $order->notes,
                treatmentProjectId: $order->treatment_project_id,
                translatorLanguageId: null,
                translatorLanguageName: null,
                occurredOn: CarbonImmutable::parse('2026-09-24'),
                items: $items->map(static fn ($item): array => [
                    'project_name' => (string) $item->project_snapshot,
                    'treatment_project_id' => $item->treatment_project_id,
                    'specification' => $item->specification,
                    'quantity' => $item->quantity,
                    'unit_price_krw' => (int) $item->unit_price_krw,
                    'amount_krw' => (int) $item->amount_krw,
                    'notes' => $item->notes,
                ])->all(),
                reason: '拒绝未来业务日期',
                expectedUpdatedAt: $order->updated_at?->format('Y-m-d H:i:s.u'),
            ), $this->admin->id, null);
            $this->fail('A business date after the business clock must be rejected.');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.business_date_in_future'), $exception->getMessage());
        }

        $this->assertSame('2026-09-20', $order->fresh()->occurred_on?->toDateString());
    }

    public function test_daily_order_gateway_uses_business_clock_for_direct_completion_time(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-23 14:30:00', 'Asia/Shanghai'));
        $this->actingAs($this->admin);
        $this->saveRate(300, '2026-09-20');
        $this->saveRate(500, '2026-09-22');
        $customerId = $this->createArrivedCustomer($this->manager, '日常网关完成时间客户', '2026-09-20');

        $createCompletedId = app(DailyOrderGateway::class)->create(new DailyOrderData(
            customerId: $customerId,
            institutionId: $this->institution->id,
            agentId: null,
            projectName: '日常登记项目',
            amountKrw: 100000,
            status: 'completed',
            completedOn: CarbonImmutable::parse('2026-09-20', 'Asia/Shanghai'),
            translatorName: null,
            notes: null,
            ownerId: $this->manager->id,
            ipAddress: null,
        ));

        $createdOrder = Order::query()->findOrFail($createCompletedId);
        $this->assertSame('2026-09-20', $createdOrder->occurred_on?->toDateString());
        $this->assertSame('2026-09-23 14:30:00', $createdOrder->completed_at?->format('Y-m-d H:i:s'));
        $this->assertDatabaseHas('direct_order_commissions', [
            'order_id' => $createCompletedId,
            'rate_bps' => 500,
        ]);

        $pendingId = app(DailyOrderGateway::class)->create(new DailyOrderData(
            customerId: $customerId,
            institutionId: $this->institution->id,
            agentId: null,
            projectName: '日常补录项目',
            amountKrw: 200000,
            status: 'pending',
            completedOn: null,
            translatorName: null,
            notes: null,
            ownerId: $this->manager->id,
            ipAddress: null,
        ));
        app(DailyOrderGateway::class)->complete(
            $pendingId,
            CarbonImmutable::parse('2026-09-20', 'Asia/Shanghai'),
            $this->admin->id,
            null,
        );

        $completedOrder = Order::query()->findOrFail($pendingId);
        $this->assertSame('2026-09-20', $completedOrder->occurred_on?->toDateString());
        $this->assertSame('2026-09-23 14:30:00', $completedOrder->completed_at?->format('Y-m-d H:i:s'));
        $this->assertDatabaseHas('direct_order_commissions', [
            'order_id' => $pendingId,
            'rate_bps' => 500,
        ]);
    }

    public function test_backdated_rate_closes_at_the_next_existing_rate(): void
    {
        $this->actingAs($this->admin);
        $this->saveRate(500, '2026-10-01');
        $this->saveRate(300, '2026-09-01');

        $this->assertDatabaseHas('direct_commission_rates', [
            'effective_from' => '2026-09-01',
            'effective_until' => '2026-09-30',
        ]);
        $this->assertDatabaseHas('direct_commission_rates', [
            'effective_from' => '2026-10-01',
            'effective_until' => null,
        ]);
    }

    public function test_direct_order_visibility_follows_current_customer_owner_after_transfer(): void
    {
        $this->actingAs($this->admin);
        $this->saveRate(300, '2026-09-20');
        $customerId = $this->createArrivedCustomer($this->manager, '转移后历史订单客户', '2026-09-20');
        $orderId = $this->register($customerId, 100000, '2026-09-20');
        app(CustomerTransferManager::class)->direct($customerId, $this->otherManager->id, '负责人交接', $this->admin, null);

        $this->actingAs($this->manager)->get(route('orders.show', $orderId))->assertNotFound();
        $this->assertContains($customerId, app(CustomerOrderReferenceReader::class)->directCustomerIdsForOwner($this->otherManager->id));
        $this->actingAs($this->otherManager);
        $this->assertSame(1, app(OrderManagementWorkspace::class)->paginate([], 20)->total());
        $detail = app(OrderManagementWorkspace::class)->detail($orderId);
        $this->assertSame($customerId, $detail['customer']['id']);
        $this->assertFalse($detail['financial']['commission_visible']);
        $this->assertNull($detail['financial']['commission']);
        $this->get(route('orders.show', $orderId))
            ->assertOk()
            ->assertDontSee(__('orders.detail.direct_commission_description'))
            ->assertDontSee('3,000');

        $this->actingAs($this->admin);
        $adminDetail = app(OrderManagementWorkspace::class)->detail($orderId);
        $this->assertTrue($adminDetail['financial']['commission_visible']);
        $this->assertSame(3000, $adminDetail['financial']['commission']['amount_krw']);
        $this->get(route('orders.show', $orderId))
            ->assertOk()
            ->assertDontSee('<h3 class="font-semibold">'.__('orders.detail.direct_commission_title').'</h3>', false)
            ->assertDontSee('3,000')
            ->assertDontSee(__('orders.values.unknown_agent'))
            ->assertSee(__('orders.fields.expected_settlement_date'))
            ->assertSee('2026-10-10');
        $this->assertDatabaseHas('direct_order_commissions', [
            'order_id' => $orderId,
            'owner_id' => $this->manager->id,
            'status' => 'active',
        ]);
        $this->actingAs($this->otherManager);
        $this->expectException(AuthorizationException::class);
        app(InstitutionMonthlySalesService::class)->summary('2026-09');
    }

    public function test_customer_orders_hides_historical_direct_commission_after_owner_transfer(): void
    {
        $this->actingAs($this->admin);
        $this->saveRate(300, '2026-09-20');
        $customerId = $this->createArrivedCustomer($this->manager, '客户订单佣金隔离客户', '2026-09-20');
        $orderId = $this->register($customerId, 100000, '2026-09-20');
        app(CustomerTransferManager::class)->direct($customerId, $this->otherManager->id, '负责人交接', $this->admin, null);

        $this->actingAs($this->otherManager);
        $this->get(route('customers.orders', $customerId))
            ->assertOk()
            ->assertDontSee('3,000')
            ->assertDontSee('3.00%');
        $newOwnerContext = app(DailyOrderWorkspace::class)->context($customerId);
        $this->assertNull($newOwnerContext['orders'][0]['commissionAmountKrw']);
        $this->assertNull($newOwnerContext['orders'][0]['commissionRateBps']);

        $this->actingAs($this->manager);
        $this->get(route('customers.orders', $customerId))->assertNotFound();

        $this->actingAs($this->admin);
        $adminContext = app(DailyOrderWorkspace::class)->context($customerId);
        $this->assertSame(3000, $adminContext['orders'][0]['commissionAmountKrw']);
        $this->assertSame(300, $adminContext['orders'][0]['commissionRateBps']);
        $this->assertDatabaseHas('direct_order_commissions', [
            'order_id' => $orderId,
            'owner_id' => $this->manager->id,
            'status' => 'active',
        ]);
    }

    public function test_role_change_is_rejected_while_user_still_owns_direct_customers(): void
    {
        $this->actingAs($this->admin);
        $this->createArrivedCustomer($this->manager, '角色保护客户', '2026-09-20');

        try {
            app(UserManagementGateway::class)->setRole(
                $this->manager->id,
                UserRole::CustomerService->value,
                $this->admin->id,
                null,
            );
            $this->fail('Role change should be rejected while direct customers remain assigned.');
        } catch (DomainException $exception) {
            $this->assertSame(__('auth.errors.user_role_has_direct_customers', ['count' => 1]), $exception->getMessage());
        }
        $this->assertDatabaseHas('users', ['id' => $this->manager->id, 'role' => UserRole::DirectCustomerManager->value]);
    }

    public function test_role_scoped_agent_filter_options_do_not_leak_metadata(): void
    {
        $firstAgent = Agent::query()->create([
            'agent_type_code_id' => AgentTypeCode::query()->firstOrFail()->id,
            'code' => 'FILTER-AGENT',
            'name' => '不可见代理商选项',
            'cooperation_status' => 'active',
        ]);
        Agent::query()->create([
            'agent_type_code_id' => $firstAgent->agent_type_code_id,
            'code' => 'FILTER-OTHER',
            'name' => '另一代理商',
            'cooperation_status' => 'active',
        ]);
        $this->actingAs($this->manager);

        $this->assertSame([], app(OrderManagementWorkspace::class)->options()['agents']);
        $this->assertSame([], app(ReportSearch::class)->options()['agents']);
        $this->get(route('orders.index'))->assertOk()->assertDontSee('不可见代理商选项');
        $this->get(route('reports.search'))->assertOk()->assertDontSee('不可见代理商选项');

        Customer::query()->create([
            'code' => 'FILTER-CUSTOMER',
            'name' => '客服负责客户',
            'source_type' => 'agent',
            'source_agent_id' => $firstAgent->id,
            'owner_id' => $this->manager->id,
        ]);
        $customerServiceContext = new AccessContext(
            userId: $this->manager->id,
            role: 'employee',
            businessGroupIds: [1],
            agentIds: [$firstAgent->id, (int) Agent::query()->where('code', 'FILTER-OTHER')->value('id')],
            groupUserIds: [$this->manager->id],
            permissions: [
                'offline.customers.view' => [['scopes' => ['own'], 'source' => 'role:customer_service']],
                'reports.query' => [['scopes' => ['own'], 'source' => 'role:customer_service']],
            ],
            businessRoles: [UserRole::CustomerService->value],
        );
        app(AccessContextResolver::class)->using($customerServiceContext, function (): void {
            $this->assertSame(['FILTER-AGENT'], array_column(app(OrderManagementWorkspace::class)->options()['agents'], 'code'));
            $this->assertSame(
                [],
                app(ReportSearch::class)->options()['agents'],
            );
        });
    }

    private function saveRate(int $rateBps, string $effectiveFrom): void
    {
        app(DirectCommissionConfigurationGateway::class)->saveRate(
            rateBps: $rateBps,
            effectiveFrom: CarbonImmutable::parse($effectiveFrom),
            effectiveUntil: null,
            reason: 'PR3 验收规则',
            actorId: $this->admin->id,
            ipAddress: null,
        );
    }

    private function register(int $customerId, int $amountKrw, string $occurredOn, ?int $appointmentId = null): int
    {
        return app(CompletedOrderRegistrar::class)->register(new CompletedOrderRegistrationData(
            customerId: $customerId,
            institutionId: $this->institution->id,
            agentId: null,
            items: [new CompletedOrderItemData('皮肤管理', $amountKrw)],
            occurredOn: CarbonImmutable::parse($occurredOn),
            actorId: $this->admin->id,
            ipAddress: null,
            ownerId: null,
            source: 'pr3_test',
            appointmentId: $appointmentId,
        ));
    }

    private function createArrivedCustomer(User $owner, string $name, string $arrivedOn): int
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
                notes: 'PR3 直客提成测试',
                sourceType: 'direct',
                directChannelId: $channelId,
            ),
            institutionId: $this->institution->id,
            arrivalAt: CarbonImmutable::parse($arrivedOn.' 10:00'),
            translatorName: null,
            actorId: $this->admin->id,
            ownerId: $owner->id,
            confirmedCode: $manager->previewDirectCode(),
            automaticCode: true,
            ipAddress: null,
        );
        $this->resetAsArrived($customerId, $arrivedOn);

        return $customerId;
    }

    private function resetAsArrived(int $customerId, string $arrivedOn): void
    {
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
    }
}
