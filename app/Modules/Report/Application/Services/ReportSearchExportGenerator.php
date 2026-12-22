<?php

namespace App\Modules\Report\Application\Services;

use App\Infrastructure\Localization\SupportedLocale;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Report\Infrastructure\Models\ReportExport;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Throwable;

final readonly class ReportSearchExportGenerator
{
    public function __construct(private ReportSearch $search, private AccessContextResolver $access) {}

    public function generate(ReportExport $export): ReportExport
    {
        $snapshot = $export->criteria_snapshot['_access'] ?? null;
        abort_unless(is_array($snapshot) && ($snapshot['user_id'] ?? null) === (int) $export->created_by, 403);
        $current = $this->access->fromSnapshot($snapshot);
        $current->authorize('reports.export.create');
        $current->authorize('reports.query');
        $export->update([
            'status' => 'generating',
            'failure_reason' => null,
            'failure_reason_key' => null,
            'failure_reason_parameters' => null,
        ]);
        /** @var array<string, mixed> $criteria */
        $criteria = $export->criteria_snapshot;
        $accessSnapshot = $criteria['_access'] ?? null;
        unset($criteria['_access']);
        $context = is_array($accessSnapshot)
            ? $this->access->fromSnapshot($accessSnapshot)
            : throw new AuthorizationException('Missing export access snapshot.');

        return $this->access->using($context, fn (): ReportExport => $this->generateInContext($export, $criteria));
    }

    /** @param array<string, mixed> $criteria */
    private function generateInContext(ReportExport $export, array $criteria): ReportExport
    {
        $locale = SupportedLocale::fromCandidate($criteria['_locale'] ?? null) ?? SupportedLocale::default();
        unset($criteria['_locale']);
        $previousLocale = App::getLocale();
        App::setLocale($locale->value);
        $spreadsheet = null;
        $absolutePath = null;
        try {
            $query = $this->search->queryData($criteria);
            if ($this->search->countFor($query) > max(1, (int) config('reporting.max_export_rows', 50000))) {
                throw new RuntimeException(__('search.page.exports.failure_reasons.too_many_rows'));
            }

            $rows = $this->search->rowsFor($query);
            $contract = $this->search->contractFor($query);
            $spreadsheet = new Spreadsheet;
            $disk = Storage::disk('local');
            $path = "reports/exports/{$export->created_by}/{$export->id}.xlsx";
            $absolutePath = $disk->path($path);
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->fromArray([
                [
                    __('search.page.results.headers.occurred_on'),
                    __('search.page.results.headers.created_at'),
                    __('search.page.results.headers.completed_at'),
                    __('search.page.results.headers.customer'),
                    __('search.page.results.headers.agent'),
                    __('search.page.results.headers.project'),
                    __('search.page.results.headers.institution'),
                    __('search.page.results.headers.translator'),
                    __('search.page.results.headers.amount'),
                ],
            ]);
            foreach ($rows as $index => $row) {
                $sheet->fromArray([[
                    $row['occurred_on'],
                    $row['created_at'],
                    $row['completed_at'],
                    $row['customer'],
                    $row['agent'],
                    $row['project'],
                    $row['institution'],
                    $row['translator'],
                    $row['amount_krw'],
                ]], null, 'A'.($index + 2));
            }
            foreach (range('A', 'I') as $column) {
                $sheet->getColumnDimension($column)->setAutoSize(true);
            }

            $directory = dirname($absolutePath);
            $disk->makeDirectory(dirname($path));
            if (! is_dir($directory) || ! is_writable($directory)) {
                throw new RuntimeException(__('search.page.exports.failure_reasons.directory_unwritable'));
            }

            (new Xlsx($spreadsheet))->save($absolutePath);
            if (! is_file($absolutePath)) {
                throw new RuntimeException(__('search.page.exports.failure_reasons.file_missing'));
            }

            $sha256 = hash_file('sha256', $absolutePath);
            if ($sha256 === false) {
                throw new RuntimeException(__('search.page.exports.failure_reasons.checksum_failed'));
            }

            $export->update([
                'status' => 'completed',
                'path' => $path,
                'sha256' => $sha256,
                'generated_at' => now(),
                'data_snapshot' => [
                    '_export_meta' => [
                        'date_field' => $contract['date_field'],
                        'date_contract_version' => $contract['date_contract_version'],
                        'timezone' => $contract['timezone'],
                        'locale' => $locale->value,
                    ],
                    '_authorization_manifest' => ['orders' => array_map('intval', array_column($rows, 'id')), 'customers' => []],
                ],
            ]);

            return $export->refresh();
        } catch (Throwable $exception) {
            if (is_string($absolutePath) && is_file($absolutePath)) {
                @unlink($absolutePath);
            }

            throw $exception;
        } finally {
            $spreadsheet?->disconnectWorksheets();
            App::setLocale($previousLocale);
        }
    }
}
