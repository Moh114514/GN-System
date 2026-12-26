<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Config\Infrastructure\Models\Institution;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Report\Application\Services\ReportExportManager;
use App\Modules\Report\Application\Services\ReportSearch;
use App\Modules\Report\Application\Services\ReportSearchExportGenerator;
use App\Modules\Report\Infrastructure\Models\ReportExport;
use App\Modules\Report\Jobs\GenerateReportExport;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * FIX-04: registration-time (completed_at) display, filtering, sorting and export
 * must not depend on the PostgreSQL session TimeZone. Stored historical values
 * keep their mixed "Shanghai midnight instant" and "Shanghai wall clock" shapes;
 * the reader interprets completed_at as the stored wall clock via
 * `AT TIME ZONE 'UTC'` instead of session-bound `::time` / naive timestamptz
 * comparisons.
 */
class ReportRegistrationTimezoneTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private int $institutionId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-22 12:00:00', 'Asia/Shanghai'));
        $this->admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->institutionId = (int) Institution::query()->value('id');
        Storage::fake('local');
        $this->actingAs($this->admin);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_completed_at_display_filters_sort_time_and_export_are_identical_under_utc_and_shanghai_sessions(): void
    {
        $this->withSessionTimezone('UTC', fn (): array => $this->createFixtures());
        $projects = [
            'lateDec' => 'A-除夕深夜',
            'earlyJan' => 'B-元旦凌晨',
            'morningDec' => 'C-十二月上午',
            'dateDec' => 'D-日期精度零点',
            'dateNull' => 'E-日期精度缺时刻',
            'exactJan' => 'F-元旦零点',
        ];

        $results = [];
        foreach (['Asia/Shanghai', 'UTC'] as $timezone) {
            $results[$timezone] = $this->withSessionTimezone($timezone, function () use ($projects, $timezone): array {
                $search = app(ReportSearch::class);

                $all = $search->paginate(['date_field' => 'completed_at', 'sort_field' => 'completed_at'], 50, 1);
                $this->assertSame(6, $all['page']->total, $timezone);
                $this->assertSame(
                    [$projects['earlyJan'], $projects['exactJan'], $projects['lateDec'], $projects['morningDec'], $projects['dateNull'], $projects['dateDec']],
                    array_column($all['rows'], 'project'),
                    $timezone,
                );
                $display = collect($all['rows'])->keyBy('project');
                $this->assertSame('2026-12-31 23:30', $display[$projects['lateDec']]['completed_at'], $timezone);
                $this->assertSame('2027-01-01 00:30', $display[$projects['earlyJan']]['completed_at'], $timezone);
                $this->assertSame('2026-12-31 08:30', $display[$projects['morningDec']]['completed_at'], $timezone);
                $this->assertSame('2026-12-31', $display[$projects['dateDec']]['completed_at'], $timezone);
                $this->assertSame('2026-12-31', $display[$projects['dateNull']]['completed_at'], $timezone);
                $this->assertSame('2027-01-01 00:00', $display[$projects['exactJan']]['completed_at'], $timezone);

                $decDay = $search->paginate([
                    'date_field' => 'completed_at',
                    'date_from' => '2026-12-31',
                    'date_to' => '2026-12-31',
                    'sort_field' => 'completed_at',
                ], 50, 1);
                $decDayProjects = array_column($decDay['rows'], 'project');
                $this->assertSame(
                    [$projects['lateDec'], $projects['morningDec'], $projects['dateNull'], $projects['dateDec']],
                    $decDayProjects,
                    $timezone,
                );
                $this->assertSame(4, $decDay['page']->total, $timezone);
                $this->assertSame(4, $search->count([
                    'date_field' => 'completed_at',
                    'date_from' => '2026-12-31',
                    'date_to' => '2026-12-31',
                ]), $timezone);

                $janDay = $search->paginate([
                    'date_field' => 'completed_at',
                    'date_from' => '2027-01-01',
                    'date_to' => '2027-01-01',
                    'sort_field' => 'completed_at',
                ], 50, 1);
                $this->assertSame([$projects['earlyJan'], $projects['exactJan']], array_column($janDay['rows'], 'project'), $timezone);
                $this->assertSame(2, $janDay['page']->total, $timezone);

                $decMonth = $search->paginate([
                    'date_field' => 'completed_at',
                    'date_from' => '2026-12-01',
                    'date_to' => '2026-12-31',
                    'sort_field' => 'completed_at',
                ], 50, 1);
                $this->assertSame($decDayProjects, array_column($decMonth['rows'], 'project'), $timezone);
                $this->assertSame(4, $decMonth['page']->total, $timezone);

                $janMonth = $search->paginate([
                    'date_field' => 'completed_at',
                    'date_from' => '2027-01-01',
                    'date_to' => '2027-01-31',
                    'sort_field' => 'completed_at',
                ], 50, 1);
                $this->assertSame([$projects['earlyJan'], $projects['exactJan']], array_column($janMonth['rows'], 'project'), $timezone);
                $this->assertSame(2, $janMonth['page']->total, $timezone);

                $lateNight = $search->paginate([
                    'date_field' => 'completed_at',
                    'time_from' => '23:00',
                    'time_to' => '23:59',
                    'sort_field' => 'completed_at',
                ], 50, 1);
                $this->assertSame([$projects['lateDec']], array_column($lateNight['rows'], 'project'), $timezone);
                $this->assertSame(1, $lateNight['page']->total, $timezone);

                $lateNightDay = $search->paginate([
                    'date_field' => 'completed_at',
                    'date_from' => '2026-12-31',
                    'date_to' => '2026-12-31',
                    'time_from' => '23:00',
                    'time_to' => '23:59',
                    'sort_field' => 'completed_at',
                ], 50, 1);
                $this->assertSame([$projects['lateDec']], array_column($lateNightDay['rows'], 'project'), $timezone);

                $createdDay = $search->paginate([
                    'date_field' => 'created_at',
                    'date_from' => '2026-12-31',
                    'date_to' => '2026-12-31',
                    'sort_field' => 'created_at',
                ], 50, 1);
                $this->assertSame(
                    [$projects['lateDec'], $projects['morningDec'], $projects['dateNull'], $projects['dateDec']],
                    array_column($createdDay['rows'], 'project'),
                    $timezone,
                );
                $createdLateNight = $search->paginate([
                    'date_field' => 'created_at',
                    'date_from' => '2026-12-31',
                    'date_to' => '2026-12-31',
                    'time_from' => '23:00',
                    'time_to' => '23:59',
                ], 50, 1);
                $this->assertSame([$projects['lateDec']], array_column($createdLateNight['rows'], 'project'), $timezone);

                $occurredNov = $search->paginate(['date_field' => 'occurred_on', 'date_from' => '2026-11-21', 'date_to' => '2026-11-21'], 50, 1);
                $this->assertSame([$projects['lateDec']], array_column($occurredNov['rows'], 'project'), $timezone);
                $occurredDec = $search->paginate(['date_field' => 'occurred_on', 'date_from' => '2026-12-31', 'date_to' => '2026-12-31'], 50, 1);
                $this->assertSame([$projects['morningDec'], $projects['dateNull'], $projects['dateDec']], array_column($occurredDec['rows'], 'project'), $timezone);
                $occurredJan = $search->paginate(['date_field' => 'occurred_on', 'date_from' => '2027-01-01', 'date_to' => '2027-01-01'], 50, 1);
                $this->assertSame([$projects['earlyJan'], $projects['exactJan']], array_column($occurredJan['rows'], 'project'), $timezone);

                $decExport = $this->exportRegistration('2026-12-31', '2026-12-31');
                $this->assertSame($decDayProjects, array_column($decExport['rows'], 5), $timezone);
                $this->assertSame('2026-12-31 23:30', $decExport['rows'][0][2], $timezone);
                $this->assertSame('2026-12-31 08:30', $decExport['rows'][1][2], $timezone);
                $this->assertSame('2026-12-31', $decExport['rows'][2][2], $timezone);
                $this->assertSame('2026-12-31', $decExport['rows'][3][2], $timezone);
                $this->assertSame(['2026-11-21', '2026-12-31', '2026-12-31', '2026-12-31'], array_column($decExport['rows'], 0), $timezone);

                $janExport = $this->exportRegistration('2027-01-01', '2027-01-01');
                $this->assertSame([$projects['earlyJan'], $projects['exactJan']], array_column($janExport['rows'], 5), $timezone);
                $this->assertSame('2027-01-01 00:30', $janExport['rows'][0][2], $timezone);
                $this->assertSame('2027-01-01 00:00', $janExport['rows'][1][2], $timezone);

                $this->assertEquals([
                    'date_field' => 'completed_at',
                    'date_contract_version' => 2,
                    'timezone' => 'Asia/Shanghai',
                    'locale' => 'zh_CN',
                ], $decExport['meta'], $timezone);
                $this->assertEqualsCanonicalizing(array_column($decDay['rows'], 'id'), $decExport['ids'], $timezone);

                return [
                    'all' => array_column($all['rows'], 'project'),
                    'dec' => $decDayProjects,
                    'jan' => array_column($janDay['rows'], 'project'),
                    'lateNight' => array_column($lateNight['rows'], 'project'),
                    'decExport' => $decExport['rows'],
                    'janExport' => $janExport['rows'],
                    'decMeta' => $decExport['meta'],
                    'janMeta' => $janExport['meta'],
                    'decIds' => $decExport['ids'],
                    'janIds' => $janExport['ids'],
                ];
            });
        }

        $this->assertSame($results['UTC'], $results['Asia/Shanghai'], 'UTC and Asia/Shanghai sessions must return identical registration-mode results.');
    }

    public function test_legacy_registration_snapshot_export_is_identical_under_utc_and_shanghai_sessions(): void
    {
        $this->withSessionTimezone('UTC', fn (): array => $this->createFixtures());

        $exports = [];
        foreach (['Asia/Shanghai', 'UTC'] as $timezone) {
            $exports[$timezone] = $this->withSessionTimezone($timezone, function (): array {
                $export = $this->legacyExport('2026-12-01', '2026-12-31');
                $sheet = IOFactory::load(Storage::disk('local')->path($export->path))->getActiveSheet();
                $rows = $sheet->rangeToArray('A2:I'.$sheet->getHighestRow(), null, true, true, false);

                $this->assertSame(['A-除夕深夜', 'C-十二月上午', 'E-日期精度缺时刻', 'D-日期精度零点'], array_column($rows, 5));
                $this->assertSame('2026-12-31 23:30', $rows[0][2]);
                $this->assertSame('2026-12-31 08:30', $rows[1][2]);
                $this->assertSame('2026-12-31', $rows[2][2]);
                $this->assertSame('2026-12-31', $rows[3][2]);
                $this->assertEquals([
                    'date_field' => 'completed_at',
                    'date_contract_version' => 1,
                    'timezone' => 'Asia/Shanghai',
                    'locale' => 'zh_CN',
                ], $export->data_snapshot['_export_meta']);
                $this->assertSame('completed_at', $export->criteria_snapshot['sort_field']);

                return [
                    'rows' => $rows,
                    'meta' => $export->data_snapshot['_export_meta'] ?? [],
                    'ids' => $export->data_snapshot['_authorization_manifest']['orders'] ?? [],
                ];
            });
        }

        $this->assertSame($exports['UTC'], $exports['Asia/Shanghai']);
    }

    /**
     * @return array<string, Order>
     */
    private function createFixtures(): array
    {
        $agent = Agent::query()->create([
            'agent_type_code_id' => (int) AgentTypeCode::query()->value('id'),
            'code' => 'FIX04-AGENT',
            'name' => 'FIX04 代理商',
            'cooperation_status' => 'active',
        ]);
        $customer = Customer::query()->create([
            'code' => 'FIX04-C',
            'name' => 'FIX04 客户',
            'source_type' => 'agent',
            'source_agent_id' => $agent->id,
            'direct_channel_id' => null,
            'owner_id' => $this->admin->id,
        ]);

        return [
            'lateDec' => $this->order($customer, 'A-除夕深夜', '2026-11-21', '2026-12-31 23:30:00', '2026-12-31 23:10:00'),
            'earlyJan' => $this->order($customer, 'B-元旦凌晨', '2027-01-01', '2027-01-01 00:30:00', '2027-01-01 00:10:00'),
            'morningDec' => $this->order($customer, 'C-十二月上午', '2026-12-31', '2026-12-31 08:30:00', '2026-12-31 08:40:00'),
            'dateDec' => $this->order($customer, 'D-日期精度零点', '2026-12-31', '2026-12-31 00:00:00', '2026-12-31 01:00:00', 'date'),
            'dateNull' => $this->order($customer, 'E-日期精度缺时刻', '2026-12-31', null, '2026-12-31 02:00:00', 'date'),
            'exactJan' => $this->order($customer, 'F-元旦零点', '2027-01-01', '2027-01-01 00:00:00', '2027-01-01 00:00:00'),
        ];
    }

    private function order(Customer $customer, string $project, string $occurredOn, ?string $completedAt, string $createdAt, string $precision = 'datetime'): Order
    {
        return Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institutionId,
            'source_type' => 'agent',
            'agent_id' => $customer->source_agent_id,
            'project_name' => $project,
            'treatment_project_snapshot' => $project,
            'amount_krw' => 1000000,
            'status' => 'completed',
            'record_status' => 'active',
            'occurred_on' => $occurredOn,
            'completed_on' => $occurredOn,
            'completed_at' => $completedAt === null ? null : CarbonImmutable::parse($completedAt, 'Asia/Shanghai'),
            'created_at' => CarbonImmutable::parse($createdAt, 'Asia/Shanghai'),
            'updated_at' => CarbonImmutable::parse($createdAt, 'Asia/Shanghai'),
            'completion_precision' => $precision,
            'owner_id' => $this->admin->id,
        ]);
    }

    /**
     * @return array{rows: array<int, array<int, mixed>>, meta: array<string, mixed>, ids: list<int>}
     */
    private function exportRegistration(string $from, string $to): array
    {
        $export = app(ReportExportManager::class)->startSearch($this->admin, [
            'date_field' => 'completed_at',
            'date_from' => $from,
            'date_to' => $to,
            'sort_field' => 'completed_at',
            'sort_direction' => 'desc',
        ]);
        $this->assertSame('completed', $export->status);
        $sheet = IOFactory::load(Storage::disk('local')->path($export->path))->getActiveSheet();
        $rows = $sheet->getHighestRow() >= 2
            ? $sheet->rangeToArray('A2:I'.$sheet->getHighestRow(), null, true, true, false)
            : [];

        return [
            'rows' => $rows,
            'meta' => $export->data_snapshot['_export_meta'] ?? [],
            'ids' => $export->data_snapshot['_authorization_manifest']['orders'] ?? [],
        ];
    }

    private function legacyExport(string $from, string $to): ReportExport
    {
        $context = app(AccessContextResolver::class)->forUser($this->admin);
        $export = ReportExport::query()->create([
            'created_by' => $this->admin->id,
            'kind' => 'search',
            'format' => 'xlsx',
            'status' => 'queued',
            'criteria_snapshot' => [
                'completed_from' => $from,
                'completed_to' => $to,
                'sort_field' => 'completed_at',
                'sort_direction' => 'desc',
                '_locale' => 'zh_CN',
                '_access' => $context->toSnapshot(),
            ],
            'expires_at' => now()->addHour(),
        ]);
        (new GenerateReportExport($export->id))->handle(app(ReportSearchExportGenerator::class));
        $export->refresh();
        $this->assertSame('completed', $export->status);

        return $export;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withSessionTimezone(string $timezone, callable $callback): mixed
    {
        $previous = (string) (DB::selectOne("SELECT current_setting('TimeZone') AS tz")->tz ?? 'UTC');
        $quote = fn (string $zone): string => (string) DB::connection()->getPdo()->quote($zone);
        DB::statement('SET TIME ZONE '.$quote($timezone));
        try {
            return $callback();
        } finally {
            DB::statement('SET TIME ZONE '.$quote($previous));
        }
    }
}
