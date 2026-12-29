<?php

namespace App\Modules\Settlement\Presentation\Http;

use App\Modules\Settlement\Application\Services\SettlementCoverageReader;
use App\Modules\Settlement\Application\Services\SettlementPermissionAccess;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

final readonly class SettlementLateExportController
{
    private const CLASSIFICATIONS = [
        'covered',
        'covered_corrected',
        'uncovered_candidate',
        'case_exists',
        'offline_paid',
        'source_conflict',
        'manual_review',
        'reverse_anomaly',
        'already_posted',
    ];

    public function __construct(
        private SettlementPermissionAccess $access,
        private SettlementCoverageReader $coverage,
    ) {}

    public function __invoke(Request $request): StreamedResponse
    {
        $this->access->authorize('settlements.view');
        abort_unless($this->access->allows('settlements.reconciliation.export'), 403);
        $periodEnd = trim((string) $request->query('period_end', ''));
        $classification = trim((string) $request->query('classification', ''));
        if ($classification !== '' && $classification !== 'all') {
            abort_unless(in_array($classification, self::CLASSIFICATIONS, true), 422);
        } else {
            $classification = '';
        }
        $inspection = $this->coverage->inspectPeriod($periodEnd);
        $rows = $inspection['rows'];
        if ($classification !== '') {
            $rows = array_values(array_filter($rows, static fn (array $row): bool => (string) $row['classification'] === $classification));
        }
        $filename = __('settlements.late.export.filename', [
            'start' => $inspection['period_start'],
            'end' => $inspection['period_end'],
        ]);
        $headers = [
            __('settlements.late.export.columns.agent'),
            __('settlements.late.export.columns.source_order_id'),
            __('settlements.late.export.columns.source_period_start'),
            __('settlements.late.export.columns.source_period_end'),
            __('settlements.late.export.columns.occurred_on'),
            __('settlements.late.export.columns.consumption_krw'),
            __('settlements.late.export.columns.commission_krw'),
            __('settlements.late.export.columns.classification'),
            __('settlements.late.export.columns.case_id'),
            __('settlements.late.export.columns.case_status'),
            __('settlements.late.export.columns.case_revision'),
            __('settlements.late.export.columns.progress_label'),
            __('settlements.late.export.columns.progress_state'),
            __('settlements.late.export.columns.pending_consumption_krw'),
            __('settlements.late.export.columns.pending_commission_krw'),
            __('settlements.late.export.columns.posted_unsettled_consumption_krw'),
            __('settlements.late.export.columns.posted_unsettled_commission_krw'),
            __('settlements.late.export.columns.settled_consumption_krw'),
            __('settlements.late.export.columns.settled_commission_krw'),
            __('settlements.late.export.columns.target_items'),
            __('settlements.late.export.columns.anomaly_codes'),
            __('settlements.late.export.columns.evidence_issues'),
        ];

        return response()->streamDownload(function () use ($rows, $headers, $inspection): void {
            $out = fopen('php://output', 'wb');
            if ($out === false) {
                return;
            }
            fputcsv($out, $headers);
            foreach ($rows as $row) {
                $case = is_array($row['case'] ?? null) ? $row['case'] : null;
                $progress = is_array($case['posting_progress'] ?? null) ? $case['posting_progress'] : null;
                $progressLabel = '';
                if ($case !== null) {
                    $progressLabel = $progress !== null
                        ? __((string) $progress['label_key'])
                        : __('settlements.late.statuses.'.(string) $case['derived_status']);
                }
                $targetItems = '';
                $anomalyCodes = '';
                if ($progress !== null) {
                    $targetItems = implode(';', array_map(static function (array $item): string {
                        $period = $item['target_period_start'] !== null && $item['target_period_end'] !== null
                            ? $item['target_period_start'].'~'.$item['target_period_end']
                            : '';

                        return implode('|', [
                            (string) $item['revision'],
                            (string) $item['kind'],
                            $item['target_settlement_id'] === null ? '' : (string) $item['target_settlement_id'],
                            $period,
                            $item['target_status'] === null ? '' : (string) $item['target_status'],
                            (string) $item['state'],
                            (string) $item['consumption_delta_krw'],
                            (string) $item['commission_delta_krw'],
                        ]);
                    }, $progress['items']));
                    $anomalyCodes = implode(';', array_map(static fn (array $anomaly): string => (string) $anomaly['code'], $progress['anomalies']));
                }
                $pending = is_array($progress['pending_net'] ?? null) ? $progress['pending_net'] : null;
                $postedUnsettled = is_array($progress['posted_unsettled_net'] ?? null) ? $progress['posted_unsettled_net'] : null;
                $settled = is_array($progress['settled_net'] ?? null) ? $progress['settled_net'] : null;
                fputcsv($out, [
                    $row['agent']['code'].' '.$row['agent']['name'],
                    (string) $row['order_id'],
                    $inspection['period_start'],
                    $inspection['period_end'],
                    $row['occurred_on'] ?? '',
                    $row['amount_krw'] ?? '',
                    $row['commission_krw'] ?? '',
                    __('settlements.late.classification.'.(string) $row['classification']),
                    $case === null ? '' : (string) $case['id'],
                    $case === null ? '' : (string) $case['status'],
                    $case === null ? '' : (string) $case['revision'],
                    $progressLabel,
                    $progress === null ? '' : (string) $progress['state'],
                    $pending === null ? '' : (string) $pending['consumption_krw'],
                    $pending === null ? '' : (string) $pending['commission_krw'],
                    $postedUnsettled === null ? '' : (string) $postedUnsettled['consumption_krw'],
                    $postedUnsettled === null ? '' : (string) $postedUnsettled['commission_krw'],
                    $settled === null ? '' : (string) $settled['consumption_krw'],
                    $settled === null ? '' : (string) $settled['commission_krw'],
                    $targetItems,
                    $anomalyCodes,
                    implode('; ', array_map(static fn (mixed $issue): string => __('settlements.late.coverage_issues.'.(string) $issue), array_values((array) ($row['issues'] ?? [])))),
                ]);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
