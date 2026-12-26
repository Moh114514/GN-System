<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Config\Infrastructure\Models\Institution;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Order\Application\Contracts\ReportOrderReader;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Report\Application\Data\ReportPageData;
use App\Modules\Report\Application\Services\DashboardRangeFactory;
use App\Modules\Report\Application\Services\DashboardService;
use App\Modules\Report\Application\Services\ReportExportManager;
use App\Modules\Report\Application\Services\ReportSearch;
use App\Modules\Report\Application\Services\ReportSearchExportGenerator;
use App\Modules\Report\Application\Services\SavedQueryManager;
use App\Modules\Report\Infrastructure\Models\ReportExport;
use App\Modules\Report\Infrastructure\Models\SavedQuery;
use App\Modules\Report\Jobs\GenerateReportExport;
use App\Modules\Settlement\Infrastructure\Models\OrderCommission;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class ReportDateConsistencyTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private int $institutionId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $this->admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->institutionId = (int) Institution::query()->value('id');
        $this->actingAs($this->admin);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_d02_consumption_creation_and_registration_days_are_queried_independently(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-03 10:00:00', 'Asia/Shanghai'));
        $agent = $this->agent('RPT-D02', 'D02 代理商');
        $customer = $this->agentCustomer('RPT-D02-C', $agent);
        $order = $this->order($customer, [
            'project_name' => 'D02 项目',
            'treatment_project_snapshot' => 'D02 项目',
            'amount_krw' => 700000,
            'occurred_on' => '2026-12-31',
            'completed_on' => '2026-12-31',
            'completed_at' => CarbonImmutable::parse('2027-01-02 09:00:00', 'Asia/Shanghai'),
            'created_at' => CarbonImmutable::parse('2027-01-01 23:30:00', 'Asia/Shanghai'),
            'updated_at' => CarbonImmutable::parse('2027-01-01 23:30:00', 'Asia/Shanghai'),
            'completion_precision' => 'datetime',
        ]);

        $default = $this->search([]);
        $this->assertSame(1, $default['page']->total);
        $row = $default['rows'][0];
        $this->assertSame('2026-12-31', $row['occurred_on']);
        $this->assertSame('2027-01-01 23:30', $row['created_at']);
        $this->assertSame('2027-01-02 09:00', $row['completed_at']);
        $this->assertSame('agent', $row['source_type']);
        $this->assertSame('D02 代理商', $row['agent']);

        $this->assertSame(1, $this->search(['date_field' => 'occurred_on', 'date_from' => '2026-12-31', 'date_to' => '2026-12-31'])['page']->total);
        $this->assertSame(0, $this->search(['date_field' => 'occurred_on', 'date_from' => '2027-01-01', 'date_to' => '2027-01-01'])['page']->total);
        $this->assertSame(1, $this->search(['date_field' => 'created_at', 'date_from' => '2027-01-01', 'date_to' => '2027-01-01'])['page']->total);
        $this->assertSame(0, $this->search(['date_field' => 'created_at', 'date_from' => '2026-12-31', 'date_to' => '2026-12-31'])['page']->total);
        $this->assertSame(1, $this->search(['date_field' => 'completed_at', 'date_from' => '2027-01-02', 'date_to' => '2027-01-02'])['page']->total);
        $this->assertSame(0, $this->search(['date_field' => 'completed_at', 'date_from' => '2027-01-01', 'date_to' => '2027-01-01'])['page']->total);

        $reader = app(ReportOrderReader::class);
        $december = CarbonImmutable::parse('2026-12-01 00:00:00', 'Asia/Shanghai');
        $decemberEnd = CarbonImmutable::parse('2026-12-31 23:59:59', 'Asia/Shanghai');
        $january = CarbonImmutable::parse('2027-01-01 00:00:00', 'Asia/Shanghai');
        $januaryEnd = CarbonImmutable::parse('2027-01-31 23:59:59', 'Asia/Shanghai');
        $this->assertSame([$order->id => '2026-12'], $reader->completedOrderMonths($december, $decemberEnd));
        $this->assertSame([], $reader->completedOrderMonths($january, $januaryEnd));

        OrderCommission::query()->create([
            'order_id' => $order->id,
            'agent_id' => $agent->id,
            'rate_bps' => 1000,
            'amount_krw' => 70000,
            'rule_snapshot' => ['test' => true],
        ]);

        $ranges = app(DashboardRangeFactory::class);
        $decemberSnapshot = app(DashboardService::class)->snapshot($ranges->make('custom', '2026-12-01', '2026-12-31'), true)->toArray();
        $januarySnapshot = app(DashboardService::class)->snapshot($ranges->make('custom', '2027-01-01', '2027-01-31'), true)->toArray();

        $this->assertSame(700000, $decemberSnapshot['metrics']['revenue']['value']);
        $this->assertSame(700000, $decemberSnapshot['metrics']['offline_revenue']['value']);
        $this->assertSame([['key' => '2026-12', 'value' => 700000]], $decemberSnapshot['charts']['monthly_consumption']);
        $this->assertSame([['id' => $agent->id, 'key' => 'D02 代理商', 'value' => 700000]], $decemberSnapshot['charts']['agent_sales_ranking']);
        $this->assertSame([['key' => '2026-12', 'value' => 70000]], $decemberSnapshot['charts']['monthly_promotion']);
        $this->assertSame(70000, $decemberSnapshot['panels']['promotion_fee']);
        $this->assertSame(0, $januarySnapshot['metrics']['revenue']['value']);
        $this->assertSame([], $januarySnapshot['charts']['monthly_consumption']);
        $this->assertSame([], $januarySnapshot['charts']['agent_sales_ranking']);
        $this->assertSame([], $januarySnapshot['charts']['monthly_promotion']);
        $this->assertSame(0, $januarySnapshot['panels']['promotion_fee']);
    }

    public function test_d01_cross_month_direct_sale_counts_in_consumption_month_and_registration_mode_stays_visible(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 12:00:00', 'Asia/Shanghai'));
        $customer = $this->directCustomer('RPT-D01-C', $this->admin);
        $order = $this->order($customer, [
            'project_name' => 'D01 跨月直客项目',
            'treatment_project_snapshot' => 'D01 跨月直客项目',
            'amount_krw' => 5330000,
            'occurred_on' => '2026-11-21',
            'completed_on' => '2026-11-21',
            'completed_at' => CarbonImmutable::parse('2026-12-03 15:00:00', 'Asia/Shanghai'),
            'completion_precision' => 'datetime',
        ]);

        $november = $this->search(['date_field' => 'occurred_on', 'date_from' => '2026-11-01', 'date_to' => '2026-11-30']);
        $december = $this->search(['date_field' => 'occurred_on', 'date_from' => '2026-12-01', 'date_to' => '2026-12-31']);
        $registrationDecember = $this->search(['date_field' => 'completed_at', 'date_from' => '2026-12-01', 'date_to' => '2026-12-31']);
        $registrationNovember = $this->search(['date_field' => 'completed_at', 'date_from' => '2026-11-01', 'date_to' => '2026-11-30']);

        $this->assertSame(1, $november['page']->total);
        $this->assertSame(0, $december['page']->total);
        $this->assertSame(1, $registrationDecember['page']->total);
        $this->assertSame(0, $registrationNovember['page']->total);
        $this->assertSame('2026-11-21', $november['rows'][0]['occurred_on']);
        $this->assertSame('2026-12-03 15:00', $november['rows'][0]['completed_at']);
        $this->assertSame('direct', $november['rows'][0]['source_type']);
        $this->assertSame(__('search.page.sources.direct'), $november['rows'][0]['agent']);

        $reader = app(ReportOrderReader::class);
        $this->assertSame(
            [$order->id => '2026-11'],
            $reader->completedOrderMonths(
                CarbonImmutable::parse('2026-11-01 00:00:00', 'Asia/Shanghai'),
                CarbonImmutable::parse('2026-11-30 23:59:59', 'Asia/Shanghai'),
            ),
        );

        $ranges = app(DashboardRangeFactory::class);
        $novemberSnapshot = app(DashboardService::class)->snapshot($ranges->make('custom', '2026-11-01', '2026-11-30'), true)->toArray();
        $decemberSnapshot = app(DashboardService::class)->snapshot($ranges->make('custom', '2026-12-01', '2026-12-31'), true)->toArray();

        $this->assertSame(5330000, $novemberSnapshot['metrics']['revenue']['value']);
        $this->assertSame(5330000, $novemberSnapshot['metrics']['online_revenue']['value']);
        $this->assertSame([['key' => '2026-11', 'value' => 5330000]], $novemberSnapshot['charts']['monthly_consumption']);
        $this->assertSame(0, $decemberSnapshot['metrics']['revenue']['value']);
        $this->assertSame(0, $decemberSnapshot['metrics']['online_revenue']['value']);
        $this->assertSame([], $decemberSnapshot['charts']['monthly_consumption']);
        $this->assertSame(0, array_sum(array_column($decemberSnapshot['charts']['institution_revenue'], 'value')));
    }

    public function test_d03_date_precision_registration_shows_date_only_and_skips_time_filters(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-22 12:00:00', 'Asia/Shanghai'));
        $agent = $this->agent('RPT-D03', 'D03 代理商');
        $customer = $this->agentCustomer('RPT-D03-C', $agent);

        // Migration-backfilled date row: raw instant is Shanghai midnight (previous day 16:00 UTC).
        $this->order($customer, [
            'project_name' => '迁移回填日期行',
            'treatment_project_snapshot' => '迁移回填日期行',
            'occurred_on' => '2026-12-31',
            'completed_on' => '2026-12-31',
            'completed_at' => CarbonImmutable::parse('2026-12-30 16:00:00', 'UTC'),
            'completion_precision' => 'date',
        ]);
        // Imported date row written after the reporting migration: raw midnight UTC (reads 08:00 Shanghai before this change).
        $this->order($customer, [
            'project_name' => '导入日期行',
            'treatment_project_snapshot' => '导入日期行',
            'occurred_on' => '2026-12-31',
            'completed_on' => '2026-12-31',
            'completed_at' => CarbonImmutable::parse('2026-12-31 00:00:00', 'Asia/Shanghai'),
            'completion_precision' => 'date',
        ]);
        $this->order($customer, [
            'project_name' => '精确时刻行',
            'treatment_project_snapshot' => '精确时刻行',
            'occurred_on' => '2026-12-31',
            'completed_on' => '2026-12-31',
            'completed_at' => CarbonImmutable::parse('2026-12-31 09:30:00', 'Asia/Shanghai'),
            'completion_precision' => 'datetime',
        ]);

        $all = $this->search(['date_field' => 'completed_at', 'date_from' => '2026-12-31', 'date_to' => '2026-12-31']);
        $this->assertSame(3, $all['page']->total);
        $rows = collect($all['rows'])->keyBy('project');
        $this->assertSame('2026-12-31', $rows['迁移回填日期行']['completed_at']);
        $this->assertSame('2026-12-31', $rows['导入日期行']['completed_at']);
        $this->assertSame('2026-12-31 09:30', $rows['精确时刻行']['completed_at']);
        $this->assertStringNotContainsString('08:00', json_encode($all['rows'], JSON_THROW_ON_ERROR));

        $this->assertSame(0, $this->search(['date_field' => 'completed_at', 'date_from' => '2026-12-30', 'date_to' => '2026-12-30'])['page']->total);

        $timeFiltered = $this->search([
            'date_field' => 'completed_at',
            'date_from' => '2026-12-31',
            'date_to' => '2026-12-31',
            'time_from' => '09:00',
            'time_to' => '10:00',
        ]);
        $this->assertSame(1, $timeFiltered['page']->total);
        $this->assertSame('精确时刻行', $timeFiltered['rows'][0]['project']);

        $this->assertSame(0, $this->search([
            'date_field' => 'completed_at',
            'date_from' => '2026-12-31',
            'date_to' => '2026-12-31',
            'time_from' => '08:00',
            'time_to' => '08:30',
        ])['page']->total);

        $this->assertSame(3, $this->search(['date_field' => 'occurred_on', 'date_from' => '2026-12-31', 'date_to' => '2026-12-31'])['page']->total);
        $this->assertSame(0, $this->search(['date_field' => 'occurred_on', 'date_from' => '2026-12-30', 'date_to' => '2026-12-30'])['page']->total);
        $this->assertSame(0, app(ReportOrderReader::class)->missingOccurredOnSummary()['orders']);
    }

    public function test_d03_midnight_boundaries_cross_midnight_and_wall_clock_display(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-22 12:00:00', 'Asia/Shanghai'));
        $agent = $this->agent('RPT-D03B', 'D03B 代理商');
        $customer = $this->agentCustomer('RPT-D03B-C', $agent);

        $createdLate = $this->order($customer, [
            'project_name' => '午夜前创建',
            'treatment_project_snapshot' => '午夜前创建',
            'occurred_on' => '2026-12-20',
            'completed_on' => '2026-12-20',
            'created_at' => CarbonImmutable::parse('2026-12-31 23:59:00', 'Asia/Shanghai'),
            'updated_at' => CarbonImmutable::parse('2026-12-31 23:59:00', 'Asia/Shanghai'),
            'completed_at' => CarbonImmutable::parse('2027-01-01 01:00:00', 'Asia/Shanghai'),
            'completion_precision' => 'datetime',
        ]);
        $this->order($customer, [
            'project_name' => '零点创建',
            'treatment_project_snapshot' => '零点创建',
            'occurred_on' => '2026-12-20',
            'completed_on' => '2026-12-20',
            'created_at' => CarbonImmutable::parse('2027-01-01 00:00:00', 'Asia/Shanghai'),
            'updated_at' => CarbonImmutable::parse('2027-01-01 00:00:00', 'Asia/Shanghai'),
            'completed_at' => CarbonImmutable::parse('2027-01-01 12:00:00', 'Asia/Shanghai'),
            'completion_precision' => 'datetime',
        ]);
        $this->order($customer, [
            'project_name' => '晚间创建',
            'treatment_project_snapshot' => '晚间创建',
            'occurred_on' => '2026-12-20',
            'completed_on' => '2026-12-20',
            'created_at' => CarbonImmutable::parse('2027-01-01 22:00:00', 'Asia/Shanghai'),
            'updated_at' => CarbonImmutable::parse('2027-01-01 22:00:00', 'Asia/Shanghai'),
            'completed_at' => CarbonImmutable::parse('2027-01-01 22:00:00', 'Asia/Shanghai'),
            'completion_precision' => 'datetime',
        ]);

        $createdLastDay = $this->search(['date_field' => 'created_at', 'date_from' => '2026-12-31', 'date_to' => '2026-12-31']);
        $this->assertSame(1, $createdLastDay['page']->total);
        $this->assertSame('午夜前创建', $createdLastDay['rows'][0]['project']);
        $this->assertSame('2026-12-31 23:59', $createdLastDay['rows'][0]['created_at']);

        $createdNewYear = $this->search(['date_field' => 'created_at', 'date_from' => '2027-01-01', 'date_to' => '2027-01-01']);
        $this->assertSame(2, $createdNewYear['page']->total);
        $createdRows = collect($createdNewYear['rows'])->keyBy('project');
        $this->assertSame('2027-01-01 00:00', $createdRows['零点创建']['created_at']);
        $this->assertSame('2027-01-01 22:00', $createdRows['晚间创建']['created_at']);
        $this->assertSame('2027-01-01 12:00', $createdRows['零点创建']['completed_at']);
        $this->assertSame('2027-01-01 22:00', $createdRows['晚间创建']['completed_at']);

        $crossMidnightCreated = $this->search([
            'date_field' => 'created_at',
            'date_from' => '2027-01-01',
            'date_to' => '2027-01-01',
            'time_from' => '22:00',
            'time_to' => '02:00',
        ]);
        $this->assertSame(2, $crossMidnightCreated['page']->total);
        $this->assertEqualsCanonicalizing(['零点创建', '晚间创建'], array_column($crossMidnightCreated['rows'], 'project'));

        $registration = $this->search(['date_field' => 'completed_at', 'date_from' => '2027-01-01', 'date_to' => '2027-01-01']);
        $this->assertSame(3, $registration['page']->total);
        $registrationRows = collect($registration['rows'])->keyBy('project');
        $this->assertSame('2027-01-01 01:00', $registrationRows['午夜前创建']['completed_at']);
        $this->assertSame('2027-01-01 12:00', $registrationRows['零点创建']['completed_at']);
        $this->assertSame('2027-01-01 22:00', $registrationRows['晚间创建']['completed_at']);

        $crossMidnightRegistration = $this->search([
            'date_field' => 'completed_at',
            'date_from' => '2027-01-01',
            'date_to' => '2027-01-01',
            'time_from' => '22:00',
            'time_to' => '02:00',
        ]);
        $this->assertSame(2, $crossMidnightRegistration['page']->total);
        $this->assertEqualsCanonicalizing(['午夜前创建', '晚间创建'], array_column($crossMidnightRegistration['rows'], 'project'));
        $this->assertSame(0, $this->search(['date_field' => 'completed_at', 'date_from' => '2026-12-31', 'date_to' => '2026-12-31'])['page']->total);

        $occurred = $this->search(['date_field' => 'occurred_on', 'date_from' => '2026-12-20', 'date_to' => '2026-12-20']);
        $this->assertSame(3, $occurred['page']->total);
        $this->assertSame($createdLate->id, (int) collect($occurred['rows'])->firstWhere('project', '午夜前创建')['id']);
    }

    public function test_d04_only_effective_completed_orders_enter_metrics_and_missing_dates_are_diagnosed(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-22 12:00:00', 'Asia/Shanghai'));
        $agent = $this->agent('RPT-D04', 'D04 代理商');
        $customerA = $this->agentCustomer('RPT-D04-A', $agent);
        $customerB = $this->agentCustomer('RPT-D04-B', $agent);
        $customerC = $this->agentCustomer('RPT-D04-C', $agent);

        $this->order($customerA, ['project_name' => 'A1', 'treatment_project_snapshot' => 'A1', 'occurred_on' => '2026-12-05', 'completed_on' => '2026-12-05', 'amount_krw' => 100000]);
        $this->order($customerA, ['project_name' => 'A2', 'treatment_project_snapshot' => 'A2', 'occurred_on' => '2026-12-06', 'completed_on' => '2026-12-06', 'amount_krw' => 200000]);
        $this->order($customerB, ['project_name' => 'B1', 'treatment_project_snapshot' => 'B1', 'occurred_on' => '2026-12-05', 'completed_on' => '2026-12-05', 'amount_krw' => 300000]);
        $this->order($customerB, ['project_name' => 'B2-voided', 'treatment_project_snapshot' => 'B2-voided', 'occurred_on' => '2026-12-05', 'completed_on' => '2026-12-05', 'amount_krw' => 400000, 'record_status' => 'voided']);
        $this->order($customerC, ['project_name' => 'C1', 'treatment_project_snapshot' => 'C1', 'occurred_on' => '2026-12-05', 'completed_on' => '2026-12-05', 'amount_krw' => 500000]);
        $deleted = $this->order($customerC, ['project_name' => 'C2-deleted', 'treatment_project_snapshot' => 'C2-deleted', 'occurred_on' => '2026-12-05', 'completed_on' => '2026-12-05', 'amount_krw' => 600000]);
        $deleted->delete();
        $this->order($customerA, ['project_name' => 'pending', 'treatment_project_snapshot' => 'pending', 'occurred_on' => '2026-12-05', 'completed_on' => '2026-12-05', 'amount_krw' => 700000, 'status' => 'pending']);
        $this->order($customerA, ['project_name' => 'cancelled', 'treatment_project_snapshot' => 'cancelled', 'occurred_on' => '2026-12-05', 'completed_on' => '2026-12-05', 'amount_krw' => 800000, 'status' => 'cancelled']);
        $missing = $this->order($customerB, [
            'project_name' => 'missing-occurred-on',
            'treatment_project_snapshot' => 'missing-occurred-on',
            'occurred_on' => null,
            'completed_on' => '2026-12-10',
            'completed_at' => CarbonImmutable::parse('2026-12-10 10:00:00', 'Asia/Shanghai'),
            'completion_precision' => 'datetime',
            'amount_krw' => 900000,
        ]);

        $reader = app(ReportOrderReader::class);
        $dashboard = $reader->dashboard(
            CarbonImmutable::parse('2026-12-01 00:00:00', 'Asia/Shanghai'),
            CarbonImmutable::parse('2026-12-31 23:59:59', 'Asia/Shanghai'),
        );
        $this->assertSame(1100000, $dashboard['completed_amount']);
        $this->assertSame(4, $dashboard['completed_orders']);
        $this->assertSame(3, $dashboard['completed_customers']);
        $this->assertSame(1, $dashboard['interval_repeat_customers']);
        $this->assertSame(1, $dashboard['lifecycle']['repeat_customers']);
        $this->assertSame(33.33, $dashboard['repurchase_rate']);
        $this->assertSame([['key' => '2026-12', 'value' => 1100000]], $dashboard['monthly_consumption']);
        $this->assertSame([['key' => '2026-12', 'value' => 4]], $dashboard['monthly_orders']);

        $missingSummary = $reader->missingOccurredOnSummary();
        $this->assertSame(1, $missingSummary['orders']);
        $this->assertSame(900000, $missingSummary['amount_krw']);
        $this->assertSame([$missing->id], $missingSummary['order_ids']);

        $defaultSearch = $this->search([]);
        $this->assertSame(4, $defaultSearch['page']->total);
        $this->assertEqualsCanonicalizing(['A1', 'A2', 'B1', 'C1'], array_column($defaultSearch['rows'], 'project'));

        $registrationSearch = $this->search(['date_field' => 'completed_at', 'date_from' => '2026-12-10', 'date_to' => '2026-12-10']);
        $this->assertSame(1, $registrationSearch['page']->total);
        $this->assertSame('missing-occurred-on', $registrationSearch['rows'][0]['project']);
        $this->assertSame('', $registrationSearch['rows'][0]['occurred_on']);
        $this->assertSame('2026-12-10 10:00', $registrationSearch['rows'][0]['completed_at']);

        $snapshot = app(DashboardService::class)
            ->snapshot(app(DashboardRangeFactory::class)->make('custom', '2026-12-01', '2026-12-31'), true)
            ->toArray();
        $this->assertSame(1100000, $snapshot['metrics']['revenue']['value']);
        $this->assertSame(4, $snapshot['metrics']['completed_orders']['value']);
        $this->assertSame(1, $snapshot['diagnostics']['missing_occurred_on']['orders']);
        $this->assertSame(900000, $snapshot['diagnostics']['missing_occurred_on']['amount_krw']);
        $this->assertSame([$missing->id], $snapshot['diagnostics']['missing_occurred_on']['order_ids']);
        $this->assertSame(1, $snapshot['diagnostics']['interval_repeat_customers']);
    }

    public function test_d05_stable_ordering_pagination_and_export_sets_match(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-22 12:00:00', 'Asia/Shanghai'));
        Storage::fake('local');
        $agent = $this->agent('RPT-D05', 'D05 代理商');
        $customer = $this->agentCustomer('RPT-D05-C', $agent);

        $first = $this->order($customer, [
            'project_name' => '排序项目', 'treatment_project_snapshot' => '排序项目', 'amount_krw' => 1000,
            'occurred_on' => '2026-12-05', 'completed_on' => '2026-12-05',
            'created_at' => CarbonImmutable::parse('2026-12-05 09:00:00', 'Asia/Shanghai'),
            'updated_at' => CarbonImmutable::parse('2026-12-05 09:00:00', 'Asia/Shanghai'),
            'completed_at' => CarbonImmutable::parse('2026-12-06 10:00:00', 'Asia/Shanghai'),
        ]);
        $second = $this->order($customer, [
            'project_name' => '排序项目', 'treatment_project_snapshot' => '排序项目', 'amount_krw' => 1000,
            'occurred_on' => '2026-12-05', 'completed_on' => '2026-12-05',
            'created_at' => CarbonImmutable::parse('2026-12-05 10:00:00', 'Asia/Shanghai'),
            'updated_at' => CarbonImmutable::parse('2026-12-05 10:00:00', 'Asia/Shanghai'),
            'completed_at' => CarbonImmutable::parse('2026-12-06 10:00:00', 'Asia/Shanghai'),
        ]);
        $third = $this->order($customer, [
            'project_name' => '排序项目', 'treatment_project_snapshot' => '排序项目', 'amount_krw' => 1000,
            'occurred_on' => '2026-12-05', 'completed_on' => '2026-12-05',
            'created_at' => CarbonImmutable::parse('2026-12-05 11:00:00', 'Asia/Shanghai'),
            'updated_at' => CarbonImmutable::parse('2026-12-05 11:00:00', 'Asia/Shanghai'),
            'completed_at' => CarbonImmutable::parse('2026-12-06 10:00:00', 'Asia/Shanghai'),
        ]);

        $search = app(ReportSearch::class);
        $pageOne = $search->paginate([], 2, 1);
        $pageTwo = $search->paginate([], 2, 2);
        $this->assertSame(3, $pageOne['page']->total);
        $this->assertSame([$third->id, $second->id], array_column($pageOne['rows'], 'id'));
        $this->assertSame([$first->id], array_column($pageTwo['rows'], 'id'));
        $this->assertSame([$third->id, $second->id, $first->id], array_column($search->rows([]), 'id'));
        $this->assertSame(3, $search->count([]));

        $amountAsc = $search->rows(['sort_field' => 'amount', 'sort_direction' => 'asc']);
        $this->assertSame([$third->id, $second->id, $first->id], array_column($amountAsc, 'id'));

        $export = app(ReportExportManager::class)->startSearch($this->admin, []);
        $this->assertSame('completed', $export->status);
        $this->assertSame([$third->id, $second->id, $first->id], $export->data_snapshot['_authorization_manifest']['orders']);
        $this->assertSame('occurred_on', $export->criteria_snapshot['date_field']);
        $this->assertSame(2, $export->criteria_snapshot['_date_contract_version']);
        $this->assertSame('Asia/Shanghai', $export->criteria_snapshot['_timezone']);
        $this->assertEquals([
            'date_field' => 'occurred_on',
            'date_contract_version' => 2,
            'timezone' => 'Asia/Shanghai',
            'locale' => 'zh_CN',
        ], $export->data_snapshot['_export_meta']);

        $sheet = IOFactory::load(Storage::disk('local')->path($export->path))->getActiveSheet();
        $this->assertSame(
            ['消费日期', '创建时间', '首次登记时间', '客户', '来源/代理商', '项目', '机构', '翻译', '金额 KRW'],
            $sheet->rangeToArray('A1:I1', null, true, true, false)[0],
        );
        $rows = $sheet->rangeToArray('A2:I4', null, true, true, false);
        $this->assertCount(3, $rows);
        $this->assertSame('2026-12-05', $rows[0][0]);
        $this->assertSame('2026-12-05 11:00', $rows[0][1]);
        $this->assertSame('2026-12-06 10:00', $rows[0][2]);
        $this->assertSame('2026-12-05 10:00', $rows[1][1]);
        $this->assertSame('2026-12-05 09:00', $rows[2][1]);
        $this->assertSame('D05 代理商', $rows[0][4]);
    }

    public function test_d05_legacy_saved_query_url_and_queued_export_keep_registration_mode(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-22 12:00:00', 'Asia/Shanghai'));
        Storage::fake('local');
        $agent = $this->agent('RPT-D05L', 'D05L 代理商');
        $customer = $this->agentCustomer('RPT-D05L-C', $agent);
        $order = $this->order($customer, [
            'project_name' => '旧口径项目',
            'treatment_project_snapshot' => '旧口径项目',
            'occurred_on' => '2026-06-20',
            'completed_on' => '2026-06-20',
            'completed_at' => CarbonImmutable::parse('2026-07-15 10:00:00', 'Asia/Shanghai'),
            'created_at' => CarbonImmutable::parse('2026-12-22 09:00:00', 'Asia/Shanghai'),
            'updated_at' => CarbonImmutable::parse('2026-12-22 09:00:00', 'Asia/Shanghai'),
            'completion_precision' => 'datetime',
            'amount_krw' => 500000,
        ]);

        $legacySaved = SavedQuery::query()->create([
            'created_by' => $this->admin->id,
            'name' => '旧保存查询',
            'scope' => 'personal',
            'criteria' => [
                'completed_from' => '2026-07-01',
                'completed_to' => '2026-07-31',
                'sort_field' => 'completed_at',
                'sort_direction' => 'desc',
            ],
            'sort_field' => 'completed_at',
            'sort_direction' => 'desc',
        ]);

        $search = app(ReportSearch::class);
        $legacyQuery = $search->queryData($legacySaved->criteria);
        $this->assertSame('completed_at', $legacyQuery->dateField);
        $this->assertTrue($legacyQuery->legacyDateMode);
        $this->assertSame('2026-07-01', $legacyQuery->dateFrom);
        $this->assertSame('2026-07-31', $legacyQuery->dateTo);
        $this->assertSame('completed_at', $legacyQuery->sortField);
        $this->assertSame(1, $search->contractFor($legacyQuery)['date_contract_version']);
        $legacyResult = $search->paginate($legacySaved->criteria, 50, 1);
        $this->assertSame(1, $legacyResult['page']->total);
        $this->assertSame($order->id, $legacyResult['rows'][0]['id']);

        $this->assertSame(0, $search->paginate(['date_field' => 'occurred_on', 'date_from' => '2026-07-01', 'date_to' => '2026-07-31'], 50, 1)['page']->total);
        $this->assertSame(1, $search->paginate(['date_field' => 'occurred_on', 'date_from' => '2026-06-01', 'date_to' => '2026-06-30'], 50, 1)['page']->total);

        $newSaved = app(SavedQueryManager::class)->save($this->admin, '消费查询', 'personal', [
            'date_from' => '2026-06-01',
            'date_to' => '2026-06-30',
        ]);
        $this->assertSame('occurred_on', $newSaved->criteria['date_field']);
        $this->assertSame('2026-06-01', $newSaved->criteria['date_from']);
        $this->assertSame('2026-06-30', $newSaved->criteria['date_to']);
        $this->assertSame(2, $newSaved->criteria['_date_contract_version']);
        $this->assertSame('Asia/Shanghai', $newSaved->criteria['_timezone']);
        $this->assertSame('occurred_on', $newSaved->sort_field);
        $this->assertSame($this->admin->id, $newSaved->created_by);
        $legacySavedAgain = app(SavedQueryManager::class)->save($this->admin, '旧式保存', 'personal', [
            'completed_from' => '2026-07-01',
            'completed_to' => '2026-07-31',
        ]);
        $this->assertSame('completed_at', $legacySavedAgain->criteria['date_field']);
        $this->assertSame('2026-07-01', $legacySavedAgain->criteria['date_from']);
        $this->assertSame('2026-07-31', $legacySavedAgain->criteria['date_to']);
        $this->assertSame('completed_at', $legacySavedAgain->sort_field);

        $this->get(route('reports.search', ['completedFrom' => '2026-07-01', 'completedTo' => '2026-07-31']))
            ->assertOk()
            ->assertSee('旧口径项目')
            ->assertSee('data-test="legacy-date-notice"', false)
            ->assertSee(__('search.page.legacy_notice'));
        $this->get(route('reports.search', ['dateField' => 'occurred_on', 'dateFrom' => '2026-06-01', 'dateTo' => '2026-06-30']))
            ->assertOk()
            ->assertSee('旧口径项目')
            ->assertDontSee('data-test="legacy-date-notice"', false);

        $context = app(AccessContextResolver::class)->forUser($this->admin);
        $oldExport = ReportExport::query()->create([
            'created_by' => $this->admin->id,
            'kind' => 'search',
            'format' => 'xlsx',
            'status' => 'queued',
            'criteria_snapshot' => [
                'completed_from' => '2026-07-01T00:00:00+08:00',
                'completed_to' => '2026-07-31T23:59:59+08:00',
                'time_from' => null,
                'time_to' => null,
                'customer_id' => null,
                'agent_id' => null,
                'institution_id' => null,
                'project_name' => null,
                'translator_name' => null,
                'amount_min' => null,
                'amount_max' => null,
                'sort_field' => 'completed_at',
                'sort_direction' => 'desc',
                '_locale' => 'zh_CN',
                '_access' => $context->toSnapshot(),
            ],
            'expires_at' => now()->addHour(),
        ]);
        (new GenerateReportExport($oldExport->id))->handle(app(ReportSearchExportGenerator::class));
        $oldExport->refresh();
        $this->assertSame('completed', $oldExport->status);
        $this->assertSame('completed_at', $oldExport->data_snapshot['_export_meta']['date_field']);
        $this->assertSame(1, $oldExport->data_snapshot['_export_meta']['date_contract_version']);
        $this->assertSame([$order->id], $oldExport->data_snapshot['_authorization_manifest']['orders']);
        $sheet = IOFactory::load(Storage::disk('local')->path($oldExport->path))->getActiveSheet();
        $rows = $sheet->rangeToArray('A2:I2', null, true, true, false);
        $this->assertSame('2026-06-20', $rows[0][0]);
        $this->assertSame('2026-07-15 10:00', $rows[0][2]);
        $this->assertSame('旧口径项目', $rows[0][5]);
    }

    public function test_invalid_date_field_dates_and_time_filters_are_rejected(): void
    {
        $search = app(ReportSearch::class);

        try {
            $search->queryData(['date_field' => 'created_at; drop table orders']);
            $this->fail('An invalid date_field must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('dateField', $exception->errors());
        }

        try {
            $search->queryData(['date_from' => 'not-a-date']);
            $this->fail('An unparsable date must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('dateFrom', $exception->errors());
        }

        try {
            $search->queryData(['date_field' => 'created_at', 'time_from' => '9am']);
            $this->fail('An invalid time format must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('timeFrom', $exception->errors());
        }

        try {
            $search->paginate(['date_field' => 'occurred_on', 'time_from' => '09:00'], 50, 1);
            $this->fail('Time filters must be rejected for the consumption date mode.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('timeFrom', $exception->errors());
            $this->assertSame(__('search.errors.time_not_supported'), $exception->errors()['timeFrom'][0]);
        }
    }

    public function test_d06_direct_source_and_restricted_agent_labels_do_not_leak_into_global_search_or_exports(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-22 12:00:00', 'Asia/Shanghai'));
        Storage::fake('local');
        $agent = $this->agent('RPT-D06', 'D06 代理商');
        $agentCustomer = $this->agentCustomer('RPT-D06-AC', $agent);
        $directCustomer = $this->directCustomer('RPT-D06-DC', $this->admin);
        $agentOrder = $this->order($agentCustomer, [
            'project_name' => '代理商项目',
            'treatment_project_snapshot' => '代理商项目',
            'occurred_on' => '2026-12-05',
            'completed_on' => '2026-12-05',
        ]);
        $directOrder = $this->order($directCustomer, [
            'project_name' => '直客项目',
            'treatment_project_snapshot' => '直客项目',
            'occurred_on' => '2026-12-05',
            'completed_on' => '2026-12-05',
        ]);

        $search = app(ReportSearch::class);
        $rows = collect($search->rows([]))->keyBy('project');
        $this->assertSame(__('search.page.sources.direct'), $rows['直客项目']['agent']);
        $this->assertSame('D06 代理商', $rows['代理商项目']['agent']);
        $this->assertSame('direct', $rows['直客项目']['source_type']);
        $this->assertSame('agent', $rows['代理商项目']['source_type']);

        $this->get(route('global-search', ['q' => '直客项目']))
            ->assertOk()
            ->assertSee('直客项目')
            ->assertSee(__('search.page.sources.direct'))
            ->assertSee(__('search.groups.orders.columns.occurred_on'))
            ->assertSee('2026-12-05');

        $service = User::factory()->create();
        $restrictedAgent = $this->agent('RPT-D06-RA', '受限范围代理商');
        $serviceCustomer = $this->agentCustomer('RPT-D06-SC', $restrictedAgent, $service);
        $serviceOrder = $this->order($serviceCustomer, [
            'project_name' => '客服范围订单',
            'treatment_project_snapshot' => '客服范围订单',
            'occurred_on' => '2026-12-05',
            'completed_on' => '2026-12-05',
        ]);

        $this->actingAs($service);
        $serviceRows = $search->rows([]);
        $this->assertCount(1, $serviceRows);
        $this->assertSame($serviceOrder->id, $serviceRows[0]['id']);
        $this->assertSame(__('search.page.fallbacks.restricted_agent'), $serviceRows[0]['agent']);
        $this->assertNotSame('受限范围代理商', $serviceRows[0]['agent']);
        $this->assertNotSame(__('search.page.fallbacks.missing_agent'), $serviceRows[0]['agent']);

        $serviceExport = app(ReportExportManager::class)->startSearch($service, []);
        $this->assertSame('completed', $serviceExport->status);
        $this->assertSame([$serviceOrder->id], $serviceExport->data_snapshot['_authorization_manifest']['orders']);
        $this->assertNotContains($agentOrder->id, $serviceExport->data_snapshot['_authorization_manifest']['orders']);
        $this->assertNotContains($directOrder->id, $serviceExport->data_snapshot['_authorization_manifest']['orders']);

        $this->actingAs($this->admin);
        $adminRows = collect($search->rows(['project_name' => '客服范围订单']))->keyBy('project');
        $this->assertSame('受限范围代理商', $adminRows['客服范围订单']['agent']);
    }

    /** @return array{page: ReportPageData, rows: array<int, array<string, int|string|null>>} */
    private function search(array $criteria): array
    {
        return app(ReportSearch::class)->paginate($criteria, 50, 1);
    }

    private function agent(string $code, string $name): Agent
    {
        return Agent::query()->create([
            'agent_type_code_id' => (int) AgentTypeCode::query()->value('id'),
            'code' => $code,
            'name' => $name,
            'cooperation_status' => 'active',
        ]);
    }

    private function agentCustomer(string $code, Agent $agent, ?User $owner = null): Customer
    {
        return Customer::query()->create([
            'code' => $code,
            'name' => '客户 '.$code,
            'source_type' => 'agent',
            'source_agent_id' => $agent->id,
            'direct_channel_id' => null,
            'owner_id' => $owner?->id ?? $this->admin->id,
        ]);
    }

    private function directCustomer(string $code, User $owner): Customer
    {
        return Customer::query()->create([
            'code' => $code,
            'name' => '直客 '.$code,
            'source_type' => 'direct',
            'source_agent_id' => null,
            'direct_channel_id' => (int) DB::table('direct_customer_channels')->value('id'),
            'owner_id' => $owner->id,
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function order(Customer $customer, array $overrides = []): Order
    {
        $isDirect = (string) $customer->source_type === 'direct';

        return Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institutionId,
            'source_type' => $isDirect ? 'direct' : 'agent',
            'agent_id' => $isDirect ? null : $customer->source_agent_id,
            'project_name' => '报表项目',
            'treatment_project_snapshot' => '报表项目',
            'amount_krw' => 1000000,
            'status' => 'completed',
            'record_status' => 'active',
            'occurred_on' => '2026-11-21',
            'completed_on' => '2026-11-21',
            'completed_at' => CarbonImmutable::parse('2026-12-03 10:00:00', 'Asia/Shanghai'),
            'completion_precision' => 'datetime',
            'owner_id' => $customer->owner_id,
            ...$overrides,
        ]);
    }
}
