<?php

namespace App\Modules\Settlement\Application\Services;

use App\Infrastructure\Reporting\ReportDataVersion;
use App\Infrastructure\Time\BusinessClock;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Data\AccessContext;
use App\Modules\Settlement\Application\Contracts\PaidOrderCorrectionGateway;
use App\Modules\Settlement\Application\Data\PaidOrderCorrectionData;
use App\Modules\Settlement\Infrastructure\Models\Settlement;
use App\Modules\Settlement\Infrastructure\Models\SettlementAdjustment;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final readonly class DatabasePaidOrderCorrectionGateway implements PaidOrderCorrectionGateway
{
    public function __construct(
        private BusinessClock $clock,
        private AccessContextResolver $access,
    ) {}

    public function record(PaidOrderCorrectionData $data): void
    {
        $context = $this->access->current();
        $context->authorize('settlements.paid_orders.correct');
        abort_unless($context->isSuperAdmin(), 403);
        abort_unless($context->userId === $data->actorId, 403);
        $context->authorizeResource(
            AccessContext::businessPrefix($data->sourceType).'.orders.correct',
            $data->customerOwnerId,
            $data->agentId,
        );
        $context->authorizeResource('settlements.paid_orders.correct', $data->customerOwnerId, $data->agentId);
        $created = false;
        try {
            DB::transaction(function () use ($data, &$created): void {
                $existing = SettlementAdjustment::query()
                    ->where('adjustment_key', $data->correctionKey)
                    ->first();
                if ($existing !== null) {
                    $this->assertSameAdjustment($existing, $data);

                    return;
                }
                $settlement = Settlement::query()->lockForUpdate()->findOrFail($data->originalSettlementId);
                if (! in_array((string) $settlement->status, ['settled', 'paid', 'reconciled'], true)) {
                    abort(409);
                }
                // Re-check after waiting on the settlement lock: a concurrent retry
                // with the same key may have committed while this transaction waited.
                $existing = SettlementAdjustment::query()
                    ->where('adjustment_key', $data->correctionKey)
                    ->first();
                if ($existing !== null) {
                    $this->assertSameAdjustment($existing, $data);

                    return;
                }
                $previousCorrection = SettlementAdjustment::query()
                    ->where('source_order_id', $data->orderId)
                    ->where('kind', 'paid_order_correction')
                    ->whereNotNull('original_settlement_id')
                    ->latest('id')
                    ->first();
                $previousCommission = $previousCorrection === null
                    ? $data->oldCommissionKrw
                    : (int) data_get($previousCorrection->snapshot, 'after.commission_krw', $data->oldCommissionKrw);
                $previousRate = $previousCorrection === null
                    ? $data->oldRateBps
                    : (int) data_get($previousCorrection->snapshot, 'after.rate_bps', $data->oldRateBps);

                $commissionDelta = $data->newCommissionKrw - $previousCommission;
                $consumptionDelta = $data->newAmountKrw - $data->oldAmountKrw;
                if ($commissionDelta === 0 && $consumptionDelta === 0) {
                    return;
                }

                SettlementAdjustment::query()->create([
                    'agent_id' => $data->agentId,
                    'source_order_id' => $data->orderId,
                    'order_commission_id' => $data->orderCommissionId,
                    'original_settlement_id' => $data->originalSettlementId,
                    'target_settlement_id' => null,
                    'adjustment_key' => $data->correctionKey,
                    'kind' => 'paid_order_correction',
                    'eligible_period_start' => $this->clock->now()->startOfMonth()->toDateString(),
                    'consumption_delta_krw' => $consumptionDelta,
                    'commission_delta_krw' => $commissionDelta,
                    'reason' => trim($data->reason),
                    'created_by' => $data->actorId,
                    'snapshot' => [
                        'order_id' => $data->orderId,
                        'original_settlement_id' => $data->originalSettlementId,
                        'actor_id' => $data->actorId,
                        'before' => [
                            'occurred_on' => $data->oldOccurredOn->toDateString(),
                            'amount_krw' => $data->oldAmountKrw,
                            'commission_krw' => $previousCommission,
                            'rate_bps' => $previousRate,
                            'rule_source' => $data->oldRuleSource,
                            'rule_id' => $data->oldRuleId,
                            'rule_effective_month' => $data->oldEffectiveMonth,
                        ],
                        'after' => [
                            'occurred_on' => $data->newOccurredOn->toDateString(),
                            'amount_krw' => $data->newAmountKrw,
                            'commission_krw' => $data->newCommissionKrw,
                            'rate_bps' => $data->newRateBps,
                            'rule_source' => $data->newRuleSource,
                            'rule_id' => $data->newRuleId,
                            'rule_effective_month' => $data->newEffectiveMonth,
                        ],
                    ],
                ]);
                $created = true;
            }, 3);
        } catch (QueryException $exception) {
            if (! $this->isUniqueViolation($exception)) {
                throw $exception;
            }
            $existing = SettlementAdjustment::query()
                ->where('adjustment_key', $data->correctionKey)
                ->first();
            if ($existing === null) {
                throw $exception;
            }
            $this->assertSameAdjustment($existing, $data);

            return;
        }

        if ($created) {
            ReportDataVersion::bumpAfterCommit();
        }
    }

    private function assertSameAdjustment(SettlementAdjustment $existing, PaidOrderCorrectionData $data): void
    {
        $sameResult = (int) data_get($existing->snapshot, 'after.amount_krw') === $data->newAmountKrw
            && (int) data_get($existing->snapshot, 'after.commission_krw') === $data->newCommissionKrw
            && (int) data_get($existing->snapshot, 'after.rate_bps') === $data->newRateBps
            && data_get($existing->snapshot, 'after.rule_source') === $data->newRuleSource
            && (int) data_get($existing->snapshot, 'after.rule_id', 0) === (int) ($data->newRuleId ?? 0)
            && data_get($existing->snapshot, 'after.rule_effective_month') === $data->newEffectiveMonth
            && (string) data_get($existing->snapshot, 'after.occurred_on') === $data->newOccurredOn->toDateString()
            && (string) $existing->reason === trim($data->reason);
        if (! $sameResult) {
            abort(409);
        }
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return (string) $exception->getCode() === '23505'
            || str_contains($exception->getMessage(), 'SQLSTATE[23505]')
            || str_contains($exception->getMessage(), 'settlement_adjustments_adjustment_key_unique');
    }
}
