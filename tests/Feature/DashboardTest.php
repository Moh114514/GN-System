<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use App\Modules\Auth\Domain\UserRole;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Customer\Infrastructure\Models\DirectCustomerChannel;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Report\Application\Services\DashboardRangeFactory;
use App\Modules\Report\Application\Services\DashboardService;
use App\Modules\Report\Presentation\Livewire\Dashboard;
use App\Modules\Settlement\Infrastructure\Models\Settlement;
use App\Modules\Settlement\Infrastructure\Models\SettlementRun;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $response = $this->get(route('dashboard'));
        $response->assertRedirect(route('login'));
    }

    public function test_authenticated_users_can_visit_the_dashboard(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $response = $this->get(route('dashboard'));
        $response
            ->assertOk()
            ->assertSee('GN-System')
            ->assertSee('data-test="app-logo-light"', false)
            ->assertSee('data-test="app-logo-dark"', false)
            ->assertSee('数据看板')
            ->assertSee('id="global-search"', false)
            ->assertSee('action="'.route('global-search').'"', false)
            ->assertSee('name="q"', false)
            ->assertSee('href="'.route('reports.search').'"', false)
            ->assertSee('href="'.route('reminders.index').'"', false)
            ->assertSee('name="date"', false)
            ->assertDontSee('PNG')
            ->assertSee('新增客户')
            ->assertSee('营收与订单趋势')
            ->assertSee('各机构销售额')
            ->assertDontSee('客户生命周期概览')
            ->assertDontSee('最近客户记录')
            ->assertDontSee('演示数据');
    }

    public function test_topbar_date_opens_the_selected_day_on_the_dashboard(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('dashboard', ['date' => '2026-07-15']));

        $response
            ->assertOk()
            ->assertSee('value="2026-07-15"', false)
            ->assertSee('起始日期')
            ->assertSee('终止日期')
            ->assertSee('2026-07-15 至 2026-07-15');
    }

    public function test_institution_revenue_panel_follows_the_selected_range_by_consumption_date(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 10:00:00', 'Asia/Shanghai'));
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $institutionId = (int) DB::table('institutions')->value('id');
        $customer = Customer::query()->create([
            'code' => 'DASH-INSTITUTION-RANGE',
            'name' => '机构区间客户',
            'source_type' => 'direct',
            'direct_channel_id' => DirectCustomerChannel::query()->firstOrFail()->id,
        ]);
        Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $institutionId,
            'agent_id' => null,
            'source_type' => 'direct',
            'project_name' => '十一月消费项目',
            'amount_krw' => 1200000,
            'completed_on' => '2026-11-21',
            'occurred_on' => '2026-11-21',
            'completed_at' => CarbonImmutable::parse('2026-12-03 10:00:00', 'Asia/Shanghai'),
            'completion_precision' => 'datetime',
            'owner_id' => $admin->id,
            'record_status' => 'active',
            'status' => 'completed',
        ]);

        $this->actingAs($admin);
        $ranges = app(DashboardRangeFactory::class);
        $november = app(DashboardService::class)
            ->snapshot($ranges->make('custom', '2026-11-01', '2026-11-30'), true)
            ->toArray();
        $december = app(DashboardService::class)
            ->snapshot($ranges->make('custom', '2026-12-01', '2026-12-15'), true)
            ->toArray();
        $year = app(DashboardService::class)->snapshot($ranges->make('year'), true)->toArray();

        $this->assertSame(1200000, $november['charts']['institution_revenue'][0]['value']);
        $this->assertSame(0, array_sum(array_column($december['charts']['institution_revenue'], 'value')));
        $this->assertSame(1200000, $year['charts']['institution_revenue'][0]['value']);
        $this->assertSame(1200000, $november['metrics']['revenue']['value']);
        $this->assertSame(0, $december['metrics']['revenue']['value']);

        $dashboard = Livewire::test(Dashboard::class)
            ->set('preset', 'custom')
            ->set('customFrom', '2026-11-01')
            ->set('customTo', '2026-11-30')
            ->call('applyCustomRange')
            ->assertSet('rangeError', null)
            ->assertSee(__('dashboard.panels.institution_revenue_range'))
            ->assertSee('1,200,000')
            ->assertSee('href="'.e(route('reports.institution-sales', ['month' => '2026-11'])).'"', false);

        $dashboard
            ->set('customFrom', '2026-01-01')
            ->set('customTo', '2026-12-15')
            ->call('applyCustomRange')
            ->assertSet('rangeError', null)
            ->assertSee(__('dashboard.panels.institution_revenue_range'))
            ->assertSee('1,200,000')
            ->assertDontSee('href="'.e(route('reports.institution-sales', ['month' => '2026-11'])).'"', false);
    }

    public function test_new_customer_metric_drilldown_matches_the_role_and_statistics_source(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $manager = User::factory()->create(['role' => UserRole::DirectCustomerManager]);
        $customerService = User::factory()->create();
        $bd = User::factory()->create(['role' => UserRole::BdManager]);
        $agent = Agent::query()->create([
            'agent_type_code_id' => AgentTypeCode::query()->firstOrFail()->id,
            'code' => 'DASHBOARD-SOURCE', 'name' => '看板代理商', 'cooperation_status' => 'active',
        ]);
        $createdAt = CarbonImmutable::parse('2026-09-30 12:00:00', config('app.timezone'));
        Customer::query()->create([
            'code' => 'DASHBOARD-AGENT', 'name' => '看板新增代理商客户', 'source_type' => 'agent',
            'source_agent_id' => $agent->id, 'owner_id' => $customerService->id, 'created_at' => $createdAt,
        ]);
        $direct = Customer::query()->create([
            'code' => 'DC-000001', 'name' => '看板新增直客', 'source_type' => 'direct',
            'direct_channel_id' => DirectCustomerChannel::query()->firstOrFail()->id,
            'owner_id' => $manager->id, 'created_at' => $createdAt,
        ]);
        Customer::query()->create([
            'code' => 'DC-000002', 'name' => '范围外旧直客', 'source_type' => 'direct',
            'direct_channel_id' => $direct->direct_channel_id,
            'owner_id' => $manager->id, 'created_at' => $createdAt->subDay(),
        ]);
        $filters = ['createdFrom' => '2026-09-30', 'createdTo' => '2026-09-30'];
        $range = app(DashboardRangeFactory::class)->make('custom', '2026-09-30', '2026-09-30');

        foreach ([[$manager, 'direct-customers.index', 1], [$customerService, 'customers.index', 1], [$bd, 'customers.index', 0]] as [$user, $routeName, $expectedCount]) {
            $this->actingAs($user)->get(route('dashboard', ['date' => '2026-09-30']))
                ->assertOk()->assertSee('href="'.e(route($routeName, $filters)).'"', false);
            $this->assertSame($expectedCount, app(DashboardService::class)->snapshot($range)->toArray()['metrics']['new_customers']['value']);
        }
        $this->actingAs($manager)->get(route('direct-customers.index', $filters))
            ->assertOk()->assertSee('看板新增直客')->assertDontSee('范围外旧直客')->assertDontSee('看板新增代理商客户');
        $this->actingAs($admin)->get(route('dashboard', ['date' => '2026-09-30']))
            ->assertOk()->assertSee(__('dashboard.metrics.new_customers'))
            ->assertSee('href="'.e(route('customers.all', $filters)).'"', false)
            ->assertSee('aria-label="'.__('dashboard.metrics.new_customers').'"', false);
        $this->assertSame(2, app(DashboardService::class)->snapshot($range)->toArray()['metrics']['new_customers']['value']);
    }

    public function test_customer_source_share_drills_into_the_combined_list_with_a_source_filter(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $agent = Agent::query()->create([
            'agent_type_code_id' => AgentTypeCode::query()->firstOrFail()->id,
            'code' => 'DASHBOARD-ALL-SOURCES',
            'name' => '来源下钻代理商',
            'cooperation_status' => 'active',
        ]);
        $channel = DirectCustomerChannel::query()->firstOrFail();
        Customer::query()->create([
            'code' => 'DASHBOARD-ALL-AGENT',
            'name' => '来源下钻代理商客户',
            'source_type' => 'agent',
            'source_agent_id' => $agent->id,
        ]);
        Customer::query()->create([
            'code' => 'DASHBOARD-ALL-DIRECT',
            'name' => '来源下钻直客',
            'source_type' => 'direct',
            'direct_channel_id' => $channel->id,
        ]);

        $this->actingAs($admin)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('data-test="customer-source-share"', false)
            ->assertSee('/customers/all?createdFrom=', false)
            ->assertSee('sourceType=direct&amp;createdFrom=', false)
            ->assertSee('sourceType=agent&amp;createdFrom=', false)
            ->assertSee('&amp;createdTo=', false);

        $this->get(route('customers.all', ['createdFrom' => '2026-01-01', 'createdTo' => '2026-12-31']))
            ->assertOk()
            ->assertSee('客户总列表')
            ->assertSee('返回经营总览')
            ->assertSee(__('customers.source_list.period', ['from' => '2026-01-01', 'to' => '2026-12-31']))
            ->assertSee('来源下钻代理商客户')
            ->assertSee('来源下钻直客')
            ->assertSee('href="'.route('dashboard').'"', false);

        $this->get(route('customers.all', ['sourceType' => 'direct']))
            ->assertOk()
            ->assertSee('来源下钻直客')
            ->assertDontSee('来源下钻代理商客户');
        $this->get(route('customers.all', ['sourceType' => 'agent']))
            ->assertOk()
            ->assertSee('来源下钻代理商客户')
            ->assertDontSee('来源下钻直客');
    }

    public function test_customer_source_share_and_total_customers_follow_the_selected_month(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $agent = Agent::query()->create([
            'agent_type_code_id' => AgentTypeCode::query()->firstOrFail()->id,
            'code' => 'DASHBOARD-MONTH-AGENT',
            'name' => '月度口径代理商',
            'cooperation_status' => 'active',
        ]);
        $channelId = (int) DirectCustomerChannel::query()->firstOrFail()->id;
        $createCustomer = function (string $code, string $sourceType, string $createdAt) use ($agent, $channelId): void {
            Customer::query()->create([
                'code' => $code,
                'name' => $code,
                'source_type' => $sourceType,
                'source_agent_id' => $sourceType === 'agent' ? $agent->id : null,
                'direct_channel_id' => $sourceType === 'direct' ? $channelId : null,
                'created_at' => CarbonImmutable::parse($createdAt, config('app.timezone')),
                'updated_at' => CarbonImmutable::parse($createdAt, config('app.timezone')),
            ]);
        };
        for ($index = 1; $index <= 30; $index++) {
            $createCustomer('DASH-MONTH-OLD-AGENT-'.$index, 'agent', '2026-10-05 09:00:00');
        }
        for ($index = 1; $index <= 12; $index++) {
            $createCustomer('DASH-MONTH-OLD-DIRECT-'.$index, 'direct', '2026-09-15 09:00:00');
        }
        $createCustomer('DASH-MONTH-NOV-DIRECT-1', 'direct', '2026-11-03 09:00:00');
        $createCustomer('DASH-MONTH-NOV-DIRECT-2', 'direct', '2026-11-10 09:00:00');
        $createCustomer('DASH-MONTH-NOV-AGENT-1', 'agent', '2026-11-18 09:00:00');
        $createCustomer('DASH-MONTH-NOV-AGENT-2', 'agent', '2026-11-25 09:00:00');

        $this->actingAs($admin);
        $dashboard = Livewire::test(Dashboard::class)
            ->set('preset', 'custom')
            ->set('customFrom', '2026-11-01')
            ->set('customTo', '2026-11-30')
            ->call('applyCustomRange')
            ->assertSet('rangeError', null)
            ->assertDontSee('crm-metric-calendar', false);

        $november = $dashboard->get('snapshot');
        $this->assertSame('2026-11-01T00:00:00+08:00', $november['range']['from']);
        $this->assertSame(4, $november['metrics']['new_customers']['value']);
        $this->assertSame(46, $november['metrics']['completed_customers']['value']);
        $this->assertSame(4, $november['panels']['customer_channel_share']['total']);
        $this->assertSame(2, $november['panels']['customer_channel_share']['direct_count']);
        $this->assertSame(2, $november['panels']['customer_channel_share']['agent_count']);
        $this->assertSame(50.0, $november['panels']['customer_channel_share']['direct_percentage']);
        $this->assertSame(['direct' => 14, 'agent' => 32], $november['panels']['customer_count_breakdown']);
        $this->assertArrayNotHasKey('calendar_new_customers', $november['panels']);
        $dashboard->assertSee('aria-label="'.__('dashboard.panels.customer_count_center').' 4 '.__('dashboard.panels.customer_unit').'"', false);
        $dashboard->assertSee('data-test="customer-count-breakdown"', false);
        $dashboard->assertSee(__('dashboard.metrics.customer_count_breakdown', ['direct' => '14', 'agent' => '32']));

        $dashboard
            ->set('customFrom', '2026-10-01')
            ->set('customTo', '2026-10-31')
            ->call('applyCustomRange')
            ->assertSet('rangeError', null);
        $october = $dashboard->get('snapshot');
        $this->assertSame('2026-10-01T00:00:00+08:00', $october['range']['from']);
        $this->assertSame(30, $october['metrics']['new_customers']['value']);
        $this->assertSame(30, $october['panels']['customer_channel_share']['total']);
        $this->assertSame(0, $october['panels']['customer_channel_share']['direct_count']);
        $this->assertSame(30, $october['panels']['customer_channel_share']['agent_count']);
        $this->assertSame(100.0, $october['panels']['customer_channel_share']['agent_percentage']);
        $this->assertSame(['direct' => 12, 'agent' => 30], $october['panels']['customer_count_breakdown']);
        $dashboard->assertSee('aria-label="'.__('dashboard.panels.customer_count_center').' 30 '.__('dashboard.panels.customer_unit').'"', false);
        $dashboard->assertSee(__('dashboard.metrics.customer_count_breakdown', ['direct' => '12', 'agent' => '30']));
    }

    public function test_customer_count_breakdown_requires_access_to_both_customer_sources(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $range = app(DashboardRangeFactory::class)->make('month');

        $this->actingAs($admin);
        $adminSnapshot = app(DashboardService::class)->snapshot($range, true)->toArray();
        $this->assertArrayHasKey('customer_count_breakdown', $adminSnapshot['panels']);
        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('data-test="customer-count-breakdown"', false);

        $bd = User::factory()->create(['role' => UserRole::BdManager]);
        $this->actingAs($bd);
        $bdSnapshot = app(DashboardService::class)->snapshot($range, true)->toArray();
        $this->assertArrayNotHasKey('customer_count_breakdown', $bdSnapshot['panels']);
        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee(__('dashboard.metrics.customer_count'))
            ->assertDontSee('data-test="customer-count-breakdown"', false);
    }

    public function test_employee_without_customer_read_permission_cannot_open_combined_source_list(): void
    {
        $customerService = User::factory()->create();
        DB::table('user_business_roles')->where('user_id', $customerService->id)->delete();

        $this->actingAs($customerService)->get(route('customers.all'))->assertForbidden();
    }

    public function test_combined_customer_source_list_applies_the_employee_customer_scope(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $employee = User::factory()->create();
        $other = User::factory()->create();
        $permissions = app(PermissionManagementGateway::class);
        $roleId = $permissions->saveRole(null, 'source_list_own_reader', '来源列表本人读取', '', [
            'offline.customers.view' => ['own'],
        ], '验证来源总表按本人范围过滤', $admin->id);
        $permissions->assignRoles($employee->id, [$roleId], '仅授予本人客户读取', $admin->id, $employee->fresh()->permission_version);

        $agent = Agent::query()->create([
            'agent_type_code_id' => AgentTypeCode::query()->firstOrFail()->id,
            'code' => 'SOURCE-LIST-SCOPE', 'name' => '来源列表范围代理商', 'cooperation_status' => 'active',
        ]);
        Customer::query()->create([
            'code' => 'SOURCE-LIST-OWN', 'name' => '来源列表本人客户', 'source_type' => 'agent',
            'source_agent_id' => $agent->id, 'owner_id' => $employee->id,
        ]);
        Customer::query()->create([
            'code' => 'SOURCE-LIST-OTHER', 'name' => '来源列表他人客户', 'source_type' => 'agent',
            'source_agent_id' => $agent->id, 'owner_id' => $other->id,
        ]);

        $this->actingAs($employee)->get(route('customers.all'))
            ->assertOk()
            ->assertSee('来源列表本人客户')
            ->assertDontSee('来源列表他人客户');
    }

    public function test_super_admin_without_two_factor_is_redirected_to_security_settings(): void
    {
        $user = User::factory()->superAdmin()->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertRedirect(route('security.edit'));
    }

    public function test_super_admin_with_two_factor_can_visit_the_dashboard(): void
    {
        $user = User::factory()->superAdmin()->withTwoFactor()->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response
            ->assertOk()
            ->assertSee('GN-System')
            ->assertSee('data-test="app-logo-light"', false)
            ->assertSee('data-test="app-logo-dark"', false)
            ->assertSee('数据看板');

        $bdCommissionLink = 'href="'.route('bd-commissions.index').'"';
        $response->assertSee($bdCommissionLink, false);
        $this->assertSame(1, substr_count($response->getContent(), $bdCommissionLink));
    }

    public function test_korean_users_see_translated_dashboard_labels(): void
    {
        $user = User::factory()->create(['preferred_locale' => 'ko_KR']);

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response
            ->assertOk()
            ->assertSee('<html lang="ko-KR"', false)
            ->assertSee('대시보드')
            ->assertSee('신규 고객')
            ->assertSee('매출 및 주문 추이')
            ->assertDontSee('고객 생애주기 개요');

        $admin = User::factory()->superAdmin()->withTwoFactor()->create(['preferred_locale' => 'ko_KR']);
        $this->actingAs($admin)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('신규 고객 수')
            ->assertSee('온라인 0명 · 오프라인 0명');
    }

    public function test_dashboard_renders_without_order_metrics_or_fake_sparklines_and_respects_link_permissions(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $user = User::factory()->create();
        $permissions = app(PermissionManagementGateway::class);
        $roleId = $permissions->saveRole(null, 'dashboard_customers_only', '仅看板与客户', '', [
            'dashboard.view' => ['own'],
            'offline.customers.view' => ['own'],
        ], '验证无订单权限时看板不报错且隐藏无权限链接', $admin->id);
        $permissions->assignRoles($user->id, [$roleId], '仅授予看板与客户读取', $admin->id, $user->fresh()->permission_version);

        $this->actingAs($user)->get(route('dashboard'))
            ->assertOk()
            ->assertSee(__('dashboard.metrics.new_customers'))
            ->assertSee(__('dashboard.metrics.customer_count'))
            ->assertDontSee('crm-spark', false)
            ->assertDontSee('crm-trend-card', false)
            ->assertDontSee('wire:click="export(\'pdf\')"', false)
            ->assertDontSee('wire:click="export(\'html\')"', false)
            ->assertDontSee(route('reports.search'), false);
    }

    public function test_dashboard_zero_delta_is_neutral_and_trend_chart_exposes_localized_series_labels(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-15 12:00:00', 'Asia/Shanghai'));
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $institutionId = (int) DB::table('institutions')->value('id');
        $customer = Customer::query()->create([
            'code' => 'DASH-FLAT-DELTA',
            'name' => '持平客户',
            'source_type' => 'direct',
            'direct_channel_id' => DirectCustomerChannel::query()->firstOrFail()->id,
        ]);
        foreach (['2026-09-20', '2026-10-10'] as $occurredOn) {
            Order::query()->create([
                'customer_id' => $customer->id,
                'institution_id' => $institutionId,
                'agent_id' => null,
                'source_type' => 'direct',
                'project_name' => '持平订单',
                'amount_krw' => 500000,
                'completed_on' => $occurredOn,
                'occurred_on' => $occurredOn,
                'completed_at' => CarbonImmutable::parse($occurredOn.' 10:00:00', 'Asia/Shanghai'),
                'completion_precision' => 'datetime',
                'owner_id' => $admin->id,
                'record_status' => 'active',
                'status' => 'completed',
            ]);
        }

        $html = $this->actingAs($admin)->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('crm-spark', false)
            ->assertSee('data-series-labels="'.e(json_encode([__('dashboard.panels.revenue_krw'), __('dashboard.panels.orders_count')], JSON_UNESCAPED_UNICODE)).'"', false)
            ->getContent();

        $this->assertMatchesRegularExpression('/<span class="crm-delta\s*">\s*'.preg_quote(__('dashboard.metrics.period_change'), '/').'\s*(?:<!--.*?-->\s*)*0\.00%\s*(?:<!--.*?-->\s*)*<\/span>/us', $html);
        $this->assertDoesNotMatchRegularExpression('/is-positive">\s*'.preg_quote(__('dashboard.metrics.period_change'), '/').'\s*(?:<!--.*?-->\s*)*<b>↑<\/b>\s*0\.00%/us', $html);
    }

    public function test_dashboard_settlement_progress_clamps_negative_carry_and_links_to_period_end(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-20 12:00:00', 'Asia/Shanghai'));
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $typeId = AgentTypeCode::query()->firstOrFail()->id;
        $positiveAgent = Agent::query()->create([
            'agent_type_code_id' => $typeId,
            'code' => 'SETTLE-POS',
            'name' => '正向代理商',
            'cooperation_status' => 'active',
        ]);
        $negativeAgent = Agent::query()->create([
            'agent_type_code_id' => $typeId,
            'code' => 'SETTLE-NEG',
            'name' => '负结转代理商',
            'cooperation_status' => 'active',
        ]);
        $run = SettlementRun::query()->create([
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-30',
            'trigger_source' => 'manual',
            'status' => 'completed',
            'total_agents' => 2,
        ]);
        Settlement::query()->create([
            'settlement_run_id' => $run->id,
            'agent_id' => $positiveAgent->id,
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-30',
            'total_commission_krw' => 100000,
            'status' => 'settled',
            'settled_on' => '2026-10-05',
            'generation_status' => 'generated',
            'snapshot' => ['test' => true],
        ]);
        Settlement::query()->create([
            'settlement_run_id' => $run->id,
            'agent_id' => $negativeAgent->id,
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-30',
            'total_commission_krw' => -40000,
            'status' => 'approved',
            'settled_on' => null,
            'generation_status' => 'generated',
            'snapshot' => ['test' => true],
        ]);

        $this->actingAs($admin);
        $snapshot = app(DashboardService::class)
            ->snapshot(app(DashboardRangeFactory::class)->make('month'), true)
            ->toArray();
        $progress = $snapshot['panels']['settlement_progress'];

        $this->assertSame(100.0, $progress['percentage']);
        $this->assertSame(100000, $progress['positive_expected_amount']);
        $this->assertSame(-40000, $progress['negative_carry_amount']);
        $this->assertSame(60000, $progress['expected_amount']);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('href="'.e(route('settlements.index', ['selectedPeriodEnd' => '2026-09-30'])).'"', false)
            ->assertSee('100.0%')
            ->assertSee('-40,000')
            ->assertSee(__('dashboard.panels.negative_carry_fee'));
    }

    public function test_dashboard_export_omits_duplicate_active_customers_when_completed_customers_exists(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->actingAs($admin);
        $snapshot = app(DashboardService::class)
            ->snapshot(app(DashboardRangeFactory::class)->make('month'), true)
            ->toArray();
        $snapshot['locale'] = 'zh_CN';

        $rendered = view('reports.dashboard-export', [
            'snapshot' => $snapshot,
            'pdfRegularFontPath' => null,
            'pdfBoldFontPath' => null,
        ])->render();

        $this->assertStringContainsString(__('dashboard.export.metric_labels.completed_customers'), $rendered);
        $this->assertStringNotContainsString(__('dashboard.export.metric_labels.active_customers'), $rendered);
    }

    public function test_settlement_progress_uses_positive_only_numerator_and_denominator_across_negative_carry_cases(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-15 10:00:00', 'Asia/Shanghai'));
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $type = AgentTypeCode::query()->where('code', 'JG')->firstOrFail();
        $agentA = Agent::query()->create(['agent_type_code_id' => $type->id, 'code' => 'AGT-NEG-1', 'name' => '正向代理A', 'cooperation_status' => 'active', 'cooperation_started_on' => '2026-01-01']);
        $agentB = Agent::query()->create(['agent_type_code_id' => $type->id, 'code' => 'AGT-NEG-2', 'name' => '负结转代理B', 'cooperation_status' => 'active', 'cooperation_started_on' => '2026-01-01']);
        $run = SettlementRun::query()->create([
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-30',
            'trigger_source' => 'manual',
            'status' => 'completed',
            'total_agents' => 2,
        ]);

        $cases = [
            'all_negative' => [
                [$agentA->id, -20000, 'settled'],
                [$agentB->id, -30000, 'approved'],
                'expected_percentage' => 0.0,
            ],
            'net_zero_both_settled' => [
                [$agentA->id, 50000, 'settled'],
                [$agentB->id, -50000, 'settled'],
                'expected_percentage' => 100.0,
            ],
            'positive_and_negative_both_settled' => [
                [$agentA->id, 100000, 'settled'],
                [$agentB->id, -30000, 'settled'],
                'expected_percentage' => 100.0,
            ],
            'partial_payment_with_settled_negative' => [
                [$agentA->id, 100000, 'paid'],
                [$agentB->id, -30000, 'settled'],
                'extra' => [
                    'code' => 'AGT-NEG-3',
                    'amount' => 100000,
                    'status' => 'approved',
                ],
                'expected_percentage' => 50.0,
            ],
        ];

        $this->actingAs($admin);
        foreach ($cases as $label => $case) {
            Settlement::query()->where('settlement_run_id', $run->id)->delete();
            Settlement::query()->create([
                'settlement_run_id' => $run->id,
                'agent_id' => $case[0][0],
                'period_start' => '2026-09-01',
                'period_end' => '2026-09-30',
                'total_commission_krw' => $case[0][1],
                'status' => $case[0][2],
                'settled_on' => in_array($case[0][2], ['settled', 'paid'], true) ? '2026-10-05' : null,
                'generation_status' => 'generated',
                'snapshot' => ['case' => $label],
            ]);
            Settlement::query()->create([
                'settlement_run_id' => $run->id,
                'agent_id' => $case[1][0],
                'period_start' => '2026-09-01',
                'period_end' => '2026-09-30',
                'total_commission_krw' => $case[1][1],
                'status' => $case[1][2],
                'settled_on' => in_array($case[1][2], ['settled', 'paid'], true) ? '2026-10-05' : null,
                'generation_status' => 'generated',
                'snapshot' => ['case' => $label],
            ]);
            if (isset($case['extra'])) {
                $agentC = Agent::query()->firstOrCreate(
                    ['code' => $case['extra']['code']],
                    ['agent_type_code_id' => $type->id, 'name' => '待付代理C', 'cooperation_status' => 'active', 'cooperation_started_on' => '2026-01-01'],
                );
                Settlement::query()->create([
                    'settlement_run_id' => $run->id,
                    'agent_id' => $agentC->id,
                    'period_start' => '2026-09-01',
                    'period_end' => '2026-09-30',
                    'total_commission_krw' => $case['extra']['amount'],
                    'status' => $case['extra']['status'],
                    'settled_on' => null,
                    'generation_status' => 'generated',
                    'snapshot' => ['case' => $label],
                ]);
            }

            $snapshot = app(DashboardService::class)
                ->snapshot(app(DashboardRangeFactory::class)->make('month'), true)
                ->toArray();

            $this->assertSame($case['expected_percentage'], $snapshot['panels']['settlement_progress']['percentage'], "Case {$label} percentage mismatch");

            if ($label === 'partial_payment_with_settled_negative') {
                $this->actingAs($admin)->get(route('dashboard'))
                    ->assertOk()
                    ->assertSee('50.0%')
                    ->assertSee(__('dashboard.panels.positive_payable_progress'))
                    ->assertSee(__('dashboard.panels.settled_fee'))
                    ->assertSee(__('dashboard.panels.negative_carry_fee'))
                    ->assertSee(__('dashboard.panels.total_fee'))
                    ->assertSee('70,000')
                    ->assertSee('-30,000')
                    ->assertSee('170,000');
            }
            if ($label === 'all_negative') {
                $this->actingAs($admin)->get(route('dashboard'))
                    ->assertOk()
                    ->assertSee('data-test="settlement-no-positive-payable"', false)
                    ->assertSee(__('dashboard.panels.no_positive_payable'))
                    ->assertSee(__('dashboard.panels.negative_carry_fee'))
                    ->assertSee('-50,000');
            }
        }
    }

    public function test_dashboard_institution_revenue_gates_list_and_detail_links_separately(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-15 10:00:00', 'Asia/Shanghai'));
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $channel = DirectCustomerChannel::query()->firstOrFail();
        $customer = Customer::query()->create([
            'code' => 'INST-GATE-CUST',
            'name' => '机构权限客户',
            'source_type' => 'direct',
            'direct_channel_id' => $channel->id,
            'owner_id' => $admin->id,
        ]);
        $institutionId = (int) DB::table('institutions')->value('id');
        Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $institutionId,
            'source_type' => 'direct',
            'owner_id' => $admin->id,
            'project_name' => '机构权限测试单',
            'amount_krw' => 120000,
            'status' => 'completed',
            'record_status' => 'active',
            'occurred_on' => '2026-09-10',
            'completed_on' => '2026-09-10',
            'completed_at' => CarbonImmutable::parse('2026-09-10 10:00:00', 'Asia/Shanghai'),
            'completion_precision' => 'datetime',
        ]);

        $permissions = app(PermissionManagementGateway::class);
        $listOnlyRoleId = $permissions->saveRole(
            null,
            'dash_inst_list_only',
            '看板机构列表岗',
            '',
            [
                'dashboard.view' => ['organization_read'],
                'direct.customers.view' => ['organization_read'],
                'direct.orders.view' => ['organization_read'],
                'institutions.sales.view' => ['organization_read'],
            ],
            '仅机构列表',
            $admin->id,
        );
        $listOnlyUser = User::factory()->create();
        $permissions->assignRoles($listOnlyUser->id, [$listOnlyRoleId], '测试', $admin->id, $listOnlyUser->fresh()->permission_version);

        $this->actingAs($listOnlyUser)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('data-test="institution-revenue-panel"', false)
            ->assertSee(route('reports.institution-sales', ['month' => '2026-09']), false)
            ->assertDontSee(route('reports.institution-sales.show', ['institution' => $institutionId, 'month' => '2026-09']), false);

        $noInstRoleId = $permissions->saveRole(
            null,
            'dash_no_inst',
            '看板无机构权岗',
            '',
            [
                'dashboard.view' => ['organization_read'],
                'direct.customers.view' => ['organization_read'],
                'direct.orders.view' => ['organization_read'],
            ],
            '无机构报表权',
            $admin->id,
        );
        $noInstUser = User::factory()->create();
        $permissions->assignRoles($noInstUser->id, [$noInstRoleId], '测试', $admin->id, $noInstUser->fresh()->permission_version);

        $this->actingAs($noInstUser)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('data-test="institution-revenue-panel"', false)
            ->assertDontSee(route('reports.institution-sales', ['month' => '2026-09']), false)
            ->assertDontSee(route('reports.institution-sales.show', ['institution' => $institutionId, 'month' => '2026-09']), false);

        $this->actingAs($admin)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('data-test="institution-revenue-panel"', false)
            ->assertSee(route('reports.institution-sales', ['month' => '2026-09']), false)
            ->assertSee(route('reports.institution-sales.show', ['institution' => $institutionId, 'month' => '2026-09']), false);
    }
}
