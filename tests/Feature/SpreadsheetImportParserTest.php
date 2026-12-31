<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Agent\Application\Contracts\AgentImportGateway;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\DataImport\Application\Services\ImportTemplateGenerator;
use App\Modules\DataImport\Application\Services\SpreadsheetImportParser;
use App\Modules\DataImport\Domain\ImportBatchStatus;
use App\Modules\DataImport\Domain\ImportProfile;
use App\Modules\DataImport\Domain\ImportRowStatus;
use App\Modules\DataImport\Infrastructure\EncryptedImportStorage;
use App\Modules\DataImport\Infrastructure\Models\ImportBatch;
use App\Modules\DataImport\Infrastructure\Models\ImportFile;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;
use Throwable;

class SpreadsheetImportParserTest extends TestCase
{
    use RefreshDatabase;

    public function test_xlsx_date_cells_are_read_from_the_cell_value_and_format(): void
    {
        Storage::fake('local');
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $user = User::factory()->superAdmin()->withTwoFactor()->create();
        $batch = ImportBatch::query()->create([
            'created_by' => $user->id,
            'status' => ImportBatchStatus::Uploaded,
        ]);

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray([[
            '代理商编号', '代理商名称', '代理类型', '联系人', '联系方式', '代理等级', '等级体系', '等级起始月',
            '合作开始月份', '合作状态', '备注', '合同编号', '合同有效期',
        ]]);
        $sheet->fromArray([['SZ-JG', '测试机构代理商', '旅行社', '测试联系人', '13800000000', '', '', null, null, '合作中', '', '', '']], null, 'A2');
        $sheet->setCellValue('H2', ExcelDate::PHPToExcel(new DateTimeImmutable('2026-06-10')));
        $sheet->setCellValue('I2', ExcelDate::PHPToExcel(new DateTimeImmutable('2026-06-11')));
        $sheet->getStyle('H2:I2')->getNumberFormat()->setFormatCode('yyyy/m/d');

        $path = storage_path('app/private/import-date-test.xlsx');
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        try {
            $this->attach($batch, '日期单元格.xlsx', (string) file_get_contents($path));
        } finally {
            @unlink($path);
        }

        app(SpreadsheetImportParser::class)->parse($batch->fresh('files'));

        $row = $batch->rows()->firstOrFail();
        $this->assertSame(ImportRowStatus::Valid, $row->status);
        $this->assertSame('2026-06-10', $row->normalized_data['grade_effective_month']);
        $this->assertSame('2026-06-11', $row->normalized_data['cooperation_started_on']);
        $this->assertEquals(ExcelDate::PHPToExcel(new DateTimeImmutable('2026-06-10')), $row->raw_payload_encrypted['cells']['等级起始月']['raw_value']);
        $this->assertSame('yyyy/m/d', $row->raw_payload_encrypted['cells']['等级起始月']['number_format']);
    }

    public function test_incremental_detail_resolves_existing_agent_name_to_its_normalized_code(): void
    {
        Storage::fake('local');
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $type = AgentTypeCode::query()->where('code', 'GT')->firstOrFail();
        Agent::query()->create([
            'agent_type_code_id' => $type->id,
            'code' => 'ZH-GT',
            'name' => '张先生（个体户）',
            'business_role' => '个体户',
        ]);
        $user = User::factory()->superAdmin()->withTwoFactor()->create();
        $batch = ImportBatch::query()->create([
            'created_by' => $user->id,
            'status' => ImportBatchStatus::Uploaded,
        ]);

        $this->attach($batch, '月明细.csv', "代理商名称,客户编号,姓名,联系方式,意向机构,项目,实际消费日期,消费金额（KRW 韩币）,推广费比例,推广费金额（KRW 韩币）,翻译负责人,负责人,备注\n张先生（个体户）,ZH-GT-0001,测试客户,,DOD,测试项目,2026-07-10,1000000,10%,100000,,,\n");
        $this->attach($batch, '月结汇总.csv', "代理商编号,代理商名称,代理商等级,结算周期,月客户总数,消费总额（KRW),推广费总额（KRW),结算日期,结算汇率,推广费总额（RMB 元）,结算状态,备注\nZH-GT,张先生（个体户）,黄金代理,2026-07,1,1000000,100000,2026-08-10,200,500,已对账,\n");

        app(SpreadsheetImportParser::class)->parse($batch->fresh('files'));

        $detail = $batch->rows()->where('profile', ImportProfile::MonthlyDetail)->firstOrFail();
        $summary = $batch->rows()->where('profile', ImportProfile::SettlementSummary)->firstOrFail();
        $this->assertSame('ZH-GT', $detail->normalized_data['agent_code']);
        $this->assertSame('ZH-GT', $summary->normalized_data['agent_code']);
        $this->assertSame('2026-07', $summary->normalized_data['settlement_period']);
        $this->assertSame(ImportRowStatus::Valid, $summary->status);
    }

