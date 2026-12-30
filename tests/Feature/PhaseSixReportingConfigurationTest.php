<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Agent\Application\Contracts\AgentBusinessGroupAssignmentGateway;
use App\Modules\Auth\Application\Contracts\BusinessGroupManagementGateway;
use App\Modules\Auth\Application\Contracts\UserManagementGateway;
use App\Modules\Auth\Domain\UserRole;
use App\Modules\Auth\Infrastructure\Notifications\InternalUserInvitationNotification;
use App\Modules\Config\Application\Services\ConfigurationCatalogManager;
use App\Modules\Config\Infrastructure\Models\Institution;
use App\Modules\Customer\Application\Contracts\ConfigurationHistoryGateway as CustomerConfigurationHistory;
use App\Modules\Customer\Domain\BlindIndex;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Customer\Infrastructure\Models\CustomerIdentityDocument;
use App\Modules\Customer\Infrastructure\Models\CustomerStatus;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Report\Application\Services\DashboardExportGenerator;
use App\Modules\Report\Application\Services\DashboardRangeFactory;
use App\Modules\Report\Application\Services\DashboardService;
use App\Modules\Report\Application\Services\ReportExportManager;
use App\Modules\Report\Application\Services\ReportSearch;
use App\Modules\Report\Application\Services\ReportSearchExportGenerator;
use App\Modules\Report\Infrastructure\Models\ReportExport;
use App\Modules\Report\Jobs\GenerateReportExport;
use App\Modules\Report\Presentation\Livewire\Dashboard;
use App\Modules\Report\Presentation\Livewire\ReportSearchPage;
use App\Modules\Settlement\Infrastructure\Models\DirectOrderCommission;
use App\Modules\Settlement\Infrastructure\Models\OrderCommission;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class PhaseSixReportingConfigurationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private User $admin;

    private Customer $customer;

    private int $institutionId;

    private int $agentId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $this->user = User::factory()->create(['role' => UserRole::BdManager]);
        $this->admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $groups = app(BusinessGroupManagementGateway::class);
        $groupId = $groups->create('P6-TEST', 'Phase Six test group', $this->admin->id, null)['id'];
        $groups->assignMember($groupId, $this->user->id, '2026-01-01', null, 'Phase Six test scope', $this->admin->id, null);
        $this->institutionId = (int) DB::table('institutions')->value('id');
        $this->agentId = (int) DB::table('agents')->insertGetId([
            'agent_type_code_id' => DB::table('agent_type_codes')->value('id'),
            'code' => 'P6-AGENT',
            'name' => 'Phase Six Agent',
            'cooperation_status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        app(AgentBusinessGroupAssignmentGateway::class)->assign($this->agentId, $groupId, '2026-01-01', null, 'Phase Six test scope', $this->admin->id, null);
        $statusId = (int) CustomerStatus::query()->where('key', 'booked')->value('id');
        $this->customer = Customer::query()->create([
            'code' => 'P6-AGENT-0001',
            'name' => 'Phase Six Customer',
            'source_agent_id' => $this->agentId,
            'current_status_id' => $statusId,
            'owner_id' => $this->user->id,
        ]);
        CustomerIdentityDocument::query()->create([
            'customer_id' => $this->customer->id,
            'type' => 'passport_or_residence_card',
            'number_encrypted' => 'M123-4567',
            'lookup_hash' => app(BlindIndex::class)->for('M123-4567'),
        ]);
        $this->actingAs($this->user);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_nine_dimension_order_search_uses_exact_passport_index_and_fixed_pagination(): void
    {
        $completedAt = CarbonImmutable::parse('2026-07-15 14:30:00', 'Asia/Shanghai');
        Order::query()->create([
            'customer_id' => $this->customer->id,
            'institution_id' => $this->institutionId,
            'agent_id' => $this->agentId,
            'project_name' => 'Skin Care',
            'treatment_project_snapshot' => 'Skin Care',
            'amount_krw' => 1200000,
            'completed_on' => $completedAt->toDateString(),
            'occurred_on' => $completedAt->toDateString(),
            'completed_at' => $completedAt,
            'completion_precision' => 'datetime',
            'translator_name' => 'Kim',
            'owner_id' => $this->user->id,
            'status' => 'completed',
        ]);
        Order::query()->create([
            'customer_id' => $this->customer->id,
            'institution_id' => $this->institutionId,
            'agent_id' => $this->agentId,
            'project_name' => 'Other',
            'amount_krw' => 1,
            'completed_on' => '2026-06-01',
            'occurred_on' => '2026-06-01',
            'completed_at' => CarbonImmutable::parse('2026-06-01 08:00:00', 'Asia/Shanghai'),
            'completion_precision' => 'datetime',
            'owner_id' => $this->user->id,
            'status' => 'completed',
        ]);

        $result = app(ReportSearch::class)->paginate([
            'date_field' => 'completed_at',
            'completed_from' => '2026-07-15',
            'completed_to' => '2026-07-15',
            'time_from' => '14:30',
            'time_to' => '14:30',
            'customer_id' => $this->customer->id,
            'agent_id' => '',
            'project_name' => 'Skin',
            'institution_id' => $this->institutionId,
            'translator_name' => 'Kim',
            'amount_min' => 1200000,
            'amount_max' => 1200000,
            'passport' => 'm123 4567',
            'sort_field' => 'amount',
            'sort_direction' => 'asc',
        ], 50, 1);

        $this->assertSame(1, $result['page']->total);
        $this->assertSame(50, $result['page']->perPage);
        $this->assertSame('Phase Six Customer', $result['rows'][0]['customer']);
        $this->assertArrayNotHasKey('passport', $result['rows'][0]);

        $missing = app(ReportSearch::class)->paginate(['passport' => 'UNKNOWN'], 50, 1);
        $this->assertSame(0, $missing['page']->total);

        $otherCustomer = Customer::query()->create([
            'code' => 'P6-AGENT-OTHER',
            'name' => 'Other Customer',
            'source_agent_id' => $this->agentId,
            'current_status_id' => (int) CustomerStatus::query()->where('key', 'booked')->value('id'),
            'owner_id' => $this->user->id,
        ]);
        $mismatch = app(ReportSearch::class)->paginate([
            'customer_id' => $otherCustomer->id,
            'passport' => 'm123 4567',
        ], 50, 1);
        $this->assertSame(0, $mismatch['page']->total);
    }

    public function test_report_project_filter_matches_any_order_item_project(): void
    {
        $order = Order::query()->create([
            'customer_id' => $this->customer->id,
            'institution_id' => $this->institutionId,
            'agent_id' => $this->agentId,
            'project_name' => '水光针',
            'treatment_project_snapshot' => '水光针',
            'amount_krw' => 900000,
            'completed_on' => '2026-07-15',
            'occurred_on' => '2026-07-15',
            'completed_at' => CarbonImmutable::parse('2026-07-15 14:30:00', 'Asia/Shanghai'),
            'completion_precision' => 'datetime',
            'owner_id' => $this->user->id,
            'status' => 'completed',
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

        $this->actingAs($this->user);
        $result = app(ReportSearch::class)->paginate([
            'project_name' => 'Botox',
        ], 50, 1);

        $this->assertSame(1, $result['page']->total);
        $this->assertSame($order->id, $result['rows'][0]['id']);
    }

    public function test_topbar_enter_search_groups_all_authorized_result_types(): void
    {
        Order::query()->create([
            'customer_id' => $this->customer->id,
            'institution_id' => $this->institutionId,
            'agent_id' => $this->agentId,
            'project_name' => 'Phase Six Project',
            'treatment_project_snapshot' => 'Phase Six Project',
            'amount_krw' => 660000,
            'completed_on' => '2026-07-30',
            'occurred_on' => '2026-07-30',
            'completed_at' => CarbonImmutable::parse('2026-07-30 10:00:00', 'Asia/Shanghai'),
            'completion_precision' => 'datetime',
            'owner_id' => $this->user->id,
            'status' => 'completed',
        ]);
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();

        $this->actingAs($admin)->get(route('global-search', ['q' => 'Phase Six']))
            ->assertOk()
            ->assertSee(__('search.title'))
            ->assertSee(__('search.back'))
            ->assertSee('href="'.route('dashboard').'"', false)
            ->assertSee('Phase Six Customer')
            ->assertSee('Phase Six Project')
            ->assertSee('Phase Six Agent')
            ->assertSee('href="'.route('customers.index', ['search' => 'Phase Six']).'"', false)
            ->assertSee('href="'.route('reports.search', ['projectName' => 'Phase Six']).'"', false)
            ->assertSee('href="'.route('agents.index', ['search' => 'Phase Six']).'"', false);

        $this->actingAs($this->user)->get(route('global-search', ['q' => 'Phase Six']))
            ->assertOk()
            ->assertSee('Phase Six Customer')
            ->assertSee('Phase Six Project')
            ->assertSee('查看全部代理商');

        $koUser = User::factory()->create(['preferred_locale' => 'ko_KR']);
        $this->actingAs($koUser)->get(route('global-search', ['q' => 'Phase Six']))
            ->assertOk()
            ->assertSee('<html lang="ko-KR"', false)
            ->assertSee('전체 검색 결과')
            ->assertSee('개요로 돌아가기')
            ->assertSee('고객')
            ->assertSee('주문 프로젝트');

        $limitedUser = User::factory()->create();
        DB::table('user_business_roles')->where('user_id', $limitedUser->id)->delete();
        DB::table('user_permission_overrides')->insert([
            [
                'user_id' => $limitedUser->id,
                'permission_key' => 'search.global.use',
                'effect' => 'grant',
                'scope_keys' => json_encode(['own'], JSON_THROW_ON_ERROR),
                'reason' => 'Global search link permission regression test',
                'granted_by' => $admin->id,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'user_id' => $limitedUser->id,
                'permission_key' => 'offline.customers.view',
                'effect' => 'grant',
                'scope_keys' => json_encode(['organization_read'], JSON_THROW_ON_ERROR),
                'reason' => 'Prerequisite for offline.orders.view in global search test',
                'granted_by' => $admin->id,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'user_id' => $limitedUser->id,
                'permission_key' => 'offline.orders.view',
                'effect' => 'grant',
                'scope_keys' => json_encode(['organization_read'], JSON_THROW_ON_ERROR),
                'reason' => 'Global search orders section without reports.query',
                'granted_by' => $admin->id,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
        $this->actingAs($limitedUser)->get(route('global-search', ['q' => 'Phase Six']))
            ->assertOk()
            ->assertSee('Phase Six Project')
            ->assertDontSee(route('reports.search', ['projectName' => 'Phase Six']), false);

        $searchOnlyUser = User::factory()->create();
        DB::table('user_business_roles')->where('user_id', $searchOnlyUser->id)->delete();
        DB::table('user_permission_overrides')->insert([
            'user_id' => $searchOnlyUser->id,
            'permission_key' => 'search.global.use',
            'effect' => 'grant',
            'scope_keys' => json_encode(['own'], JSON_THROW_ON_ERROR),
            'reason' => 'Global search without customer/order/report permissions',
            'granted_by' => $admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->actingAs($searchOnlyUser)->get(route('global-search', ['q' => 'Phase Six']))
            ->assertOk()
            ->assertDontSee('aria-label="'.__('search.aria.customers_table').'"', false)
            ->assertDontSee('aria-label="'.__('search.aria.orders_table').'"', false)
            ->assertDontSee(route('customers.index', ['search' => 'Phase Six']), false)
            ->assertDontSee(route('reports.search', ['projectName' => 'Phase Six']), false);
    }

    public function test_query_export_is_private_hashed_retryable_and_expires(): void
    {
        Storage::fake('local');
        Queue::fake();
        $export = app(ReportExportManager::class)->queueSearch($this->user, []);
        Queue::assertPushed(GenerateReportExport::class);

        (new GenerateReportExport($export->id))->handle(app(ReportSearchExportGenerator::class));
        $export->refresh();
        $this->assertSame('completed', $export->status);
        $this->assertNotNull($export->sha256);
        Storage::disk('local')->assertExists($export->path);
        $sheet = IOFactory::load(Storage::disk('local')->path($export->path))->getActiveSheet();
        $this->assertSame(
            ['消费日期', '创建时间', '首次登记时间', '客户', '来源/代理商', '项目', '机构', '翻译', '金额 KRW'],
            $sheet->rangeToArray('A1:I1', null, true, true, false)[0],
        );

        $other = User::factory()->create();
        $this->actingAs($other)->get(route('reports.exports.download', $export))->assertForbidden();
        $this->actingAs($this->user)->get(route('reports.exports.download', $export))->assertOk();

        $export->update(['expires_at' => now()->subMinute()]);
        $this->artisan('app:purge-report-exports')->assertSuccessful();
        $this->assertSame('expired', $export->fresh()->status);
        Storage::disk('local')->assertMissing((string) $export->path);
    }

    public function test_query_export_restores_the_snapshot_locale_and_translates_excel_headers(): void
    {
        Storage::fake('local');
        Queue::fake();
        $previousLocale = App::getLocale();
        App::setLocale('ko_KR');

        try {
            $export = app(ReportExportManager::class)->queueSearch($this->user, []);
            $this->assertSame('ko_KR', $export->criteria_snapshot['_locale']);

            (new GenerateReportExport($export->id))->handle(app(ReportSearchExportGenerator::class));
            $sheet = IOFactory::load(Storage::disk('local')->path($export->fresh()->path))->getActiveSheet();

            $this->assertSame(
                ['소비 날짜', '생성 시간', '최초 등록 시간', '고객', '유입/에이전시', '프로젝트', '기관', '통역', '금액 KRW'],
                $sheet->rangeToArray('A1:I1', null, true, true, false)[0],
            );
        } finally {
            App::setLocale($previousLocale);
        }
    }

    public function test_search_page_downloads_excel_immediately_and_only_shows_recent_exports(): void
    {
        Storage::fake('local');
        Queue::fake();

        $component = Livewire::actingAs($this->user)->test(ReportSearchPage::class);
        $component->call('downloadExport');

        $export = ReportExport::query()
            ->where('created_by', $this->user->id)
            ->where('kind', 'search')
            ->latest('id')
            ->firstOrFail();

        $component->assertRedirect(route('reports.exports.download', $export));
        $this->assertSame('completed', $export->status);
        Queue::assertNothingPushed();
        Storage::disk('local')->assertExists($export->path);

        $this->actingAs($this->user)->get(route('reports.search'))
            ->assertOk()
            ->assertSee('导出 Excel')
            ->assertDontSee('异步导出 Excel')
            ->assertDontSee('常用查询')
            ->assertSee('最近导出');
    }

    public function test_large_search_export_is_queued_instead_of_blocking_the_livewire_request(): void
    {
        config(['reporting.max_sync_export_rows' => 0]);
        Queue::fake();

        Order::query()->create([
            'customer_id' => $this->customer->id,
            'institution_id' => $this->institutionId,
            'agent_id' => $this->agentId,
            'project_name' => 'Queued Export Project',
            'amount_krw' => 100,
            'completed_on' => '2026-07-30',
            'occurred_on' => '2026-07-30',
            'completed_at' => CarbonImmutable::parse('2026-07-30 10:00:00', 'Asia/Shanghai'),
            'completion_precision' => 'datetime',
            'owner_id' => $this->user->id,
            'status' => 'completed',
        ]);

        $component = Livewire::actingAs($this->user)->test(ReportSearchPage::class);
        $component->call('downloadExport')
            ->assertHasNoErrors();

        $export = ReportExport::query()
            ->where('created_by', $this->user->id)
            ->where('kind', 'search')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame('queued', $export->status);
        Queue::assertPushed(GenerateReportExport::class);
    }

    public function test_dashboard_uses_real_snapshot_for_metrics_charts_and_server_exports(): void
    {
        Storage::fake('local');
        $this->actingAs($this->user);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-30 12:00:00', 'Asia/Shanghai'));
        $this->customer->update([
            'created_at' => CarbonImmutable::now()->subMinute(),
            'updated_at' => CarbonImmutable::now()->subMinute(),
        ]);
        $order = Order::query()->create([
            'customer_id' => $this->customer->id,
            'institution_id' => $this->institutionId,
            'agent_id' => $this->agentId,
            'project_name' => 'Dashboard Project',
            'amount_krw' => 880000,
            'completed_on' => '2026-07-30',
            'occurred_on' => '2026-07-30',
            'completed_at' => CarbonImmutable::now(),
            'completion_precision' => 'datetime',
            'owner_id' => $this->user->id,
            'record_status' => 'active',
            'status' => 'completed',
        ]);
        OrderCommission::query()->create([
            'order_id' => $order->id,
            'agent_id' => $this->agentId,
            'rate_bps' => 1000,
            'amount_krw' => 88000,
            'rule_snapshot' => ['test' => true],
        ]);
        DB::table('reminders')->insert([
            'customer_id' => $this->customer->id,
            'source_type' => 'manual',
            'reminder_type' => 'manual',
            'title' => 'Overdue',
            'priority' => 3,
            'due_at' => now()->subHour(),
            'status' => 'pending',
            'notification_status' => 'pending',
            'dedupe_key' => hash('sha256', 'phase-six-overdue'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $range = app(DashboardRangeFactory::class)->make('month');
        $snapshot = app(DashboardService::class)->snapshot($range, true)->toArray();
        $this->assertSame(880000, $snapshot['metrics']['completed_amount']['value']);
        $this->assertSame(880000, $snapshot['metrics']['offline_revenue']['value']);
        $this->assertArrayNotHasKey('online_revenue', $snapshot['metrics']);
        $this->assertFalse($snapshot['visibility']['customer_channel_share']);
        $this->assertArrayNotHasKey('customer_channel_share', $snapshot['panels']);
        $this->assertArrayNotHasKey('calendar_new_customers', $snapshot['panels']);
        $this->assertSame(1, $snapshot['metrics']['overdue_customers']['value']);
        $this->assertCount(8, $snapshot['charts']);
        $this->assertSame(880000, $snapshot['charts']['agent_sales_ranking'][0]['value']);
        $this->assertTrue($snapshot['visibility']['agent_finance']);
        $this->assertArrayNotHasKey('agent_promotion_ranking', $snapshot['charts']);
        $this->assertArrayNotHasKey('pending_reminders', $snapshot['panels']);
        $this->assertSame(880000, $snapshot['panels']['monthly_revenue_orders'][0]['value']);
        $this->assertSame(1, $snapshot['panels']['monthly_revenue_orders'][0]['orders']);
        $this->assertSame(880000, $snapshot['charts']['institution_revenue'][0]['value']);
        $this->assertSame($this->institutionId, $snapshot['charts']['institution_revenue'][0]['id']);
        $this->assertArrayNotHasKey('institution_revenue_month', $snapshot['panels']);
        $this->assertArrayNotHasKey('today_tasks', $snapshot['panels']);
        $this->assertArrayNotHasKey('recent_customers', $snapshot['panels']);
        $this->assertArrayNotHasKey('lifecycle', $snapshot['panels']);

        $html = app(DashboardExportGenerator::class)->generate($this->user, 'html', $snapshot);
        $pdf = app(DashboardExportGenerator::class)->generate($this->user, 'pdf', $snapshot);
        $reusedPdf = app(DashboardExportGenerator::class)->generate($this->user, 'pdf', $snapshot);
        $this->assertSame($html->data_snapshot['generated_at'], $pdf->data_snapshot['generated_at']);
        $this->assertSame($pdf->id, $reusedPdf->id);
        $this->assertSame(
            1,
            ReportExport::query()
                ->where('created_by', $this->user->id)
                ->where('kind', 'dashboard')
                ->where('format', 'pdf')
                ->count(),
        );
        Storage::disk('local')->assertExists($html->path);
        Storage::disk('local')->assertExists($pdf->path);
        $this->assertFileIsReadable((string) config('reporting.pdf.font_regular_path'));
        $this->assertFileIsReadable((string) config('reporting.pdf.font_bold_path'));
        $this->assertStringEndsWith('GNSystemSans-Regular.ttf', (string) config('reporting.pdf.font_regular_path'));
        $this->assertStringEndsWith('GNSystemSans-Bold.ttf', (string) config('reporting.pdf.font_bold_path'));
        $this->assertGreaterThan(0, Storage::disk('local')->size($pdf->path));

        $this->actingAs($this->user)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('数据看板')
            ->assertSee('线下销售额（代理商）')
            ->assertDontSee('线上销售额（直客）')
            ->assertSee('营收与订单趋势')
            ->assertSee('代理商业绩排行')
            ->assertSee('各机构销售额')
            ->assertSee('最近结算进度')
            ->assertSee('data-dashboard-chart="monthly_revenue_orders"', false)
            ->assertDontSee('data-dashboard-export', false)
            ->assertDontSee('PNG')
            ->assertDontSee('$refs.dashboard', false)
            ->assertDontSee('crm-report-chart-grid', false)
            ->assertDontSee('演示数据')
            ->assertSee('href="'.e(route('reports.search', ['dateField' => 'occurred_on', 'dateFrom' => '2026-07-01', 'dateTo' => '2026-07-30'])).'"', false)
            ->assertSee('href="'.e(route('customers.index', ['createdFrom' => '2026-07-01', 'createdTo' => '2026-07-30'])).'"', false)
            ->assertDontSee('href="'.e(route('reports.institution-sales', ['month' => '2026-07'])).'"', false)
            ->assertSee('href="'.e(route('reminders.index')).'"', false)
            ->assertSee('href="'.e(route('settlements.index')).'"', false)
            ->assertSee('href="'.e(route('agents.index')).'"', false)
            ->assertDontSee('href="'.e(route('agents.index')).'?search=', false);

        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->actingAs($admin)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('href="'.e(route('settlements.index')).'"', false)
            ->assertSee('href="'.e(route('agents.show', $this->agentId)).'"', false)
            ->assertSee('href="'.e(route('reports.institution-sales', ['month' => '2026-07'])).'"', false)
            ->assertSee('href="'.e(route('reports.institution-sales.show', ['institution' => $this->institutionId, 'month' => '2026-07'])).'"', false);

        foreach (['html', 'pdf'] as $format) {
            $component = Livewire::actingAs($this->user)->test(Dashboard::class);
            $component->call('export', $format);
            $componentExport = ReportExport::query()
                ->where('created_by', $this->user->id)
                ->where('kind', 'dashboard')
                ->where('format', $format)
                ->latest('id')
                ->firstOrFail();

            $component->assertRedirect(route('reports.exports.download', $componentExport));
            Storage::disk('local')->assertExists($componentExport->path);
        }
    }

    public function test_customer_service_dashboard_and_export_use_only_owned_customer_scope(): void
    {
        $service = User::factory()->create(['role' => UserRole::CustomerService]);
        $otherService = User::factory()->create(['role' => UserRole::CustomerService]);
        $this->customer->update(['owner_id' => $service->id]);
        $now = CarbonImmutable::now('Asia/Shanghai');
        Order::query()->create([
            'customer_id' => $this->customer->id,
            'institution_id' => $this->institutionId,
            'agent_id' => $this->agentId,
            'project_name' => '客服范围订单',
            'amount_krw' => 700000,
            'completed_on' => $now->toDateString(),
            'occurred_on' => $now->toDateString(),
            'completed_at' => $now,
            'completion_precision' => 'datetime',
            'owner_id' => $service->id,
            'status' => 'completed',
            'record_status' => 'active',
        ]);
        $otherCustomer = Customer::query()->create([
            'code' => 'P6-OTHER-'.uniqid(),
            'name' => '客服范围外客户',
            'source_agent_id' => $this->agentId,
            'current_status_id' => CustomerStatus::query()->where('key', 'booked')->value('id'),
            'owner_id' => $otherService->id,
        ]);
        Order::query()->create([
            'customer_id' => $otherCustomer->id,
            'institution_id' => $this->institutionId,
            'agent_id' => $this->agentId,
            'project_name' => '其他客服订单',
            'amount_krw' => 9000000,
            'completed_on' => $now->toDateString(),
            'occurred_on' => $now->toDateString(),
            'completed_at' => $now,
            'completion_precision' => 'datetime',
            'owner_id' => $otherService->id,
            'status' => 'completed',
            'record_status' => 'active',
        ]);

        $this->actingAs($service);
        $range = app(DashboardRangeFactory::class)->make('month');
        $snapshot = app(DashboardService::class)->snapshot($range, true)->toArray();
        $this->assertSame(700000, $snapshot['metrics']['revenue']['value']);
        $this->assertSame(700000, $snapshot['metrics']['offline_revenue']['value']);
        $this->assertArrayNotHasKey('online_revenue', $snapshot['metrics']);
        $this->assertArrayNotHasKey('customer_channel_share', $snapshot['panels']);
        $this->assertArrayNotHasKey('customer_count_breakdown', $snapshot['panels']);
        $this->assertSame(1, $snapshot['metrics']['completed_customers']['value']);
        $this->assertSame(1, $snapshot['metrics']['completed_orders']['value']);
        $this->assertFalse($snapshot['visibility']['agent_finance']);
        $this->assertArrayNotHasKey('agent_sales_ranking', $snapshot['charts']);
        $this->assertArrayNotHasKey('source_distribution', $snapshot['charts']);
        $this->assertArrayNotHasKey('promotion_fee', $snapshot['panels']);
        $this->assertArrayNotHasKey('settlement_progress', $snapshot['panels']);

        Storage::fake('local');
        $export = app(DashboardExportGenerator::class)->generate($service, 'html', $snapshot);
        $this->assertSame('completed', $export->status);
        $this->assertSame(700000, $export->data_snapshot['metrics']['revenue']['value']);
        $this->assertArrayNotHasKey('online_revenue', $export->data_snapshot['metrics']);
        $this->assertArrayNotHasKey('customer_channel_share', $export->data_snapshot['panels']);
        $searchExport = app(ReportExportManager::class)->startSearch($service, []);
        $this->assertSame('completed', $searchExport->status);
    }

    public function test_direct_customer_manager_dashboard_shows_owned_sales_and_commission_only(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-15 12:00:00', 'Asia/Shanghai'));
        $manager = User::factory()->create(['role' => UserRole::DirectCustomerManager]);
        $otherManager = User::factory()->create(['role' => UserRole::DirectCustomerManager]);
        $channelId = (int) DB::table('direct_customer_channels')->value('id');
        $makeCustomer = fn (string $code, string $name, User $owner): Customer => Customer::query()->create([
            'code' => $code,
            'name' => $name,
            'source_type' => 'direct',
            'source_agent_id' => null,
            'direct_channel_id' => $channelId,
            'owner_id' => $owner->id,
            'current_status_id' => CustomerStatus::query()->where('key', 'booked')->value('id'),
        ]);
        $makeOrder = function (Customer $customer, User $owner, int $amount) use ($channelId): Order {
            return Order::query()->create([
                'customer_id' => $customer->id,
                'institution_id' => $this->institutionId,
                'source_type' => 'direct',
                'agent_id' => null,
                'project_name' => '直客完成订单',
                'amount_krw' => $amount,
                'completed_on' => '2026-07-15',
                'occurred_on' => '2026-07-15',
                'completed_at' => CarbonImmutable::now(),
                'completion_precision' => 'datetime',
                'owner_id' => $owner->id,
                'business_attribution_snapshot' => ['source' => 'direct', 'channel_id' => $channelId],
                'status' => 'completed',
                'record_status' => 'active',
            ]);
        };
        $customer = $makeCustomer('P6-DIRECT-1', '本人直客', $manager);
        $otherCustomer = $makeCustomer('P6-DIRECT-2', '其他直客', $otherManager);
        $order = $makeOrder($customer, $manager, 700000);
        $otherOrder = $makeOrder($otherCustomer, $otherManager, 9000000);
        DirectOrderCommission::query()->create([
            'order_id' => $order->id,
            'owner_id' => $manager->id,
            'rate_bps' => 500,
            'order_amount_krw' => 700000,
            'commission_amount_krw' => 35000,
            'completed_at' => CarbonImmutable::now(),
            'status' => 'active',
            'rule_snapshot' => ['test' => true],
        ]);
        DirectOrderCommission::query()->create([
            'order_id' => $otherOrder->id,
            'owner_id' => $otherManager->id,
            'rate_bps' => 500,
            'order_amount_krw' => 9000000,
            'commission_amount_krw' => 450000,
            'completed_at' => CarbonImmutable::now(),
            'status' => 'active',
            'rule_snapshot' => ['test' => true],
        ]);

        $this->actingAs($manager);
        $snapshot = app(DashboardService::class)
            ->snapshot(app(DashboardRangeFactory::class)->make('month'), true)
            ->toArray();
        $this->assertSame(700000, $snapshot['metrics']['revenue']['value']);
        $this->assertSame(700000, $snapshot['metrics']['online_revenue']['value']);
        $this->assertArrayNotHasKey('offline_revenue', $snapshot['metrics']);
        $this->assertArrayNotHasKey('customer_channel_share', $snapshot['panels']);
        $this->assertArrayNotHasKey('customer_count_breakdown', $snapshot['panels']);
        $this->assertSame(1, $snapshot['metrics']['completed_customers']['value']);
        $this->assertSame(1, $snapshot['metrics']['completed_orders']['value']);
        $this->assertSame(35000, $snapshot['metrics']['direct_commission']['value']);
        $this->assertSame(1, $snapshot['metrics']['direct_commission_orders']['value']);
        $this->assertSame([
            'agent_finance' => false,
            'agent_operations' => false,
            'institution_revenue' => true,
            'direct_commission' => true,
            'settlement_progress' => false,
            'online_revenue' => true,
            'offline_revenue' => false,
            'customer_channel_share' => false,
        ], $snapshot['visibility']);
        $this->assertArrayNotHasKey('agent_sales_ranking', $snapshot['charts']);
        $this->assertArrayNotHasKey('promotion_fee', $snapshot['panels']);
        $this->assertArrayNotHasKey('settlement_progress', $snapshot['panels']);
    }

    public function test_dashboard_includes_active_institutions_without_sales_for_super_admin(): void
    {
        $zeroSalesInstitution = Institution::query()->create([
            'code' => 'P6-ZERO',
            'name' => 'Phase Six Zero Sales Institution',
            'is_active' => true,
        ]);
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $range = app(DashboardRangeFactory::class)->make('month');

        $this->actingAs($admin);
        $snapshot = app(DashboardService::class)->snapshot($range, true)->toArray();
        $zeroSalesRow = collect($snapshot['charts']['institution_revenue'])
            ->firstWhere('id', $zeroSalesInstitution->id);

        $this->assertIsArray($zeroSalesRow);
        $this->assertSame(0, $zeroSalesRow['value']);
        $this->assertSame('Phase Six Zero Sales Institution', $zeroSalesRow['key']);
    }

    public function test_dashboard_splits_sales_and_shows_calendar_customer_mix_for_super_admin(): void
    {
        Storage::fake('local');
        $asOf = CarbonImmutable::parse('2026-10-23 12:00:00', 'Asia/Shanghai');
        CarbonImmutable::setTestNow($asOf);
        $this->customer->update([
            'created_at' => CarbonImmutable::parse('2026-10-05 09:00:00', 'Asia/Shanghai'),
            'updated_at' => $asOf,
        ]);
        $oldAgentCustomer = Customer::query()->create([
            'code' => 'P6-OLD-AGENT-CUSTOMER',
            'name' => '旧代理商客户',
            'source_type' => 'agent',
            'source_agent_id' => $this->agentId,
            'owner_id' => $this->user->id,
            'created_at' => CarbonImmutable::parse('2026-07-01 09:00:00', 'Asia/Shanghai'),
            'updated_at' => $asOf,
        ]);
        $directCustomer = Customer::query()->create([
            'code' => 'P6-DIRECT-CUSTOMER',
            'name' => '直客客户',
            'source_type' => 'direct',
            'source_agent_id' => null,
            'direct_channel_id' => (int) DB::table('direct_customer_channels')->value('id'),
            'owner_id' => $this->user->id,
            'created_at' => CarbonImmutable::parse('2026-10-20 09:00:00', 'Asia/Shanghai'),
            'updated_at' => $asOf,
        ]);
        $createOrder = function (Customer $customer, string $source, int $amount, CarbonImmutable $completedAt): void {
            Order::query()->create([
                'customer_id' => $customer->id,
                'institution_id' => $this->institutionId,
                'source_type' => $source,
                'agent_id' => $source === 'agent' ? $this->agentId : null,
                'project_name' => '看板渠道口径',
                'amount_krw' => $amount,
                'completed_on' => $completedAt->toDateString(),
                'occurred_on' => $completedAt->toDateString(),
                'completed_at' => $completedAt,
                'completion_precision' => 'datetime',
                'owner_id' => $this->user->id,
                'business_attribution_snapshot' => $source === 'direct' ? ['source' => 'direct'] : null,
                'record_status' => 'active',
                'status' => 'completed',
            ]);
        };
        $createOrder($this->customer, 'agent', 700000, $asOf->setDay(5));
        $createOrder($directCustomer, 'direct', 300000, $asOf->setDay(20));

        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->actingAs($admin);
        $range = app(DashboardRangeFactory::class)->make('custom', '2026-10-01', '2026-10-31');
        $snapshot = app(DashboardService::class)->snapshot($range, true)->toArray();

        $this->assertSame(1000000, $snapshot['metrics']['revenue']['value']);
        $this->assertSame(300000, $snapshot['metrics']['online_revenue']['value']);
        $this->assertSame(700000, $snapshot['metrics']['offline_revenue']['value']);
        $this->assertSame([
            'direct_count' => 1,
            'agent_count' => 1,
            'total' => 2,
            'direct_percentage' => 50.0,
            'agent_percentage' => 50.0,
            'sources' => [
                ['key' => 'direct', 'count' => 1, 'percentage' => 50.0],
                ['key' => 'agent', 'count' => 1, 'percentage' => 50.0],
            ],
        ], $snapshot['panels']['customer_channel_share']);
        $this->assertSame(['direct' => 1, 'agent' => 2], $snapshot['panels']['customer_count_breakdown']);
        $this->get(route('dashboard', ['date' => '2026-10-31']))
            ->assertOk()
            ->assertSee('线上销售额（直客）')
            ->assertSee('线下销售额（代理商）')
            ->assertSee('客户来源占比')
            ->assertSee('data-test="customer-source-share"', false)
            ->assertSee('data-test="customer-source-row-direct"', false)
            ->assertSee('data-test="customer-source-row-agent"', false)
            ->assertSee('href="'.e(route('customers.all', ['createdFrom' => '2026-10-31', 'createdTo' => '2026-10-31'])).'"', false)
            ->assertSee('sourceType=direct&amp;createdFrom=2026-10-31&amp;createdTo=2026-10-31', false)
            ->assertSee('data-test="customer-count-breakdown"', false)
            ->assertSee(__('dashboard.metrics.customer_count_breakdown', ['direct' => '1', 'agent' => '2']))
            ->assertDontSee('本月新增')
            ->assertDontSee('本季度新增');

        $html = app(DashboardExportGenerator::class)->generate($admin, 'html', $snapshot);
        $content = Storage::disk('local')->get($html->path);
        $this->assertStringContainsString('线上销售额（直客）', $content);
        $this->assertStringContainsString('线下销售额（代理商）', $content);
        $this->assertStringContainsString('50.0%', $content);
        $this->assertStringNotContainsString('33.3%', $content);
        $this->assertStringNotContainsString('66.7%', $content);

        $nextMonth = CarbonImmutable::parse('2026-11-01 12:00:00', 'Asia/Shanghai');
        CarbonImmutable::setTestNow($nextMonth);
        $nextDaySnapshot = app(DashboardService::class)->snapshot($range)->toArray();
        $this->assertSame(2, $nextDaySnapshot['metrics']['new_customers']['value']);
        $this->assertSame(2, $nextDaySnapshot['panels']['customer_channel_share']['total']);
        $this->assertSame(['direct' => 1, 'agent' => 2], $nextDaySnapshot['panels']['customer_count_breakdown']);
        $this->assertArrayNotHasKey('calendar_new_customers', $nextDaySnapshot['panels']);
    }

    public function test_dashboard_customer_channel_share_has_an_empty_state(): void
    {
        Storage::fake('local');
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->actingAs($admin);
        $range = app(DashboardRangeFactory::class)->make('custom', '2020-01-01', '2020-01-31');
        $snapshot = app(DashboardService::class)->snapshot($range, true)->toArray();

        $this->assertSame([
            'direct_count' => 0,
            'agent_count' => 0,
            'total' => 0,
            'direct_percentage' => 0.0,
            'agent_percentage' => 0.0,
            'sources' => [
                ['key' => 'direct', 'count' => 0, 'percentage' => 0.0],
                ['key' => 'agent', 'count' => 0, 'percentage' => 0.0],
            ],
        ], $snapshot['panels']['customer_channel_share']);
        $this->assertSame(['direct' => 0, 'agent' => 0], $snapshot['panels']['customer_count_breakdown']);
        $html = app(DashboardExportGenerator::class)->generate($admin, 'html', $snapshot);
        $this->assertStringContainsString('暂无客户数据', Storage::disk('local')->get($html->path));
        $this->get(route('dashboard', ['date' => '2020-01-31']))
            ->assertOk()
            ->assertSee('data-test="customer-source-row-direct"', false)
            ->assertSee('data-test="customer-source-row-agent"', false)
            ->assertSee('0 位');
    }

    public function test_export_failures_store_safe_keys_and_localize_recent_exports(): void
    {
        $export = ReportExport::query()->create([
            'created_by' => $this->user->id,
            'kind' => 'search',
            'format' => 'xlsx',
            'status' => 'queued',
            'criteria_snapshot' => [],
            'expires_at' => now()->addHour(),
        ]);

        (new GenerateReportExport($export->id))->failed(new \RuntimeException('storage credential leaked'));
        $export->refresh();
        $this->assertSame('search.page.exports.failure_reasons.unexpected', $export->failure_reason_key);
        $this->assertNull($export->failure_reason);
        $this->assertSame([], $export->failure_reason_parameters);

        ReportExport::query()->create([
            'created_by' => $this->user->id,
            'kind' => 'search',
            'format' => 'xlsx',
            'status' => 'failed',
            'criteria_snapshot' => [],
            'failure_reason' => 'legacy internal storage path',
            'expires_at' => now()->addHour(),
        ]);
        $previousLocale = App::getLocale();
        App::setLocale('ko_KR');
        try {
            $this->actingAs($this->user)->get(route('reports.search'))
                ->assertOk()
                ->assertSee(__('search.page.exports.failure_reasons.generic'))
                ->assertDontSee('legacy internal storage path')
                ->assertDontSee('storage credential leaked');
        } finally {
            App::setLocale($previousLocale);
        }
    }

    public function test_dashboard_exports_are_locale_specific_and_do_not_reuse_another_language(): void
    {
        Storage::fake('local');
        $snapshot = app(DashboardService::class)->snapshot(
            app(DashboardRangeFactory::class)->make('month'),
            true,
        )->toArray();
        $previousLocale = App::getLocale();

        try {
            App::setLocale('zh_CN');
            $zhExport = app(DashboardExportGenerator::class)->generate($this->user, 'html', $snapshot);
            App::setLocale('ko_KR');
            $koExport = app(DashboardExportGenerator::class)->generate($this->user, 'html', $snapshot);

            $this->assertNotSame($zhExport->id, $koExport->id);
            $this->assertSame('zh_CN', $zhExport->data_snapshot['locale']);
            $this->assertSame('ko_KR', $koExport->data_snapshot['locale']);
            $this->assertArrayNotHasKey('recent_customers', $zhExport->data_snapshot['panels']);
            $this->assertArrayNotHasKey('recent_customers', $koExport->data_snapshot['panels']);
            $this->assertSame(2, ReportExport::query()->where('kind', 'dashboard')->count());
            $this->assertStringContainsString('<html lang="zh-CN">', Storage::disk('local')->get($zhExport->path));
            $this->assertStringContainsString('GN-System 数据看板', Storage::disk('local')->get($zhExport->path));
            $this->assertStringContainsString('<html lang="ko-KR">', Storage::disk('local')->get($koExport->path));
            $this->assertStringContainsString('GN-System 대시보드', Storage::disk('local')->get($koExport->path));
            $this->assertStringNotContainsString('GN-System 数据看板', Storage::disk('local')->get($koExport->path));
        } finally {
            App::setLocale($previousLocale);
        }
    }

    public function test_configuration_catalog_user_safeguards_and_customer_snapshot_rollback(): void
    {
        Notification::fake();
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $catalog = app(ConfigurationCatalogManager::class);
        $catalog->saveInstitution(null, 'P6', 'Phase Six Hospital', 'Address', 'Contact', '10086', $admin->id, null);
        $this->assertDatabaseHas('institutions', ['code' => 'P6', 'address' => 'Address', 'is_active' => true]);
        $catalog->saveDictionaryItem(null, 'treatment_project', 'SKIN', 'Skin Project', $admin->id, null);
        $catalog->saveParameter('report_default_per_page', 75, $admin->id, null);
        $this->assertEquals(75, DB::table('system_parameters')->where('key', 'report_default_per_page')->value('value'));

        $users = app(UserManagementGateway::class);
        $invited = $users->invite('Invited User', 'invite@example.com', false, $admin->id, null);
        $this->assertSame('sent', $invited['invitation_status']);
        $invitedUser = User::query()->findOrFail($invited['id']);
        Notification::assertSentTo($invitedUser, InternalUserInvitationNotification::class);
        $users->setActive($invitedUser->id, false, $admin->id, null);
        $this->assertFalse($invitedUser->fresh()->is_active);
        $this->assertSame(2, $invitedUser->fresh()->session_version);

        $status = CustomerStatus::query()->where('key', 'booked')->firstOrFail();
        $history = app(CustomerConfigurationHistory::class);
        $snapshotId = $history->capture($admin->id);
        $status->update(['name' => 'Changed']);
        OrderCommission::query()->first()?->update(['amount_krw' => 123]);
        $history->rollback($snapshotId, $admin->id, null, '恢复测试快照');
        $this->assertNotSame('Changed', $status->fresh()->name);
        $this->assertDatabaseHas('customer_configuration_snapshots', [
            'action' => 'rollback',
            'target_snapshot_id' => $snapshotId,
        ]);
    }

    public function test_user_management_protects_self_and_last_active_super_admin(): void
    {
        $users = app(UserManagementGateway::class);

        try {
            $users->setActive($this->admin->id, false, $this->admin->id, null);
            $this->fail('Self-deactivation should have failed.');
        } catch (DomainException $exception) {
            $this->assertSame('不能停用当前登录账号。', $exception->getMessage());
        }

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('不能降级最后一个启用中的超级管理员。');
        $users->changeRole($this->admin->id, false, $this->admin->id, null);
    }

    public function test_operations_director_cannot_create_or_manage_super_admin_accounts(): void
    {
        $operationsDirector = User::factory()->withTwoFactor()->create(['role' => UserRole::OperationsDirector]);
        $superAdmin = User::factory()->superAdmin()->withTwoFactor()->create();
        $users = app(UserManagementGateway::class);
        $expected = __('auth.errors.super_admin_management_restricted');

        foreach ([
            fn () => $users->inviteWithRole('Another Admin', 'another-admin@example.com', 'super_admin', $operationsDirector->id, null),
            fn () => $users->setRole($superAdmin->id, 'bd_manager', $operationsDirector->id, null),
            fn () => $users->setActive($superAdmin->id, false, $operationsDirector->id, null),
            fn () => $users->resendInvitation($superAdmin->id, $operationsDirector->id, null),
            fn () => $users->sendPasswordResetLink($superAdmin->id, $operationsDirector->id, null),
            fn () => $users->setDingTalkMention($superAdmin->id, 'user_id', 'admin', $operationsDirector->id, null),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Operations director should not manage super admin accounts.');
            } catch (DomainException|AuthorizationException $exception) {
                if ($exception instanceof DomainException) {
                    $this->assertSame($expected, $exception->getMessage());
                } else {
                    $this->assertStringContainsString('Missing permission:', $exception->getMessage());
                }
            }
        }

        $this->assertTrue($superAdmin->fresh()->is_active);
        $this->assertSame(UserRole::SuperAdmin, $superAdmin->fresh()->roleValue());
    }

    public function test_operations_director_role_migration_refuses_rollback_while_role_is_in_use(): void
    {
        $operationsDirector = User::factory()->create(['role' => UserRole::OperationsDirector]);
        $migration = require database_path('migrations/2026_10_28_000100_add_operations_director_role.php');

        try {
            $migration->down();
            $this->fail('The role constraint migration must not remove a role still assigned to users.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('found 1 operations director user(s)', $exception->getMessage());
        }

        $this->assertDatabaseHas('users', [
            'id' => $operationsDirector->id,
            'role' => UserRole::OperationsDirector->value,
        ]);
    }

    public function test_phase_six_migration_backfills_local_midnight_and_can_roll_back_without_dropping_completed_on(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        $order = Order::query()->create([
            'customer_id' => $this->customer->id,
            'institution_id' => $this->institutionId,
            'agent_id' => $this->agentId,
            'project_name' => 'Historical Project',
            'amount_krw' => 1,
            'completed_on' => '2026-07-01',
            'completed_at' => null,
            'completion_precision' => 'date',
            'owner_id' => $this->user->id,
            'status' => 'completed',
        ]);
        $pr4Migration = require database_path('migrations/2026_08_24_000200_add_institution_return_order_facts.php');
        $order->update(['occurred_on' => null]);
        $pr4Migration->down();
        $migration = require database_path('migrations/2026_07_30_030000_add_phase_six_reporting_and_configuration.php');

        $migration->down();
        $this->assertTrue(Schema::hasColumn('orders', 'completed_on'));
        $this->assertFalse(Schema::hasColumn('orders', 'completed_at'));

        $migration->up();
        $backfilled = Order::query()->findOrFail($order->id);
        $this->assertSame(
            '2026-07-01 00:00:00',
            $backfilled->completed_at?->setTimezone('Asia/Shanghai')->format('Y-m-d H:i:s'),
        );
        $this->assertSame('date', $backfilled->completion_precision);
        $this->assertSame('Historical Project', $backfilled->treatment_project_snapshot);
        $this->assertSame(4, DB::table('pg_indexes')
            ->where('schemaname', 'public')
            ->whereIn('indexname', [
                'orders_completed_at_index',
                'orders_agent_completed_at_index',
                'orders_institution_completed_at_index',
                'orders_amount_krw_index',
            ])
            ->count());
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    }

    public function test_structured_failure_migration_is_additive_and_reversible(): void
    {
        $migration = require database_path('migrations/2026_08_07_000400_add_structured_failure_messages_to_settlement_runs_and_report_exports.php');

        $migration->down();
        $this->assertFalse(Schema::hasColumn('report_exports', 'failure_reason_key'));
        $this->assertFalse(Schema::hasColumn('report_exports', 'failure_reason_parameters'));
        $this->assertFalse(Schema::hasColumn('settlements', 'exchange_rate_quote_error_key'));
        $this->assertFalse(Schema::hasColumn('settlements', 'exchange_rate_quote_error_parameters'));

        $migration->up();
        $this->assertTrue(Schema::hasColumn('report_exports', 'failure_reason_key'));
        $this->assertTrue(Schema::hasColumn('report_exports', 'failure_reason_parameters'));
        $this->assertTrue(Schema::hasColumn('settlements', 'exchange_rate_quote_error_key'));
        $this->assertTrue(Schema::hasColumn('settlements', 'exchange_rate_quote_error_parameters'));
    }

    public function test_phase_six_navigation_and_configuration_children_return_to_parent(): void
    {
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->actingAs($this->user)->get(route('reports.search'))
            ->assertOk()
            ->assertSee('多维查询');

        $koUser = User::factory()->create(['preferred_locale' => 'ko_KR']);
        $this->actingAs($koUser)->get(route('reports.search'))
            ->assertOk()
            ->assertSee('<html lang="ko-KR"', false)
            ->assertSee('다차원 조회')
            ->assertSee('Excel 내보내기')
            ->assertDontSee('多维查询');

        foreach ([
            'configuration.catalog',
            'configuration.users-and-notifications',
            'configuration.history',
        ] as $route) {
            $this->actingAs($admin)->get(route($route))
                ->assertOk()
                ->assertSee('返回配置中心')
                ->assertSee('href="'.route('configuration.index').'"', false);
        }

        $admin->update(['preferred_locale' => 'ko_KR']);
        $this->actingAs($admin)->get(route('audit-logs.index'))
            ->assertOk()
            ->assertSee('전역 감사 로그')
            ->assertSee('사용자 관리로 돌아가기')
            ->assertDontSee('全局审计日志');
    }
}
