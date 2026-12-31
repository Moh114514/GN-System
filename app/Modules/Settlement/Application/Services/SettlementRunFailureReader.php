<?php

namespace App\Modules\Settlement\Application\Services;

use App\Modules\Agent\Application\Contracts\AgentReferenceReader;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Settlement\Application\Data\SettlementRunFailureData;
use App\Modules\Settlement\Infrastructure\Models\SettlementRun;

final readonly class SettlementRunFailureReader
{
    public function __construct(private AgentReferenceReader $agents) {}

    /** @return array<int, SettlementRunFailureData> */
    public function read(SettlementRun $run, string $permission = 'settlements.exceptions.view'): array
    {
        $allowed = $this->allowedAgents($permission);
        $members = $run->members()->where('outcome', 'failed')->when($allowed !== null, fn ($q) => $q->whereIn('agent_id', $allowed ?? []))->get();
        if ($members->isNotEmpty()) {
            $agentIds = $members->pluck('agent_id')->map(static fn ($id): int => (int) $id)->all();
            $agents = $this->agents->agentsByIds($agentIds);
            $failures = [];
            foreach ($members as $member) {
                $agent = $agents[(int) $member->agent_id] ?? null;
                $failures[] = new SettlementRunFailureData(
                    agentId: (int) $member->agent_id,
                    agentCode: $agent['code'] ?? __('settlements.failure_fallbacks.agent_code'),
                    agentName: $agent['name'] ?? __('settlements.failure_fallbacks.agent_name'),
                    reason: $this->reason([
                        'message_key' => $member->error_message_key,
                        'parameters' => $member->error_parameters ?? [],
                    ]),
                );
            }

            return $failures;
        }

        $agentIds = [];
        foreach (array_keys($run->errors ?? []) as $rawAgentId) {
            $agentId = (int) $rawAgentId;
            if ($agentId > 0 && ($allowed === null || in_array($agentId, $allowed, true))) {
                $agentIds[] = $agentId;
            }
        }
        $agents = $this->agents->agentsByIds(array_values(array_unique($agentIds)));
        $failures = [];
        foreach ($run->errors ?? [] as $agentId => $reason) {
            $agentId = (int) $agentId;
            if ($agentId <= 0 || ($allowed !== null && ! in_array($agentId, $allowed, true))) {
                continue;
            }
            $agent = $agents[$agentId] ?? null;
            $failures[] = new SettlementRunFailureData(
                agentId: $agentId,
                agentCode: $agent['code'] ?? __('settlements.failure_fallbacks.agent_code'),
                agentName: $agent['name'] ?? __('settlements.failure_fallbacks.agent_name'),
                reason: $this->reason($reason),
            );
        }

        return $failures;
    }

    public function scopedRun(SettlementRun $run): SettlementRun
    {
        $allowed = $this->allowedAgents('settlements.exceptions.view');
        if ($allowed === null) {
            return $run;
        }
        $members = $run->members()->whereIn('agent_id', $allowed)->get();
        $legacyErrors = array_filter($run->errors ?? [], fn ($key): bool => in_array((int) $key, $allowed, true), ARRAY_FILTER_USE_KEY);
        abort_if($members->isEmpty() && $legacyErrors === [], 404);
        $result = clone $run;
        $result->total_agents = $members->isEmpty() ? count($legacyErrors) : $members->count();
        $result->processed_agents = $members->where('outcome', 'generated')->count();
        $result->existing_agents = $members->where('outcome', 'existing')->count();
        $result->failed_agents = $members->isEmpty() ? count($legacyErrors) : $members->where('outcome', 'failed')->count();
        $result->errors = $legacyErrors;
        $result->status = $result->failed_agents > 0 ? 'partial_failed' : 'completed';

        return $result;
    }

    /** @return list<int>|null */
    private function allowedAgents(string $permission): ?array
    {
        if (! in_array($permission, ['settlements.exceptions.view', 'settlements.exceptions.download'], true)) {
            throw new \InvalidArgumentException('Unknown failure report operation.');
        }
        $context = app(AccessContextResolver::class)->current();
        $context->authorize($permission);
        if ($context->isSuperAdmin() || ($context->hasScope($permission, 'organization_read') && $context->hasScope('settlements.view', 'organization_read'))) {
            return null;
        }

        return array_values(array_filter($context->agentIds, fn (int $id): bool => $context->canAccess($permission, agentId: $id)));
    }

    private function reason(mixed $reason): string
    {
        if (is_array($reason) && in_array($reason['message_key'] ?? null, [
            'settlements.failure_reasons.missing_commission_snapshot',
            'settlements.failure_reasons.agent_policy_missing',
            'settlements.failure_reasons.existing_settlement',
            'settlements.failure_reasons.business_rule',
            'settlements.failure_reasons.unexpected',
            'permissions.task_revoked',
        ], true)) {
            return __($reason['message_key'], is_array($reason['parameters'] ?? null) ? $reason['parameters'] : []);
        }
        if (! is_string($reason)) {
            return __('settlements.failure_reasons.legacy_unknown');
        }
        $legacy = (string) $reason;
        if (preg_match('/^已完成订单\s*(\d+)\s*缺少推广费快照。?$/u', $legacy, $matches) === 1) {
            return __('settlements.failure_reasons.missing_commission_snapshot', ['order_id' => $matches[1]]);
        }
        if ($legacy === '代理商在当月没有生效政策等级。') {
            return __('settlements.failure_reasons.agent_policy_missing');
        }
        if (preg_match('/^系统处理失败，请联系管理员并提供参考编号：(.+?)。?$/u', $legacy, $matches) === 1) {
            return __('settlements.failure_reasons.unexpected', ['reference' => $matches[1]]);
        }

        return __('settlements.failure_reasons.legacy_unknown');
    }
}