    public function test_customer_followup_with_commission_columns_stays_in_its_profile_and_requires_source_facts(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $type = AgentTypeCode::query()->where('code', 'JG')->firstOrFail();
        Agent::query()->create(['agent_type_code_id' => $type->id, 'code' => 'SZ-JG', 'name' => '来源代理商']);
        $batch = ImportBatch::query()->create([
            'created_by' => User::factory()->superAdmin()->withTwoFactor()->create()->id,
            'status' => ImportBatchStatus::Uploaded,
        ]);
        $this->attach($batch, 'DOD客户跟进表.csv', "DOD · 客户跟进表\n客户编号,客户姓名,当前阶段,预约到店日期,实际消费日期,施术项目明细,消费金额（韩元）,推广费比例,推广费金额（韩元）\n"
            ."SZ-JG-0001,测试客户甲,已消费,2026-06-30,2026-07-01,测试项目,100000,0%,0\n"
            ."SZ-JG-0002,测试客户乙,已消费,2026-06-30,,测试项目,100000,10%,10000\n"
            ."SZ-JG-0003,测试客户丙,已消费,2026-06-30,2026-07-01,测试项目,100000,10%,\n");

        app(SpreadsheetImportParser::class)->parse($batch->fresh('files'));

        [$valid, $missingDate, $missingFee] = $batch->rows()->where('profile', ImportProfile::CustomerFollowup)->orderBy('source_row')->get()->all();
        $this->assertSame(ImportRowStatus::Valid, $valid->status);
        $this->assertSame('2026-06-30', $valid->normalized_data['scheduled_on']);
        $this->assertSame('2026-07-01', $valid->normalized_data['occurred_on']);
        $this->assertSame(0, $valid->normalized_data['rate_bps']);
        $this->assertSame(0, $valid->normalized_data['commission_krw']);
        $this->assertSame(ImportRowStatus::Error, $missingDate->status);
        $this->assertContains(__('data_import.actual_consumption_required'), $missingDate->errors);
        $this->assertSame(ImportRowStatus::Error, $missingFee->status);
        $this->assertContains(__('data_import.historical_commission_required'), $missingFee->errors);
    }

    public function test_malformed_actual_consumption_date_becomes_a_row_error_instead_of_failing_the_file(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $type = AgentTypeCode::query()->where('code', 'JG')->firstOrFail();
        Agent::query()->create(['agent_type_code_id' => $type->id, 'code' => 'SZ-JG', 'name' => '来源代理商']);
        $batch = ImportBatch::query()->create([
            'created_by' => User::factory()->superAdmin()->withTwoFactor()->create()->id,
            'status' => ImportBatchStatus::Uploaded,
        ]);
        $this->attach($batch, 'DOD客户跟进表.csv', "DOD · 客户跟进表\n客户编号,客户姓名,当前阶段,预约到店日期,实际消费日期,施术项目明细,消费金额（韩元）,推广费比例,推广费金额（韩元）\n"
            ."SZ-JG-0001,畸形日期客户,已消费,2026-06-30,不是日期,测试项目,100000,10%,10000\n"
            ."SZ-JG-0002,正常日期客户,已消费,2026-06-30,2026-07-01,测试项目,100000,10%,10000\n");

        app(SpreadsheetImportParser::class)->parse($batch->fresh('files'));

        $file = $batch->fresh('files')->files->firstOrFail();
        $this->assertSame('parsed', $file->status);
        [$broken, $valid] = $batch->rows()->where('profile', ImportProfile::CustomerFollowup)->orderBy('source_row')->get()->all();
        $this->assertSame(ImportRowStatus::Error, $broken->status);
        $this->assertContains(__('data_import.actual_consumption_required'), $broken->errors);
        $this->assertSame(ImportRowStatus::Valid, $valid->status);
        $this->assertSame('2026-07-01', $valid->normalized_data['occurred_on']);
    }

