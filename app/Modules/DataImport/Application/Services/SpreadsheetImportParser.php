<?php

namespace App\Modules\DataImport\Application\Services;

use App\Modules\Agent\Application\Contracts\AgentImportGateway;
use App\Modules\Config\Application\Contracts\CatalogImportGateway;
use App\Modules\DataImport\Domain\ImportBatchStatus;
use App\Modules\DataImport\Domain\ImportProfile;
use App\Modules\DataImport\Domain\ImportRowStatus;
use App\Modules\DataImport\Infrastructure\EncryptedImportStorage;
use App\Modules\DataImport\Infrastructure\Models\ImportBatch;
use App\Modules\DataImport\Infrastructure\Models\ImportFile;
use App\Modules\DataImport\Infrastructure\Models\ImportRow;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Throwable;

final readonly class SpreadsheetImportParser
{
    public const int PARSER_VERSION = 2;

    public function __construct(
        private EncryptedImportStorage $storage,
        private AgentImportGateway $agents,
        private CatalogImportGateway $catalog,
        private SpreadsheetCellValueReader $cells,
        private ImportIssueRecorder $issues,
        private ImportStageTracker $stages,
    ) {}

    public function parse(ImportBatch $batch): void
    {
        $this->stages->initialize($batch);
        $this->stages->update($batch, 'file_detection', 'running');
        $batch->update([
            'status' => ImportBatchStatus::Parsing,
            'failure_reason' => null,
            'failure_reason_key' => null,
            'failure_reason_parameters' => null,
        ]);
        $batch->issues()->delete();
        $batch->rows()->delete();

        try {
            foreach ($batch->files as $file) {
                $this->parseFile($file);
            }
            $this->stages->update($batch, 'file_detection', 'passed');
        } catch (Throwable $exception) {
            $this->failStage($batch, 'file_detection', 'file_detection_failed', $exception);
            throw $exception;
        }

        try {
            $this->issues->syncRows($batch, 'field_validation');
        } catch (Throwable $exception) {
            $this->failStage($batch, 'field_validation', 'field_validation_failed', $exception);
            throw $exception;
        }

        try {
            $this->reconcile($batch);
        } catch (Throwable $exception) {
            $this->failStage($batch, 'relation_validation', 'relation_validation_failed', $exception);
            throw $exception;
        }

        try {
            $this->issues->syncRows($batch, null, false);
        } catch (Throwable $exception) {
            $this->failStage($batch, 'normalization', 'normalization_failed', $exception);
            throw $exception;
        }

        try {
            $this->refreshBatchCounts($batch);
        } catch (Throwable $exception) {
            $this->failStage($batch, 'summary_validation', 'summary_validation_failed', $exception);
            throw $exception;
        }
    }

    private function failStage(ImportBatch $batch, string $stage, string $code, Throwable $exception): void
    {
        $message = Str::limit($exception->getMessage(), 2000);
        $this->stages->update($batch, $stage, 'failed', ['issue_count' => 1]);
        $this->issues->record($batch, $stage, 'error', $code, $message);
        $this->issues->markBatchFailure($batch, $code, $message);
        $batch->update(['status' => ImportBatchStatus::Failed]);
    }

    private function parseFile(ImportFile $file): void
    {
        $contents = $this->storage->decrypt($file->encrypted_path);
        $temporaryPath = storage_path('app/private/import-temp/'.Str::uuid().'.'.$file->extension);
        $encoding = 'UTF-8';
        $preflight = [
            'format' => strtoupper($file->extension),
            'encoding' => $encoding,
            'delimiter' => $file->extension === 'csv' ? ',' : null,
            'sheets' => [],
        ];

        $file->update([
            'status' => 'parsing',
            'profile' => null,
            'preflight' => null,
        ]);

        if (! is_dir(dirname($temporaryPath))) {
            mkdir(dirname($temporaryPath), 0700, true);
        }

        if ($file->extension === 'csv' && ! mb_check_encoding($contents, 'UTF-8')) {
            $contents = mb_convert_encoding($contents, 'UTF-8', 'GB18030');
            $encoding = 'GB18030 → UTF-8';
            $preflight['encoding'] = $encoding;
        }

        file_put_contents($temporaryPath, $contents);

        try {
            $spreadsheet = $file->extension === 'csv'
                ? $this->loadCommaSeparatedCsv($temporaryPath)
                : IOFactory::load($temporaryPath);

            if ($this->isStructureExample($spreadsheet)) {
                throw new InvalidArgumentException(
                    '当前文件是结构示例文件，不能作为正式数据导入；请使用“可导入模拟数据”模板或填写真实脱敏数据。',
                );
            }

            $profiles = [];

            foreach ($spreadsheet->getWorksheetIterator() as $worksheet) {
                $rows = $worksheet->toArray(null, true, true, true);
                [$profile, $headerRow, $headers] = $this->detectProfile(
                    $rows,
                    $worksheet->getTitle(),
                );

                $preflight['sheets'][] = [
                    'name' => $worksheet->getTitle(),
                    'header_row' => $headerRow > 0 ? $headerRow : null,
                    'profile' => $profile?->value,
                    'profile_label' => $profile?->label() ?? '未识别',
                    'headers' => array_values($headers),
                ];

                if ($profile === null) {
                    $file->update(['preflight' => $preflight]);
                    $delimiterHint = count($headers) <= 1
                        ? '；CSV 必须使用英文逗号分隔，请检查分隔符'
                        : '';

                    throw new InvalidArgumentException(
                        "文件“{$file->original_name}”工作表“{$worksheet->getTitle()}”表头未识别{$delimiterHint}。"
                        ."请使用结构示例核对字段，当前候选表头行：{$headerRow}。",
                    );
                }

                $profiles[] = $profile->value;

                if ($profile === ImportProfile::Codebook) {
                    continue;
                }

                $institution = $this->institutionFromSheet($spreadsheet, $worksheet->getTitle(), $rows);

                foreach ($rows as $rowNumber => $row) {
                    if ($rowNumber <= $headerRow) {
                        continue;
                    }

                    [$raw, $cellMetadata] = $this->mapRow($headers, $worksheet, $profile, (int) $rowNumber);
                    if ($this->isBlank($raw) || $this->isTemplateRow($raw)) {
                        continue;
                    }

                    [$status, $normalized, $errors] = $this->normalize(
                        $profile,
                        $raw,
                        $institution,
                    );

                    ImportRow::query()->create([
                        'import_batch_id' => $file->import_batch_id,
                        'import_file_id' => $file->id,
                        'sheet_name' => $worksheet->getTitle(),
                        'source_row' => $rowNumber,
                        'profile' => $profile,
                        'status' => $status,
                        'raw_payload_encrypted' => [
                            'values' => $raw,
                            'cells' => $cellMetadata,
                        ],
                        'normalized_data' => $normalized,
                        'errors' => $errors,
                    ]);
                }
            }

            $file->update([
                'status' => 'parsed',
                'profile' => count(array_unique($profiles)) === 1 ? $profiles[0] : 'mixed',
                'preflight' => $preflight,
            ]);
        } catch (Throwable $exception) {
            $file->update([
                'status' => 'failed',
                'preflight' => $preflight,
            ]);

            throw $exception;
        } finally {
            if (isset($spreadsheet)) {
                $spreadsheet->disconnectWorksheets();
            }

            if (is_file($temporaryPath)) {
                unlink($temporaryPath);
            }
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{ImportProfile|null, int, array<string, string>}
     */
    private function detectProfile(array $rows, string $sheetName): array
    {
        if ($this->isExplicitCodebook($sheetName)) {
            return [ImportProfile::Codebook, 0, []];
        }

        foreach (array_slice($rows, 0, 20, true) as $rowNumber => $row) {
            $values = array_map(fn ($value): string => $this->cleanText($value), $row);

            $profile = match (true) {
                in_array('代理商编号', $values, true) && in_array('代理商名称', $values, true)
                    && in_array('代理商等级', $values, true) => ImportProfile::SettlementSummary,
                in_array('代理商编号', $values, true) && in_array('代理商名称', $values, true) => ImportProfile::AgentArchive,
                in_array('客户姓名', $values, true) && in_array('当前阶段', $values, true) => ImportProfile::CustomerFollowup,
                in_array('客户编号', $values, true) && $this->containsHeader($values, '推广费比例') => ImportProfile::MonthlyDetail,
                default => null,
            };

            if ($profile !== null) {
                $headers = [];
                foreach ($row as $column => $value) {
                    $header = $this->cleanText($value);
                    if ($header !== '') {
                        $headers[$column] = $header;
                    }
                }

                return [$profile, (int) $rowNumber, $headers];
            }
        }

        [$candidateRow, $candidateHeaders] = $this->candidateHeader($rows);

        return [null, $candidateRow, array_combine(
            array_map(fn (int $index): string => (string) $index, array_keys($candidateHeaders)),
            $candidateHeaders,
        ) ?: []];
    }

    private function loadCommaSeparatedCsv(string $path): Spreadsheet
    {
        $reader = new Csv;
        $reader->setDelimiter(',');
        $reader->setEnclosure('"');
        $reader->setInputEncoding('UTF-8');

        return $reader->load($path);
    }

    private function isExplicitCodebook(string $sheetName): bool
    {
        return preg_match('/^(说明|导入说明|代码表|字典|codebook)$/iu', trim($sheetName)) === 1;
    }

    private function isStructureExample(Spreadsheet $spreadsheet): bool
    {
        return $this->cleanText($spreadsheet->getSheet(0)->getCell('A1')->getValue())
            === (string) config('data-import.structure_template_marker');
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{int, array<int, string>}
     */
    private function candidateHeader(array $rows): array
    {
        $bestRow = 0;
        $bestHeaders = [];

        foreach (array_slice($rows, 0, 20, true) as $rowNumber => $row) {
            $headers = array_values(array_filter(
                array_map(fn ($value): string => $this->cleanText($value), $row),
                fn (string $value): bool => $value !== '',
            ));

            if (count($headers) > count($bestHeaders)) {
                $bestRow = (int) $rowNumber;
                $bestHeaders = $headers;
            }
        }

        return [$bestRow, $bestHeaders];
    }

    /**
     * @param  array<string, string>  $headers
     * @return array{array<string, mixed>, array<string, array<string, mixed>>}
     */
    private function mapRow(array $headers, Worksheet $worksheet, ImportProfile $profile, int $rowNumber): array
    {
        $mapped = [];
        $metadata = [];
        foreach ($headers as $column => $header) {
            $cell = $worksheet->getCell($column.$rowNumber);
            $details = $this->cells->read($cell, $this->isDateField($header, $profile));
            $mapped[$header] = $details['normalized_value'];
            $metadata[$header] = $details;
        }

        return [$mapped, $metadata];
    }

    private function isDateField(string $header, ImportProfile $profile): bool
    {
        if ($profile === ImportProfile::SettlementSummary && str_contains($header, '结算周期')) {
            return false;
        }

        return str_contains($header, '日期')
            || str_contains($header, '月份')
            || str_contains($header, '到院')
            || str_contains($header, '起始')
            || str_contains($header, '有效期');
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array{ImportRowStatus, array<string, mixed>, array<int, string>}
     */
    private function normalize(ImportProfile $profile, array $raw, ?string $institution): array
    {
        try {
            return match ($profile) {
                ImportProfile::AgentArchive => $this->normalizeAgent($raw),
                ImportProfile::CustomerFollowup => $this->normalizeCustomer($raw, $institution),
                ImportProfile::MonthlyDetail => $this->normalizeMonthlyDetail($raw),
                ImportProfile::SettlementSummary => $this->normalizeSettlementSummary($raw),
                ImportProfile::Codebook => [ImportRowStatus::Ignored, [], []],
                ImportProfile::AgentType,
                ImportProfile::Institution,
                ImportProfile::PolicySystem,
                ImportProfile::PolicyGrade,
                ImportProfile::CommissionRule,
                ImportProfile::Agent,
                ImportProfile::GradeAssignment => throw new InvalidArgumentException('基础配置工作表必须使用独立的基础配置导入页面。'),
            };
        } catch (Throwable $exception) {
            return [ImportRowStatus::Error, [], [$exception->getMessage()]];
        }
    }

    /** @param array<string, mixed> $raw
     * @return array{ImportRowStatus, array<string, mixed>, array<int, string>}
     */
    private function normalizeAgent(array $raw): array
    {
        $sourceCode = $this->requiredText($raw, '代理商编号');
        $code = $this->agents->normalizeAgentCode($sourceCode);
        $typeCode = (string) str($code)->afterLast('-');
        $activeTypeCodes = array_column($this->agents->activeAgentTypes(), 'code');

        if (! in_array($typeCode, $activeTypeCodes, true)) {
            throw new InvalidArgumentException("代理商编号 {$sourceCode} 对应的代理类型 {$typeCode} 未配置或未启用。");
        }

        return [ImportRowStatus::Valid, [
            'source_code' => strtoupper($sourceCode),
            'code' => $code,
            'legacy_code' => strtoupper($sourceCode) === $code ? null : strtoupper($sourceCode),
            'name' => $this->requiredText($raw, '代理商名称'),
            'business_role' => $this->text($raw, '代理类型'),
            'contact_name' => $this->text($raw, '联系人'),
            'contact_value' => $this->text($raw, '联系方式'),
            'policy_grade' => $this->text($raw, '代理等级'),
            'policy_system' => $this->text($raw, '等级体系'),
            'grade_effective_month' => $this->date($raw['等级起始月'] ?? null)?->format('Y-m-d'),
            'cooperation_started_on' => $this->date($raw['合作开始月份'] ?? null)?->format('Y-m-d'),
            'cooperation_status' => $this->cooperationStatus($this->text($raw, '合作状态')),
            'notes' => $this->text($raw, '备注'),
            'contract_number' => $this->nullableContractNumber($this->text($raw, '合同编号')),
            ...$this->contractDates($this->text($raw, '合同有效期')),
        ], []];
    }

    /** @param array<string, mixed> $raw
     * @return array{ImportRowStatus, array<string, mixed>, array<int, string>}
     */
    private function normalizeCustomer(array $raw, ?string $institution): array
    {
        $sourceCode = $this->text($raw, '客户编号');
        $errors = [];
        $code = null;
        $legacyCode = null;

        if ($sourceCode === null) {
            $errors[] = '缺少客户编号。客户示例：SZ-JG-0001。';
        } else {
            $code = $this->normalizeCustomerCode($sourceCode);
            $legacyCode = strtoupper($sourceCode) === $code ? null : strtoupper($sourceCode);
        }

        if ($institution === null) {
            $errors[] = '无法从工作表名称或标题识别机构。';
        }

        $data = [
            'source_code' => $sourceCode,
            'code' => $code,
            'legacy_code' => $legacyCode,
            'name' => $this->requiredText($raw, '客户姓名'),
            'wechat_added_on' => $this->date($raw['加微信日期'] ?? null)?->format('Y-m-d'),
            'status' => $this->text($raw, '当前阶段'),
            'gender' => $this->text($raw, '性别'),
            'birth_date' => $this->date($raw['出生日期'] ?? null)?->format('Y-m-d'),
            'contact' => $this->text($raw, '电话/WeChat'),
            'project_intention' => $this->text($raw, '项目意向'),
            'identity_document' => $this->text($raw, '护照号/登陆证'),
            'scheduled_on' => $this->date($raw['预约到店日期'] ?? null)?->format('Y-m-d'),
            'occurred_on' => $this->actualConsumptionDate($raw),
            'translator_name' => $this->text($raw, '翻译匹配'),
            'institution' => $institution,
            'project_name' => $this->text($raw, '施术项目明细'),
            'amount_krw' => $this->money($raw['消费金额（韩元）'] ?? null),
            'followup_day_1' => $this->text($raw, '术后 1 天回访内容（恢复情况）'),
            'followup_day_7' => $this->text($raw, '术后 7 天回访内容（效果反馈/拍照）'),
            'followup_day_30' => $this->text($raw, '术后 30 天回访内容（最终效果+推荐意愿）'),
            'satisfaction' => $this->text($raw, '客户满意度'),
            'repurchase_intention' => $this->text($raw, '复购/转介绍意愿'),
            'followup_on' => $this->date($raw['跟进日期'] ?? null)?->format('Y-m-d'),
            'owner_name' => $this->text($raw, '负责人'),
            'notes' => $this->text($raw, '备注'),
        ];
        $orderErrors = [];
        if ($data['amount_krw'] > 0 && $data['project_name'] !== null && $institution !== null) {
            $data += $this->historicalCommission($raw);
            $orderErrors = HistoricalOrderFacts::errors($data);
        }

        return [$orderErrors !== [] ? ImportRowStatus::Error : ($errors === [] ? ImportRowStatus::Valid : ImportRowStatus::Warning), $data, [...$errors, ...$orderErrors]];
    }

    /** @param array<string, mixed> $raw
     * @return array{ImportRowStatus, array<string, mixed>, array<int, string>}
     */
    private function normalizeMonthlyDetail(array $raw): array
    {
        return [ImportRowStatus::Valid, [
            'agent_ref' => $this->requiredText($raw, '代理商名称'),
            'customer_code' => $this->normalizeCustomerCode($this->requiredText($raw, '客户编号')),
            'customer_name' => $this->requiredText($raw, '姓名'),
            'contact' => $this->text($raw, '联系方式'),
            'institution' => $this->requiredText($raw, '意向机构'),
            'project_name' => $this->requiredText($raw, '项目'),
            'scheduled_on' => $this->date($raw['预约到院'] ?? null)?->format('Y-m-d'),
            'occurred_on' => $this->actualConsumptionDate($raw),
            'amount_krw' => $this->money($raw['消费金额（KRW 韩币）'] ?? null),
            ...$this->historicalCommission($raw),
            'translator_name' => $this->text($raw, '翻译负责人'),
            'owner_name' => $this->text($raw, '负责人'),
            'notes' => $this->text($raw, '备注'),
        ], []];
    }

    /** @param array<string, mixed> $raw
     * @return array{ImportRowStatus, array<string, mixed>, array<int, string>}
     */
    private function normalizeSettlementSummary(array $raw): array
    {
        $exchangeRate = $this->decimal($raw['结算汇率'] ?? null);
        $settledOn = $this->date($raw['结算日期'] ?? null);
        $settlementPeriod = $this->settlementPeriod($this->findValue($raw, '结算周期'));
        [$periodStart, $periodEnd] = $settlementPeriod !== null
            ? $this->periodBounds($settlementPeriod)
            : [
                $settledOn?->subMonthNoOverflow()->startOfMonth()->format('Y-m-d'),
                $settledOn?->subMonthNoOverflow()->endOfMonth()->format('Y-m-d'),
            ];

        return [ImportRowStatus::Valid, [
            'agent_code' => $this->agents->normalizeAgentCode($this->requiredText($raw, '代理商编号')),
            'agent_name' => $this->text($raw, '代理商名称'),
            'policy_grade' => $this->text($raw, '代理商等级'),
            'settlement_period' => $settlementPeriod,
            'customer_count' => $this->integer($raw['月客户总数'] ?? null),
            'consumption_krw' => $this->money($this->findValue($raw, '消费总额')),
            'commission_krw' => $this->money($this->findValue($raw, '推广费总额（KRW')),
            'settled_on' => $settledOn?->format('Y-m-d'),
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'exchange_rate_krw_per_cny' => $exchangeRate,
            'payout_cny_fen' => $this->cnyFen($this->findValue($raw, '推广费总额（RMB')),
            'status' => $this->settlementStatus($this->text($raw, '结算状态')),
            'notes' => $this->text($raw, '备注'),
        ], []];
    }

    private function reconcile(ImportBatch $batch): void
    {
        /** @var array<string, string|null> $agentMap */
        $agentMap = [];
        foreach ($batch->rows()->where('profile', ImportProfile::AgentArchive)->get() as $row) {
            $data = $row->normalized_data ?? [];
            if (isset($data['name'], $data['code'])) {
                foreach ([(string) $data['name'], (string) ($data['source_code'] ?? $data['code']), (string) $data['code']] as $reference) {
                    $this->addBatchAgentReference($agentMap, $reference, (string) $data['code']);
                }
            }
        }

        foreach ($batch->rows()->where('profile', ImportProfile::CustomerFollowup)->get() as $row) {
            if ($row->status === ImportRowStatus::Error) {
                continue;
            }

            $data = $row->normalized_data ?? [];
            $code = (string) ($data['code'] ?? '');
            $errors = $row->errors ?? [];

            if (preg_match('/^(.+)-\d{4}$/', $code, $matches) === 1) {
                $agentReference = $matches[1];
                try {
                    $resolved = $this->batchAgentCode($agentMap, $agentReference)
                        ?? $this->agents->resolveAgentReference($agentReference)?->code;
                } catch (InvalidArgumentException $exception) {
                    $resolved = null;
                    $errors[] = $exception->getMessage();
                }
                if ($resolved === null) {
                    $errors[] = "未知客户来源代理商：{$agentReference}";
                }
            }

            $institution = (string) ($data['institution'] ?? '');
            if ($institution !== '' && $this->catalog->resolveInstitutionId($institution) === null) {
                $errors[] = "未知机构：{$institution}";
            }

            $row->update([
                'errors' => array_values(array_unique($errors)),
                'status' => $errors === [] ? ImportRowStatus::Valid : ImportRowStatus::Error,
            ]);
        }

        /** @var array<string, array{count: int, consumption_krw: int, commission_krw: int, source_rows: array<int, int>}> $aggregates */
        $aggregates = [];
        /** @var array<string, array{total: int, valid: int, periods: array<string, bool>, period_stats: array<string, array{total: int, valid: int}>}> $detailStats */
        $detailStats = [];
        foreach ($batch->rows()->where('profile', ImportProfile::MonthlyDetail)->get() as $row) {
            $data = $row->normalized_data ?? [];
            $reference = (string) ($data['agent_ref'] ?? '');
            $errors = $row->errors ?? [];
            try {
                $agentCode = $this->batchAgentCode($agentMap, $reference);
                if ($agentCode === null) {
                    $agentCode = $this->agents->resolveAgentReference($reference)?->code;
                }
            } catch (InvalidArgumentException $exception) {
                $agentCode = null;
                $errors[] = $exception->getMessage();
            }

            if ($agentCode === null) {
                $errors[] = "无法识别代理商：{$reference}";
            }

            if ($agentCode !== null) {
                $detailStats[$agentCode] ??= [
                    'total' => 0,
                    'valid' => 0,
                    'periods' => [],
                    'period_stats' => [],
                ];
                $detailStats[$agentCode]['total']++;
            }

            $period = $this->monthFromDate($data['occurred_on'] ?? null);
            if ($period === null) {
                $errors[] = '消费日期无法确定结算周期。';
            } elseif ($agentCode !== null) {
                $detailStats[$agentCode]['periods'][$period] = true;
                $detailStats[$agentCode]['period_stats'][$period] ??= ['total' => 0, 'valid' => 0];
                $detailStats[$agentCode]['period_stats'][$period]['total']++;
            }

            $errors = [...$errors, ...HistoricalOrderFacts::errors($data)];

            $institution = (string) ($data['institution'] ?? '');
            if ($institution !== '' && $this->catalog->resolveInstitutionId($institution) === null) {
                $errors[] = "未知机构：{$institution}";
            }

            $data['agent_code'] = $agentCode;
            $row->update([
                'normalized_data' => $data,
                'errors' => array_values(array_unique($errors)),
                'status' => $errors === [] ? ImportRowStatus::Valid : ImportRowStatus::Error,
            ]);

            if ($errors === [] && $agentCode !== null) {
                $detailStats[$agentCode]['valid']++;
                if ($period !== null) {
                    $detailStats[$agentCode]['period_stats'][$period]['valid']++;
                    $key = $agentCode.'|'.$period;
                    $aggregates[$key] ??= ['count' => 0, 'consumption_krw' => 0, 'commission_krw' => 0, 'source_rows' => []];
                    $aggregates[$key]['count']++;
                    $aggregates[$key]['consumption_krw'] += (int) $data['amount_krw'];
                    $aggregates[$key]['commission_krw'] += (int) $data['commission_krw'];
                    $aggregates[$key]['source_rows'][] = (int) $row->source_row;
                }
            }
        }

        $summaryGroups = [];
        foreach ($batch->rows()->with('file')->where('profile', ImportProfile::SettlementSummary)->orderBy('id')->get() as $row) {
            if ($row->status === ImportRowStatus::Error) {
                continue;
            }

            $data = $row->normalized_data ?? [];
            $errors = $row->errors ?? [];
            $reference = (string) ($data['agent_code'] ?? '');
            $batchCode = null;
            try {
                $batchCode = $this->batchAgentCode($agentMap, $reference);
                if ($batchCode === null && ! empty($data['agent_name'])) {
                    $batchCode = $this->batchAgentCode($agentMap, (string) $data['agent_name']);
                }
                $resolved = $batchCode === null ? $this->agents->resolveAgentReference($reference) : null;
                if ($resolved === null && $batchCode === null && ! empty($data['agent_name'])) {
                    $resolved = $this->agents->resolveAgentReference((string) $data['agent_name']);
                }
            } catch (InvalidArgumentException $exception) {
                $resolved = null;
                $errors[] = $exception->getMessage();
            }

            if ($resolved === null && $batchCode === null) {
                $errors[] = "代理商无法匹配：{$reference}";
                $row->update([
                    'errors' => array_values(array_unique($errors)),
                    'status' => ImportRowStatus::Error,
                ]);

                continue;
            }

            $code = $batchCode ?? $resolved->code;
            $data['agent_code'] = $code;
            $stats = $detailStats[$code] ?? [
                'total' => 0,
                'valid' => 0,
                'periods' => [],
                'period_stats' => [],
            ];
            $period = $this->settlementPeriod($data['settlement_period'] ?? null);
            $resolution = $row->resolution ?? [];

            if ($period === null && ($periodFromBounds = $this->monthFromDate($data['period_start'] ?? null)) !== null) {
                $period = $periodFromBounds;
                $data['settlement_period'] = $period;
                $resolution['settlement_period'] = [
                    'source' => 'period_bounds',
                    'value' => $period,
                    'warning' => '旧模板未提供结算周期，已复用结算日期推导的结算周期。',
                ];
            } elseif ($period === null && count($stats['periods']) === 1) {
                $period = (string) array_key_first($stats['periods']);
                $data['settlement_period'] = $period;
                [$data['period_start'], $data['period_end']] = $this->periodBounds($period);
                $resolution['settlement_period'] = [
                    'source' => 'detail_rows',
                    'value' => $period,
                    'warning' => '旧模板未提供结算周期，已根据唯一消费月份推导。',
                ];
            } elseif ($period === null) {
                $errors[] = "代理商 {$code} 的结算周期无法确定。";
            }

            $isZeroSummary = $this->isZeroSettlementSummary($data);
            $periodStats = $period === null
                ? ['total' => 0, 'valid' => 0]
                : ($stats['period_stats'][$period] ?? ['total' => 0, 'valid' => 0]);

            if ($period !== null && $periodStats['total'] > 0 && $periodStats['valid'] === 0) {
                $errors[] = "代理商 {$code} 的月结汇总无法校验。原因：该代理商 {$period} 月的月明细全部无效。";
            }

            $actual = $period === null ? null : ($aggregates[$code.'|'.$period] ?? null);
            if ($actual === null && $errors === []) {
                if ($isZeroSummary && $periodStats['total'] === 0) {
                    $actual = $this->zeroSettlementAggregate();
                    $resolution['aggregate'] = $actual;
                    $resolution['settlement_type'] = 'zero_consumption';
                } else {
                    $errors[] = "代理商 {$code} 的 {$period} 月结汇总无法校验。原因：没有找到对应消费月份的有效月明细。";
                }
            }

            if ($actual !== null) {
                foreach (['count' => 'customer_count', 'consumption_krw' => 'consumption_krw', 'commission_krw' => 'commission_krw'] as $actualKey => $sourceKey) {
                    if ((int) $actual[$actualKey] !== (int) ($data[$sourceKey] ?? 0)) {
                        $difference = (int) $data[$sourceKey] - (int) $actual[$actualKey];
                        $errors[] = "代理商 {$code} 的 {$period} 月结汇总与月明细不一致。月结汇总填写：{$data[$sourceKey]}；月明细计算结果：{$actual[$actualKey]}；差额：{$difference}；参与计算的明细行：".implode('、', $actual['source_rows']).'。';
                    }
                }
                $resolution['aggregate'] = $actual;
            }

            $row->update([
                'normalized_data' => $data,
                'errors' => $errors,
                'resolution' => $resolution,
                'status' => $errors === [] ? ImportRowStatus::Valid : ImportRowStatus::Error,
            ]);

            $periodStart = $this->cleanText($data['period_start'] ?? null);
            $periodEnd = $this->cleanText($data['period_end'] ?? null);
            if ($period !== null && $periodStart !== '' && $periodEnd !== '') {
                $resolvedAgentId = $resolved->id ?? $this->agents->resolveAgentId($code);
                $canonicalAgentKey = $resolvedAgentId !== null ? 'id:'.$resolvedAgentId : 'code:'.$code;
                $summaryGroups["{$canonicalAgentKey}|{$periodStart}|{$periodEnd}"][] = [
                    'row' => $row,
                    'code' => $code,
                    'period' => $period,
                ];
            }
        }

        foreach ($summaryGroups as $entries) {
            if (count($entries) < 2) {
                continue;
            }
            $locations = array_map(
                fn (array $entry): string => $this->formatImportRowLocation($entry['row']),
                $entries,
            );
            $rowIds = array_map(
                static fn (array $entry): int => (int) $entry['row']->id,
                $entries,
            );
            $locationText = implode('、', $locations);
            foreach ($entries as $entry) {
                /** @var ImportRow $dupRow */
                $dupRow = $entry['row'];
                $dupErrors = $dupRow->errors ?? [];
                $dupErrors[] = __('imports.errors.duplicate_settlement_summary', [
                    'agent_code' => $entry['code'],
                    'period' => $entry['period'],
                    'locations' => $locationText,
                ]);
                $dupResolution = $dupRow->resolution ?? [];
                $dupResolution['duplicate_settlement_summary'] = [
                    'locations' => $locations,
                    'row_ids' => $rowIds,
                ];
                $dupRow->update([
                    'errors' => array_values(array_unique($dupErrors)),
                    'resolution' => $dupResolution,
                    'status' => ImportRowStatus::Error,
                ]);
            }
        }
    }

    private function formatImportRowLocation(ImportRow $row): string
    {
        $fileName = $row->file->original_name ?? 'unknown';
        $sheetName = $row->sheet_name ?: __('imports.historical.tables.default_sheet');

        return "{$fileName} / {$sheetName} #{$row->source_row}";
    }

    /** @param array<string, string|null> $agentMap */
    private function addBatchAgentReference(array &$agentMap, string $reference, string $code): void
    {
        foreach ([$reference, $this->agentNameKey($reference)] as $key) {
            if ($key === '') {
                continue;
            }

            if (array_key_exists($key, $agentMap) && $agentMap[$key] !== $code) {
                $agentMap[$key] = null;

                continue;
            }

            $agentMap[$key] = $code;
        }
    }

    /** @param array<string, string|null> $agentMap */
    private function batchAgentCode(array $agentMap, string $reference): ?string
    {
        $codes = [];
        foreach ([$reference, $this->agentNameKey($reference)] as $key) {
            if (array_key_exists($key, $agentMap)) {
                if ($agentMap[$key] === null) {
                    throw new InvalidArgumentException("代理商匹配不唯一：{$reference}");
                }

                $codes[$agentMap[$key]] = true;
            }
        }

        if (count($codes) > 1) {
            throw new InvalidArgumentException("代理商匹配不唯一：{$reference}");
        }

        return $codes === [] ? null : (string) array_key_first($codes);
    }

    private function agentNameKey(string $value): string
    {
        $value = trim($value);
        if (class_exists(\Normalizer::class)) {
            $value = \Normalizer::normalize($value, \Normalizer::FORM_KC) ?: $value;
        }

        return strtoupper((string) preg_replace('/\s+/u', ' ', str_replace(['（', '）'], ['(', ')'], $value)));
    }

    private function monthFromDate(mixed $value): ?string
    {
        $value = $this->cleanText($value);

        return $value === '' ? null : CarbonImmutable::parse($value)->format('Y-m');
    }

    /** @param array<string, mixed> $data */
    private function isZeroSettlementSummary(array $data): bool
    {
        return (int) ($data['customer_count'] ?? 0) === 0
            && (int) ($data['consumption_krw'] ?? 0) === 0
            && (int) ($data['commission_krw'] ?? 0) === 0
            && (int) ($data['payout_cny_fen'] ?? 0) === 0;
    }

    /** @return array{count: int, consumption_krw: int, commission_krw: int, source_rows: array<int, int>} */
    private function zeroSettlementAggregate(): array
    {
        return [
            'count' => 0,
            'consumption_krw' => 0,
            'commission_krw' => 0,
            'source_rows' => [],
        ];
    }

    private function refreshBatchCounts(ImportBatch $batch): void
    {
        $counts = $batch->rows()
            ->select('status', DB::raw('COUNT(*) AS aggregate'))
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $valid = (int) ($counts[ImportRowStatus::Valid->value] ?? 0);
        $warnings = (int) ($counts[ImportRowStatus::Warning->value] ?? 0)
            + (int) ($counts[ImportRowStatus::DuplicateCandidate->value] ?? 0);
        $errors = (int) ($counts[ImportRowStatus::Error->value] ?? 0);

        $summary = $batch->summary ?? [];
        $summary['parser_version'] = self::PARSER_VERSION;
        $summary['profiles'] = $batch->rows()->selectRaw('profile, COUNT(*) AS count')->groupBy('profile')->pluck('count', 'profile');
        $fieldIssues = $batch->issues()->where('stage', 'field_validation');
        $fieldErrorIssues = (clone $fieldIssues)->where('severity', 'error');
        $fieldWarnings = (clone $fieldIssues)->where('severity', 'warning')->whereNotNull('import_row_id')->distinct()->count('import_row_id');
        $fieldErrors = (clone $fieldErrorIssues)->whereNotNull('import_row_id')->distinct()->count('import_row_id');
        $fieldIssueRows = (clone $fieldIssues)->whereNotNull('import_row_id')->distinct()->count('import_row_id');
        $summary['stages']['field_validation'] = [
            'status' => $fieldErrorIssues->exists() ? 'failed' : 'passed',
            'passed_rows' => max(0, $batch->rows()->count() - $fieldIssueRows),
            'warning_rows' => $fieldWarnings,
            'error_rows' => $fieldErrors,
        ];
        foreach (['normalization', 'relation_validation', 'summary_validation'] as $stage) {
            $issueCount = $batch->issues()->where('stage', $stage)->count();
            $summary['stages'][$stage] = [
                'status' => $issueCount > 0 ? 'failed' : 'passed',
                'issue_count' => $issueCount,
            ];
        }

        $batch->update([
            'total_rows' => $batch->rows()->count(),
            'valid_rows' => $valid,
            'warning_rows' => $warnings,
            'error_rows' => $errors,
            'status' => ($warnings + $errors) > 0
                ? ImportBatchStatus::NeedsReview
                : ImportBatchStatus::Validated,
            'summary' => $summary,
        ]);
    }

    /**
     * @param  array<string, string>  $values
     */
    private function containsHeader(array $values, string $needle): bool
    {
        return collect($values)->contains(fn (string $value): bool => str_contains($value, $needle));
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function isBlank(array $raw): bool
    {
        return collect($raw)->every(fn ($value): bool => $this->cleanText($value) === '');
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function isTemplateRow(array $raw): bool
    {
        return collect($raw)->contains(function ($value): bool {
            $text = $this->cleanText($value);

            return str_starts_with($text, '示例：') || str_contains($text, '#VALUE!');
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function institutionFromSheet(Spreadsheet $spreadsheet, string $sheetName, array $rows): ?string
    {
        if ($spreadsheet->getSheetCount() > 1 && $this->catalog->resolveInstitutionId($sheetName) !== null) {
            return $sheetName;
        }

        $firstRow = $rows[1] ?? [];
        $title = $this->cleanText($firstRow['A'] ?? array_values($firstRow)[0] ?? null);
        if (str_contains($title, '· 客户跟进表')) {
            return trim(strstr($title, '· 客户跟进表', true) ?: $title);
        }

        return $this->catalog->resolveInstitutionId($sheetName) !== null ? $sheetName : null;
    }

    private function cleanText(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        return trim(preg_replace('/\s+/u', ' ', (string) $value) ?? (string) $value);
    }

    private function normalizeCustomerCode(string $sourceCode): string
    {
        try {
            return $this->agents->normalizeCustomerCode($sourceCode);
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException(
                "无效客户编号：{$sourceCode}。客户编号应为“代理商编号-四位流水”，例如 SZ-JG-0001。",
            );
        }
    }

    /** @param array<string, mixed> $raw */
    private function requiredText(array $raw, string $key): string
    {
        $value = $this->text($raw, $key);
        if ($value === null) {
            throw new InvalidArgumentException("缺少必填字段：{$key}");
        }

        return $value;
    }

    /** @param array<string, mixed> $raw */
    private function text(array $raw, string $key): ?string
    {
        $value = $this->cleanText($raw[$key] ?? null);

        return $value === '' ? null : $value;
    }

    /** @param array<string, mixed> $raw */
    private function findValue(array $raw, string $partialHeader): mixed
    {
        foreach ($raw as $header => $value) {
            if (str_contains($header, $partialHeader)) {
                return $value;
            }
        }

        return null;
    }

    private function money(mixed $value): int
    {
        $text = str_replace([',', ' ', '₩'], '', $this->cleanText($value));
        if ($text === '') {
            return 0;
        }

        if (! is_numeric($text)) {
            throw new InvalidArgumentException("无效金额：{$value}");
        }

        $amount = BigDecimal::of($text)->toScale(0, RoundingMode::HalfUp)->toInt();
        if ($amount < 0) {
            throw new InvalidArgumentException('金额不能为负数。');
        }

        return $amount;
    }

    private function integer(mixed $value): int
    {
        return $this->money($value);
    }

    private function rateBps(mixed $value): int
    {
        $text = $this->cleanText($value);
        $basisPoints = str_contains($text, '%')
            ? BigDecimal::of(str_replace('%', '', $text))
                ->multipliedBy(100)
                ->toScale(0, RoundingMode::HalfUp)
                ->toInt()
            : BigDecimal::of($text)
                ->multipliedBy(10000)
                ->toScale(0, RoundingMode::HalfUp)
                ->toInt();

        if ($basisPoints < 0 || $basisPoints > 10000) {
            throw new InvalidArgumentException("无效推广费比例：{$value}");
        }

        return $basisPoints;
    }

    private function decimal(mixed $value): ?string
    {
        $text = str_replace(',', '', $this->cleanText($value));

        if ($text === '') {
            return null;
        }

        return (string) BigDecimal::of($text);
    }

    private function cnyFen(mixed $value): int
    {
        $text = str_replace([',', ' ', '¥', '￥'], '', $this->cleanText($value));
        if ($text === '') {
            return 0;
        }

        $amount = BigDecimal::of($text)
            ->multipliedBy(100)
            ->toScale(0, RoundingMode::HalfUp)
            ->toInt();

        if ($amount < 0) {
            throw new InvalidArgumentException('人民币金额不能为负数。');
        }

        return $amount;
    }

    private function settlementPeriod(mixed $value): ?string
    {
        $text = $this->cleanText($value);
        if ($text === '') {
            return null;
        }

        if (preg_match('/^(\d{4})[-\/.](\d{1,2})$/', $text, $matches) !== 1) {
            throw new InvalidArgumentException("无效结算周期：{$value}");
        }

        $month = (int) $matches[2];
        if ($month < 1 || $month > 12) {
            throw new InvalidArgumentException("无效结算周期：{$value}");
        }

        return sprintf('%04d-%02d', (int) $matches[1], $month);
    }

    /** @return array{string|null, string|null} */
    private function periodBounds(?string $period): array
    {
        if ($period === null) {
            return [null, null];
        }

        $month = CarbonImmutable::createFromFormat('!Y-m', $period);

        return [$month->startOfMonth()->format('Y-m-d'), $month->endOfMonth()->format('Y-m-d')];
    }

    /** @param array<string, mixed> $raw */
    private function actualConsumptionDate(array $raw): ?string
    {
        foreach (['实际消费日期', '消费日期', '实际施术日期', '施术日期'] as $header) {
            $value = $raw[$header] ?? null;
            $text = $this->cleanText($value);
            if ($text === '') {
                continue;
            }
            if (! is_numeric($value)) {
                $parsed = date_parse(str_replace(['年', '月', '日'], ['-', '-', ''], $text));
                if ($parsed['year'] === false || $parsed['month'] === false || $parsed['day'] === false
                    || $parsed['warning_count'] > 0 || $parsed['error_count'] > 0 || isset($parsed['relative'])) {
                    throw new InvalidArgumentException(__('data_import.actual_consumption_required'));
                }
            }

            return $this->date($value)?->toDateString();
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array{rate_bps: int|null, commission_krw: int|null}
     */
    private function historicalCommission(array $raw): array
    {
        $rate = $this->findValue($raw, '推广费比例');
        $amount = $this->findValue($raw, '推广费金额');

        return [
            'rate_bps' => $this->cleanText($rate) === '' ? null : $this->rateBps($rate),
            'commission_krw' => $this->cleanText($amount) === '' ? null : $this->money($amount),
        ];
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if ($value === null || $this->cleanText($value) === '') {
            return null;
        }

        if (is_numeric($value)) {
            return CarbonImmutable::instance(ExcelDate::excelToDateTimeObject((float) $value))->startOfDay();
        }

        try {
            return CarbonImmutable::parse(str_replace(['年', '月', '日'], ['-', '-', ''], $this->cleanText($value)))->startOfDay();
        } catch (Throwable) {
            throw new InvalidArgumentException("无效日期：{$value}");
        }
    }

    private function cooperationStatus(?string $value): string
    {
        return match (true) {
            $value !== null && str_contains($value, '暂停') => 'paused',
            $value !== null && str_contains($value, '终止') => 'terminated',
            default => 'active',
        };
    }

    public static function parseSettlementStatus(?string $value): string
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return 'draft';
        }
        $normalized = mb_strtolower((string) preg_replace('/\s+/u', ' ', $raw));

        return match ($normalized) {
            '已结清', '已付款', 'paid', 'settled' => 'paid',
            '已对账', 'reconciled' => 'reconciled',
            '草稿', 'draft' => 'draft',
            default => throw new InvalidArgumentException("结算状态“{$raw}”无法识别；请填写已结清、已对账、草稿或留空。"),
        };
    }

    private function settlementStatus(?string $value): string
    {
        return self::parseSettlementStatus($value);
    }

    private function nullableContractNumber(?string $value): ?string
    {
        return $value === null || str_contains($value, '待签') ? null : $value;
    }

    /**
     * @return array{contract_valid_from: string|null, contract_valid_until: string|null}
     */
    private function contractDates(?string $value): array
    {
        if ($value === null || preg_match('/(\d{4}-\d{2})\s*至\s*(\d{4}-\d{2})/', $value, $matches) !== 1) {
            return ['contract_valid_from' => null, 'contract_valid_until' => null];
        }

        return [
            'contract_valid_from' => CarbonImmutable::parse($matches[1].'-01')->format('Y-m-d'),
            'contract_valid_until' => CarbonImmutable::parse($matches[2].'-01')->endOfMonth()->format('Y-m-d'),
        ];
    }
}
