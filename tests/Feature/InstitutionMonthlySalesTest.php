<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentBusinessGroupAssignment;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use App\Modules\Auth\Domain\UserRole;
use App\Modules\Auth\Infrastructure\Models\BusinessGroup;
use App\Modules\Auth\Infrastructure\Models\BusinessGroupMembership;
use App\Modules\Config\Infrastructure\Models\Institution;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Customer\Infrastructure\Models\CustomerStatus;
use App\Modules\Order\Application\Contracts\ReportOrderReader;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Report\Application\Services\InstitutionMonthlySalesDetailService;
use App\Modules\Report\Application\Services\InstitutionMonthlySalesService;
use App\Modules\Report\Application\Services\ReportExportManager;
use App\Modules\Report\Presentation\Livewire\InstitutionMonthlySales;
use App\Modules\Report\Presentation\Livewire\InstitutionMonthlySalesDetail;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class InstitutionMonthlySalesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Agent $agent;

    private Institution $institutionA;

    private Institution $institutionB;

    private Institution $institutionC;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-08-15 10:00:00');
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $this->admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $typeId = AgentTypeCode::query()->value('id');
        $this->agent = Agent::query()->create([
            'agent_type_code_id' => $typeId,
            'code' => 'SALES-A',
            'name' => '销售代理商 A',
            'cooperation_status' => 'active',
        ]);
        $this->institutionA = Institution::query()->where('code', 'DOD')->firstOrFail();
        $this->institutionB = Institution::query()->where('code', 'GRAYCITY')->firstOrFail();
        $this->institutionC = Institution::query()->where('code', 'BLANCHE')->firstOrFail();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_database_aggregate_uses_occurred_on_and_only_completed_active_orders(): void
    {
        $customerA = $this->customer('销售客户 A');
        $customerB = $this->customer('销售客户 B');
        $this->order($customerA, $this->institutionA, 1_000_000, '2026-08-31', 'completed', 'active');
        $this->order($customerA, $this->institutionA, 2_000_000, '2026-08-01', 'completed', 'active', '2026-09-02 10:00:00');
        $this->order($customerB, $this->institutionA, 3_000_000, '2026-08-15', 'completed', 'active');
        $this->order($customerB, $this->institutionB, 4_000_000, '2026-08-20', 'completed', 'active');
        $this->order($customerB, $this->institutionA, 5_000_000, '2026-08-20', 'pending', 'active');
        $this->order($customerB, $this->institutionA, 6_000_000, '2026-08-20', 'completed', 'voided');
        $this->order($customerB, $this->institutionA, 7_000_000, null, 'completed', 'active');
        $deleted = $this->order($customerB, $this->institutionA, 8_000_000, '2026-08-20', 'completed', 'active');
        $deleted->delete();
        $this->order($customerB, $this->institutionA, 9_000_000, '2026-09-01', 'completed', 'active');

        $this->actingAs($this->admin);
        $summary = app(InstitutionMonthlySalesService::class)->summary('2026-08');

        $this->assertSame(3, count($summary->rows));
        $this->assertSame(3, $summary->totalCustomers);
        $this->assertSame(4, $summary->totalOrders);
        $this->assertSame(10_000_000, $summary->totalAmountKrw);
        $rows = collect($summary->rows)->keyBy('institutionId');
        $this->assertSame(6_000_000, $rows[$this->institutionA->id]->amountKrw);
        $this->assertSame(3, $rows[$this->institutionA->id]->orderCount);
        $this->assertSame(2, $rows[$this->institutionA->id]->customerCount);
        $this->assertSame(4_000_000, $rows[$this->institutionB->id]->amountKrw);
        $this->assertSame(0, $rows[$this->institutionC->id]->amountKrw);
        $this->assertSame(0, $rows[$this->institutionC->id]->orderCount);
        $this->assertSame(0, $rows[$this->institutionC->id]->customerCount);

        $institutionSummary = app(InstitutionMonthlySalesService::class)->summary('2026-08', $this->institutionA->id);
        $this->assertSame(6_000_000, $institutionSummary->totalAmountKrw);
        $this->assertCount(1, $institutionSummary->rows);
        $this->assertSame($this->institutionA->id, $institutionSummary->rows[0]->institutionId);

        $dashboardInstitutionRevenue = app(ReportOrderReader::class)->institutionRevenue(
            CarbonImmutable::parse('2026-08-01'),
            CarbonImmutable::parse('2026-08-31'),
        );
        $dashboardRows = collect($dashboardInstitutionRevenue)->keyBy('institution_id');
        $this->assertSame(6_000_000, $dashboardRows[$this->institutionA->id]['value']);
        $this->assertSame(4_000_000, $dashboardRows[$this->institutionB->id]['value']);
    }

    public function test_active_institution_without_orders_is_listed_and_detail_is_empty(): void
    {
        $customer = $this->customer('零订单客户');
        $this->order($customer, $this->institutionA, 1_000_000, '2026-08-15', 'completed', 'active');

        $this->actingAs($this->admin);
        $summary = app(InstitutionMonthlySalesService::class)->summary('2026-08');
        $zeroRow = collect($summary->rows)->firstWhere('institutionId', $this->institutionC->id);

        $this->assertNotNull($zeroRow);
        $this->assertSame(0, $zeroRow->customerCount);
        $this->assertSame(0, $zeroRow->orderCount);
        $this->assertSame(0, $zeroRow->amountKrw);
        $this->assertSame(1, $summary->totalCustomers);
        $this->assertSame(1, $summary->totalOrders);
        $this->assertSame(1_000_000, $summary->totalAmountKrw);

        $detail = app(InstitutionMonthlySalesDetailService::class)->detail('2026-08', $this->institutionC->id);
        $this->assertSame(0, $detail['customer_count']);
        $this->assertSame(0, $detail['order_count']);
        $this->assertSame(0, $detail['agent_count']);
        $this->assertSame(0, $detail['amount_krw']);
        $this->assertSame([], $detail['agents']);
        $this->assertSame([], $detail['orders']);

        $this->get(route('reports.institution-sales.show', [
            'institution' => $this->institutionC->id,
            'month' => '2026-08',
        ]))->assertOk()
            ->assertSee('机构销售详情')
            ->assertSee('返回机构销售额')
            ->assertSee('data-page-back-path="/reports/institution-sales"', false);
    }

    public function test_institution_detail_combines_agent_and_order_facts(): void
    {
        $customer = $this->customer('详情客户');
        $this->order($customer, $this->institutionA, 1_250_000, '2026-08-15', 'completed', 'active');

        $this->actingAs($this->admin);
        $detail = app(InstitutionMonthlySalesDetailService::class)->detail('2026-08', $this->institutionA->id);

        $this->assertSame(1, $detail['customer_count']);
        $this->assertSame(1, $detail['order_count']);
        $this->assertSame(1, $detail['agent_count']);
        $this->assertSame(1_250_000, $detail['amount_krw']);
        $this->assertSame('详情客户', $detail['orders'][0]['customer']);
        $this->assertSame('销售代理商 A', $detail['orders'][0]['agent']);
        $this->assertSame(1_250_000, $detail['agents'][0]['amount_krw']);
        $this->assertSame(100.0, $detail['agents'][0]['share']);
    }

    public function test_institution_detail_filters_order_source_without_changing_institution_totals(): void
    {
        $agentCustomer = $this->customer('来源筛选代理商客户');
        $directManager = User::factory()->create(['role' => UserRole::DirectCustomerManager]);
        $directChannelId = (int) DB::table('direct_customer_channels')->value('id');
        $directCustomer = Customer::query()->create([
            'code' => 'DC-DETAIL-'.uniqid(),
            'name' => '来源筛选直客客户',
            'source_type' => 'direct',
            'direct_channel_id' => $directChannelId,
            'owner_id' => $directManager->id,
            'current_status_id' => CustomerStatus::query()->where('key', 'booked')->value('id'),
        ]);
        $agentOrder = $this->order($agentCustomer, $this->institutionA, 1_000_000, '2026-08-10', 'completed', 'active');
        $directOrder = $this->order($directCustomer, $this->institutionA, 2_000_000, '2026-08-11', 'completed', 'active');
        $directOrder->update(['source_type' => 'direct', 'agent_id' => null, 'owner_id' => $directManager->id]);

        $this->actingAs($this->admin);
        $detail = app(InstitutionMonthlySalesDetailService::class)->detail(
            month: '2026-08',
            institutionId: $this->institutionA->id,
            sourceTypeFilter: 'direct',
        );

        $this->assertSame(2, $detail['order_count']);
        $this->assertSame(3_000_000, $detail['amount_krw']);
        $this->assertSame(1, $detail['orders_total']);
        $this->assertSame(2_000_000, $detail['orders_amount_krw']);
        $this->assertSame($directOrder->id, $detail['orders'][0]['id']);
        $this->assertSame(1, $detail['agents'][0]['order_count']);
        $this->assertSame(1_000_000, $detail['agents'][0]['amount_krw']);
        $this->assertSame(100.0, $detail['agents'][0]['share']);

        $this->get(route('reports.institution-sales.show', [
            'institution' => $this->institutionA->id,
            'month' => '2026-08',
            'sourceTypeFilter' => 'direct',
        ]))->assertOk()
            ->assertSee('来源筛选直客客户')
            ->assertDontSee('来源筛选代理商客户')
            ->assertSee('筛选后 1 笔 · 合计 ₩ 2,000,000');
    }

    public function test_institution_detail_project_search_matches_any_order_item_project(): void
    {
        $customer = $this->customer('明细筛选客户');
        $order = $this->order($customer, $this->institutionA, 900_000, '2026-08-15', 'completed', 'active');
        $order->items()->createMany([
            [
                'project_snapshot' => '水光针',
                'quantity' => '1',
                'unit_price_krw' => 500_000,
                'amount_krw' => 500_000,
            ],
            [
                'project_snapshot' => 'Botox',
                'quantity' => '1',
                'unit_price_krw' => 400_000,
                'amount_krw' => 400_000,
            ],
        ]);

        $this->actingAs($this->admin);
        $detail = app(InstitutionMonthlySalesDetailService::class)->detail(
            month: '2026-08',
            institutionId: $this->institutionA->id,
            search: 'Botox',
        );

        $this->assertSame(1, $detail['orders_total']);
        $this->assertSame($order->id, $detail['orders'][0]['id']);
    }

    public function test_order_reader_and_page_respect_effective_business_scope(): void
    {
        $bd = User::factory()->create(['role' => UserRole::BdManager]);
        $groupA = BusinessGroup::query()->create([
            'code' => 'SALES-GROUP-A',
            'name' => '销售范围 A',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
        BusinessGroupMembership::query()->create([
            'business_group_id' => $groupA->id,
            'user_id' => $bd->id,
            'member_role' => 'bd_manager',
            'effective_from' => '2026-01-01',
            'effective_until' => null,
            'assigned_by' => $this->admin->id,
            'reason' => 'sales scope test',
        ]);
        AgentBusinessGroupAssignment::query()->create([
            'agent_id' => $this->agent->id,
            'business_group_id' => $groupA->id,
            'effective_from' => '2026-01-01',
            'effective_until' => null,
            'assigned_by' => $this->admin->id,
            'reason' => 'sales scope test',
        ]);
        $otherAgent = Agent::query()->create([
            'agent_type_code_id' => AgentTypeCode::query()->value('id'),
            'code' => 'SALES-B',
            'name' => '销售代理商 B',
            'cooperation_status' => 'active',
        ]);
        $customerA = $this->customer('范围客户 A', $this->agent);
        $customerB = $this->customer('范围客户 B', $otherAgent);
        $this->order($customerA, $this->institutionA, 1_000_000, '2026-08-10', 'completed', 'active', null, $this->agent);
        $this->order($customerB, $this->institutionA, 9_000_000, '2026-08-10', 'completed', 'active', null, $otherAgent);

        foreach (['institutions.sales.view', 'institutions.sales.detail'] as $permission) {
            DB::table('user_permission_overrides')->insert([
                'user_id' => $bd->id,
                'permission_key' => $permission,
                'effect' => 'grant',
                'scope_keys' => json_encode(['group'], JSON_THROW_ON_ERROR),
                'reason' => 'Test the independently granted group scoped sales report.',
                'granted_by' => $this->admin->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->actingAs($bd);
        $summary = app(InstitutionMonthlySalesService::class)->summary('2026-08');
        $this->assertSame(1_000_000, $summary->totalAmountKrw);
        $this->assertSame(1, $summary->totalOrders);
        $this->assertSame(1, $summary->totalCustomers);
        $this->assertSame([$this->institutionA->id], array_column(
            app(InstitutionMonthlySalesService::class)->institutionOptions(),
            'id',
        ));
        $this->assertNotEmpty(app(ReportOrderReader::class)->institutionMonthlySales(
            CarbonImmutable::parse('2026-08-01'),
            CarbonImmutable::parse('2026-08-31'),
            $this->institutionA->id,
        ));

        DB::table('user_permission_overrides')->insert([
            'user_id' => $bd->id,
            'permission_key' => 'offline.agents.view',
            'effect' => 'deny',
            'scope_keys' => json_encode([], JSON_THROW_ON_ERROR),
            'reason' => 'Agent detail links require their own permission.',
            'granted_by' => $this->admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->get(route('reports.institution-sales.show', ['institution' => $this->institutionA->id, 'month' => '2026-08']))
            ->assertOk()
            ->assertDontSee(route('agents.show', $this->agent->id), false);
        try {
            app(InstitutionMonthlySalesService::class)->summary('2026-08', $this->institutionB->id);
            $this->fail('An institution outside the current business scope must be rejected.');
        } catch (\DomainException $exception) {
            $this->assertSame('所选机构不在当前权限范围内或已停用。', $exception->getMessage());
        }

        $this->get(route('reports.institution-sales'))->assertOk();
    }

    public function test_customer_service_cannot_open_or_export_institution_sales(): void
    {
        $customerService = User::factory()->create(['role' => UserRole::CustomerService]);

        $this->actingAs($customerService)->get(route('reports.institution-sales'))->assertForbidden();
        $this->get(route('reports.institution-sales.show', ['institution' => $this->institutionA->id]))->assertForbidden();
        $this->actingAs($customerService);
        $this->expectException(AuthorizationException::class);
        app(ReportExportManager::class)->startInstitutionMonthlySales($customerService, '2026-08');
    }

    public function test_direct_customer_manager_cannot_open_or_export_institution_sales(): void
    {
        $manager = User::factory()->create(['role' => UserRole::DirectCustomerManager]);
        $this->actingAs($manager)
            ->get(route('reports.institution-sales', ['month' => '2026-08']))
            ->assertForbidden();
        $this->get(route('reports.institution-sales.show', [
            'institution' => $this->institutionA->id,
            'month' => '2026-08',
        ]))->assertForbidden();

        $this->expectException(AuthorizationException::class);
        app(ReportExportManager::class)->startInstitutionMonthlySales($manager, '2026-08');
    }

    public function test_operations_director_can_read_and_export_all_institution_sales(): void
    {
        $operationsDirector = User::factory()->withTwoFactor()->create(['role' => UserRole::OperationsDirector]);
        $agentCustomer = $this->customer('运营总监可见代理商客户');
        $this->order($agentCustomer, $this->institutionA, 1_000_000, '2026-08-10', 'completed', 'active');

        $directOwner = User::factory()->create(['role' => UserRole::DirectCustomerManager]);
        $channelId = (int) DB::table('direct_customer_channels')->value('id');
        $directCustomer = Customer::query()->create([
            'code' => 'DC-OPS-'.uniqid(),
            'name' => '运营总监可见直客',
            'source_type' => 'direct',
            'source_agent_id' => null,
            'direct_channel_id' => $channelId,
            'owner_id' => $directOwner->id,
            'current_status_id' => CustomerStatus::query()->where('key', 'booked')->value('id'),
        ]);
        $directOrder = $this->order($directCustomer, $this->institutionB, 700_000, '2026-08-11', 'completed', 'active');
        $directOrder->update(['source_type' => 'direct', 'agent_id' => null, 'owner_id' => $directOwner->id]);

        $this->actingAs($operationsDirector)
            ->get(route('reports.institution-sales', ['month' => '2026-08']))
            ->assertOk()
            ->assertSee('1,700,000');
        $this->get(route('reports.institution-sales.show', [
            'institution' => $this->institutionA->id,
            'month' => '2026-08',
        ]))->assertOk()->assertSee('1,000,000');

        Storage::fake('local');
        $export = app(ReportExportManager::class)->startInstitutionMonthlySales($operationsDirector, '2026-08');
        $this->assertSame('completed', $export->status);
        $this->assertSame(1_700_000, $export->data_snapshot['total_amount_krw']);
    }

    public function test_page_filter_and_xlsx_export_use_the_same_summary_values(): void
    {
        $customerA = $this->customer('导出客户 A');
        $customerB = $this->customer('导出客户 B');
        $this->order($customerA, $this->institutionA, 1_200_000, '2026-08-08', 'completed', 'active');
        $this->order($customerB, $this->institutionB, 800_000, '2026-08-09', 'completed', 'active');

        $this->actingAs($this->admin);
        Livewire::test(InstitutionMonthlySales::class)
            ->set('month', '2026-08')
            ->set('institutionId', (string) $this->institutionA->id)
            ->assertSee('1,200,000')
            ->assertDontSee('800,000');

        Storage::fake('local');
        $export = app(ReportExportManager::class)->startInstitutionMonthlySales($this->admin, '2026-08', $this->institutionA->id);
        $this->assertSame('completed', $export->status);
        $this->assertSame($this->institutionA->id, $export->criteria_snapshot['institution_id']);
        $this->assertSame($this->institutionA->name, $export->criteria_snapshot['institution_name']);
        $this->assertSame(1_200_000, $export->data_snapshot['total_amount_krw']);
        $this->assertSame(1, count($export->data_snapshot['rows']));
        Storage::disk('local')->assertExists($export->path);

        $workbook = IOFactory::load(Storage::disk('local')->path($export->path));
        $sheet = $workbook->getActiveSheet();
        $this->assertSame(1_200_000, $sheet->getCell('E5')->getValue());
        $this->assertSame('n', $sheet->getCell('E5')->getDataType());
        $this->assertSame(1_200_000, $sheet->getCell('E6')->getValue());
        $detailSheet = $workbook->getSheetByName('订单明细');
        $this->assertNotNull($detailSheet);
        $this->assertSame(__('institution_sales.export.order'), $detailSheet->getCell('B4')->getValue());
        $this->assertSame('机构销售额测试项目', $detailSheet->getCell('F5')->getValue());
        $this->assertSame(1_200_000, $detailSheet->getCell('G5')->getValue());
        $this->assertSame('代理商', $detailSheet->getCell('E5')->getValue());
        $workbook->disconnectWorksheets();

        $pdfExport = app(ReportExportManager::class)->startInstitutionMonthlySales($this->admin, '2026-08', $this->institutionA->id, 'pdf');
        $this->assertSame('pdf', $pdfExport->format);
        $this->assertSame($export->data_snapshot, $pdfExport->data_snapshot);
        $this->assertStringEndsWith('.pdf', (string) $pdfExport->path);
        $this->assertStringStartsWith('%PDF-', Storage::disk('local')->get($pdfExport->path));

        $pdfPath = tempnam(sys_get_temp_dir(), 'gn-institution-sales-pdf-');
        $this->assertNotFalse($pdfPath);
        try {
            file_put_contents($pdfPath, Storage::disk('local')->get($pdfExport->path));
            $process = new Process(['pdftotext', $pdfPath, '-']);
            $process->run();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
            $this->assertStringContainsString('机构销售额', $process->getOutput());
            $this->assertStringContainsString('1,200,000', $process->getOutput());
        } finally {
            if (is_string($pdfPath) && is_file($pdfPath)) {
                unlink($pdfPath);
            }
        }

        $this->get(route('reports.exports.download', ['export' => $export]))
            ->assertOk()
            ->assertHeader('content-disposition');
        $this->get(route('reports.exports.download', ['export' => $pdfExport]))
            ->assertOk()
            ->assertHeader('content-disposition');
    }

    public function test_single_institution_pdf_contains_customer_order_and_item_details(): void
    {
        $customer = $this->customer('PDF 明细客户');
        $order = $this->order($customer, $this->institutionA, 900_000, '2026-08-08', 'completed', 'active');
        $order->items()->delete();
        $order->items()->createMany([
            [
                'project_snapshot' => '水光针',
                'quantity' => '1',
                'unit_price_krw' => 500_000,
                'amount_krw' => 500_000,
                'notes' => '首项目备注',
            ],
            [
                'project_snapshot' => 'Botox',
                'quantity' => '2',
                'unit_price_krw' => 200_000,
                'amount_krw' => 400_000,
                'notes' => '第二项目备注',
            ],
        ]);

        $this->actingAs($this->admin);
        Storage::fake('local');
        $export = app(ReportExportManager::class)->startInstitutionMonthlySales($this->admin, '2026-08', $this->institutionA->id, 'pdf');
        $pdfPath = tempnam(sys_get_temp_dir(), 'gn-institution-sales-detail-pdf-');
        $this->assertNotFalse($pdfPath);
        try {
            file_put_contents($pdfPath, Storage::disk('local')->get($export->path));
            $process = new Process(['pdftotext', $pdfPath, '-']);
            $process->run();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
            $text = $process->getOutput();
            $this->assertStringContainsString('机构', $text);
            $this->assertStringContainsString('PDF 明细客户', $text);
            $this->assertStringContainsString('#'.$order->id, $text);
            $this->assertStringContainsString(__('institution_sales.export.source'), $text);
            $this->assertStringContainsString(__('orders.sources.agent'), $text);
            $this->assertStringContainsString('水光针', $text);
            $this->assertStringContainsString('Botox', $text);
            $this->assertStringContainsString('500,000', $text);
            $this->assertStringContainsString('400,000', $text);
            $this->assertStringNotContainsString('机构筛选', $text);
            $this->assertStringNotContainsString('对象', $text);
        } finally {
            if (is_string($pdfPath) && is_file($pdfPath)) {
                unlink($pdfPath);
            }
        }
    }

    public function test_all_institution_pdf_is_grouped_and_contains_each_institution(): void
    {
        $customerA = $this->customer('全部机构客户 A');
        $customerB = $this->customer('全部机构客户 B');
        $this->order($customerA, $this->institutionA, 1_000_000, '2026-08-08', 'completed', 'active');
        $this->order($customerB, $this->institutionB, 2_000_000, '2026-08-09', 'completed', 'active');

        $this->actingAs($this->admin);
        Storage::fake('local');
        $export = app(ReportExportManager::class)->startInstitutionMonthlySales($this->admin, '2026-08', null, 'pdf');
        $pdfPath = tempnam(sys_get_temp_dir(), 'gn-institution-sales-all-pdf-');
        $this->assertNotFalse($pdfPath);
        try {
            file_put_contents($pdfPath, Storage::disk('local')->get($export->path));
            $process = new Process(['pdftotext', $pdfPath, '-']);
            $process->run();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
            $text = $process->getOutput();
            $this->assertStringContainsString('全部机构', $text);
            $this->assertStringContainsString($this->institutionA->name, $text);
            $this->assertStringContainsString($this->institutionB->name, $text);
            $this->assertStringContainsString('全部机构客户 A', $text);
            $this->assertStringContainsString('全部机构客户 B', $text);
            $this->assertStringContainsString('3,000,000', $text);
            $this->assertStringNotContainsString('机构筛选', $text);
            $this->assertStringNotContainsString('对象', $text);
        } finally {
            if (is_string($pdfPath) && is_file($pdfPath)) {
                unlink($pdfPath);
            }
        }
    }

    public function test_month_timeline_renders_fixed_calendar_year_months_with_selected_highlighted(): void
    {
        $customer = $this->customer('时间轴客户');
        $this->order($customer, $this->institutionA, 900_000, '2026-08-12', 'completed', 'active');

        $this->actingAs($this->admin);
        $component = Livewire::test(InstitutionMonthlySales::class)
            ->assertSet('month', '2026-08')
            ->assertSee('data-test="institution-sales-timeline"', false)
            ->assertSee('data-test="institution-sales-previous-year"', false)
            ->assertSee('data-test="institution-sales-selected-year"', false)
            ->assertSee('data-test="institution-sales-next-year"', false)
            ->assertSee('data-test="institution-sales-previous-month"', false)
            ->assertSee('data-test="institution-sales-next-month"', false)
            ->assertSee('data-test="institution-sales-month-2026-01"', false)
            ->assertSee('data-test="institution-sales-month-2026-08"', false)
            ->assertSee('data-test="institution-sales-month-2026-12"', false)
            ->assertDontSee('data-test="institution-sales-month-2025-12"', false)
            ->assertDontSee('data-test="institution-sales-month-2027-01"', false)
            ->assertSee(__('institution_sales.timeline.jump'))
            ->assertSee('wire:model.live="month"', false)
            ->assertSee('900,000');

        $selectedMarker = $component->html();
        $this->assertMatchesRegularExpression(
            '/<button[^>]*data-test="institution-sales-month-2026-08"[^>]*aria-current="true"/s',
            $selectedMarker,
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<button[^>]*data-test="institution-sales-month-2026-07"[^>]*aria-current="true"/s',
            $selectedMarker,
        );
    }

    public function test_previous_and_next_month_and_year_buttons_move_across_year_boundaries(): void
    {
        $customer = $this->customer('跨年客户');
        $this->order($customer, $this->institutionA, 1_500_000, '2026-12-20', 'completed', 'active');
        $this->order($customer, $this->institutionB, 500_000, '2027-01-06', 'completed', 'active');

        $this->actingAs($this->admin);
        $component = Livewire::test(InstitutionMonthlySales::class)
            ->set('month', '2026-12')
            ->assertSee('data-test="institution-sales-month-2026-01"', false)
            ->assertSee('data-test="institution-sales-month-2026-12"', false)
            ->assertDontSee('data-test="institution-sales-month-2027-01"', false)
            ->assertSee('1,500,000')
            ->call('nextMonth')
            ->assertSet('month', '2027-01')
            ->assertSee('data-test="institution-sales-month-2027-01"', false)
            ->assertSee('data-test="institution-sales-month-2027-12"', false)
            ->assertDontSee('data-test="institution-sales-month-2026-01"', false)
            ->assertSee('500,000')
            ->call('previousYear')
            ->assertSet('month', '2026-01')
            ->assertSee('data-test="institution-sales-month-2026-01"', false)
            ->call('nextYear')
            ->assertSet('month', '2027-01')
            ->call('previousMonth')
            ->assertSet('month', '2026-12')
            ->assertSet('institutionId', '')
            ->call('previousMonth')
            ->assertSet('month', '2026-11')
            ->assertSee('data-test="institution-sales-month-2026-11"', false);

        $this->assertSame('2026-11', $component->get('snapshot')['month']);
    }

    public function test_timeline_month_button_keeps_the_institution_filter_and_detail_drilldown(): void
    {
        $customer = $this->customer('联动客户');
        $this->order($customer, $this->institutionA, 700_000, '2026-08-09', 'completed', 'active');
        $this->order($customer, $this->institutionA, 200_000, '2026-07-09', 'completed', 'active');
        $this->order($customer, $this->institutionB, 300_000, '2026-07-15', 'completed', 'active');

        $this->actingAs($this->admin);
        Livewire::test(InstitutionMonthlySales::class)
            ->set('institutionId', (string) $this->institutionA->id)
            ->assertSee('700,000')
            ->assertDontSee('300,000')
            ->call('selectMonth', '2026-07')
            ->assertSet('month', '2026-07')
            ->assertSet('institutionId', (string) $this->institutionA->id)
            ->assertSee('200,000')
            ->assertDontSee('300,000')
            ->assertSee('data-test="institution-sales-month-2026-07"', false)
            ->assertSee(
                route('reports.institution-sales.show', ['institution' => $this->institutionA->id, 'month' => '2026-07']),
                false,
            );
    }

    public function test_institution_detail_pagination_switches_rows_on_next_and_previous_page(): void
    {
        $customer = $this->customer('分页客户');
        for ($day = 1; $day <= 21; $day++) {
            $this->order(
                $customer,
                $this->institutionA,
                $day * 10000,
                sprintf('2026-08-%02d', $day),
                'completed',
                'active',
            );
        }

        $this->actingAs($this->admin);
        $component = Livewire::test(InstitutionMonthlySalesDetail::class, [
            'institution' => $this->institutionA->id,
            'month' => '2026-08',
        ])
            ->assertSet('page', 1)
            ->assertSee('2026-08-21')
            ->assertDontSee('2026-08-01');

        $component->call('nextPage')
            ->assertSet('page', 2)
            ->assertSee('2026-08-01')
            ->assertDontSee('2026-08-21');

        $component->call('previousPage')
            ->assertSet('page', 1)
            ->assertSee('2026-08-21')
            ->assertDontSee('2026-08-01');
    }

    public function test_gn_89_institution_sales_list_gates_detail_links_and_export_buttons_by_permission(): void
    {
        Storage::fake('local');
        $customer = $this->customer('机构列表权限客户');
        $this->order($customer, $this->institutionA, 800_000, '2026-08-12', 'completed', 'active');
        $permissions = app(PermissionManagementGateway::class);
        $detailHref = route('reports.institution-sales.show', ['institution' => $this->institutionA->id, 'month' => '2026-08']);

        $makeUser = function (string $key, array $grants) use ($permissions): User {
            $roleId = $permissions->saveRole(null, $key, $key, '', $grants, '机构列表权限测试', $this->admin->id);
            $user = User::factory()->create();
            $permissions->assignRoles($user->id, [$roleId], '测试', $this->admin->id, $user->fresh()->permission_version);

            return $user;
        };

        $listOnly = $makeUser('inst_list_only_page', [
            'dashboard.view' => ['organization_read'],
            'direct.customers.view' => ['organization_read'],
            'direct.orders.view' => ['organization_read'],
            'institutions.sales.view' => ['organization_read'],
        ]);
        $this->actingAs($listOnly)
            ->get(route('reports.institution-sales', ['month' => '2026-08']))
            ->assertOk()
            ->assertSee($this->institutionA->name)
            ->assertDontSee($detailHref, false)
            ->assertDontSee('data-test="institution-sales-export-xlsx"', false)
            ->assertDontSee('data-test="institution-sales-export-pdf"', false);
        $this->actingAs($listOnly)->get($detailHref)->assertForbidden();
        try {
            app(ReportExportManager::class)->startInstitutionMonthlySales($listOnly, '2026-08');
            $this->fail('List-only role must not export institution sales.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        $listAndDetail = $makeUser('inst_list_detail_page', [
            'dashboard.view' => ['organization_read'],
            'direct.customers.view' => ['organization_read'],
            'direct.orders.view' => ['organization_read'],
            'institutions.sales.view' => ['organization_read'],
            'institutions.sales.detail' => ['organization_read'],
        ]);
        $this->actingAs($listAndDetail)
            ->get(route('reports.institution-sales', ['month' => '2026-08']))
            ->assertOk()
            ->assertSee($detailHref, false)
            ->assertDontSee('data-test="institution-sales-export-xlsx"', false)
            ->assertDontSee('data-test="institution-sales-export-pdf"', false);
        $this->actingAs($listAndDetail)->get($detailHref)->assertOk();

        $exportNoDownload = $makeUser('inst_export_no_download', [
            'dashboard.view' => ['organization_read'],
            'direct.customers.view' => ['organization_read'],
            'direct.orders.view' => ['organization_read'],
            'institutions.sales.view' => ['organization_read'],
            'institutions.sales.export' => ['organization_read'],
            'reports.query' => ['organization_read'],
            'reports.export.create' => ['organization_read'],
        ]);
        $this->actingAs($exportNoDownload)
            ->get(route('reports.institution-sales', ['month' => '2026-08']))
            ->assertOk()
            ->assertDontSee('data-test="institution-sales-export-xlsx"', false)
            ->assertDontSee('data-test="institution-sales-export-pdf"', false);

        $fullExporter = $makeUser('inst_export_full', [
            'dashboard.view' => ['organization_read'],
            'offline.customers.view' => ['organization_read'],
            'offline.orders.view' => ['organization_read'],
            'institutions.sales.view' => ['organization_read'],
            'institutions.sales.detail' => ['organization_read'],
            'institutions.sales.export' => ['organization_read'],
            'reports.query' => ['organization_read'],
            'reports.export.create' => ['organization_read'],
            'reports.export.download' => ['organization_read'],
        ]);
        $this->actingAs($fullExporter)
            ->get(route('reports.institution-sales', ['month' => '2026-08']))
            ->assertOk()
            ->assertSee($detailHref, false)
            ->assertSee('data-test="institution-sales-export-xlsx"', false)
            ->assertSee('data-test="institution-sales-export-pdf"', false);

        $xlsxComponent = Livewire::actingAs($fullExporter)
            ->withQueryParams(['month' => '2026-08'])
            ->test(InstitutionMonthlySales::class)
            ->call('downloadExport', 'xlsx');
        $xlsxRedirect = $xlsxComponent->effects['redirect'] ?? '';
        $this->assertStringContainsString('/reports/exports/', $xlsxRedirect);
        $this->actingAs($fullExporter)->get($xlsxRedirect)->assertOk()->assertHeader('content-disposition');

        $pdfComponent = Livewire::actingAs($fullExporter)
            ->withQueryParams(['month' => '2026-08'])
            ->test(InstitutionMonthlySales::class)
            ->call('downloadExport', 'pdf');
        $pdfRedirect = $pdfComponent->effects['redirect'] ?? '';
        $this->assertStringContainsString('/reports/exports/', $pdfRedirect);
        $pdfResponse = $this->actingAs($fullExporter)->get($pdfRedirect)->assertOk();
        $this->assertStringStartsWith('%PDF-', $pdfResponse->streamedContent());
    }

    private function customer(string $name, ?Agent $agent = null): Customer
    {
        return Customer::query()->create([
            'code' => 'SALES-CUST-'.uniqid(),
            'name' => $name,
            'source_agent_id' => $agent?->id ?? $this->agent->id,
            'current_status_id' => CustomerStatus::query()->where('key', 'booked')->value('id'),
        ]);
    }

    private function order(
        Customer $customer,
        Institution $institution,
        int $amount,
        ?string $occurredOn,
        string $status,
        string $recordStatus,
        ?string $completedAt = null,
        ?Agent $agent = null,
    ): Order {
        $order = Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $institution->id,
            'agent_id' => ($agent ?? $this->agent)->id,
            'project_name' => '机构销售额测试项目',
            'amount_krw' => $amount,
            'completed_on' => $occurredOn,
            'occurred_on' => $occurredOn,
            'completed_at' => $completedAt ?? ($occurredOn === null ? null : $occurredOn.' 10:00:00'),
            'completion_precision' => 'date',
            'status' => $status,
            'record_status' => $recordStatus,
        ]);
        $order->items()->create([
            'project_snapshot' => '机构销售额测试项目',
            'quantity' => '1',
            'unit_price_krw' => $amount,
            'amount_krw' => $amount,
            'notes' => null,
        ]);

        return $order;
    }
}
