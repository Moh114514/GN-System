<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Agent\Application\Contracts\AgentBusinessGroupAssignmentGateway;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentGradeAssignment;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\Agent\Infrastructure\Models\PolicyGrade;
use App\Modules\Agent\Infrastructure\Models\PolicySystem;
use App\Modules\Auth\Application\Contracts\BusinessGroupManagementGateway;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use App\Modules\Auth\Domain\UserRole;
use App\Modules\Config\Infrastructure\Models\DictionaryItem;
use App\Modules\Config\Infrastructure\Models\Institution;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Order\Application\Services\OrderManagementWorkspace;
use App\Modules\Order\Infrastructure\Models\Appointment;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Order\Presentation\Livewire\OrderCenter;
use App\Modules\Order\Presentation\Livewire\OrderDetail;
use App\Modules\Order\Presentation\Livewire\OrderEdit;
use App\Modules\Settlement\Infrastructure\Models\CommissionRule;
use App\Modules\Settlement\Infrastructure\Models\OrderCommission;
use App\Modules\Settlement\Infrastructure\Models\Settlement;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class OrderManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_internal_user_can_open_order_center_from_primary_navigation(): void
    {
        $user = User::factory()->superAdmin()->withTwoFactor()->create();

        $this->actingAs($user)->get(route('orders.index'))
            ->assertOk()
            ->assertSee('订单管理')
            ->assertSee('机构表单回传')
            ->assertDontSee('新建订单')
            ->assertDontSee('标记完成')
            ->assertSee('href="'.route('orders.index', ['sourceTypeFilter' => 'agent']).'"', false)
            ->assertSee('href="'.route('orders.index', ['sourceTypeFilter' => 'direct']).'"', false)
            ->assertDontSee('功能将在后续阶段开放');
    }

    public function test_order_center_clamps_long_project_names_without_changing_the_source_text(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $user = User::factory()->create();
        $institution = Institution::query()->firstOrFail();
        $agent = $this->agent();
        $customer = $this->customer($agent, $user->id);
        $projectName = '超声刀400 240万韩元，皮秒祛斑（Pico toning）20万韩元，Lituo 1V，面部提升及长期护理组合项目';
        $order = Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $institution->id,
            'agent_id' => $agent->id,
            'project_name' => $projectName,
            'amount_krw' => 2400000,
            'status' => 'pending',
            'owner_id' => $user->id,
        ]);

        Livewire::actingAs($user)->test(OrderCenter::class)
            ->assertSee($projectName)
            ->assertSee('TEST-JG-0001')
            ->assertSee('测试订单客户')
            ->assertSee($institution->name)
            ->assertSee(__('orders.fields.project_name'))
            ->assertSee(__('orders.fields.transaction_amount'))
            ->assertSee('grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5', false)
            ->assertSee('line-clamp-2', false)
            ->assertSee('min-h-[230px]', false)
            ->assertDontSee(' h-[230px]', false)
            ->assertSee('title="'.$projectName.'"', false)
            ->assertDontSee('<table', false)
            ->assertSee('#'.$order->id);
    }

    public function test_order_center_filters_by_creation_or_consumption_date_in_application_timezone(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $user = User::factory()->create();
        $institution = Institution::query()->firstOrFail();
        $agent = $this->agent();
        $customer = $this->customer($agent, $user->id);
        $inside = Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $institution->id,
            'agent_id' => $agent->id,
            'project_name' => '日期范围内订单',
            'amount_krw' => 100000,
            'status' => 'completed',
            'owner_id' => $user->id,
            'occurred_on' => '2026-09-02',
            'completed_at' => CarbonImmutable::parse('2026-09-02 23:59:59.999999', config('app.timezone')),
            'created_at' => CarbonImmutable::parse('2026-09-01 00:00:00', config('app.timezone')),
        ]);
        $outside = Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $institution->id,
            'agent_id' => $agent->id,
            'project_name' => '日期范围外订单',
            'amount_krw' => 200000,
            'status' => 'completed',
            'owner_id' => $user->id,
            'occurred_on' => '2026-09-03',
            'completed_at' => CarbonImmutable::parse('2026-09-03 00:00:00', config('app.timezone')),
            'created_at' => CarbonImmutable::parse('2026-09-02 00:00:00', config('app.timezone')),
        ]);

        $component = Livewire::actingAs($user)->test(OrderCenter::class);
        $component
            ->set('dateField', 'created_at')
            ->set('dateFrom', '2026-09-01')
            ->set('dateTo', '2026-09-01')
            ->assertSee('#'.$inside->id)
            ->assertDontSee('#'.$outside->id);
        $component
            ->set('dateTo', '')
            ->set('dateFrom', '')
            ->set('dateField', 'occurred_on')
            ->set('dateFrom', '2026-09-02')
            ->set('dateTo', '2026-09-02')
            ->assertSee('#'.$inside->id)
            ->assertDontSee('#'.$outside->id);
        $component->assertDontSee(__('orders.fields.completed_date'));
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(__('orders.errors.invalid_date_field'));
        app(OrderManagementWorkspace::class)->paginate(['date_field' => 'completed_at'], 20);
    }

    public function test_direct_order_owner_filter_drills_down_without_exposing_other_managers_orders(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $ownerA = User::factory()->create(['name' => '线上订单负责人 A', 'role' => UserRole::DirectCustomerManager]);
        $ownerB = User::factory()->create(['name' => '线上订单负责人 B', 'role' => UserRole::DirectCustomerManager]);
        $institution = Institution::query()->firstOrFail();
        $channelId = (int) DB::table('direct_customer_channels')->where('code', 'wechat')->value('id');
        $customerA = Customer::query()->create([
            'code' => 'ORDER-DIRECT-A',
            'name' => '线上订单客户 A',
            'source_type' => 'direct',
            'direct_channel_id' => $channelId,
            'owner_id' => $ownerA->id,
        ]);
        $customerB = Customer::query()->create([
            'code' => 'ORDER-DIRECT-B',
            'name' => '线上订单客户 B',
            'source_type' => 'direct',
            'direct_channel_id' => $channelId,
            'owner_id' => $ownerB->id,
        ]);
        $orderA = Order::query()->create([
            'customer_id' => $customerA->id,
            'institution_id' => $institution->id,
            'source_type' => 'direct',
            'project_name' => '负责人 A 线上订单',
            'amount_krw' => 100000,
            'status' => 'completed',
            'owner_id' => $ownerA->id,
            'occurred_on' => '2026-09-10',
        ]);
        $orderB = Order::query()->create([
            'customer_id' => $customerB->id,
            'institution_id' => $institution->id,
            'source_type' => 'direct',
            'project_name' => '负责人 B 线上订单',
            'amount_krw' => 200000,
            'status' => 'completed',
            'owner_id' => $ownerB->id,
            'occurred_on' => '2026-09-11',
        ]);

        $filters = [
            'sourceTypeFilter' => 'direct',
            'ownerIdFilter' => $ownerA->id,
            'dateField' => 'occurred_on',
            'dateFrom' => '2026-09-01',
            'dateTo' => '2026-09-30',
        ];
        $this->actingAs($admin)->get(route('orders.index', $filters))
            ->assertOk()
            ->assertSee('线上订单负责人 A')
            ->assertSee('#'.$orderA->id)
            ->assertDontSee('#'.$orderB->id);

        $this->actingAs($ownerA)->get(route('orders.index', [...$filters, 'ownerIdFilter' => $ownerB->id]))
            ->assertOk()
            ->assertSee('线上订单负责人 A')
            ->assertDontSee('#'.$orderB->id);
    }

    public function test_completed_order_card_shows_consumption_and_expected_settlement_without_first_registration_time(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $user = User::factory()->create();
        $institution = Institution::query()->firstOrFail();
        $agent = $this->agent();
        $customer = $this->customer($agent, $user->id);
        $order = Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $institution->id,
            'agent_id' => $agent->id,
            'project_name' => '独立完成时间订单',
            'amount_krw' => 100000,
            'status' => 'completed',
            'owner_id' => $user->id,
            'occurred_on' => '2026-09-22',
            'completed_at' => CarbonImmutable::parse('2026-09-23 14:05:00', config('app.timezone')),
            'completion_precision' => 'datetime',
        ]);

        Livewire::actingAs($user)->test(OrderCenter::class)
            ->assertSee('消费日期')
            ->assertSee('2026-09-22')
            ->assertDontSee('首次登记时间')
            ->assertDontSee('2026-09-23 14:05')
            ->assertSee('预计结算日期')
            ->assertSee('2026-10-10')
            ->assertSee('#'.$order->id);
        $this->assertSame('agent', app(OrderManagementWorkspace::class)->paginate([], 20)->getCollection()->first()['source_type']);
    }

    public function test_date_precision_order_card_shows_no_midnight_completion_timestamp(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $user = User::factory()->create();
        $institution = Institution::query()->firstOrFail();
        $agent = $this->agent();
        $customer = $this->customer($agent, $user->id);
        $order = Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $institution->id,
            'agent_id' => $agent->id,
            'project_name' => '僅有日期精度的歷史訂單',
            'amount_krw' => 100000,
            'status' => 'completed',
            'owner_id' => $user->id,
            'occurred_on' => '2026-09-22',
            'completed_at' => CarbonImmutable::parse('2026-09-22 00:00:00', config('app.timezone')),
            'completion_precision' => 'date',
        ]);

        Livewire::actingAs($user)->test(OrderCenter::class)
            ->assertSee('消费日期')
            ->assertSee('2026-09-22')
            ->assertDontSee('2026-09-22 00:00')
            ->assertSee(__('orders.sources.agent').' · '.$agent->name)
            ->assertSee('→')
            ->assertDontSee(__('orders.center.view_details'));

        $this->assertSame('date', $order->refresh()->completion_precision);
        $this->assertSame((int) $order->id, (int) app(OrderManagementWorkspace::class)->paginate([], 20)->getCollection()->first()['id']);
    }

    public function test_order_center_search_matches_any_order_item_project(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $user = User::factory()->create();
        $institution = Institution::query()->firstOrFail();
        $agent = $this->agent();
        $customer = $this->customer($agent, $user->id);
        $order = Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $institution->id,
            'agent_id' => $agent->id,
            'project_name' => '水光针',
            'treatment_project_snapshot' => '水光针',
            'amount_krw' => 900000,
            'status' => 'completed',
            'owner_id' => $user->id,
        ]);
        $order->items()->createMany([
            [
                'project_snapshot' => '水光针',
                'quantity' => '1',
                'unit_price_krw' => 500000,
                'amount_krw' => 500000,
            ],
            [
                'project_snapshot' => 'Botox',
                'quantity' => '1',
                'unit_price_krw' => 400000,
                'amount_krw' => 400000,
            ],
        ]);

        $this->actingAs($user);
        $result = app(OrderManagementWorkspace::class)->paginate(['search' => 'Botox'], 20);

        $this->assertSame(1, $result->total());
        $this->assertSame($order->id, $result->getCollection()->first()['id']);
        Livewire::actingAs($user)
            ->test(OrderCenter::class)
            ->set('search', 'Botox')
            ->assertSee('#'.$order->id);
    }

    public function test_korean_users_see_translated_order_center_labels(): void
    {
        $user = User::factory()->create(['preferred_locale' => 'ko_KR']);

        $this->actingAs($user)->get(route('orders.index'))
            ->assertOk()
            ->assertSee('주문 관리')
            ->assertSee('기관 양식 회신')
            ->assertDontSee('새 주문')
            ->assertDontSee('완료로 표시')
            ->assertSee('주문 번호, 고객 또는 프로젝트 검색');
    }

    public function test_order_center_routes_formal_orders_through_institution_return_page(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get(route('institution-returns.index'))
            ->assertOk()
            ->assertSee('机构表单回传')
            ->assertSee('下载固定模板')
            ->assertSee('校验并生成订单');
    }

    public function test_pending_order_can_be_edited_and_detail_page_has_parent_navigation(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $user = User::factory()->superAdmin()->withTwoFactor()->create();
        $institution = Institution::query()->firstOrFail();
        $agent = $this->agent();
        $customer = Customer::query()->create([
            'code' => 'TEST-JG-0003',
            'name' => '订单详情客户',
            'source_agent_id' => $agent->id,
            'owner_id' => $user->id,
        ]);

        $order = Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $institution->id,
            'agent_id' => $agent->id,
            'project_name' => '初始项目',
            'amount_krw' => 100000,
            'status' => 'pending',
            'owner_id' => $user->id,
        ]);
        $this->actingAs($user)->get(route('orders.show', $order))
            ->assertOk()
            ->assertSee('订单详情')
            ->assertSee('返回订单管理')
            ->assertSee('href="'.route('orders.index').'"', false)
            ->assertSee('data-test="order-header-actions"', false)
            ->assertSee('更改状态')
            ->assertDontSee('data-test="order-actions"', false)
            ->assertDontSee('等待机构回传表单')
            ->assertDontSee('保存状态');

        $this->actingAs($user)->get(route('orders.edit', $order))
            ->assertOk()
            ->assertSee('编辑订单状态')
            ->assertSee('href="'.route('orders.show', $order).'"', false);

        Livewire::actingAs($user)
            ->test(OrderEdit::class, ['order' => $order->id])
            ->set('items.0.project_name', '更新后的项目')
            ->set('items.0.amount_krw', '120000')
            ->set('items.0.unit_price_krw', '120000')
            ->set('reasonCode', 'misentry')
            ->set('reason', '修正订单项目和金额')
            ->call('save')
            ->assertHasNoErrors();

        $order->items()->create([
            'project_snapshot' => '第二个订单项目',
            'quantity' => 2,
            'unit_price_krw' => 25000,
            'amount_krw' => 50000,
            'notes' => '第二行备注',
        ]);
        $order->update(['amount_krw' => 170000]);

        $project = DictionaryItem::query()->create([
            'type' => 'treatment_project',
            'code' => 'LASER',
            'name' => '激光治疗',
            'is_active' => true,
        ]);
        $language = DictionaryItem::query()->create([
            'type' => 'translator_language',
            'code' => 'KO',
            'name' => '韩语',
            'is_active' => true,
        ]);

        Livewire::actingAs($user)
            ->test(OrderEdit::class, ['order' => $order->id])
            ->set('items.0.treatment_project_id', (string) $project->id)
            ->call('selectTreatmentProject', 0)
            ->set('items.0.project_name', '手工篡改名称')
            ->set('translatorLanguageId', (string) $language->id)
            ->set('reasonCode', 'misentry')
            ->set('reason', '改用标准项目和语种')
            ->call('save')
            ->assertHasNoErrors();

        $project->update(['name' => '重命名项目']);
        $language->update(['name' => '重命名语种']);
        Livewire::actingAs($user)
            ->test(OrderEdit::class, ['order' => $order->id])
            ->set('notes', '仅修改备注')
            ->set('reasonCode', 'misentry')
            ->set('reason', '补充订单备注')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(2, $order->items()->count());
        $this->assertDatabaseHas('order_items', [
            'order_id' => $order->id,
            'project_snapshot' => '激光治疗',
            'amount_krw' => 120000,
        ]);
        $this->assertDatabaseHas('order_items', [
            'order_id' => $order->id,
            'project_snapshot' => '第二个订单项目',
            'quantity' => '2.000',
            'amount_krw' => 50000,
            'notes' => '第二行备注',
        ]);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'project_name' => '激光治疗',
            'treatment_project_id' => $project->id,
            'treatment_project_snapshot' => '激光治疗',
            'translator_language_id' => $language->id,
            'translator_language_snapshot' => '韩语',
            'amount_krw' => 170000,
            'status' => 'pending',
        ]);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'updated',
        ]);
        $latestAudit = DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $order->id)->where('event', 'updated')->latest('id')->value('properties');
        $this->assertStringContainsString('treatment_project_id', (string) $latestAudit);
        $this->assertStringContainsString('treatment_project_snapshot', (string) $latestAudit);
    }

    public function test_completed_order_amount_correction_uses_latest_confirmed_rate_without_current_month_rule(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $owner = User::factory()->create();
        $institution = Institution::query()->firstOrFail();
        $agent = $this->agent();
        $customer = $this->customer($agent, $owner->id);
        $gradeAssignment = AgentGradeAssignment::query()->where('agent_id', $agent->id)->firstOrFail();
        $gradeAssignment->update(['effective_month' => '2026-07-01']);
        CommissionRule::query()->where('policy_grade_id', $gradeAssignment->policy_grade_id)
            ->where('institution_id', $institution->id)->delete();
        CommissionRule::query()->create([
            'policy_grade_id' => $gradeAssignment->policy_grade_id,
            'institution_id' => $institution->id,
            'rate_bps' => 2000,
            'effective_month' => '2026-11-01',
            'is_active' => true,
        ]);
        [$order, $commission] = $this->completedOrderWithHistoricalSnapshot($owner, $customer, $institution, $agent, 10000, '2026-10-15', 1500);

        Livewire::actingAs($admin)
            ->test(OrderEdit::class, ['order' => $order->id])
            ->set('items.0.amount_krw', '12000')
            ->set('items.0.unit_price_krw', '12000')
            ->set('reasonCode', 'misentry')
            ->set('reason', '更正十月订单金额')
            ->assertSee('15.00%')
            ->assertSee('1,800')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(12000, (int) $order->fresh()->amount_krw);
        $this->assertSame(1500, (int) $commission->fresh()->rate_bps);
        $this->assertSame(1800, (int) $commission->fresh()->amount_krw);
        $this->assertSame('confirmed_snapshot', $commission->fresh()->rule_snapshot['last_correction_basis']);

        Livewire::actingAs($admin)
            ->test(OrderEdit::class, ['order' => $order->id])
            ->set('notes', '仅补充备注')
            ->set('reasonCode', 'misentry')
            ->set('reason', '只更正订单备注')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertCount(1, $commission->fresh()->rule_snapshot['corrections']);
        $this->assertSame(1500, (int) $commission->fresh()->rate_bps);

        Livewire::actingAs($admin)
            ->test(OrderEdit::class, ['order' => $order->id])
            ->set('occurredOn', '2026-11-01')
            ->assertSee('20.00%')
            ->set('reasonCode', 'misentry')
            ->set('reason', '按新消费日期重新匹配费率')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame(2000, (int) $commission->fresh()->rate_bps);
        $this->assertSame(2400, (int) $commission->fresh()->amount_krw);
        $this->assertSame('matched_effective_rule', $commission->fresh()->rule_snapshot['last_correction_basis']);

        CommissionRule::query()->where('policy_grade_id', $gradeAssignment->policy_grade_id)
            ->where('institution_id', $institution->id)
            ->whereDate('effective_month', '2026-11-01')
            ->update(['rate_bps' => 3000]);
        Livewire::actingAs($admin)
            ->test(OrderEdit::class, ['order' => $order->id])
            ->set('items.0.amount_krw', '13000')
            ->set('items.0.unit_price_krw', '13000')
            ->set('reasonCode', 'misentry')
            ->set('reason', '连续更正订单金额')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame(2000, (int) $commission->fresh()->rate_bps);
        $this->assertSame(2600, (int) $commission->fresh()->amount_krw);
    }

    public function test_completed_order_date_correction_without_a_matching_rule_rolls_back(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $owner = User::factory()->create();
        $institution = Institution::query()->firstOrFail();
        $agent = $this->agent();
        $customer = $this->customer($agent, $owner->id);
        $gradeAssignment = AgentGradeAssignment::query()->where('agent_id', $agent->id)->firstOrFail();
        $gradeAssignment->update(['effective_month' => '2026-07-01']);
        CommissionRule::query()->where('policy_grade_id', $gradeAssignment->policy_grade_id)
            ->where('institution_id', $institution->id)->delete();
        CommissionRule::query()->create([
            'policy_grade_id' => $gradeAssignment->policy_grade_id,
            'institution_id' => $institution->id,
            'rate_bps' => 2000,
            'effective_month' => '2026-11-01',
            'is_active' => true,
        ]);
        [$order, $commission] = $this->completedOrderWithHistoricalSnapshot($owner, $customer, $institution, $agent, 10000, '2026-10-15', 1500);
        Livewire::actingAs($admin)
            ->test(OrderEdit::class, ['order' => $order->id])
            ->set('occurredOn', '2026-09-15')
            ->set('reasonCode', 'misentry')
            ->set('reason', '缺少九月有效规则')
            ->call('save');

        $this->assertSame('2026-10-15', $order->fresh()->occurred_on->toDateString());
        $this->assertSame(10000, (int) $order->fresh()->amount_krw);
        $this->assertSame(1500, (int) $commission->fresh()->rate_bps);
        $this->assertSame(1500, (int) $commission->fresh()->amount_krw);
        $this->assertArrayNotHasKey('corrections', $commission->fresh()->rule_snapshot);
    }

    public function test_order_edit_rejects_a_stale_optimistic_lock(): void
    {
        $this->freezeSecond();
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $owner = User::factory()->create();
        $institution = Institution::query()->firstOrFail();
        $agent = $this->agent();
        $customer = $this->customer($agent, $owner->id);
        $order = Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $institution->id,
            'agent_id' => $agent->id,
            'project_name' => '乐观锁测试项目',
            'amount_krw' => 10000,
            'status' => 'pending',
            'owner_id' => $owner->id,
        ]);
        $first = Livewire::actingAs($admin)->test(OrderEdit::class, ['order' => $order->id]);
        $stale = Livewire::actingAs($admin)->test(OrderEdit::class, ['order' => $order->id]);

        $this->travel(1)->seconds();
        $first->set('notes', '第一次保存')
            ->set('reasonCode', 'misentry')
            ->set('reason', '先提交的更正')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('orders.show', $order->id));
        $stale->set('translatorName', '不应保存')
            ->set('reasonCode', 'misentry')
            ->set('reason', '使用过期页面提交')
            ->call('save');

        $this->assertSame('第一次保存', $order->fresh()->notes);
        $this->assertNull($order->fresh()->translator_name);
        $this->assertSame(1, DB::table('activity_log')->where('log_name', 'order')->where('subject_id', $order->id)->where('event', 'updated')->count());
    }

    public function test_paid_order_corrections_preserve_original_bill_and_chain_deltas(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $owner = User::factory()->create();
        $institution = Institution::query()->firstOrFail();
        $agent = $this->agent();
        $customer = $this->customer($agent, $owner->id);
        $gradeAssignment = AgentGradeAssignment::query()->where('agent_id', $agent->id)->firstOrFail();
        $gradeAssignment->update(['effective_month' => '2026-07-01']);
        CommissionRule::query()->where('policy_grade_id', $gradeAssignment->policy_grade_id)
            ->where('institution_id', $institution->id)->delete();
        CommissionRule::query()->create([
            'policy_grade_id' => $gradeAssignment->policy_grade_id,
            'institution_id' => $institution->id,
            'rate_bps' => 2000,
            'effective_month' => '2026-11-01',
            'is_active' => true,
        ]);
        [$order, $commission] = $this->completedOrderWithHistoricalSnapshot($owner, $customer, $institution, $agent, 10000, '2026-10-15', 1500);
        $settlement = Settlement::query()->create([
            'agent_id' => $agent->id,
            'period_start' => '2026-10-01',
            'period_end' => '2026-10-31',
            'status' => 'paid',
            'generation_status' => 'generated',
            'total_consumption_krw' => 10000,
            'total_commission_krw' => 1500,
            'item_count' => 1,
        ]);
        DB::table('settlement_items')->insert([
            'settlement_id' => $settlement->id,
            'order_commission_id' => $commission->id,
            'consumption_krw' => 10000,
            'commission_krw' => 1500,
            'rule_snapshot' => json_encode(['source' => 'historical_import'], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ([12000, 11000] as $index => $amount) {
            Livewire::actingAs($admin)
                ->test(OrderEdit::class, ['order' => $order->id])
                ->set('items.0.amount_krw', (string) $amount)
                ->set('items.0.unit_price_krw', (string) $amount)
                ->set('reasonCode', 'misentry')
                ->set('reason', '已付款订单连续更正 '.($index + 1))
                ->call('save')
                ->assertHasNoErrors();
            $this->assertSame($amount, (int) $order->fresh()->amount_krw);
            $this->assertSame($index + 1, DB::table('settlement_adjustments')->where('source_order_id', $order->id)->count());
        }

        $adjustments = DB::table('settlement_adjustments')->where('source_order_id', $order->id)->orderBy('id')->get();
        $this->assertCount(2, $adjustments);
        $this->assertSame(300, (int) $adjustments[0]->commission_delta_krw);
        $this->assertSame(-150, (int) $adjustments[1]->commission_delta_krw);
        $this->assertSame(1000, (int) $adjustments->sum('consumption_delta_krw'));
        $this->assertSame(1500, (int) $settlement->fresh()->total_commission_krw);
        $this->assertSame(10000, (int) $settlement->fresh()->total_consumption_krw);
        $this->assertSame(1500, (int) $commission->fresh()->amount_krw);
        $this->assertSame(1500, (int) $commission->fresh()->rate_bps);
        $this->assertSame(11000, (int) $order->fresh()->amount_krw);
        $this->assertTrue((bool) $order->fresh()->settlement_excluded);
    }

    public function test_paid_order_date_correction_rematches_rate_and_amount_correction_keeps_latest_rule(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $owner = User::factory()->create();
        $institution = Institution::query()->firstOrFail();
        $agent = $this->agent();
        $customer = $this->customer($agent, $owner->id);
        $gradeAssignment = AgentGradeAssignment::query()->where('agent_id', $agent->id)->firstOrFail();
        $gradeAssignment->update(['effective_month' => '2026-07-01']);
        CommissionRule::query()->where('policy_grade_id', $gradeAssignment->policy_grade_id)
            ->where('institution_id', $institution->id)->delete();
        $novemberRule = CommissionRule::query()->create([
            'policy_grade_id' => $gradeAssignment->policy_grade_id,
            'institution_id' => $institution->id,
            'rate_bps' => 2000,
            'effective_month' => '2026-11-01',
            'is_active' => true,
        ]);
        [$order, $commission] = $this->completedOrderWithHistoricalSnapshot($owner, $customer, $institution, $agent, 10000, '2026-10-15', 1500);
        $settlement = Settlement::query()->create([
            'agent_id' => $agent->id,
            'period_start' => '2026-10-01',
            'period_end' => '2026-10-31',
            'status' => 'paid',
            'generation_status' => 'generated',
            'total_consumption_krw' => 10000,
            'total_commission_krw' => 1500,
            'item_count' => 1,
        ]);
        DB::table('settlement_items')->insert([
            'settlement_id' => $settlement->id,
            'order_commission_id' => $commission->id,
            'consumption_krw' => 10000,
            'commission_krw' => 1500,
            'rule_snapshot' => json_encode(['source' => 'historical_import'], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Livewire::actingAs($admin)
            ->test(OrderEdit::class, ['order' => $order->id])
            ->set('occurredOn', '2026-11-01')
            ->set('reasonCode', 'misentry')
            ->set('reason', '更正消费日期至11月')
            ->assertSeeText('20.00%')
            ->assertSeeText('2026-11')
            ->assertSeeText('500')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('2026-11-01', $order->fresh()->occurred_on->toDateString());
        $firstAdjustment = DB::table('settlement_adjustments')->where('source_order_id', $order->id)->firstOrFail();
        $firstSnapshot = json_decode($firstAdjustment->snapshot, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(0, (int) $firstAdjustment->consumption_delta_krw);
        $this->assertSame(500, (int) $firstAdjustment->commission_delta_krw);
        $this->assertSame(2000, $firstSnapshot['after']['rate_bps']);
        $this->assertSame('grade_institution_rule', $firstSnapshot['after']['rule_source']);
        $this->assertSame($novemberRule->id, $firstSnapshot['after']['rule_id']);
        $this->assertSame('2026-11-01', $firstSnapshot['after']['rule_effective_month']);

        Livewire::actingAs($admin)
            ->test(OrderEdit::class, ['order' => $order->id])
            ->set('items.0.amount_krw', '12000')
            ->set('items.0.unit_price_krw', '12000')
            ->set('reasonCode', 'misentry')
            ->set('reason', '沿用最新确认费率更正金额')
            ->call('save')
            ->assertHasNoErrors();

        $adjustments = DB::table('settlement_adjustments')->where('source_order_id', $order->id)->orderBy('id')->get();
        $this->assertCount(2, $adjustments);
        $secondSnapshot = json_decode($adjustments[1]->snapshot, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(400, (int) $adjustments[1]->commission_delta_krw);
        $this->assertSame(2000, $secondSnapshot['after']['rate_bps']);
        $this->assertSame('grade_institution_rule', $secondSnapshot['after']['rule_source']);
        $this->assertSame($novemberRule->id, $secondSnapshot['after']['rule_id']);
        $this->assertSame('2026-11-01', $secondSnapshot['after']['rule_effective_month']);
        $this->assertSame(1500, (int) $commission->fresh()->amount_krw);
        $this->assertSame(1500, (int) $settlement->fresh()->total_commission_krw);
    }

    public function test_customer_service_cannot_open_order_edit_page(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $user = User::factory()->create();
        $institution = Institution::query()->firstOrFail();
        $agent = $this->agent();
        $customer = Customer::query()->create([
            'code' => 'TEST-JG-CS-EDIT',
            'name' => '客服编辑权限客户',
            'source_agent_id' => $agent->id,
            'owner_id' => $user->id,
        ]);
        $order = Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $institution->id,
            'agent_id' => $agent->id,
            'project_name' => '客服不可编辑订单',
            'amount_krw' => 10000,
            'status' => 'pending',
            'owner_id' => $user->id,
        ]);

        $this->actingAs($user)->get(route('orders.edit', $order))->assertForbidden();
    }

    public function test_bd_can_edit_only_orders_for_assigned_agents(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $bd = User::factory()->create(['role' => UserRole::BdManager]);
        $institution = Institution::query()->firstOrFail();
        $assignedAgent = $this->agent();
        $otherAgent = Agent::query()->create([
            'agent_type_code_id' => $assignedAgent->agent_type_code_id,
            'code' => 'JG-OUT-OF-SCOPE',
            'name' => '范围外代理商',
            'cooperation_status' => 'active',
        ]);
        $groups = app(BusinessGroupManagementGateway::class);
        $groupId = $groups->create('PR5-SCOPE', 'PR5 scope', $admin->id, null)['id'];
        $groups->assignMember($groupId, $bd->id, '2026-01-01', null, 'PR5 scope', $admin->id, null);
        app(AgentBusinessGroupAssignmentGateway::class)->assign($assignedAgent->id, $groupId, '2026-01-01', null, 'PR5 scope', $admin->id, null);
        $customer = Customer::query()->create([
            'code' => 'PR5-SCOPE-CUSTOMER',
            'name' => 'PR5 scope customer',
            'source_agent_id' => $assignedAgent->id,
            'owner_id' => $bd->id,
        ]);
        $assignedOrder = Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $institution->id,
            'agent_id' => $assignedAgent->id,
            'project_name' => 'assigned order',
            'amount_krw' => 10000,
            'status' => 'pending',
            'owner_id' => $bd->id,
        ]);
        $outOfScopeOrder = Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $institution->id,
            'agent_id' => $otherAgent->id,
            'project_name' => 'out of scope order',
            'amount_krw' => 10000,
            'status' => 'pending',
            'owner_id' => $bd->id,
        ]);

        $this->actingAs($bd)->get(route('orders.edit', $assignedOrder))->assertOk();
        $this->actingAs($bd)->get(route('orders.edit', $outOfScopeOrder))->assertNotFound();
    }

    public function test_admin_can_cancel_soft_delete_restore_and_reopen_pending_order(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        // Stage 0 (both switches off): a cancelled order must stay deletable
        // through the unified delete modal using the legacy soft_delete action.
        config([
            'order_lifecycle.recovery_enabled' => false,
            'order_lifecycle.combined_actions_enabled' => false,
        ]);
        $user = User::factory()->create();
        $admin = User::factory()->create(['is_super_admin' => true, 'two_factor_confirmed_at' => now()]);
        $institution = Institution::query()->firstOrFail();
        $agent = $this->agent();
        $this->scope($agent, $user->id);
        $customer = Customer::query()->create([
            'code' => 'TEST-JG-0004',
            'name' => '订单生命周期客户',
            'source_agent_id' => $agent->id,
            'owner_id' => $user->id,
        ]);
        $order = Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $institution->id,
            'agent_id' => $agent->id,
            'project_name' => '生命周期项目',
            'amount_krw' => 200000,
            'status' => 'pending',
            'owner_id' => $user->id,
        ]);

        Livewire::actingAs($user)
            ->test(OrderDetail::class, ['order' => $order->id])
            ->set('targetStatus', 'cancelled')
            ->set('reasonCode', 'customer_cancel')
            ->set('reason', '普通用户不应执行取消')
            ->call('changeOrderStatus')
            ->assertHasErrors('targetStatus');
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'pending']);

        Livewire::actingAs($admin)
            ->test(OrderDetail::class, ['order' => $order->id])
            ->set('targetStatus', 'cancelled')
            ->set('reasonCode', 'customer_cancel')
            ->set('reason', '客户主动取消')
            ->call('changeOrderStatus')
            ->assertHasNoErrors();
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'cancelled',
            'cancellation_reason' => '客户主动取消',
        ]);

        Livewire::actingAs($admin)
            ->test(OrderDetail::class, ['order' => $order->id])
            ->call('openDeleteModal')
            ->set('deleteReasonCode', 'misentry')
            ->set('reason', '取消订单归档')
            ->set('deleteReason', '取消订单归档')
            ->call('deleteOrder')
            ->assertHasNoErrors();

        $this->assertSoftDeleted('orders', ['id' => $order->id]);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'cancelled',
            'cancellation_reason' => '客户主动取消',
            'deletion_reason' => '取消订单归档',
        ]);

        Livewire::actingAs($admin)
            ->test(OrderDetail::class, ['order' => $order->id])
            ->call('restoreOrder')
            ->assertHasNoErrors()
            ->set('targetStatus', 'pending')
            ->set('reasonCode', 'customer_request')
            ->set('reason', '确认客户仍需继续办理')
            ->call('changeOrderStatus')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'pending',
            'deleted_at' => null,
            'cancelled_at' => null,
        ]);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'order', 'subject_id' => $order->id, 'event' => 'cancelled']);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'order', 'subject_id' => $order->id, 'event' => 'deleted']);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'order', 'subject_id' => $order->id, 'event' => 'restored']);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'order', 'subject_id' => $order->id, 'event' => 'reopened']);
    }

    public function test_super_admin_can_rollback_completed_order_with_reason(): void
    {
        config([
            'order_lifecycle.recovery_enabled' => true,
            'order_lifecycle.combined_actions_enabled' => true,
        ]);
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $user = User::factory()->create();
        $admin = User::factory()->create(['is_super_admin' => true, 'two_factor_confirmed_at' => now()]);
        $institution = Institution::query()->firstOrFail();
        $agent = $this->agent();
        $customer = $this->customer($agent, $user->id);
        $appointment = Appointment::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $institution->id,
            'owner_id' => $user->id,
            'status' => 'arrived',
            'arrived_at' => CarbonImmutable::parse('2026-08-03 14:00:00'),
            'scheduled_at' => CarbonImmutable::parse('2026-08-03 14:00:00'),
        ]);
        $order = Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $institution->id,
            'appointment_id' => $appointment->id,
            'agent_id' => $agent->id,
            'project_name' => '回退项目',
            'amount_krw' => 100000,
            'status' => 'completed',
            'occurred_on' => '2026-08-03',
            'completed_on' => '2026-08-03',
            'completed_at' => '2026-08-03 14:00:00',
            'completion_precision' => 'datetime',
            'owner_id' => $user->id,
        ]);
        OrderCommission::query()->create([
            'order_id' => $order->id,
            'agent_id' => $agent->id,
            'rate_bps' => 1000,
            'amount_krw' => 10000,
            'rule_snapshot' => [
                'rule_source' => 'policy_rule',
                'rule_id' => 1,
                'rule_effective_month' => '2026-08-01',
                'rate_bps' => 1000,
                'order_amount_krw' => 100000,
                'commission_amount_krw' => 10000,
                'agent' => ['id' => $agent->id],
                'institution_id' => $institution->id,
            ],
        ]);

        Livewire::actingAs($admin)
            ->test(OrderDetail::class, ['order' => $order->id])
            ->set('targetStatus', 'pending')
            ->set('reasonCode', 'misentry')
            ->set('reason', '客户要求重新确认成交信息')
            ->call('changeOrderStatus')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'pending',
            'occurred_on' => null,
            'completed_on' => null,
            'completed_at' => null,
            'completion_precision' => 'date',
        ]);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'order',
            'subject_id' => $order->id,
            'event' => 'completion_rolled_back',
        ]);
        $this->assertDatabaseHas('order_lifecycle_snapshots', [
            'order_id' => $order->id,
            'action' => 'rollback_completed',
            'before_status' => 'completed',
        ]);
        $latestAudit = DB::table('activity_log')
            ->where('log_name', 'order')
            ->where('subject_id', $order->id)
            ->where('event', 'completion_rolled_back')
            ->latest('id')
            ->first();
        $this->assertNotNull($latestAudit);
        $auditProperties = json_decode((string) $latestAudit->properties, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('2026-08-03', $auditProperties['before']['occurred_on'] ?? null);
        $this->assertArrayHasKey('occurred_on', $auditProperties['after']);
        $this->assertNull($auditProperties['after']['occurred_on']);
    }

    public function test_non_admin_cannot_read_recycle_bin_or_deleted_order_detail(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        config([
            'order_lifecycle.recovery_enabled' => false,
            'order_lifecycle.combined_actions_enabled' => false,
        ]);
        $admin = User::factory()->create(['is_super_admin' => true, 'two_factor_confirmed_at' => now()]);
        $user = User::factory()->create();
        $institution = Institution::query()->firstOrFail();
        $agent = $this->agent();
        $customer = $this->customer($agent, $user->id);
        $order = Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $institution->id,
            'agent_id' => $agent->id,
            'project_name' => '待删除订单',
            'amount_krw' => 100000,
            'status' => 'cancelled',
            'owner_id' => $user->id,
            'cancellation_reason' => '测试取消',
        ]);

        Livewire::actingAs($admin)
            ->test(OrderDetail::class, ['order' => $order->id])
            ->call('openDeleteModal')
            ->set('deleteReasonCode', 'misentry')
            ->set('deleteReason', '测试回收站')
            ->call('deleteOrder')
            ->assertHasNoErrors();

        $this->actingAs($user)->get(route('orders.show', $order->id))->assertNotFound();
        $this->actingAs($user)->get(route('orders.recycle-bin'))->assertForbidden();
        $this->actingAs($admin)->get(route('orders.index'))
            ->assertOk()
            ->assertSee('回收站')
            ->assertSee('href="'.route('orders.recycle-bin').'"', false);
        $this->actingAs($admin)->get(route('orders.recycle-bin'))
            ->assertOk()
            ->assertSee('订单回收站')
            ->assertSee('返回订单管理')
            ->assertSee('待删除订单');
        $this->actingAs($admin)->get(route('orders.show', $order->id))->assertOk();
    }

    public function test_authorized_employee_can_view_and_restore_only_in_scope_deleted_orders(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $employee = User::factory()->create();
        $institution = Institution::query()->firstOrFail();
        $agent = $this->agent();
        $this->scope($agent, $employee->id);
        $customer = Customer::query()->create([
            'code' => 'TEST-JG-0099',
            'name' => '授权回收站客户',
            'source_agent_id' => $agent->id,
            'owner_id' => $employee->id,
        ]);
        $order = Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $institution->id,
            'agent_id' => $agent->id,
            'project_name' => '授权回收站订单',
            'amount_krw' => 100000,
            'status' => 'cancelled',
            'owner_id' => $employee->id,
            'cancellation_reason' => '客户取消',
        ]);
        $order->delete();

        $permissions = app(PermissionManagementGateway::class);
        foreach (['offline.orders.recycle_bin.view', 'offline.orders.restore'] as $permission) {
            $permissions->setOverride($employee->id, $permission, 'grant', ['group'], '授权组内回收站恢复', $admin->id, $employee->fresh()->permission_version);
        }

        $this->actingAs($employee)->get(route('orders.recycle-bin'))
            ->assertOk()
            ->assertSee('授权回收站订单');

        Livewire::actingAs($employee)
            ->test(OrderDetail::class, ['order' => $order->id])
            ->call('restoreOrder')
            ->assertHasNoErrors();

        $this->assertNotSoftDeleted('orders', ['id' => $order->id]);
    }

    public function test_order_lifecycle_migration_refuses_rollback_when_business_data_exists(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $user = User::factory()->create();
        $institution = Institution::query()->firstOrFail();
        $agent = $this->agent();
        $customer = $this->customer($agent, $user->id);
        $order = Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $institution->id,
            'agent_id' => $agent->id,
            'project_name' => '回滚测试订单',
            'amount_krw' => 100000,
            'status' => 'pending',
            'owner_id' => $user->id,
        ]);
        $order->update([
            'status' => 'cancelled',
            'cancellation_reason' => '保留业务事实',
        ]);

        $migration = require database_path('migrations/2026_08_03_000500_add_order_lifecycle_management.php');
        $this->expectException(\RuntimeException::class);
        $migration->down();
    }

    private function agent(): Agent
    {
        $agent = Agent::query()->firstOrCreate(
            ['code' => 'TEST-JG'],
            [
                'agent_type_code_id' => AgentTypeCode::query()->where('code', 'JG')->value('id'),
                'name' => '测试代理商',
                'cooperation_started_on' => '2026-01-01',
                'cooperation_status' => 'active',
            ],
        );

        $system = PolicySystem::query()->firstOrCreate(['name' => '测试政策'], ['is_active' => true]);
        $grade = PolicyGrade::query()->firstOrCreate(
            ['policy_system_id' => $system->id, 'name' => '测试等级'],
            ['sort_order' => 10, 'is_active' => true],
        );
        AgentGradeAssignment::query()->firstOrCreate(
            ['agent_id' => $agent->id, 'policy_grade_id' => $grade->id, 'effective_month' => now()->startOfMonth()],
            ['reason' => '订单测试'],
        );
        CommissionRule::query()->firstOrCreate(
            ['policy_grade_id' => $grade->id, 'institution_id' => Institution::query()->firstOrFail()->id, 'effective_month' => now()->startOfMonth()],
            ['rate_bps' => 1000, 'is_active' => true],
        );

        return $agent;
    }

    /** @return array{0: Order, 1: OrderCommission} */
    private function completedOrderWithHistoricalSnapshot(User $owner, Customer $customer, Institution $institution, Agent $agent, int $amountKrw, string $occurredOn, int $rateBps): array
    {
        $order = Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $institution->id,
            'agent_id' => $agent->id,
            'project_name' => '历史快照订单',
            'amount_krw' => $amountKrw,
            'status' => 'completed',
            'owner_id' => $owner->id,
            'occurred_on' => $occurredOn,
            'completed_on' => $occurredOn,
            'completed_at' => CarbonImmutable::parse($occurredOn.' 12:00:00'),
            'completion_precision' => 'datetime',
        ]);
        $order->items()->create([
            'project_snapshot' => '历史项目',
            'quantity' => 1,
            'unit_price_krw' => $amountKrw,
            'amount_krw' => $amountKrw,
        ]);
        $commission = OrderCommission::query()->create([
            'order_id' => $order->id,
            'agent_id' => $agent->id,
            'rate_bps' => $rateBps,
            'amount_krw' => (int) round($amountKrw * $rateBps / 10000, 0, PHP_ROUND_HALF_UP),
            'rule_snapshot' => [
                'source' => 'historical_import',
                'institution' => $institution->name,
                'rate_bps' => $rateBps,
            ],
            'override_reason' => '保留确认的历史费率',
        ]);

        return [$order, $commission];
    }

    public function test_order_center_hides_institution_returns_button_without_permission_and_detail_highlights_settlement_date(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $user = User::factory()->create(['role' => UserRole::CustomerService]);
        $institution = Institution::query()->firstOrFail();
        $agent = $this->agent();
        $customer = $this->customer($agent, $user->id);

        app(PermissionManagementGateway::class)->setOverride(
            userId: $user->id,
            permission: 'institutions.returns.view',
            effect: 'deny',
            scopes: [],
            reason: 'Verify order center button respects institutions.returns.view permission',
            actorId: User::factory()->superAdmin()->withTwoFactor()->create()->id,
            expectedVersion: (int) $user->fresh()->permission_version,
        );

        $this->actingAs($user->fresh())->get(route('orders.index'))
            ->assertOk()
            ->assertDontSee(route('institution-returns.index'), false);

        $order = Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $institution->id,
            'agent_id' => $agent->id,
            'project_name' => '结算高亮订单',
            'amount_krw' => 150000,
            'status' => 'completed',
            'occurred_on' => '2026-08-03',
            'completed_on' => '2026-08-03',
            'owner_id' => $user->id,
        ]);

        $this->actingAs($user)->get(route('orders.show', $order))
            ->assertOk()
            ->assertSee('text-red-600', false);
    }

    private function customer(Agent $agent, int $ownerId): Customer
    {
        $this->scope($agent, $ownerId);

        return Customer::query()->create([
            'code' => 'TEST-JG-0001',
            'name' => '测试订单客户',
            'source_agent_id' => $agent->id,
            'owner_id' => $ownerId,
        ]);
    }

    private function scope(Agent $agent, int $ownerId): void
    {
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->actingAs($admin);
        $groups = app(BusinessGroupManagementGateway::class);
        $groupId = $groups->create('ORDER-'.$ownerId.'-'.$agent->id, 'Order test scope', $admin->id, null)['id'];
        $groups->assignMember($groupId, $ownerId, '2026-01-01', null, 'Order test scope', $admin->id, null);
        app(AgentBusinessGroupAssignmentGateway::class)->assign($agent->id, $groupId, '2026-01-01', null, 'Order test scope', $admin->id, null);
    }
}