    public function test_unknown_historical_settlement_status_is_rejected_instead_of_becoming_a_draft(): void
    {
        Storage::fake('local');
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $user = User::factory()->superAdmin()->withTwoFactor()->create();
        $batch = ImportBatch::query()->create([
            'created_by' => $user->id,
            'status' => ImportBatchStatus::Uploaded,
        ]);

        $this->attach($batch, '月结汇总.csv', "代理商编号,代理商名称,代理商等级,结算周期,月客户总数,消费总额（KRW),推广费总额（KRW),结算日期,结算汇率,推广费总额（RMB 元）,结算状态,备注\nSZ-JG,神州国际旅行社,黄金代理,2026-07,1,1000000,100000,2026-08-10,200,500,已完成,\n");

        app(SpreadsheetImportParser::class)->parse($batch->fresh('files'));

        $summary = $batch->rows()->where('profile', ImportProfile::SettlementSummary)->firstOrFail();
        $this->assertSame(ImportRowStatus::Error, $summary->status);
        $this->assertSame([], $summary->normalized_data);
        $this->assertStringContainsString('结算状态“已完成”无法识别', $summary->errors[0]);
    }

    public function test_agent_reference_resolution_rejects_cross_field_ambiguity(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $type = AgentTypeCode::query()->where('code', 'GT')->firstOrFail();
        Agent::query()->create([
            'agent_type_code_id' => $type->id,
            'code' => 'SHARED-GT',
            'name' => '第一代理商',
        ]);
        Agent::query()->create([
            'agent_type_code_id' => $type->id,
            'code' => 'OTHER-GT',
            'legacy_code' => 'SHARED-GT',
            'name' => '第二代理商',
        ]);

        $gateway = app(AgentImportGateway::class);
        $this->expectExceptionMessage('代理商匹配不唯一：SHARED-GT');
        $gateway->resolveAgentReference('SHARED-GT');
    }

    public function test_agent_reference_resolution_rejects_normalized_name_ambiguity(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $type = AgentTypeCode::query()->where('code', 'GT')->firstOrFail();
        Agent::query()->create([
            'agent_type_code_id' => $type->id,
            'code' => 'FULL-GT',
            'name' => '张三（韩国）',
        ]);
        Agent::query()->create([
            'agent_type_code_id' => $type->id,
            'code' => 'HALF-GT',
            'name' => '张三(韩国)',
        ]);

        $gateway = app(AgentImportGateway::class);
        $this->expectExceptionMessage('代理商匹配不唯一：张三（韩国）');
        $gateway->resolveAgentReference('张三（韩国）');
    }

