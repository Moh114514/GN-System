<?php

namespace App\Modules\Auth\Console;

use App\Modules\Auth\Application\Services\BusinessGroupAssignmentDiagnostics;
use Illuminate\Console\Command;
use Throwable;

final class BusinessGroupDiagnosticsCommand extends Command
{
    protected $signature = 'app:business-group-diagnostics';

    protected $description = 'Count future business group assignments and assignment anomalies without modifying data';

    public function handle(BusinessGroupAssignmentDiagnostics $diagnostics): int
    {
        try {
            $report = $diagnostics->scan();
            $this->line(json_encode($report, JSON_THROW_ON_ERROR));
        } catch (Throwable) {
            // Database exceptions may include SQL and bindings. Never print a partial report.
            $this->line('{"errors":{"scan_failed":1}}');

            return self::FAILURE;
        }

        return array_sum($report['anomalies']) > 0 ? self::FAILURE : self::SUCCESS;
    }
}
