<?php

namespace App\Modules\Order\Console;

use App\Modules\Order\Application\Services\OrderRecoveryInspector;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;

final class InspectOrderRecoveryCommand extends Command
{
    protected $signature = 'orders:inspect-recovery
        {--order= : Order ID to inspect (read-only)}
        {--json : Output the report as JSON}';

    protected $description = 'Read-only inspection of an order rollback/recovery candidate';

    public function handle(OrderRecoveryInspector $inspector): int
    {
        $raw = $this->option('order');
        if (! is_string($raw) || ! ctype_digit(trim($raw)) || (int) trim($raw) < 1) {
            $this->error('A positive --order ID is required.');

            return self::FAILURE;
        }

        try {
            $report = $inspector->inspect((int) trim($raw));
        } catch (ModelNotFoundException) {
            $this->error('Order not found.');

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->info('Read-only inspection; no orders, snapshots, audit rows, caches or files were modified.');
        $this->line('classification: '.$report['classification']);
        $this->line('next_step: '.$report['next_step']);
        $this->line('order: #'.$report['order']['id'].' status='.$report['order']['status'].' record_status='.$report['order']['record_status'].' version='.$report['order']['version']);
        $this->line('candidate: occurred_on='.($report['candidate']['occurred_on'] ?? '—').' source='.($report['candidate']['occurred_on_source'] ?? '—').' completed_at='.($report['candidate']['completed_at'] ?? '—').' provenance='.($report['candidate']['provenance'] ?? '—'));
        $this->line('snapshot: available='.($report['snapshot']['available'] ? 'yes' : 'no').' operation_id='.($report['snapshot']['operation_id'] ?? '—'));
        $this->line('missing_fields: '.($report['missing_fields'] === [] ? 'none' : implode(', ', $report['missing_fields'])));
        $this->line('blocking_reasons: '.($report['blocking_reasons'] === [] ? 'none' : implode(', ', $report['blocking_reasons'])));
        $this->line('related_orders: '.($report['related_orders'] === [] ? 'none' : implode(', ', array_map('strval', $report['related_orders']))));
        $this->line('rollback_events: '.count($report['history']['events']).' total; latest_rollback='.(($report['history']['latest_rollback']['occurred_at'] ?? null) ?? '—'));

        return self::SUCCESS;
    }
}
