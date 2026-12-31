<?php

namespace App\Modules\Settlement\Application\Services;

use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Settlement\Infrastructure\Models\SettlementUpdatePreview;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Issues short-lived, actor-bound preview credentials for explicit batch
 * settlement writes. Credential rows are never financial facts.
 */
final readonly class SettlementUpdatePreviewService
{
    public function __construct(
        private SettlementReconciliationService $reconciliation,
        private AccessContextResolver $access,
    ) {}

    /**
     * @param  list<int|string>  $agentIds
     * @return array<string, mixed>
     */
    public function previewSelection(string $periodEnd, ?string $runId, array $agentIds, string $action): array
    {
        $context = $this->access->current();
        $context->authorize('settlements.view');
        if ($context->userId === null) {
            throw new AuthorizationException('A manual settlement preview requires an employee.');
        }
        if (! in_array($action, ['refresh', 'supplement', 'link'], true)) {
            throw new DomainException(__('settlements.reconciliation.errors.invalid_action'));
        }
        $requested = array_values(array_unique(array_filter(array_map('intval', $agentIds), static fn (int $id): bool => $id > 0)));
        sort($requested);
        if ($requested === []) {
            throw new DomainException(__('settlements.reconciliation.errors.selection_empty'));
        }

        $inspection = $this->reconciliation->inspectPeriod($periodEnd, $runId);
        $byAgent = [];
        foreach ($inspection['rows'] as $row) {
            $byAgent[(int) $row['agent_id']] = $row;
        }
        $selected = [];
        foreach ($requested as $agentId) {
            if (! isset($byAgent[$agentId])) {
                throw new AuthorizationException('Selection is outside the visible settlement scope.');
            }
            $row = $byAgent[$agentId];
            if ($action === 'refresh') {
                if (! in_array($row['action'], ['refresh', 'historical_refresh'], true)) {
                    throw new DomainException(__('settlements.reconciliation.errors.selection_not_actionable', ['agent_id' => $agentId]));
                }
                if (($row['can']['refresh'] ?? false) !== true) {
                    throw new AuthorizationException('Missing permission: settlements.refresh');
                }
                if (count($requested) > 1 && ($row['can']['refresh_batch'] ?? false) !== true) {
                    throw new AuthorizationException('Missing permission: settlements.refresh.batch');
                }
            } elseif ($action === 'supplement') {
                if ($row['action'] !== 'supplement') {
                    throw new DomainException(__('settlements.reconciliation.errors.selection_not_actionable', ['agent_id' => $agentId]));
                }
                if (($row['can']['supplement'] ?? false) !== true) {
                    throw new AuthorizationException('Missing permission: settlements.runs.supplement');
                }
            } else {
                if ($row['action'] !== 'link') {
                    throw new DomainException(__('settlements.reconciliation.errors.selection_not_actionable', ['agent_id' => $agentId]));
                }
                if (($row['can']['link'] ?? false) !== true) {
                    throw new AuthorizationException('Missing permission: settlements.runs.supplement');
                }
            }
            if (($row['projected_outcome_hash'] ?? null) === null) {
                throw new DomainException(__('settlements.reconciliation.errors.selection_not_actionable', ['agent_id' => $agentId]));
            }
            $selected[] = $row;
        }

        $ttl = max(1, (int) config('settlements.preview_ttl_minutes', 30));
        $expiresAt = CarbonImmutable::now()->addMinutes($ttl);
        $rows = [];
        $reasons = [];
        $adjustmentIds = [];
        $downstream = [];
        $sumConsumption = 0;
        $sumCommission = 0;
        $sumNetConsumption = 0;
        $sumNetCommission = 0;
        $totalsComputable = true;
        foreach ($selected as $row) {
            $token = bin2hex(random_bytes(32));
            $payload = [
                'fingerprint_version' => SettlementRowInspector::FINGERPRINT_VERSION,
                'row' => $row,
                'requires_confirmation' => (bool) $row['requires_confirm'],
                'confirm_reasons' => $row['confirm_reasons'],
                'action_category' => $action,
                'issued_at' => CarbonImmutable::now()->toIso8601String(),
            ];
            SettlementUpdatePreview::query()->create([
                'token' => $token,
                'actor_id' => (int) $context->userId,
                'action' => $action,
                'period_start' => $inspection['period_start'],
                'period_end' => $inspection['period_end'],
                'agent_id' => (int) $row['agent_id'],
                'settlement_id' => $row['settlement']['id'] ?? null,
                'settlement_run_id' => $inspection['run_id'],
                'before_hash' => $row['input_hash'],
                'after_hash' => $row['projected_outcome_hash'],
                'payload' => $payload,
                'expires_at' => $expiresAt,
            ]);
            $requiresConfirmation = (bool) $row['requires_confirm'];
            foreach ($row['confirm_reasons'] as $reason) {
                $reasons[] = $reason;
            }
            if ($action !== 'link') {
                if ($row['net_change_consumption_krw'] === null || $row['net_change_commission_krw'] === null) {
                    $totalsComputable = false;
                } else {
                    $sumNetConsumption += (int) $row['net_change_consumption_krw'];
                    $sumNetCommission += (int) $row['net_change_commission_krw'];
                }
                if ($row['after']['consumption_krw'] !== null && $row['after']['commission_krw'] !== null) {
                    $sumConsumption += (int) $row['after']['consumption_krw'];
                    $sumCommission += (int) $row['after']['commission_krw'];
                } else {
                    $totalsComputable = false;
                }
            }
            foreach ($row['after']['to_claim_adjustments'] ?? [] as $entry) {
                $adjustmentIds[] = (int) $entry['id'];
            }
            $carry = $row['carry'];
            if (($carry['target_settlement_id'] ?? null) !== null) {
                $downstream[] = [
                    'agent_id' => (int) $row['agent_id'],
                    'source_settlement_id' => $row['settlement']['id'] ?? null,
                    'target_settlement_id' => (int) $carry['target_settlement_id'],
                    'target_status' => $carry['target_status'] ?? null,
                    'target_locked' => (bool) ($carry['target_locked'] ?? false),
                    'before_delta_krw' => (int) $carry['commission_delta_krw'],
                    'after_delta_krw' => (int) ($carry['outcome_projected']['commission_delta_krw'] ?? 0),
                ];
            }
            $rows[] = [
                'agent_id' => (int) $row['agent_id'],
                'token' => $token,
                'requires_confirmation' => $requiresConfirmation,
                'confirm_reasons' => $row['confirm_reasons'],
                'row' => $row,
            ];
        }

        return [
            'period_start' => $inspection['period_start'],
            'period_end' => $inspection['period_end'],
            'run_id' => $inspection['run_id'],
            'action' => $action,
            'fingerprint_version' => SettlementRowInspector::FINGERPRINT_VERSION,
            'actor_id' => (int) $context->userId,
            'expires_at' => $expiresAt->toIso8601String(),
            'requires_confirmation' => $reasons !== [],
            'confirm_reasons' => array_values(array_unique($reasons)),
            'rows' => $rows,
            'totals' => [
                'after_consumption_krw' => $action === 'link' ? 0 : ($totalsComputable ? $sumConsumption : null),
                'after_commission_krw' => $action === 'link' ? 0 : ($totalsComputable ? $sumCommission : null),
                'net_change_consumption_krw' => $action === 'link' ? 0 : ($totalsComputable ? $sumNetConsumption : null),
                'net_change_commission_krw' => $action === 'link' ? 0 : ($totalsComputable ? $sumNetCommission : null),
            ],
            'adjustment_ids' => array_values(array_unique($adjustmentIds)),
            'downstream' => $downstream,
        ];
    }
}
