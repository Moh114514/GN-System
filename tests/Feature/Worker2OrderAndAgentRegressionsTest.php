<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Agent\Application\Services\AgentConfigurationCoordinator;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\Agent\Infrastructure\Models\PolicyGrade;
use App\Modules\Agent\Infrastructure\Models\PolicySystem;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use App\Modules\Auth\Infrastructure\Models\BusinessGroup;
use App\Modules\Config\Infrastructure\Models\Institution;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Customer\Infrastructure\Models\CustomerStatus;
use App\Modules\Customer\Infrastructure\Models\DirectCustomerChannel;
use App\Modules\Customer\Presentation\Livewire\CustomerOverview;
use App\Modules\Order\Application\Contracts\OrderLifecycleGateway;
use App\Modules\Order\Application\Contracts\OrderRegistrationDraftGateway;
use App\Modules\Order\Application\Data\OrderUpdateData;
use App\Modules\Order\Application\Services\OrderManagementWorkspace;
use App\Modules\Order\Infrastructure\Models\Appointment;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Order\Presentation\Livewire\CustomerOrderRegistration;
use App\Modules\Order\Presentation\Livewire\CustomerOrders;
use App\Modules\Order\Presentation\Livewire\InstitutionReturnCenter;
use App\Modules\Order\Presentation\Livewire\OrderCenter;
use App\Modules\Order\Presentation\Livewire\OrderRecycleBin;
use App\Modules\Settlement\Infrastructure\Models\AgentCommissionOverride;
use App\Modules\Settlement\Infrastructure\Models\CommissionRule;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

final class Worker2OrderAndAgentRegressionsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Institution $institution;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-08-01 10:00:00');
        Storage::fake('local');
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $this->admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->institution = Institution::query()->firstOrFail();
        Auth::login($this->admin);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_f1_07_agent_configuration_displays_inactive_institution_name_instead_of_all_institutions(): void
    {
        $inactive = Institution::query()->create([
            'code' => 'INACT-01',
            'name' => '已停用测试机构',
            'is_active' => false,
        ]);
        $type = AgentTypeCode::query()->where('code', 'JG')->firstOrFail();
        $system = PolicySystem::query()->create(['name' => '测试政策体系', 'is_active' => true]);
        $grade = PolicyGrade::query()->create([
            'policy_system_id' => $system->id,
            'name' => '一级',
            'sort_order' => 1,
            'is_active' => true,
        ]);
        $agent = Agent::query()->create([
            'agent_type_code_id' => $type->id,
            'code' => 'AGT-F107',
            'name' => '机构停用测试代理',
            'cooperation_status' => 'active',
            'cooperation_started_on' => '2026-01-01',
        ]);
        CommissionRule::query()->create([
            'policy_grade_id' => $grade->id,
            'institution_id' => $inactive->id,
            'rate_bps' => 1200,
            'effective_month' => '2026-01-01',
            'is_active' => true,
        ]);
        AgentCommissionOverride::query()->create([
            'agent_id' => $agent->id,
            'institution_id' => $inactive->id,
            'rate_bps' => 1500,
            'effective_from' => '2026-01-01',
            'reason' => '停用机构历史特批',
            'approved_by' => $this->admin->id,
        ]);
        AgentCommissionOverride::query()->create([
            'agent_id' => $agent->id,
            'institution_id' => null,
            'rate_bps' => 900,
            'effective_from' => '2026-02-01',
            'reason' => '全机构特批',
            'approved_by' => $this->admin->id,
        ]);

        $state = app(AgentConfigurationCoordinator::class)->state();
        $this->assertNotContains($inactive->id, array_column($state['institutions'], 'id'));
        $expectedLabel = '已停用测试机构'.__('config.agent.inactive_institution_suffix');
        $this->assertSame($expectedLabel, $state['institution_names'][$inactive->id]);

        $this->get(route('agent-configuration.index'))
            ->assertOk()
            ->assertSee($expectedLabel)
            ->assertSee('停用机构历史特批')
            ->assertSee('全机构特批');
    }

    public function test_f1_02_order_recycle_bin_branches_source_label_for_direct_and_agent_orders(): void
    {
        $channel = DirectCustomerChannel::query()->firstOrFail();
        $directCustomer = Customer::query()->create([
            'code' => 'DIR-F102',
            'name' => '直客回收站测试',
            'source_type' => 'direct',
            'direct_channel_id' => $channel->id,
            'owner_id' => $this->admin->id,
        ]);
        $directOrder = Order::query()->create([
            'customer_id' => $directCustomer->id,
            'institution_id' => $this->institution->id,
            'source_type' => 'direct',
            'agent_id' => null,
            'owner_id' => $this->admin->id,
            'project_name' => '直客已删除项目',
            'amount_krw' => 100000,
            'status' => 'cancelled',
        ]);
        $directOrder->delete();

        $type = AgentTypeCode::query()->where('code', 'JG')->firstOrFail();
        $agent = Agent::query()->create([
            'agent_type_code_id' => $type->id,
            'code' => 'AGT-F102',
            'name' => '代理商回收站',
            'cooperation_status' => 'active',
            'cooperation_started_on' => '2026-01-01',
        ]);
        $agentCustomer = Customer::query()->create([
            'code' => 'CUS-F102',
            'name' => '代理客户回收站测试',
            'source_type' => 'agent',
            'source_agent_id' => $agent->id,
            'owner_id' => $this->admin->id,
        ]);
        $agentOrder = Order::query()->create([
            'customer_id' => $agentCustomer->id,
            'institution_id' => $this->institution->id,
            'source_type' => 'agent',
            'agent_id' => $agent->id,
            'owner_id' => $this->admin->id,
            'project_name' => '代理已删除项目',
            'amount_krw' => 200000,
            'status' => 'cancelled',
        ]);
        $agentOrder->delete();

        Livewire::test(OrderRecycleBin::class)
            ->assertSee(__('orders.sources.direct').' · '.$channel->name)
            ->assertSee(__('orders.sources.agent').' · '.$agent->name);
    }

    public function test_f1_04_institution_return_center_shows_evidence_hint_and_array_errors(): void
    {
        Livewire::test(InstitutionReturnCenter::class)
            ->assertSee('data-test="institution-return-evidence-hint"', false)
            ->assertSee(__('orders.institution_return.evidence_hint'))
            ->set('institutionId', (string) $this->institution->id)
            ->call('uploadReturn')
            ->assertHasErrors(['communicationScreenshots', 'settlementReceipts'])
            ->assertSee(__('orders.errors.order_evidence_required'));
    }

    public function test_f1_18_customer_order_registration_hides_save_draft_and_skips_latest_open_without_permission(): void
    {
        $channel = DirectCustomerChannel::query()->firstOrFail();
        $customer = Customer::query()->create([
            'code' => 'DIR-F118',
            'name' => '无草稿权限客户',
            'source_type' => 'direct',
            'direct_channel_id' => $channel->id,
            'owner_id' => $this->admin->id,
        ]);
        Appointment::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institution->id,
            'status' => 'arrived',
            'scheduled_at' => CarbonImmutable::now()->subHour(),
            'arrived_at' => CarbonImmutable::now(),
        ]);

        $permissions = app(PermissionManagementGateway::class);
        $roleId = $permissions->saveRole(
            null,
            'direct_order_no_draft',
            '无草稿权限直客角色',
            '',
            [
                'direct.customers.view' => ['own'],
                'direct.orders.view' => ['own'],
                'direct.orders.create' => ['own'],
            ],
            '无草稿权限',
            $this->admin->id,
        );
        $user = User::factory()->create();
        $permissions->assignRoles($user->id, [$roleId], '测试', $this->admin->id, $user->fresh()->permission_version);
        $customer->update(['owner_id' => $user->id]);

        $mockDrafts = Mockery::mock(OrderRegistrationDraftGateway::class);
        $mockDrafts->shouldNotReceive('latestOpen');
        $this->app->instance(OrderRegistrationDraftGateway::class, $mockDrafts);

        $this->actingAs($user);
        Livewire::test(CustomerOrderRegistration::class, ['customerId' => $customer->id])
            ->assertSet('canManageDrafts', false)
            ->assertDontSee(__('orders.registration.save_draft'));
    }

    public function test_f1_21_update_pending_forwards_request_id_and_reason_code(): void
    {
        $channel = DirectCustomerChannel::query()->firstOrFail();
        $customer = Customer::query()->create([
            'code' => 'DIR-F121',
            'name' => '编辑转发测试客户',
            'source_type' => 'direct',
            'direct_channel_id' => $channel->id,
            'owner_id' => $this->admin->id,
        ]);
        $order = Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institution->id,
            'source_type' => 'direct',
            'agent_id' => null,
            'owner_id' => $this->admin->id,
            'project_name' => '初始项目',
            'amount_krw' => 50000,
            'status' => 'pending',
        ]);

        $captured = null;
        $mockLifecycle = Mockery::mock(OrderLifecycleGateway::class);
        $mockLifecycle->shouldReceive('updatePending')
            ->once()
            ->with(Mockery::on(function (OrderUpdateData $data) use (&$captured): bool {
                $captured = $data;

                return $data->requestId === 'req-f121-uuid' && $data->reasonCode === 'input_error';
            }), $this->admin->id, '127.0.0.1')
            ->andReturn($order->id);
        $this->app->instance(OrderLifecycleGateway::class, $mockLifecycle);

        app(OrderManagementWorkspace::class)->updatePending(new OrderUpdateData(
            orderId: $order->id,
            institutionId: $this->institution->id,
            agentId: null,
            projectName: '修改后项目',
            amountKrw: 60000,
            translatorName: null,
            notes: null,
            treatmentProjectId: null,
            translatorLanguageId: null,
            translatorLanguageName: null,
            reason: '修正输入',
            requestId: 'req-f121-uuid',
            reasonCode: 'input_error',
        ), $this->admin->id, '127.0.0.1');

        $this->assertNotNull($captured);
        $this->assertSame('req-f121-uuid', $captured->requestId);
        $this->assertSame('input_error', $captured->reasonCode);
    }

    public function test_f1_12_order_center_filters_by_business_group_and_clears_on_agent_filter(): void
    {
        $groupA = BusinessGroup::query()->create(['code' => 'BG-A', 'name' => '组A', 'is_active' => true]);
        $groupB = BusinessGroup::query()->create(['code' => 'BG-B', 'name' => '组B', 'is_active' => true]);
        $type = AgentTypeCode::query()->where('code', 'JG')->firstOrFail();
        $agent = Agent::query()->create([
            'agent_type_code_id' => $type->id,
            'code' => 'AGT-F112',
            'name' => '业务组测试代理',
            'cooperation_status' => 'active',
            'cooperation_started_on' => '2026-01-01',
        ]);
        $customer = Customer::query()->create([
            'code' => 'CUS-F112',
            'name' => '业务组测试客户',
            'source_type' => 'agent',
            'source_agent_id' => $agent->id,
            'owner_id' => $this->admin->id,
        ]);
        Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institution->id,
            'source_type' => 'agent',
            'agent_id' => $agent->id,
            'owner_id' => $this->admin->id,
            'project_name' => '组A订单',
            'amount_krw' => 100000,
            'status' => 'completed',
            'business_attribution_snapshot' => ['business_group' => ['business_group_id' => $groupA->id]],
        ]);
        Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institution->id,
            'source_type' => 'agent',
            'agent_id' => $agent->id,
            'owner_id' => $this->admin->id,
            'project_name' => '组B订单',
            'amount_krw' => 200000,
            'status' => 'completed',
            'business_attribution_snapshot' => ['business_group' => ['business_group_id' => $groupB->id]],
        ]);

        $component = Livewire::withQueryParams(['businessGroupFilter' => (string) $groupA->id])
            ->test(OrderCenter::class)
            ->assertSee('组A订单')
            ->assertDontSee('组B订单');

        $component->set('agentFilter', (string) $agent->id)
            ->assertSet('businessGroupFilter', '');

        $component->set('businessGroupFilter', (string) $groupB->id)
            ->assertSee('组B订单')
            ->assertDontSee('组A订单')
            ->call('clearFilters')
            ->assertSet('businessGroupFilter', '');
    }

    public function test_f1_30_customer_orders_back_link_matches_customer_source_type(): void
    {
        $channel = DirectCustomerChannel::query()->firstOrFail();
        $directCustomer = Customer::query()->create([
            'code' => 'DIR-F130',
            'name' => '直客订单返回测试',
            'source_type' => 'direct',
            'direct_channel_id' => $channel->id,
            'owner_id' => $this->admin->id,
        ]);
        $type = AgentTypeCode::query()->where('code', 'JG')->firstOrFail();
        $agent = Agent::query()->create([
            'agent_type_code_id' => $type->id,
            'code' => 'AGT-F130',
            'name' => '代理返回测试',
            'cooperation_status' => 'active',
            'cooperation_started_on' => '2026-01-01',
        ]);
        $agentCustomer = Customer::query()->create([
            'code' => 'CUS-F130',
            'name' => '代理客户订单返回测试',
            'source_type' => 'agent',
            'source_agent_id' => $agent->id,
            'owner_id' => $this->admin->id,
        ]);

        Livewire::test(CustomerOrders::class, ['customer' => $directCustomer->id])
            ->assertSee('href="'.route('direct-customers.show', $directCustomer->id).'"', false);

        Livewire::test(CustomerOrders::class, ['customer' => $agentCustomer->id])
            ->assertSee('href="'.route('customers.show', $agentCustomer->id).'"', false);
    }

    public function test_gn_89_customer_overview_disables_reminder_links_without_reminder_permission(): void
    {
        $permissions = app(PermissionManagementGateway::class);
        $roleId = $permissions->saveRole(
            null,
            'cust_only_no_rem',
            '仅客户无提醒',
            '',
            ['offline.customers.view' => ['organization_read']],
            '无提醒查看权',
            $this->admin->id,
        );
        $user = User::factory()->create();
        $permissions->assignRoles($user->id, [$roleId], '测试', $this->admin->id, $user->fresh()->permission_version);

        Livewire::actingAs($user)->test(CustomerOverview::class)
            ->assertSee('data-test="customer-overview-pending-followups"', false)
            ->assertSee('data-test="customer-overview-today-tasks"', false)
            ->assertDontSee('href="'.route('reminders.index').'"', false);
    }

    public function test_gn_10_registration_shows_missing_permission_notices_and_disables_unavailable_submit_buttons(): void
    {
        $type = AgentTypeCode::query()->where('code', 'JG')->firstOrFail();
        $agent = Agent::query()->create([
            'agent_type_code_id' => $type->id,
            'code' => 'AGT-GN10',
            'name' => '权限提示代理',
            'cooperation_status' => 'active',
            'cooperation_started_on' => '2026-01-01',
        ]);
        $permissions = app(PermissionManagementGateway::class);
        $roleId = $permissions->saveRole(
            null,
            'create_order_no_upload',
            '建单无上传',
            '',
            [
                'offline.customers.view' => ['own'],
                'offline.orders.create' => ['own'],
            ],
            '无凭证与回传上传权',
            $this->admin->id,
        );
        $user = User::factory()->create();
        $permissions->assignRoles($user->id, [$roleId], '测试', $this->admin->id, $user->fresh()->permission_version);

        $arrivedStatus = CustomerStatus::query()->where('key', 'arrived')->firstOrFail();
        $customer = Customer::query()->create([
            'code' => 'CUS-GN10',
            'name' => '建单权限客户',
            'source_type' => 'agent',
            'source_agent_id' => $agent->id,
            'owner_id' => $user->id,
            'current_status_id' => $arrivedStatus->id,
        ]);
        Appointment::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institution->id,
            'scheduled_at' => CarbonImmutable::now()->subHour(),
            'arrived_at' => CarbonImmutable::now()->subMinutes(30),
            'status' => 'arrived',
            'owner_id' => $user->id,
        ]);

        Livewire::actingAs($user)->test(CustomerOrderRegistration::class, ['customerId' => $customer->id])
            ->assertSee('data-test="missing-evidence-permission-notice"', false)
            ->assertSee('data-test="missing-return-permission-notice"', false)
            ->assertSee(__('orders.registration.missing_evidence_permission'))
            ->assertSee(__('orders.registration.missing_return_permission'));
    }
}
