<?php

namespace App\Modules\Settlement\Presentation\Http;

use App\Modules\Settlement\Application\Services\SettlementPermissionAccess;
use App\Modules\Settlement\Application\Services\SettlementReconciliationService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

final readonly class SettlementReconciliationExportController
{
    public function __construct(
        private SettlementPermissionAccess $access,
        private SettlementReconciliationService $reconciliation,
    ) {}

    public function __invoke(Request $request): StreamedResponse
    {
        $this->access->authorize('settlements.view');
        abort_unless($this->access->allows('settlements.reconciliation.export'), 403);
        $periodEnd = trim((string) $request->query('period_end', ''));
        $runId = $request->query('run_id');
        $runId = is_string($runId) && $runId !== '' ? $runId : null;
        $inspection = $this->reconciliation->inspectPeriod($periodEnd, $runId);
        $filename = __('settlements.reconciliation.export.filename', [
            'start' => $inspection['period_start'],
            'end' => $inspection['period_end'],
        ]);
        $headers = [
            __('settlements.reconciliation.columns.agent'),
            __('settlements.reconciliation.columns.action'),
            __('settlements.reconciliation.columns.before_orders'),
            __('settlements.reconciliation.columns.after_orders'),
            __('settlements.reconciliation.columns.before_consumption'),
            __('settlements.reconciliation.columns.after_consumption'),
            __('settlements.reconciliation.columns.before_commission'),
            __('settlements.reconciliation.columns.after_commission'),
            __('settlements.reconciliation.columns.adjustments'),
            __('settlements.reconciliation.columns.net_change_consumption'),
            __('settlements.reconciliation.columns.net_change_commission'),
            __('settlements.reconciliation.columns.status'),
            __('settlements.reconciliation.detail.issues'),
            __('settlements.reconciliation.detail.added_orders'),
            __('settlements.reconciliation.detail.removed_orders'),
            __('settlements.reconciliation.detail.to_claim'),
        ];

        return response()->streamDownload(function () use ($inspection, $headers): void {
            $out = fopen('php://output', 'wb');
            if ($out === false) {
                return;
            }
            fputcsv($out, $headers);
            foreach ($inspection['rows'] as $row) {
                fputcsv($out, [
                    $row['agent']['code'].' '.$row['agent']['name'],
                    __($row['action_label_key']),
                    $row['before']['order_count'],
                    $row['after']['order_count'],
                    $row['before']['consumption_krw'],
                    $row['after']['consumption_krw'] ?? '',
                    $row['before']['commission_krw'],
                    $row['after']['commission_krw'] ?? '',
                    $row['after']['adjustment_count'],
                    $row['net_change_consumption_krw'] ?? '',
                    $row['net_change_commission_krw'] ?? '',
                    $row['settlement']['status'] ?? ($row['run']['status'] ?? ''),
                    implode('; ', array_map(static fn (array $issue): string => __($issue['message_key'], $issue['parameters'] ?? []), $row['issues'])),
                    implode(',', $row['added_order_ids']),
                    implode(',', $row['removed_order_ids']),
                    implode(',', array_map(static fn (array $a): string => (string) $a['id'], $row['after']['to_claim_adjustments'])),
                ]);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
