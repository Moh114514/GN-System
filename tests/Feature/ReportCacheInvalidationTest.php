<?php

namespace Tests\Feature;

use App\Infrastructure\Reporting\ReportDataVersion;
use App\Models\User;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\Config\Infrastructure\Models\Institution;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Order\Application\Contracts\ReportOrderReader;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Report\Application\Services\DashboardExportGenerator;
use App\Modules\Report\Application\Services\DashboardRangeFactory;
use App\Modules\Report\Application\Services\DashboardService;
use App\Modules\Report\Application\Services\ReportExportManager;
use App\Modules\Settlement\Infrastructure\Models\OrderCommission;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class ReportCacheInvalidationTest extends TestCase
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

    public function test_dashboard_cache_uses_data_version_and_refreshes_only_after_bump(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 12:00:00', 'Asia/Shanghai'));
        $agent = $this->agent('CACHE-AGENT', '缓存测试代理商');
        $customer = $this->agentCustomer('CACHE-C', $agent);
        $order = $this->order($customer, [
            'project_name' => '缓存项目',
            'treatment_project_snapshot' => '缓存项目',
            'amount_krw' => 1000000,
            'occurred_on' => '2026-11-20',
            'completed_on' => '2026-11-20',
            'completed_at' => CarbonImmutable::parse('2026-12-03 10:00:00', 'Asia/Shanghai'),
        ]);

        $service = app(DashboardService::class);
        $ranges = app(DashboardRangeFactory::class);
        $november = $ranges->make('custom', '2026-11-01', '2026-11-30');
        $december = $ranges->make('custom', '2026-12-01', '2026-12-31');
        $baseVersion = app(ReportDataVersion::class)->current();

        $first = $service->snapshot($november, true)->toArray();
        $this->assertSame($baseVersion, $first['data_version']);
        $this->assertSame(1000000, $first['metrics']['revenue']['value']);

        // A direct write without bumping the shared version keeps serving the cached snapshot.
        $order->update(['occurred_on' => '2026-12-05', 'completed_on' => '2026-12-05']);
        $stale = $service->snapshot($november)->toArray();
        $this->assertSame($baseVersion, $stale['data_version']);
        $this->assertSame(1000000, $stale['metrics']['revenue']['value']);

        app(ReportDataVersion::class)->bump();

        $freshNovember = $service->snapshot($november)->toArray();
        $freshDecember = $service->snapshot($december)->toArray();
        $this->assertSame($baseVersion + 1, $freshNovember['data_version']);
        $this->assertSame(0, $freshNovember['metrics']['revenue']['value']);
        $this->assertSame($baseVersion + 1, $freshDecember['data_version']);
        $this->assertSame(1000000, $freshDecember['metrics']['revenue']['value']);

        app(ReportDataVersion::class)->bump();
        $this->assertSame($baseVersion + 2, $service->snapshot($december)->toArray()['data_version']);
    }

    public function test_d07_cross_month_correction_refreshes_periods_repeat_metrics_and_export(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 12:00:00', 'Asia/Shanghai'));
        Storage::fake('local');
        $agent = $this->agent('D07-AGENT', 'D07 代理商');
        $customer = $this->agentCustomer('D07-C', $agent);
        $moved = $this->order($customer, [
            'project_name' => '跨月项目',
            'treatment_project_snapshot' => '跨月项目',
            'amount_krw' => 1000000,
            'occurred_on' => '2026-11-20',
            'completed_on' => '2026-11-20',
            'completed_at' => CarbonImmutable::parse('2026-12-03 10:00:00', 'Asia/Shanghai'),
        ]);
        $stayed = $this->order($customer, [
            'project_name' => '留存项目',
            'treatment_project_snapshot' => '留存项目',
            'amount_krw' => 500000,
            'occurred_on' => '2026-11-25',
            'completed_on' => '2026-11-25',
            'completed_at' => CarbonImmutable::parse('2026-12-03 10:00:00', 'Asia/Shanghai'),
        ]);
        OrderCommission::query()->create([
            'order_id' => $moved->id,
            'agent_id' => $agent->id,
            'rate_bps' => 1500,
            'amount_krw' => 150000,
            'rule_snapshot' => ['test' => true],
        ]);

        $service = app(DashboardService::class);
        $reader = app(ReportOrderReader::class);
        $ranges = app(DashboardRangeFactory::class);
        $november = $ranges->make('custom', '2026-11-01', '2026-11-30');
        $december = $ranges->make('custom', '2026-12-01', '2026-12-31');
        $baseVersion = app(ReportDataVersion::class)->current();

        $novemberBefore = $service->snapshot($november, true)->toArray();
        $decemberBefore = $service->snapshot($december, true)->toArray();

        $this->assertSame(1500000, $novemberBefore['metrics']['revenue']['value']);
        $this->assertSame(2, $novemberBefore['metrics']['completed_orders']['value']);
        $this->assertSame(1500000, $novemberBefore['metrics']['offline_revenue']['value']);
        $this->assertSame([['id' => $agent->id, 'key' => 'D07 代理商', 'value' => 1500000]], $novemberBefore['charts']['agent_sales_ranking']);
        $this->assertSame([['key' => '2026-11', 'value' => 1500000]], $novemberBefore['charts']['monthly_consumption']);
        $this->assertSame(150000, $novemberBefore['panels']['promotion_fee']);
        $this->assertSame([['key' => '2026-11', 'value' => 150000]], $novemberBefore['charts']['monthly_promotion']);
        $this->assertSame(100.0, $novemberBefore['charts']['repurchase_rate'][0]['value']);
        $this->assertSame(1, $novemberBefore['diagnostics']['interval_repeat_customers']);
        $this->assertSame(0, $novemberBefore['metrics']['pending_settlement']['value']);

        $this->assertSame(0, $decemberBefore['metrics']['revenue']['value']);
        $this->assertSame(0, $decemberBefore['metrics']['completed_orders']['value']);
        $this->assertSame(0, $decemberBefore['panels']['promotion_fee']);
        $this->assertSame([], $decemberBefore['charts']['monthly_promotion']);
        $this->assertSame([], $decemberBefore['charts']['agent_sales_ranking']);
        $this->assertSame(0, $decemberBefore['diagnostics']['interval_repeat_customers']);
        $this->assertSame(150000, $decemberBefore['metrics']['pending_settlement']['value']);

        $novemberReaderBefore = $reader->dashboard(
            CarbonImmutable::parse('2026-11-01 00:00:00', 'Asia/Shanghai'),
            CarbonImmutable::parse('2026-11-30 23:59:59', 'Asia/Shanghai'),
        );
        $decemberReaderBefore = $reader->dashboard(
            CarbonImmutable::parse('2026-12-01 00:00:00', 'Asia/Shanghai'),
            CarbonImmutable::parse('2026-12-31 23:59:59', 'Asia/Shanghai'),
        );
        $this->assertSame(1, $novemberReaderBefore['interval_repeat_customers']);
        $this->assertSame(1, $novemberReaderBefore['lifecycle']['repeat_customers']);
        $this->assertSame(0, $decemberReaderBefore['interval_repeat_customers']);
        $this->assertSame(1, $decemberReaderBefore['lifecycle']['repeat_customers']);

        $oldExport = app(ReportExportManager::class)->startSearch($this->admin, [
            'date_field' => 'occurred_on',
            'date_from' => '2026-11-01',
            'date_to' => '2026-11-30',
        ]);
        $this->assertSame('completed', $oldExport->status);
        $this->assertEqualsCanonicalizing([$moved->id, $stayed->id], $oldExport->data_snapshot['_authorization_manifest']['orders']);
        $oldPath = (string) $oldExport->path;
        $this->assertTrue(Storage::disk('local')->exists($oldPath));
        $oldRows = IOFactory::load(Storage::disk('local')->path($oldPath))->getActiveSheet()->rangeToArray('A2:I3', null, true, true, false);
        $this->assertCount(2, $oldRows);
        $this->assertEqualsCanonicalizing(['跨月项目', '留存项目'], array_column($oldRows, 5));

        // Move the sale from November consumption to December consumption without touching completed_at.
        $moved->update(['occurred_on' => '2026-12-05', 'completed_on' => '2026-12-05']);
        app(ReportDataVersion::class)->bump();

        $novemberAfter = $service->snapshot($november)->toArray();
        $decemberAfter = $service->snapshot($december)->toArray();

        $this->assertSame($baseVersion + 1, $novemberAfter['data_version']);
        $this->assertSame(500000, $novemberAfter['metrics']['revenue']['value']);
        $this->assertSame(1, $novemberAfter['metrics']['completed_orders']['value']);
        $this->assertSame([['id' => $agent->id, 'key' => 'D07 代理商', 'value' => 500000]], $novemberAfter['charts']['agent_sales_ranking']);
        $this->assertSame([['key' => '2026-11', 'value' => 500000]], $novemberAfter['charts']['monthly_consumption']);
        $this->assertSame(0, $novemberAfter['panels']['promotion_fee']);
        $this->assertSame([], $novemberAfter['charts']['monthly_promotion']);
        $this->assertSame(0.0, $novemberAfter['charts']['repurchase_rate'][0]['value']);
        $this->assertSame(0, $novemberAfter['diagnostics']['interval_repeat_customers']);
        $this->assertSame(0, $novemberAfter['metrics']['pending_settlement']['value']);

        $this->assertSame($baseVersion + 1, $decemberAfter['data_version']);
        $this->assertSame(1000000, $decemberAfter['metrics']['revenue']['value']);
        $this->assertSame(1, $decemberAfter['metrics']['completed_orders']['value']);
        $this->assertSame([['id' => $agent->id, 'key' => 'D07 代理商', 'value' => 1000000]], $decemberAfter['charts']['agent_sales_ranking']);
        $this->assertSame([['key' => '2026-12', 'value' => 1000000]], $decemberAfter['charts']['monthly_consumption']);
        $this->assertSame(150000, $decemberAfter['panels']['promotion_fee']);
        $this->assertSame([['key' => '2026-12', 'value' => 150000]], $decemberAfter['charts']['monthly_promotion']);
        $this->assertSame(0.0, $decemberAfter['charts']['repurchase_rate'][0]['value']);
        $this->assertSame(0, $decemberAfter['diagnostics']['interval_repeat_customers']);
        $this->assertSame(150000, $decemberAfter['metrics']['pending_settlement']['value']);

        $novemberReaderAfter = $reader->dashboard(
            CarbonImmutable::parse('2026-11-01 00:00:00', 'Asia/Shanghai'),
            CarbonImmutable::parse('2026-11-30 23:59:59', 'Asia/Shanghai'),
        );
        $decemberReaderAfter = $reader->dashboard(
            CarbonImmutable::parse('2026-12-01 00:00:00', 'Asia/Shanghai'),
            CarbonImmutable::parse('2026-12-31 23:59:59', 'Asia/Shanghai'),
        );
        $this->assertSame(0, $novemberReaderAfter['interval_repeat_customers']);
        $this->assertSame(0, $novemberReaderAfter['lifecycle']['repeat_customers']);
        $this->assertSame(0, $decemberReaderAfter['interval_repeat_customers']);
        $this->assertSame(1, $decemberReaderAfter['lifecycle']['repeat_customers']);
        $this->assertSame([$stayed->id => '2026-11'], $reader->completedOrderMonths(
            CarbonImmutable::parse('2026-11-01 00:00:00', 'Asia/Shanghai'),
            CarbonImmutable::parse('2026-11-30 23:59:59', 'Asia/Shanghai'),
        ));
        $this->assertSame([$moved->id => '2026-12'], $reader->completedOrderMonths(
            CarbonImmutable::parse('2026-12-01 00:00:00', 'Asia/Shanghai'),
            CarbonImmutable::parse('2026-12-31 23:59:59', 'Asia/Shanghai'),
        ));

        $newExport = app(ReportExportManager::class)->startSearch($this->admin, [
            'date_field' => 'occurred_on',
            'date_from' => '2026-11-01',
            'date_to' => '2026-11-30',
        ]);
        $this->assertSame('completed', $newExport->status);
        $this->assertNotSame($oldExport->id, $newExport->id);
        $this->assertSame([$stayed->id], $newExport->data_snapshot['_authorization_manifest']['orders']);
        $this->assertTrue(Storage::disk('local')->exists($oldPath));
        // The old export keeps its original consumption-date ordering: stayed
        // (11-25) precedes moved (11-20) under occurred_on descending.
        $this->assertSame([$stayed->id, $moved->id], $oldExport->fresh()->data_snapshot['_authorization_manifest']['orders']);
        $newRows = IOFactory::load(Storage::disk('local')->path($newExport->path))->getActiveSheet()->rangeToArray('A2:I2', null, true, true, false);
        $this->assertSame('留存项目', $newRows[0][5]);
        $this->assertSame('2026-11-25', $newRows[0][0]);
    }

    public function test_dashboard_export_reuses_files_only_for_the_same_data_version(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 12:00:00', 'Asia/Shanghai'));
        Storage::fake('local');
        $agent = $this->agent('EXPORT-AGENT', '导出口径代理商');
        $customer = $this->agentCustomer('EXPORT-C', $agent);
        $order = $this->order($customer, [
            'project_name' => '导出口径项目',
            'treatment_project_snapshot' => '导出口径项目',
            'amount_krw' => 2000000,
            'occurred_on' => '2026-12-05',
            'completed_on' => '2026-12-05',
        ]);

        $service = app(DashboardService::class);
        $range = app(DashboardRangeFactory::class)->make('custom', '2026-12-01', '2026-12-31');
        $baseVersion = app(ReportDataVersion::class)->current();
        $snapshotV1 = $service->snapshot($range, true)->toArray();
        $generator = app(DashboardExportGenerator::class);
        $first = $generator->generate($this->admin, 'html', $snapshotV1);
        $reused = $generator->generate($this->admin, 'html', $snapshotV1);
        $this->assertSame($first->id, $reused->id);
        $this->assertSame($baseVersion, $first->criteria_snapshot['_data_version']);
        $this->assertSame($baseVersion, $first->data_snapshot['data_version']);
        $this->assertTrue(Storage::disk('local')->exists((string) $first->path));

        $order->update(['occurred_on' => '2026-12-06', 'completed_on' => '2026-12-06']);
        app(ReportDataVersion::class)->bump();
        $snapshotV2 = $service->snapshot($range)->toArray();
        $this->assertSame($baseVersion + 1, $snapshotV2['data_version']);
        $second = $generator->generate($this->admin, 'html', $snapshotV2);
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame($baseVersion + 1, $second->criteria_snapshot['_data_version']);
        $this->assertSame($baseVersion + 1, $second->data_snapshot['data_version']);
        $this->assertTrue(Storage::disk('local')->exists((string) $first->path));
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

    private function agentCustomer(string $code, Agent $agent): Customer
    {
        return Customer::query()->create([
            'code' => $code,
            'name' => '客户 '.$code,
            'source_type' => 'agent',
            'source_agent_id' => $agent->id,
            'direct_channel_id' => null,
            'owner_id' => $this->admin->id,
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function order(Customer $customer, array $overrides = []): Order
    {
        return Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institutionId,
            'source_type' => 'agent',
            'agent_id' => $customer->source_agent_id,
            'project_name' => '报表项目',
            'treatment_project_snapshot' => '报表项目',
            'amount_krw' => 1000000,
            'status' => 'completed',
            'record_status' => 'active',
            'occurred_on' => '2026-12-05',
            'completed_on' => '2026-12-05',
            'completed_at' => CarbonImmutable::parse('2026-12-10 10:00:00', 'Asia/Shanghai'),
            'completion_precision' => 'datetime',
            'owner_id' => $customer->owner_id,
            ...$overrides,
        ]);
    }
}
