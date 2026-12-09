<?php

namespace App\Modules\Report\Jobs;

use App\Modules\Report\Application\Services\ReportSearchExportGenerator;
use App\Modules\Report\Infrastructure\Models\ReportExport;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

final class GenerateReportExport implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 300];

    public function __construct(public string $exportId) {}

    public function handle(ReportSearchExportGenerator $generator): void
    {
        $export = ReportExport::query()->findOrFail($this->exportId);
        if ($export->expires_at->isPast()) {
            $export->update(['status' => 'expired']);

            return;
        }
        try {
            $generator->generate($export);
        } catch (AuthorizationException|HttpException $exception) {
            $export->update(['status' => 'failed', 'failure_reason_key' => 'permissions.export_revoked', 'failure_reason_parameters' => []]);
        }
    }

    public function failed(Throwable $exception): void
    {
        report($exception);
        ReportExport::query()->whereKey($this->exportId)->update([
            'status' => 'failed',
            'failure_reason_key' => 'search.page.exports.failure_reasons.unexpected',
            'failure_reason_parameters' => json_encode([], JSON_THROW_ON_ERROR),
        ]);
    }
}
