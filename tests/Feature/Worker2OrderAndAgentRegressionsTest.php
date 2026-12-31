<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Agent\Application\Services\AgentConfigurationCoordinator;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentBusinessGroupAssignment;
use App\Modules\Agent\Infrastructure\Models\AgentGradeAssignment;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\Agent\Infrastructure\Models\PolicyGrade;
use App\Modules\Agent\Infrastructure\Models\PolicySystem;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use App\Modules\Auth\Infrastructure\Models\BusinessGroup;
use App\Modules\Auth\Infrastructure\Models\BusinessGroupMembership;
use App\Modules\Config\Infrastructure\Models\Institution;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Customer\Infrastructure\Models\CustomerStatus;
use App\Modules\Customer\Infrastructure\Models\DirectCustomerChannel;
use App\Modules\Customer\Presentation\Livewire\CustomerOverview;
use App\Modules\Order\Application\Contracts\OrderLifecycleGateway;
use App\Modules\Order\Application\Contracts\OrderRegistrationDraftGateway;
use App\Modules\Order\Application\Data\OrderUpdateData;
use App\Modules\Order\Application\Services\InstitutionFormTemplateService;
use App\Modules\Order\Application\Services\OrderManagementWorkspace;
use App\Modules\Order\Infrastructure\Models\Appointment;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Order\Infrastructure\Models\OrderEvidenceFile;
use App\Modules\Order\Presentation\Livewire\CustomerOrderRegistration;
use App\Modules\Order\Presentation\Livewire\CustomerOrders;
use App\Modules\Order\Presentation\Livewire\InstitutionReturnCenter;
use App\Modules\Order\Presentation\Livewire\OrderCenter;
use App\Modules\Order\Presentation\Livewire\OrderRecycleBin;
use App\Modules\Reminder\Application\Services\ReminderWorkspace;
use App\Modules\Reminder\Infrastructure\Models\Reminder;
use App\Modules\Settlement\Infrastructure\Models\AgentCommissionOverride;
use App\Modules\Settlement\Infrastructure\Models\CommissionRule;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mockery;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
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
        $type = AgentTypeCode::query()->where('code', 'JG')->firstOrFail();
        $agent = Agent::query()->create([
            'agent_type_code_id' => $type->id,
            'code' => 'AGT-GN89-REM',
            'name' => '提醒状态测试代理',
            'cooperation_status' => 'active',
            'cooperation_started_on' => '2026-01-01',
        ]);
        $customer = Customer::query()->create([
            'code' => 'CUS-GN89-REM',
            'name' => '提醒状态测试客户',
            'source_type' => 'agent',
            'source_agent_id' => $agent->id,
            'owner_id' => $this->admin->id,
        ]);

        $permissions = app(PermissionManagementGateway::class);
        $noRemRoleId = $permissions->saveRole(
            null,
            'cust_only_no_rem',
            '仅客户无提醒',
            '',
            ['offline.customers.view' => ['organization_read']],
            '无提醒查看权',
            $this->admin->id,
        );
        $noRemUser = User::factory()->create();
        $permissions->assignRoles($noRemUser->id, [$noRemRoleId], '测试', $this->admin->id, $noRemUser->fresh()->permission_version);

        $withRemRoleId = $permissions->saveRole(
            null,
            'cust_with_rem',
            '客户加提醒',
            '',
            [
                'offline.customers.view' => ['organization_read'],
                'reminders.view' => ['organization_read'],
            ],
            '含提醒查看权',
            $this->admin->id,
        );
        $withRemUser = User::factory()->create();
        $permissions->assignRoles($withRemUser->id, [$withRemRoleId], '测试', $this->admin->id, $withRemUser->fresh()->permission_version);

        // State 2: with reminders.view, genuinely empty.
        Livewire::actingAs($withRemUser)->test(CustomerOverview::class)
            ->assertSee('data-test="customer-overview-pending-followups"', false)
            ->assertSee('data-test="customer-overview-today-tasks"', false)
            ->assertSee('href="'.route('reminders.index').'"', false)
            ->assertSee(__('customers.overview.no_tasks'))
            ->assertDontSee('data-test="customer-overview-reminders-no-permission"', false);

        // Create one pending and one transferred reminder due today.
        Reminder::query()->create([
            'customer_id' => $customer->id,
            'assigned_to' => $withRemUser->id,
            'created_by' => $this->admin->id,
            'source_type' => 'custom',
            'reminder_type' => 'custom',
            'title' => '正常待办提醒',
            'due_at' => CarbonImmutable::now(),
            'status' => 'pending',
            'notification_status' => 'pending',
            'dedupe_key' => hash('sha256', 'gn08-pending'),
        ]);
        Reminder::query()->create([
            'customer_id' => $customer->id,
            'assigned_to' => $withRemUser->id,
            'created_by' => $this->admin->id,
            'source_type' => 'custom',
            'reminder_type' => 'custom',
            'title' => '移交待办提醒',
            'due_at' => CarbonImmutable::now(),
            'status' => 'transferred',
            'notification_status' => 'pending',
            'dedupe_key' => hash('sha256', 'gn08-transferred'),
        ]);

        // State 1: without reminders.view, does NOT look like "no tasks" and hides real reminder titles.
        Livewire::actingAs($noRemUser)->test(CustomerOverview::class)
            ->assertSee('data-test="customer-overview-pending-followups"', false)
            ->assertSee('data-test="customer-overview-today-tasks"', false)
            ->assertSee('data-test="customer-overview-reminders-no-permission"', false)
            ->assertSee(__('customers.overview.no_reminder_permission'))
            ->assertDontSee(__('customers.overview.no_tasks'))
            ->assertDontSee('正常待办提醒')
            ->assertDontSee('移交待办提醒')
            ->assertDontSee('href="'.route('reminders.index').'"', false);

        // State 3: with reminders.view, both pending and transferred reminders are counted & shown (GN-08).
        $stats = app(ReminderWorkspace::class)->completionStats($withRemUser);
        $this->assertSame(2, $stats['pending']);
        Livewire::actingAs($withRemUser)->test(CustomerOverview::class)
            ->assertSet('overview.pending_reminders', 2)
            ->assertSee('正常待办提醒')
            ->assertSee('移交待办提醒')
            ->assertDontSee('data-test="customer-overview-reminders-no-permission"', false);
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

        $component = Livewire::actingAs($user)->test(CustomerOrderRegistration::class, ['customerId' => $customer->id])
            ->assertSee('data-test="missing-evidence-permission-notice"', false)
            ->assertSee('data-test="missing-template-permission-notice"', false)
            ->assertSee('data-test="missing-return-permission-notice"', false)
            ->assertSee(__('orders.registration.missing_evidence_permission'))
            ->assertSee(__('orders.registration.missing_template_permission'))
            ->assertSee(__('orders.registration.missing_return_permission'))
            ->assertDontSee('仍可按需下载模板');

        $html = $component->html();
        $this->assertMatchesRegularExpression('/<button\b(?=[^>]*data-test="download-template-button")(?=[^>]*\sdisabled="disabled")[^>]*>/s', $html);
        $this->assertMatchesRegularExpression('/<button\b(?=[^>]*data-test="upload-return-submit")(?=[^>]*\sdisabled="disabled")[^>]*>/s', $html);
        $this->assertMatchesRegularExpression('/<input\b(?=[^>]*wire:model="upload")(?=[^>]*\sdisabled(?:="disabled")?[\s>])[^>]*>/s', $html);
        $this->assertMatchesRegularExpression('/<input\b(?=[^>]*wire:model="communicationScreenshots")(?=[^>]*\sdisabled(?:="disabled")?[\s>])[^>]*>/s', $html);
        $this->assertMatchesRegularExpression('/<input\b(?=[^>]*wire:model="settlementReceipts")(?=[^>]*\sdisabled(?:="disabled")?[\s>])[^>]*>/s', $html);

        Livewire::actingAs($user)->test(CustomerOrderRegistration::class, ['customerId' => $customer->id])
            ->set('institutionId', (string) $this->institution->id)
            ->call('downloadTemplate')
            ->assertForbidden();
    }

    public function test_gn_10_capability_matrix_and_customer_switching_on_registration_and_return_center(): void
    {
        $type = AgentTypeCode::query()->where('code', 'JG')->firstOrFail();
        $agent = Agent::query()->create([
            'agent_type_code_id' => $type->id,
            'code' => 'AGT-GN10-MAT',
            'name' => '矩阵代理',
            'cooperation_status' => 'active',
            'cooperation_started_on' => '2026-01-01',
        ]);
        $group = BusinessGroup::query()->create([
            'code' => 'GRP-GN10',
            'name' => 'GN10测试组',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
        AgentBusinessGroupAssignment::query()->create([
            'agent_id' => $agent->id,
            'business_group_id' => $group->id,
            'effective_from' => '2026-01-01',
            'assigned_by' => $this->admin->id,
            'reason' => 'GN10',
        ]);
        $arrivedStatus = CustomerStatus::query()->where('key', 'arrived')->firstOrFail();
        $permissions = app(PermissionManagementGateway::class);

        $makeUser = function (string $key, array $grants) use ($permissions, $group): User {
            $roleId = $permissions->saveRole(null, $key, $key, '', $grants, 'GN10矩阵测试', $this->admin->id);
            $user = User::factory()->create();
            $permissions->assignRoles($user->id, [$roleId], '测试', $this->admin->id, $user->fresh()->permission_version);
            BusinessGroupMembership::query()->create([
                'business_group_id' => $group->id,
                'user_id' => $user->id,
                'member_role' => 'customer_service',
                'effective_from' => '2026-01-01',
                'assigned_by' => $this->admin->id,
                'reason' => 'GN10',
            ]);

            return $user;
        };

        $downloadOnly = $makeUser('gn10_download_only', [
            'offline.customers.view' => ['own'],
            'offline.orders.view' => ['own'],
            'offline.orders.create' => ['own'],
            'institutions.returns.view' => ['own'],
            'institutions.returns.template.download' => ['own'],
        ]);
        $uploadOnly = $makeUser('gn10_upload_only', [
            'offline.customers.view' => ['own'],
            'offline.orders.view' => ['own'],
            'offline.orders.create' => ['own'],
            'offline.order_evidence.upload' => ['own'],
            'institutions.returns.view' => ['own'],
            'institutions.returns.upload' => ['own'],
            'institutions.returns.process' => ['own'],
        ]);
        $fullPerms = $makeUser('gn10_full_perms', [
            'offline.customers.view' => ['own'],
            'offline.orders.view' => ['own'],
            'offline.orders.create' => ['own'],
            'offline.order_evidence.upload' => ['own'],
            'institutions.returns.view' => ['own'],
            'institutions.returns.template.download' => ['own'],
            'institutions.returns.upload' => ['own'],
            'institutions.returns.process' => ['own'],
        ]);
        $switcher = $makeUser('gn10_switcher', [
            'offline.customers.view' => ['group'],
            'offline.orders.view' => ['own'],
            'offline.orders.create' => ['own'],
            'offline.order_evidence.upload' => ['own'],
            'institutions.returns.view' => ['group'],
            'institutions.returns.template.download' => ['own'],
            'institutions.returns.upload' => ['own'],
            'institutions.returns.process' => ['own'],
        ]);

        $makeArrivedCustomer = function (string $code, User $owner) use ($agent, $arrivedStatus): Customer {
            $customer = Customer::query()->create([
                'code' => $code,
                'name' => '客户'.$code,
                'source_type' => 'agent',
                'source_agent_id' => $agent->id,
                'owner_id' => $owner->id,
                'current_status_id' => $arrivedStatus->id,
            ]);
            Appointment::query()->create([
                'customer_id' => $customer->id,
                'institution_id' => $this->institution->id,
                'scheduled_at' => CarbonImmutable::now()->subHour(),
                'arrived_at' => CarbonImmutable::now()->subMinutes(30),
                'status' => 'arrived',
                'owner_id' => $owner->id,
            ]);

            return $customer;
        };

        // Download-only: template enabled, upload disabled.
        $dlCustomer = $makeArrivedCustomer('CUS-GN10-DL', $downloadOnly);
        $dlHtml = Livewire::actingAs($downloadOnly)->test(CustomerOrderRegistration::class, ['customerId' => $dlCustomer->id])
            ->assertDontSee('data-test="missing-template-permission-notice"', false)
            ->assertSee('data-test="missing-return-permission-notice"', false)
            ->html();
        $this->assertDoesNotMatchRegularExpression('/<button\b(?=[^>]*data-test="download-template-button")(?=[^>]*\sdisabled="disabled")[^>]*>/s', $dlHtml);
        $this->assertMatchesRegularExpression('/<button\b(?=[^>]*data-test="upload-return-submit")(?=[^>]*\sdisabled="disabled")[^>]*>/s', $dlHtml);

        $dlReturnHtml = Livewire::actingAs($downloadOnly)->test(InstitutionReturnCenter::class)
            ->call('selectCustomer', $dlCustomer->id)
            ->assertDontSee('data-test="missing-template-permission-notice"', false)
            ->assertSee('data-test="missing-return-permission-notice"', false)
            ->html();
        $this->assertDoesNotMatchRegularExpression('/<button\b(?=[^>]*data-test="institution-return-download-template")(?=[^>]*\sdisabled="disabled")[^>]*>/s', $dlReturnHtml);
        $this->assertMatchesRegularExpression('/<button\b(?=[^>]*data-test="institution-return-submit")(?=[^>]*\sdisabled="disabled")[^>]*>/s', $dlReturnHtml);

        // Upload-only: template disabled, upload enabled.
        $upCustomer = $makeArrivedCustomer('CUS-GN10-UP', $uploadOnly);
        $upHtml = Livewire::actingAs($uploadOnly)->test(CustomerOrderRegistration::class, ['customerId' => $upCustomer->id])
            ->assertSee('data-test="missing-template-permission-notice"', false)
            ->assertDontSee('data-test="missing-return-permission-notice"', false)
            ->html();
        $this->assertMatchesRegularExpression('/<button\b(?=[^>]*data-test="download-template-button")(?=[^>]*\sdisabled="disabled")[^>]*>/s', $upHtml);
        $this->assertDoesNotMatchRegularExpression('/<button\b(?=[^>]*data-test="upload-return-submit")(?=[^>]*\sdisabled="disabled")[^>]*>/s', $upHtml);

        // Full permissions: all notices hidden, all buttons enabled.
        $fullCustomer = $makeArrivedCustomer('CUS-GN10-FULL', $fullPerms);
        $fullHtml = Livewire::actingAs($fullPerms)->test(CustomerOrderRegistration::class, ['customerId' => $fullCustomer->id])
            ->assertDontSee('data-test="missing-template-permission-notice"', false)
            ->assertDontSee('data-test="missing-evidence-permission-notice"', false)
            ->assertDontSee('data-test="missing-return-permission-notice"', false)
            ->html();
        $this->assertDoesNotMatchRegularExpression('/<button\b(?=[^>]*data-test="download-template-button")(?=[^>]*\sdisabled="disabled")[^>]*>/s', $fullHtml);
        $this->assertDoesNotMatchRegularExpression('/<button\b(?=[^>]*data-test="upload-return-submit")(?=[^>]*\sdisabled="disabled")[^>]*>/s', $fullHtml);

        // Switching between own customer and colleague's customer updates capabilities on both pages.
        $ownCustomer = $makeArrivedCustomer('CUS-GN10-OWN', $switcher);
        $otherCustomer = $makeArrivedCustomer('CUS-GN10-OTH', $this->admin);

        $returnSwitcher = Livewire::actingAs($switcher)->test(InstitutionReturnCenter::class)
            ->call('selectCustomer', $ownCustomer->id)
            ->assertDontSee('data-test="missing-template-permission-notice"', false)
            ->assertDontSee('data-test="missing-return-permission-notice"', false);
        $this->assertDoesNotMatchRegularExpression('/<button\b(?=[^>]*data-test="institution-return-submit")(?=[^>]*\sdisabled="disabled")[^>]*>/s', $returnSwitcher->html());

        $returnSwitcher->call('selectCustomer', $otherCustomer->id)
            ->assertSee('data-test="missing-template-permission-notice"', false)
            ->assertSee('data-test="missing-evidence-permission-notice"', false)
            ->assertSee('data-test="missing-return-permission-notice"', false);
        $this->assertMatchesRegularExpression('/<button\b(?=[^>]*data-test="institution-return-download-template")(?=[^>]*\sdisabled="disabled")[^>]*>/s', $returnSwitcher->html());
        $this->assertMatchesRegularExpression('/<button\b(?=[^>]*data-test="institution-return-submit")(?=[^>]*\sdisabled="disabled")[^>]*>/s', $returnSwitcher->html());

        Livewire::actingAs($switcher)->test(CustomerOrderRegistration::class, ['customerId' => $otherCustomer->id])
            ->assertSee('data-test="missing-template-permission-notice"', false)
            ->assertSee('data-test="missing-evidence-permission-notice"', false)
            ->assertSee('data-test="missing-return-permission-notice"', false);
    }

    public function test_institution_return_center_clears_uploads_when_switching_customer_or_institution(): void
    {
        $type = AgentTypeCode::query()->where('code', 'JG')->firstOrFail();
        $system = PolicySystem::query()->create(['name' => '回传清证政策', 'is_active' => true]);
        $grade = PolicyGrade::query()->create(['policy_system_id' => $system->id, 'name' => '标准级', 'sort_order' => 1, 'is_active' => true]);
        $agent = Agent::query()->create([
            'agent_type_code_id' => $type->id,
            'code' => 'AGT-RET-CLR',
            'name' => '回传清证代理',
            'cooperation_status' => 'active',
            'cooperation_started_on' => '2026-01-01',
        ]);
        AgentGradeAssignment::query()->create([
            'agent_id' => $agent->id,
            'policy_grade_id' => $grade->id,
            'effective_month' => '2026-01-01',
            'approved_by' => $this->admin->id,
        ]);
        CommissionRule::query()->create([
            'policy_grade_id' => $grade->id,
            'institution_id' => $this->institution->id,
            'rate_bps' => 1000,
            'effective_month' => '2026-01-01',
            'is_active' => true,
        ]);
        $arrivedStatus = CustomerStatus::query()->where('key', 'arrived')->firstOrFail();

        $arrivedAt = CarbonImmutable::now()->subMinutes(30);
        $makeCustomer = function (string $code, string $name) use ($agent, $arrivedStatus, $arrivedAt): Customer {
            $customer = Customer::query()->create([
                'code' => $code,
                'name' => $name,
                'source_type' => 'agent',
                'source_agent_id' => $agent->id,
                'owner_id' => $this->admin->id,
                'current_status_id' => $arrivedStatus->id,
                'arrived_at' => $arrivedAt,
            ]);
            Appointment::query()->create([
                'customer_id' => $customer->id,
                'institution_id' => $this->institution->id,
                'scheduled_at' => $arrivedAt->subMinutes(30),
                'arrived_at' => $arrivedAt,
                'status' => 'arrived',
                'owner_id' => $this->admin->id,
            ]);

            return $customer;
        };

        $customerA = $makeCustomer('CUS-RET-A', '客户甲');
        $customerB = $makeCustomer('CUS-RET-B', '客户乙');

        $generatedB = app(InstitutionFormTemplateService::class)->generate($this->institution->id, $customerB->id);
        $spreadsheet = IOFactory::load($generatedB['path']);
        $sheet = $spreadsheet->getSheetByName('机构回传') ?? $spreadsheet->getActiveSheet();
        $sheet->fromArray([
            $sheet->getCell('A2')->getValue(),
            $arrivedAt->toDateString(),
            '皮肤项目',
            1,
            100000,
            '回传清证测试',
        ], null, 'A2');
        (new Xlsx($spreadsheet))->save($generatedB['path']);
        $excelBContents = (string) file_get_contents($generatedB['path']);
        $excelB = UploadedFile::fake()->createWithContent($generatedB['filename'], $excelBContents);

        $evidenceA = UploadedFile::fake()->image('customer-a-receipt.png');
        $evidenceB = UploadedFile::fake()->image('customer-b-receipt.png');
        $shotB = UploadedFile::fake()->image('customer-b-shot.png');

        $component = Livewire::actingAs($this->admin)->test(InstitutionReturnCenter::class)
            ->set('institutionId', (string) $this->institution->id)
            ->call('selectCustomer', $customerA->id)
            ->set('communicationScreenshots', [$evidenceA])
            ->set('settlementReceipts', [UploadedFile::fake()->image('customer-a-shot.png')]);

        $initialKey = (int) $component->get('uploadResetKey');

        // Switching via clearCustomer wipes pending evidence and shows cleared notice.
        $component->call('clearCustomer')
            ->assertSet('upload', null)
            ->assertSet('communicationScreenshots', [])
            ->assertSet('settlementReceipts', [])
            ->assertSet('uploadsClearedNotice', true)
            ->assertSee('data-test="institution-return-uploads-cleared-notice"', false);
        $this->assertGreaterThan($initialKey, (int) $component->get('uploadResetKey'));

        // Select B with ONLY B's return Excel -> blocked for missing B's evidence.
        $component->call('selectCustomer', $customerB->id)
            ->set('upload', $excelB)
            ->call('uploadReturn')
            ->assertHasErrors(['communicationScreenshots', 'settlementReceipts']);
        $this->assertSame(0, Order::query()->where('customer_id', $customerB->id)->count());

        // Changing institution also clears pending uploads.
        $otherInstitution = Institution::query()->where('id', '!=', $this->institution->id)->firstOrFail();
        $component->set('institutionId', (string) $otherInstitution->id)
            ->assertSet('upload', null)
            ->assertSet('uploadsClearedNotice', true);

        // Restore institution, upload B's Excel + B's evidence -> order created with ONLY B's evidence.
        $excelB2 = UploadedFile::fake()->createWithContent($generatedB['filename'], $excelBContents);
        $component->set('institutionId', (string) $this->institution->id)
            ->set('upload', $excelB2)
            ->set('communicationScreenshots', [$evidenceB])
            ->set('settlementReceipts', [$shotB])
            ->call('uploadReturn')
            ->assertHasNoErrors();

        $orderB = Order::query()->where('customer_id', $customerB->id)->firstOrFail();
        $evidenceNames = OrderEvidenceFile::query()->where('order_id', $orderB->id)->pluck('original_name')->all();
        $this->assertEqualsCanonicalizing(['customer-b-receipt.png', 'customer-b-shot.png'], $evidenceNames);
        $this->assertNotContains('customer-a-receipt.png', $evidenceNames);
        $this->assertNotContains('customer-a-shot.png', $evidenceNames);
    }

    public function test_institution_return_center_back_link_is_always_reachable(): void
    {
        $permissions = app(PermissionManagementGateway::class);
        $makeUser = function (string $key, array $grants) use ($permissions): User {
            $roleId = $permissions->saveRole(null, $key, $key, '', $grants, '回传返回测试', $this->admin->id);
            $user = User::factory()->create();
            $permissions->assignRoles($user->id, [$roleId], '测试', $this->admin->id, $user->fresh()->permission_version);

            return $user;
        };

        $returnOnly = $makeUser('ret_back_only', ['institutions.returns.view' => ['own']]);
        $this->actingAs($returnOnly)->get(route('institution-returns.index'))
            ->assertOk()
            ->assertSee(__('orders.back.access'))
            ->assertSee('href="'.route('access.index').'"', false);

        $withDash = $makeUser('ret_back_dash', ['institutions.returns.view' => ['own'], 'dashboard.view' => ['own']]);
        $this->actingAs($withDash)->get(route('institution-returns.index'))
            ->assertOk()
            ->assertSee(__('orders.back.dashboard'))
            ->assertSee('href="'.route('dashboard').'"', false);

        $withOrders = $makeUser('ret_back_orders', [
            'institutions.returns.view' => ['own'],
            'offline.customers.view' => ['own'],
            'offline.orders.view' => ['own'],
        ]);
        $this->actingAs($withOrders)->get(route('institution-returns.index'))
            ->assertOk()
            ->assertSee(__('orders.back.order_center'))
            ->assertSee('href="'.route('orders.index').'"', false);
    }
}