    public function test_zero_consumption_summaries_are_validated_without_detail_rows(): void
    {
        Storage::fake('local');
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $user = User::factory()->superAdmin()->withTwoFactor()->create();
        $batch = ImportBatch::query()->create([
            'created_by' => $user->id,
            'status' => ImportBatchStatus::Uploaded,
        ]);

        $agents = <<<'CSV'
代理商编号,代理商名称,代理类型,联系人,联系方式,代理等级,等级体系,等级起始月,合作开始月份,合作状态,备注,合同编号,合同有效期
SZ-JG,神州国际旅行社,旅行社,张女士,13800000000,黄金代理商,代理商合作政策,2026-07,2026-07,合作中,,LY-1,2026-07 至 2028-07
ZH-GT,张先生（个体户）,个体户,张先生,13900000000,黄金合伙人,高端人脉变现计划,2026-07,2026-07,合作中,,待签,
KR-DY,金导游（在韩合伙人）,地陪,金先生,01011112222,在韩合伙人,在韩合伙人政策,2026-07,2026-07,合作中,,,
KR-XY,李同学（在韩合伙人）,留学生,李同学,01022223333,在韩合伙人,在韩合伙人政策,2026-07,2026-07,合作中,,,
KR-BJ,朴社长（釜山·在韩合伙人）,旅行社,朴社长,01033334444,在韩合伙人,在韩合伙人政策,2026-07,2026-07,合作中,,,
CSV;

        $details = <<<'CSV'
代理商名称,客户编号,姓名,联系方式,意向机构,项目,实际消费日期,消费金额（KRW 韩币）,推广费比例,推广费金额（KRW 韩币）,翻译负责人,负责人,备注
神州国际旅行社,SZ-JG-0001,王女士,13800138000,dod 皮肤科,抗衰,2026-07-25,"3,500,000",12%,"420,000",金老师,小李,
神州国际旅行社,SZ-JG-0002,陈女士,13800138001,dod 皮肤科,干细胞,2026-07-28,"5,000,000",12%,"600,000",金老师,小李,
神州国际旅行社,SZ-JG-0003,赵先生,13800138002,Blanche 齿科,牙贴片,2026-07-30,"2,000,000",6%,"120,000",朴老师,小王,
神州国际旅行社,SZ-JG-0004,周女士,13800138003,Graycity 纹绣,眉眼唇,2026-07-31,"1,500,000",14%,"210,000",朴老师,小王,
张先生（个体户）,ZH-GT-0001,李女士,13900139000,Blanche 齿科,牙贴片,2026-07-30,"1,500,000",4%,"60,000",朴老师,小王,
CSV;

        $summaryUtf8 = <<<'CSV'
代理商编号,代理商名称,代理商等级,月客户总数,消费总额（KRW),推广费总额（KRW),结算日期,结算汇率,推广费总额（RMB 元）,结算状态,备注
SZ-JG,神州国际旅行社,黄金代理商,4,"12,000,000","1,350,000",2026/8/5,224,"6,027",已对账,备注中的数值不参与计算
ZH-GT,张先生（个体户）,黄金合伙人,1,"1,500,000","60,000",2026/8/5,224,268,已结清,
KR-DY,金导游（在韩合伙人）,在韩合伙人,0,0,0,2026/8/5,0,0,,
KR-XY,李同学（在韩合伙人）,在韩合伙人,0,0,0,2026/8/5,0,0,,
KR-BJ,朴社长（釜山·在韩合伙人）,在韩合伙人,0,0,0,2026/8/5,0,0,,
CSV;

        $this->attach($batch, '代理商档案.csv', $agents);
        $this->attach($batch, '代理商月明细.csv', $details);
        $this->attach($batch, '代理商月结汇总.csv', mb_convert_encoding($summaryUtf8, 'GB18030', 'UTF-8'));

        app(SpreadsheetImportParser::class)->parse($batch->fresh('files'));
        $batch->refresh();

        $this->assertSame(ImportBatchStatus::Validated, $batch->status);
        $this->assertSame(15, $batch->total_rows);
        $this->assertSame(15, $batch->valid_rows);
        $this->assertSame(0, $batch->error_rows);

        $this->assertDatabaseHas('import_rows', [
            'profile' => ImportProfile::MonthlyDetail->value,
            'status' => ImportRowStatus::Valid->value,
        ]);

        $sz = $batch->rows()
            ->where('profile', ImportProfile::SettlementSummary)
            ->whereJsonContains('normalized_data->agent_code', 'SZ-JG')
            ->firstOrFail();
        $this->assertSame(1350000, $sz->normalized_data['commission_krw']);
        $this->assertSame(602700, $sz->normalized_data['payout_cny_fen']);

        $koreanSummaries = $batch->rows()
            ->where('profile', ImportProfile::SettlementSummary)
            ->whereJsonContains('normalized_data->agent_code', 'DY-KR')
            ->get();
        $this->assertCount(1, $koreanSummaries);
        $this->assertSame(ImportRowStatus::Valid, $koreanSummaries->sole()->status);
        $this->assertSame('2026-07', $koreanSummaries->sole()->normalized_data['settlement_period']);
        $this->assertSame('zero_consumption', $koreanSummaries->sole()->resolution['settlement_type']);

        $koreanErrors = $batch->rows()
            ->where('profile', ImportProfile::SettlementSummary)
            ->where('status', ImportRowStatus::Error)
            ->count();
        $this->assertSame(0, $koreanErrors);

        $file = $batch->files()->where('original_name', '代理商档案.csv')->firstOrFail();
        $this->assertSame(',', $file->preflight['delimiter']);
        $this->assertSame('UTF-8', $file->preflight['encoding']);
        $this->assertSame(1, $file->preflight['sheets'][0]['header_row']);
        $this->assertSame('代理商档案', $file->preflight['sheets'][0]['profile_label']);
    }

    public function test_non_zero_summary_without_matching_detail_is_rejected(): void
    {
        Storage::fake('local');
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $user = User::factory()->superAdmin()->withTwoFactor()->create();
        $batch = ImportBatch::query()->create([
            'created_by' => $user->id,
            'status' => ImportBatchStatus::Uploaded,
        ]);

        $this->attach(
            $batch,
            '代理商档案.csv',
            "代理商编号,代理商名称,代理类型\nSZ-JG,神州国际旅行社,旅行社\n",
        );
        $this->attach(
            $batch,
            '代理商月结汇总.csv',
            "代理商编号,代理商名称,代理商等级,月客户总数,消费总额（KRW),推广费总额（KRW),结算日期,结算汇率,推广费总额（RMB 元）,结算状态,备注\n"
            ."SZ-JG,神州国际旅行社,黄金代理商,1,1000000,100000,2026/8/5,224,500,已对账,\n",
        );

        app(SpreadsheetImportParser::class)->parse($batch->fresh('files'));

        $summary = $batch->rows()->where('profile', ImportProfile::SettlementSummary)->firstOrFail();
        $this->assertSame(ImportRowStatus::Error, $summary->status);
        $this->assertStringContainsString('没有找到对应消费月份的有效月明细', implode(' ', $summary->errors ?? []));
    }

    public function test_zero_summary_with_invalid_detail_is_rejected(): void
    {
        Storage::fake('local');
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $user = User::factory()->superAdmin()->withTwoFactor()->create();
        $batch = ImportBatch::query()->create([
            'created_by' => $user->id,
            'status' => ImportBatchStatus::Uploaded,
        ]);

        $this->attach(
            $batch,
            '代理商档案.csv',
            "代理商编号,代理商名称,代理类型\nSZ-JG,神州国际旅行社,旅行社\n",
        );
        $this->attach(
            $batch,
            '代理商月明细.csv',
            "代理商名称,客户编号,姓名,联系方式,意向机构,项目,实际消费日期,消费金额（KRW 韩币）,推广费比例,推广费金额（KRW 韩币）\n"
            ."SZ-JG,SZ-JG-0001,测试客户,,DOD,测试项目,2026-07-25,1000000,10%,99999\n",
        );
        $this->attach(
            $batch,
            '代理商月结汇总.csv',
            "代理商编号,代理商名称,代理商等级,月客户总数,消费总额（KRW),推广费总额（KRW),结算日期,结算汇率,推广费总额（RMB 元）,结算状态,备注\n"
            ."SZ-JG,神州国际旅行社,黄金代理商,0,0,0,2026/8/5,0,0,,\n",
        );

        app(SpreadsheetImportParser::class)->parse($batch->fresh('files'));

        $detail = $batch->rows()->where('profile', ImportProfile::MonthlyDetail)->firstOrFail();
        $summary = $batch->rows()->where('profile', ImportProfile::SettlementSummary)->firstOrFail();
        $this->assertSame(ImportRowStatus::Error, $detail->status);
        $this->assertSame(ImportRowStatus::Error, $summary->status);
        $this->assertStringContainsString('月明细全部无效', implode(' ', $summary->errors ?? []));
    }

    public function test_zero_summary_allows_valid_detail_in_another_month(): void
    {
        Storage::fake('local');
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $user = User::factory()->superAdmin()->withTwoFactor()->create();
        $batch = ImportBatch::query()->create([
            'created_by' => $user->id,
            'status' => ImportBatchStatus::Uploaded,
        ]);

        $this->attach(
            $batch,
            '代理商档案.csv',
            "代理商编号,代理商名称,代理类型\nSZ-JG,神州国际旅行社,旅行社\n",
        );
        $this->attach(
            $batch,
            '代理商月明细.csv',
            "代理商名称,客户编号,姓名,联系方式,意向机构,项目,实际消费日期,消费金额（KRW 韩币）,推广费比例,推广费金额（KRW 韩币）\n"
            ."SZ-JG,SZ-JG-0001,测试客户,,DOD,测试项目,2026-06-25,1000000,10%,100000\n",
        );
        $this->attach(
            $batch,
            '代理商月结汇总.csv',
            "代理商编号,代理商名称,代理商等级,月客户总数,消费总额（KRW),推广费总额（KRW),结算日期,结算汇率,推广费总额（RMB 元）,结算状态,备注\n"
            ."SZ-JG,神州国际旅行社,黄金代理商,0,0,0,2026/8/5,0,0,,\n",
        );

        app(SpreadsheetImportParser::class)->parse($batch->fresh('files'));
        $batch->refresh();

        $summary = $batch->rows()->where('profile', ImportProfile::SettlementSummary)->firstOrFail();
        $this->assertSame(ImportBatchStatus::Validated, $batch->status);
        $this->assertSame(ImportRowStatus::Valid, $summary->status);
        $this->assertSame('2026-07', $summary->normalized_data['settlement_period']);
        $this->assertSame('zero_consumption', $summary->resolution['settlement_type']);
    }

    public function test_semicolon_csv_fails_with_a_delimiter_and_header_message_instead_of_codebook(): void
    {
        Storage::fake('local');
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $user = User::factory()->superAdmin()->withTwoFactor()->create();
        $batch = ImportBatch::query()->create([
            'created_by' => $user->id,
            'status' => ImportBatchStatus::Uploaded,
        ]);
        $this->attach(
            $batch,
            '错误分隔符.csv',
            "代理商编号;代理商名称;代理类型\nSZ-JG;测试代理商;旅行社\n",
        );

        try {
            app(SpreadsheetImportParser::class)->parse($batch->fresh('files'));
            $this->fail('Expected the parser to reject a semicolon-delimited CSV.');
        } catch (Throwable $exception) {
            $this->assertStringContainsString('表头未识别', $exception->getMessage());
            $this->assertStringContainsString('英文逗号分隔', $exception->getMessage());
        }

        $batch->refresh();
        $file = $batch->files()->firstOrFail();
        $this->assertSame(ImportBatchStatus::Failed, $batch->status);
        $this->assertSame('failed', $file->status);
        $this->assertSame(',', $file->preflight['delimiter']);
        $this->assertSame('未识别', $file->preflight['sheets'][0]['profile_label']);
        $this->assertNotSame(ImportProfile::Codebook->value, $file->profile);
    }

    public function test_invalid_customer_code_reports_both_supported_formats(): void
    {
        Storage::fake('local');
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $user = User::factory()->superAdmin()->withTwoFactor()->create();
        $batch = ImportBatch::query()->create([
            'created_by' => $user->id,
            'status' => ImportBatchStatus::Uploaded,
        ]);
        $this->attach(
            $batch,
            '代理商月明细.csv',
            "代理商名称,客户编号,姓名,意向机构,项目,推广费比例\n"
            ."SZ-JG,错误编号,测试客户,dod,测试项目,10%\n",
        );

        app(SpreadsheetImportParser::class)->parse($batch->fresh('files'));

        $row = $batch->rows()->firstOrFail();
        $this->assertSame(ImportRowStatus::Error, $row->status);
        $this->assertStringContainsString('SZ-JG-0001', implode(' ', $row->errors ?? []));
    }

    public function test_generated_simulation_workbook_is_recognized_and_validated(): void
    {
        Storage::fake('local');
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $user = User::factory()->superAdmin()->withTwoFactor()->create();
        $batch = ImportBatch::query()->create([
            'created_by' => $user->id,
            'status' => ImportBatchStatus::Uploaded,
        ]);
        $path = app(ImportTemplateGenerator::class)->importableSimulation();

        try {
            $this->attach($batch, '可导入模拟数据.xlsx', (string) file_get_contents($path));
        } finally {
            @unlink($path);
        }

        app(SpreadsheetImportParser::class)->parse($batch->fresh('files'));
        $batch->refresh();

        $this->assertSame(ImportBatchStatus::Validated, $batch->status);
        $this->assertSame(4, $batch->valid_rows);
        $this->assertSame(0, $batch->warning_rows);
        $this->assertSame(0, $batch->error_rows);
        $this->assertSame('mixed', $batch->files()->sole()->profile);
    }

    public function test_structure_example_workbook_is_explicitly_rejected(): void
    {
        Storage::fake('local');
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $user = User::factory()->superAdmin()->withTwoFactor()->create();
        $batch = ImportBatch::query()->create([
            'created_by' => $user->id,
            'status' => ImportBatchStatus::Uploaded,
        ]);
        $path = app(ImportTemplateGenerator::class)->structureExample();

        try {
            $this->attach($batch, '结构示例.xlsx', (string) file_get_contents($path));
        } finally {
            @unlink($path);
        }

        $this->expectExceptionMessage('结构示例文件');
        app(SpreadsheetImportParser::class)->parse($batch->fresh('files'));
    }

    public function test_missing_historical_order_facts_record_specific_localized_issue_keys(): void
    {
        Storage::fake('local');
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $user = User::factory()->superAdmin()->withTwoFactor()->create();
        $batch = ImportBatch::query()->create([
            'created_by' => $user->id,
            'status' => ImportBatchStatus::Uploaded,
        ]);
        $this->attach(
            $batch,
            'DOD皮肤科客户跟进.csv',
            "客户编号,客户姓名,预约到店日期,实际消费日期,消费项目,消费金额（KRW）,推广费比例,推广费金额（KRW）\n"
            ."SZ-JG-0001,缺项客户,2026-11-18,,水光针,2000000,,\n",
        );

        app(SpreadsheetImportParser::class)->parse($batch->fresh('files'));

        $keys = $batch->fresh()->issues()->pluck('message_key')->all();
        $this->assertContains('imports.errors.actual_consumption_required', $keys);
        $this->assertContains('imports.errors.historical_commission_required', $keys);
        $this->assertNotContains('imports.errors.field_validation_failed', $keys);
    }

    public function test_gn_14_settlement_status_uses_explicit_mapping_and_rejects_negated_values(): void
    {
        Storage::fake('local');
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $user = User::factory()->superAdmin()->withTwoFactor()->create();
        $batch = ImportBatch::query()->create([
            'created_by' => $user->id,
            'status' => ImportBatchStatus::Uploaded,
        ]);

        $this->attach(
            $batch,
            '代理商档案.csv',
            "代理商编号,代理商名称,代理类型\n"
            ."SA-JG,状态代理A,旅行社\n"
            ."SB-JG,状态代理B,旅行社\n"
            ."SC-JG,状态代理C,旅行社\n"
            ."SD-JG,状态代理D,旅行社\n"
            ."SE-JG,状态代理E,旅行社\n"
            ."SF-JG,状态代理F,旅行社\n",
        );
        $this->attach(
            $batch,
            '代理商月结汇总.csv',
            "代理商编号,代理商名称,代理商等级,月客户总数,消费总额（KRW),推广费总额（KRW),结算日期,结算汇率,推广费总额（RMB 元）,结算状态,备注\n"
            ."SA-JG,状态代理A,黄金代理商,0,0,0,2026/8/5,224,0,已结清,\n"
            ."SB-JG,状态代理B,黄金代理商,0,0,0,2026/8/5,224,0,已对账,\n"
            ."SC-JG,状态代理C,黄金代理商,0,0,0,2026/8/5,224,0,,\n"
            ."SD-JG,状态代理D,黄金代理商,0,0,0,2026/8/5,224,0,未结清,\n"
            ."SE-JG,状态代理E,黄金代理商,0,0,0,2026/8/5,224,0,未对账,\n"
            ."SF-JG,状态代理F,黄金代理商,0,0,0,2026/8/5,224,0,已结算,\n",
        );

        app(SpreadsheetImportParser::class)->parse($batch->fresh('files'));

        $this->assertSame(
            SpreadsheetImportParser::PARSER_VERSION,
            $batch->fresh()->summary['parser_version'] ?? null,
        );

        $rows = $batch->rows()
            ->where('profile', ImportProfile::SettlementSummary)
            ->orderBy('source_row')
            ->get()
            ->keyBy(fn ($row): string => (string) ($row->normalized_data['agent_code'] ?? $row->raw_payload_encrypted['values']['代理商编号'] ?? ''));

        $this->assertSame(ImportRowStatus::Valid, $rows['SA-JG']->status);
        $this->assertSame('paid', $rows['SA-JG']->normalized_data['status']);

        $this->assertSame(ImportRowStatus::Valid, $rows['SB-JG']->status);
        $this->assertSame('reconciled', $rows['SB-JG']->normalized_data['status']);

        $this->assertSame(ImportRowStatus::Valid, $rows['SC-JG']->status);
        $this->assertSame('draft', $rows['SC-JG']->normalized_data['status']);

        $this->assertSame(ImportRowStatus::Error, $rows['SD-JG']->status);
        $this->assertStringContainsString('未结清', implode(' ', $rows['SD-JG']->errors ?? []));

        $this->assertSame(ImportRowStatus::Error, $rows['SE-JG']->status);
        $this->assertStringContainsString('未对账', implode(' ', $rows['SE-JG']->errors ?? []));

        $this->assertSame(ImportRowStatus::Error, $rows['SF-JG']->status);
        $this->assertStringContainsString('已结算', implode(' ', $rows['SF-JG']->errors ?? []));
    }

    public function test_same_batch_duplicate_settlement_summaries_are_rejected_regardless_of_order(): void
    {
        $cases = [
            'paid_then_draft' => [
                "DA-JG,重复代理,黄金代理商,0,0,0,2026/8/5,224,0,已结清,\n"
                ."DA-JG,重复代理,黄金代理商,0,0,0,2026/8/5,224,0,,\n",
            ],
            'draft_then_paid' => [
                "DA-JG,重复代理,黄金代理商,0,0,0,2026/8/5,224,0,,\n"
                ."DA-JG,重复代理,黄金代理商,0,0,0,2026/8/5,224,0,已结清,\n",
            ],
            'rate_only_diff' => [
                "DA-JG,重复代理,黄金代理商,0,0,0,2026/8/5,224,0,已结清,\n"
                ."DA-JG,重复代理,黄金代理商,0,0,0,2026/8/5,210,0,已结清,\n",
            ],
            'identical_duplicate' => [
                "DA-JG,重复代理,黄金代理商,0,0,0,2026/8/5,224,0,已结清,\n"
                ."DA-JG,重复代理,黄金代理商,0,0,0,2026/8/5,224,0,已结清,\n",
            ],
            'code_case_and_name_variant' => [
                "DA-JG,重复代理,黄金代理商,0,0,0,2026/8/5,224,0,已结清,\n"
                ." da-jg ,重复代理旧称,黄金代理商,0,0,0,2026/8/5,224,0,,\n",
            ],
        ];

        Storage::fake('local');
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $user = User::factory()->superAdmin()->withTwoFactor()->create();

        foreach ($cases as $label => [$summaryRows]) {
            $batch = ImportBatch::query()->create([
                'created_by' => $user->id,
                'status' => ImportBatchStatus::Uploaded,
            ]);
            $this->attach(
                $batch,
                '代理商档案.csv',
                "代理商编号,代理商名称,代理类型\nDA-JG,重复代理,旅行社\n",
            );
            $this->attach(
                $batch,
                '代理商月结汇总.csv',
                "代理商编号,代理商名称,代理商等级,月客户总数,消费总额（KRW),推广费总额（KRW),结算日期,结算汇率,推广费总额（RMB 元）,结算状态,备注\n"
                .$summaryRows,
            );

            app(SpreadsheetImportParser::class)->parse($batch->fresh('files'));
            $fresh = $batch->fresh();
            $this->assertSame(ImportBatchStatus::NeedsReview, $fresh->status, "case={$label}");
            $this->assertSame(2, $fresh->error_rows, "case={$label}");
            $this->assertContains(
                'imports.errors.duplicate_settlement_summary',
                $fresh->issues()->pluck('message_key')->all(),
                "case={$label}",
            );
            foreach ($fresh->rows()->where('profile', ImportProfile::SettlementSummary)->get() as $row) {
                $this->assertSame(ImportRowStatus::Error, $row->status, "case={$label}");
                $joined = implode(' ', $row->errors ?? []);
                $this->assertStringContainsString('代理商月结汇总.csv', $joined, "case={$label}");
                $this->assertStringContainsString('#2', $joined, "case={$label}");
                $this->assertStringContainsString('#3', $joined, "case={$label}");
            }
        }

        // Cross-file duplicates within the same batch are also rejected.
        $crossBatch = ImportBatch::query()->create([
            'created_by' => $user->id,
            'status' => ImportBatchStatus::Uploaded,
        ]);
        $this->attach(
            $crossBatch,
            '代理商档案.csv',
            "代理商编号,代理商名称,代理类型\nDA-JG,重复代理,旅行社\n",
        );
        $header = "代理商编号,代理商名称,代理商等级,月客户总数,消费总额（KRW),推广费总额（KRW),结算日期,结算汇率,推广费总额（RMB 元）,结算状态,备注\n";
        $this->attach($crossBatch, '汇总A.csv', $header."DA-JG,重复代理,黄金代理商,0,0,0,2026/8/5,224,0,已结清,\n");
        $this->attach($crossBatch, '汇总B.csv', $header."DA-JG,重复代理,黄金代理商,0,0,0,2026/8/5,224,0,,\n");

        app(SpreadsheetImportParser::class)->parse($crossBatch->fresh('files'));
        $crossFresh = $crossBatch->fresh();
        $this->assertSame(ImportBatchStatus::NeedsReview, $crossFresh->status);
        $this->assertSame(2, $crossFresh->error_rows);
        $firstError = implode(' ', $crossFresh->rows()->where('profile', ImportProfile::SettlementSummary)->firstOrFail()->errors ?? []);
        $this->assertStringContainsString('汇总A.csv', $firstError);
        $this->assertStringContainsString('汇总B.csv', $firstError);
    }

    private function attach(ImportBatch $batch, string $name, string $contents): void
    {
        $upload = UploadedFile::fake()->createWithContent($name, $contents);
        $stored = app(EncryptedImportStorage::class)->store($batch->id, $upload);
        $extension = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));

        ImportFile::query()->create([
            'import_batch_id' => $batch->id,
            'original_name' => $name,
            'extension' => $extension,
            'mime_type' => $extension === 'csv'
                ? 'text/csv'
                : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'size_bytes' => $stored['size'],
            'sha256' => $stored['sha256'],
            'encrypted_path' => $stored['path'],
            'status' => 'uploaded',
        ]);
    }
}
