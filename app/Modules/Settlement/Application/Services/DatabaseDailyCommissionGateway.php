<?php

namespace App\Modules\Settlement\Application\Services;

use App\Infrastructure\Concurrency\SettlementPeriodLock;
use App\Infrastructure\Reporting\ReportDataVersion;
use App\Modules\Agent\Application\Contracts\AgentCommissionContextReader;
use App\Modules\Agent\Application\Data\AgentCommissionContextData;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Settlement\Application\Contracts\DailyCommissionGateway;
use App\Modules\Settlement\Application\Data\CompletedOrderCommissionCorrectionData;
use App\Modules\Settlement\Application\Data\CompletedOrderCommissionData;
use App\Modules\Settlement\Application\Data\RestoreAgentOrderCommissionData;
use App\Modules\Settlement\Infrastructure\Models\AgentCommissionOverride;
use App\Modules\Settlement\Infrastructure\Models\CommissionRule;
use App\Modules\Settlement\Infrastructure\Models\OrderCommission;
use App\Modules\Settlement\Infrastructure\Models\SettlementAdjustment;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final readonly class DatabaseDailyCommissionGateway implements DailyCommissionGateway
{
    public function __construct(
        private AgentCommissionContextReader $agents,
        private AuditRecorder $audit,
    ) {}

    public function recordForCompletedOrder(CompletedOrderCommissionData $data): int
    {
        return DB::transaction(function () use ($data): int {
            // Serialize with settlement generation/refresh and other order writes
            // for the same agent + consumption month before reading or creating
            // the commission snapshot. Re-acquiring a key already held by an
            // outer order transaction is a no-op in PostgreSQL.
            SettlementPeriodLock::lockScopes(SettlementPeriodLock::scopesForDates($data->agentId, [$data->completedOn]));
            $existingId = OrderCommission::query()->where('order_id', $data->orderId)->value('id');
            if ($existingId !== null) {
                return (int) $existingId;
            }

            $resolved = $this->resolveRateForOrder($data->agentId, $data->institutionId, $data->completedOn);
            $context = $resolved['context'];
            $rateBps = $resolved['rate_bps'];
            $commissionAmount = BigDecimal::of($data->orderAmountKrw)
                ->multipliedBy($rateBps)
                ->dividedBy(10000, 0, RoundingMode::HalfUp)
                ->toInt();

            $commission = OrderCommission::query()->firstOrCreate(
                ['order_id' => $data->orderId],
                [
                    'agent_id' => $data->agentId,
                    'rate_bps' => $rateBps,
                    'amount_krw' => $commissionAmount,
                    'rule_snapshot' => [
                        'agent' => [
                            'id' => $context->agentId,
                            'code' => $context->agentCode,
                            'name' => $context->agentName,
                        ],
                        'policy_system' => [
                            'id' => $context->policySystemId,
                            'name' => $context->policySystemName,
                        ],
                        'policy_grade' => [
                            'id' => $context->policyGradeId,
                            'name' => $context->policyGradeName,
                            'assignment_id' => $context->assignmentId,
                            'effective_month' => $context->effectiveMonth->format('Y-m-d'),
                        ],
                        'institution_id' => $data->institutionId,
                        'rule_source' => $resolved['rule_source'],
                        'rule_id' => $resolved['rule_id'],
                        'rule_effective_month' => $resolved['effective_month'],
                        'rate_bps' => $rateBps,
                        'order_amount_krw' => $data->orderAmountKrw,
                        'commission_amount_krw' => $commissionAmount,
                        'calculated_at' => now()->toIso8601String(),
                    ],
                    'override_reason' => $resolved['override_reason'],
                ],
            );

            if ($commission->wasRecentlyCreated) {
                $this->audit->record(
                    description: '推广费已核算',
                    properties: $commission->rule_snapshot,
                    causerId: $data->actorId,
                    subject: $commission,
                    logName: 'commission',
                    event: 'calculated',
                    ipAddress: $data->ipAddress,
                );
                ReportDataVersion::bumpAfterCommit();
            }

            return (int) $commission->id;
        });
    }

    public function previewForOrder(int $agentId, int $institutionId, CarbonImmutable $occurredOn): array
    {
        $resolved = $this->resolveRateForOrder($agentId, $institutionId, $occurredOn);
        $context = $resolved['context'];

        return [
            'agent_name' => $context->agentName,
            'grade_name' => $context->policyGradeName,
            'rate_bps' => $resolved['rate_bps'],
            'effective_month' => $resolved['effective_month'],
            'rule_source' => $resolved['rule_source'],
            'rule_id' => $resolved['rule_id'],
        ];
    }

    public function correctForCompletedOrder(CompletedOrderCommissionCorrectionData $data): array
    {
        $result = DB::transaction(function () use ($data): array {
            // Lock both the old month (read from the order row before the caller
            // updates occurred_on) and the new month in sorted order before
            // taking the commission row lock.
            $this->lockOrderCommissionScope($data->orderId, $data->agentId, [$data->occurredOn]);
            $commission = OrderCommission::query()
                ->where('order_id', $data->orderId)
                ->lockForUpdate()
                ->first();
            if ($commission === null) {
                throw new DomainException(__('settlements.errors.commission_snapshot_invalid'));
            }
            if (DB::table('settlement_items')->where('order_commission_id', $commission->id)->exists()) {
                throw new DomainException(__('settlements.errors.order_in_settlement'));
            }
            $this->assertNoLockedLateCase($data->orderId, (int) $commission->id);

            $snapshot = $this->validatedSnapshot(
                $commission,
                $data->agentId,
                $data->institutionId,
                $data->currentOrderAmountKrw,
            );
            $resolved = $data->occurredOnChanged
                ? $this->resolveRateForOrder($data->agentId, $data->institutionId, $data->occurredOn)
                : null;
            $context = $resolved['context'] ?? null;
            $rateBps = (int) ($resolved['rate_bps'] ?? $snapshot['rate_bps']);
            $ruleSource = (string) ($resolved['rule_source'] ?? ($snapshot['rule_source'] ?? $snapshot['source']));
            $ruleId = $resolved['rule_id'] ?? ($snapshot['rule_id'] ?? null);
            $effectiveMonth = $resolved['effective_month'] ?? ($snapshot['rule_effective_month'] ?? null);
            $commissionAmount = $this->commissionAmount($data->newOrderAmountKrw, $rateBps);
            $after = [
                'order_amount_krw' => $data->newOrderAmountKrw,
                'commission_amount_krw' => $commissionAmount,
                'rate_bps' => $rateBps,
                'rule_source' => $ruleSource,
                'rule_id' => $ruleId,
                'rule_effective_month' => $effectiveMonth,
            ];
            $correction = [
                'basis' => $data->occurredOnChanged ? 'matched_effective_rule' : 'confirmed_snapshot',
                'occurred_on' => $data->occurredOn->toDateString(),
                'reason' => trim($data->reason),
                'actor_id' => $data->actorId,
                'corrected_at' => now()->toIso8601String(),
                'before' => [
                    'order_amount_krw' => (int) $snapshot['order_amount_krw'],
                    'commission_amount_krw' => (int) $snapshot['commission_amount_krw'],
                    'rate_bps' => (int) $snapshot['rate_bps'],
                    'rule_source' => (string) $snapshot['rule_source'],
                    'rule_id' => $snapshot['rule_id'] ?? null,
                    'rule_effective_month' => $snapshot['rule_effective_month'] ?? null,
                ],
                'after' => $after,
            ];
            $history = is_array($snapshot['corrections'] ?? null) ? $snapshot['corrections'] : [];
            $ruleSnapshot = [
                ...$snapshot,
                ...$after,
                'rule_effective_month' => $effectiveMonth,
                'commission_amount_krw' => $commissionAmount,
                'corrections' => [...$history, $correction],
                'last_correction_basis' => $correction['basis'],
            ];
            if ($context !== null) {
                $ruleSnapshot['agent'] = [
                    'id' => $context->agentId,
                    'code' => $context->agentCode,
                    'name' => $context->agentName,
                ];
                $ruleSnapshot['policy_system'] = [
                    'id' => $context->policySystemId,
                    'name' => $context->policySystemName,
                ];
                $ruleSnapshot['policy_grade'] = [
                    'id' => $context->policyGradeId,
                    'name' => $context->policyGradeName,
                    'assignment_id' => $context->assignmentId,
                    'effective_month' => $context->effectiveMonth->format('Y-m-d'),
                ];
                $ruleSnapshot['override_reason'] = $resolved['override_reason'];
            }

            $commission->update([
                'rate_bps' => $rateBps,
                'amount_krw' => $commissionAmount,
                'rule_snapshot' => $ruleSnapshot,
            ]);
            $this->audit->record(
                description: __('settlements.audit.commission_corrected'),
                properties: $correction,
                causerId: $data->actorId,
                subject: $commission,
                logName: 'commission',
                event: 'corrected',
                ipAddress: $data->ipAddress,
            );

            return [
                'rate_bps' => $rateBps,
                'commission_krw' => $commissionAmount,
                'rule_source' => $ruleSource,
                'rule_id' => $ruleId,
                'effective_month' => $effectiveMonth,
            ];
        }, 3);

        ReportDataVersion::bumpAfterCommit();

        return $result;
    }

    public function restoreForCompletedOrder(RestoreAgentOrderCommissionData $data): int
    {
        $attempt = 0;
        while (true) {
            try {
                $commissionId = DB::transaction(function () use ($data): int {
                    // The restored order row may already carry the new occurred_on;
                    // the Order-side transaction also holds the previous month's
                    // key when the date changed. Lock every month we can observe
                    // before taking the commission row lock.
                    $this->lockOrderCommissionScope($data->orderId, $data->agentId, [$data->occurredOn]);
                    $existing = OrderCommission::query()
                        ->where('order_id', $data->orderId)
                        ->lockForUpdate()
                        ->first();
                    if ($existing !== null) {
                        return $this->validateExistingRestoredCommission($existing, $data);
                    }

                    $this->assertNoSettlementReferences($data->orderId, null);
                    $prepared = $this->prepareRestoredAgentSnapshot($data);

                    $commission = OrderCommission::query()->create([
                        'order_id' => $data->orderId,
                        'agent_id' => $data->agentId,
                        'rate_bps' => $prepared['rate_bps'],
                        'amount_krw' => $prepared['commission_amount_krw'],
                        'rule_snapshot' => $prepared['snapshot'],
                        'override_reason' => $prepared['override_reason'],
                    ]);

                    $this->audit->record(
                        description: __('settlements.audit.commission_restored'),
                        properties: [
                            'order_id' => $data->orderId,
                            'before' => [
                                'rate_bps' => $data->originalRateBps,
                                'order_amount_krw' => $data->originalOrderAmountKrw,
                                'commission_amount_krw' => $data->originalCommissionAmountKrw,
                                'rule_snapshot_available' => $data->ruleSnapshot !== null && $data->ruleSnapshot !== [],
                            ],
                            'after' => [
                                'commission_id' => (int) $commission->id,
                                'rate_bps' => $prepared['rate_bps'],
                                'order_amount_krw' => $data->orderAmountKrw,
                                'commission_amount_krw' => $prepared['commission_amount_krw'],
                                'rule_source' => $prepared['snapshot']['rule_source'] ?? null,
                                'rule_id' => $prepared['snapshot']['rule_id'] ?? null,
                                'rule_effective_month' => $prepared['snapshot']['rule_effective_month'] ?? null,
                                'occurred_on' => $data->occurredOn->toDateString(),
                            ],
                            'occurred_on' => $data->occurredOn->toDateString(),
                            'occurred_on_changed' => $data->occurredOnChanged,
                            'restore_basis' => $prepared['basis'],
                            'restored_at' => $prepared['restored_at'],
                            'reason' => $prepared['reason'],
                            'actor_id' => $data->actorId,
                        ],
                        causerId: $data->actorId,
                        subject: $commission,
                        logName: 'commission',
                        event: 'restored',
                        ipAddress: $data->ipAddress,
                    );

                    return (int) $commission->id;
                }, 3);

                ReportDataVersion::bumpAfterCommit();

                return $commissionId;
            } catch (QueryException $exception) {
                if ($attempt >= 1 || ! $this->isUniqueViolation($exception)) {
                    throw $exception;
                }
                // A concurrent restore created the row first; retry once to validate
                // the existing snapshot against the same restore target.
                $attempt++;
            }
        }
    }

    /** @return array{context: AgentCommissionContextData, rate_bps: int, rule_source: string, rule_id: int, effective_month: string, override_reason: string|null} */
    private function resolveRateForOrder(int $agentId, int $institutionId, CarbonImmutable $occurredOn): array
    {
        $context = $this->agents->forMonth($agentId, $occurredOn);
        $override = AgentCommissionOverride::query()
            ->where('agent_id', $agentId)
            ->where(function ($query) use ($institutionId): void {
                $query->where('institution_id', $institutionId)->orWhereNull('institution_id');
            })
            ->whereDate('effective_from', '<=', $occurredOn)
            ->where(function ($query) use ($occurredOn): void {
                $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', $occurredOn);
            })
            ->orderByRaw('institution_id IS NULL')
            ->latest('effective_from')
            ->latest('id')
            ->first();
        $rule = null;
        if ($override === null) {
            $rule = CommissionRule::query()
                ->where('policy_grade_id', $context->policyGradeId)
                ->where('institution_id', $institutionId)
                ->where('is_active', true)
                ->whereDate('effective_month', '<=', $occurredOn->startOfMonth())
                ->latest('effective_month')
                ->latest('id')
                ->first();
        }
        if ($override === null && $rule === null) {
            throw new DomainException(__('settlements.errors.commission_rate_missing'));
        }
        if ($override !== null) {
            return [
                'context' => $context,
                'rate_bps' => (int) $override->rate_bps,
                'rule_source' => $override->institution_id === null ? 'agent_global_override' : 'agent_institution_override',
                'rule_id' => (int) $override->id,
                'effective_month' => $override->effective_from->startOfMonth()->format('Y-m-d'),
                'override_reason' => $override->reason,
            ];
        }

        return [
            'context' => $context,
            'rate_bps' => (int) $rule->rate_bps,
            'rule_source' => 'grade_institution_rule',
            'rule_id' => (int) $rule->id,
            'effective_month' => $rule->effective_month->format('Y-m-d'),
            'override_reason' => null,
        ];
    }

    /**
     * @return array{
     *     snapshot: array<string, mixed>,
     *     override_reason: string|null,
     *     rate_bps: int,
     *     commission_amount_krw: int,
     *     restored_at: string,
     *     reason: string,
     *     basis: string
     * }
     */
    private function prepareRestoredAgentSnapshot(RestoreAgentOrderCommissionData $data): array
    {
        $restoredAt = now()->toIso8601String();
        $reason = trim($data->reason);
        $metadata = [
            'restored_at' => $restoredAt,
            'restore_reason' => $reason,
            'replaced_order_amount_krw' => $data->originalOrderAmountKrw,
            'replaced_commission_amount_krw' => $data->originalCommissionAmountKrw,
            'original_rate_bps' => $data->originalRateBps,
            'original_order_amount_krw' => $data->originalOrderAmountKrw,
            'original_commission_amount_krw' => $data->originalCommissionAmountKrw,
        ];

        if ($data->occurredOnChanged) {
            $resolved = $this->resolveRateForOrder($data->agentId, $data->institutionId, $data->occurredOn);
            $context = $resolved['context'];
            $rateBps = (int) $resolved['rate_bps'];
            $commissionAmount = $this->commissionAmount($data->orderAmountKrw, $rateBps);

            return [
                'snapshot' => [
                    'agent' => [
                        'id' => $context->agentId,
                        'code' => $context->agentCode,
                        'name' => $context->agentName,
                    ],
                    'policy_system' => [
                        'id' => $context->policySystemId,
                        'name' => $context->policySystemName,
                    ],
                    'policy_grade' => [
                        'id' => $context->policyGradeId,
                        'name' => $context->policyGradeName,
                        'assignment_id' => $context->assignmentId,
                        'effective_month' => $context->effectiveMonth->format('Y-m-d'),
                    ],
                    'institution_id' => $data->institutionId,
                    'rule_source' => $resolved['rule_source'],
                    'rule_id' => $resolved['rule_id'],
                    'rule_effective_month' => $resolved['effective_month'],
                    'rate_bps' => $rateBps,
                    'order_amount_krw' => $data->orderAmountKrw,
                    'commission_amount_krw' => $commissionAmount,
                    'calculated_at' => $restoredAt,
                    ...$metadata,
                    'restore_basis' => 'matched_effective_rule',
                    'restored_occurred_on' => $data->occurredOn->toDateString(),
                ],
                'override_reason' => $resolved['override_reason'],
                'rate_bps' => $rateBps,
                'commission_amount_krw' => $commissionAmount,
                'restored_at' => $restoredAt,
                'reason' => $reason,
                'basis' => 'matched_effective_rule',
            ];
        }

        $normalized = $this->validatedOriginalAgentSnapshot($data);
        $rateBps = $data->originalRateBps;
        $commissionAmount = $this->commissionAmount($data->orderAmountKrw, $rateBps);
        $snapshot = [
            ...$normalized,
            'order_amount_krw' => $data->orderAmountKrw,
            'commission_amount_krw' => $commissionAmount,
            'rate_bps' => $rateBps,
            ...$metadata,
            'restore_basis' => 'confirmed_snapshot',
        ];
        if ($data->originalOrderAmountKrw !== $data->orderAmountKrw) {
            $history = is_array($normalized['corrections'] ?? null) ? $normalized['corrections'] : [];
            $snapshot['corrections'] = [
                ...$history,
                [
                    'basis' => 'restored_with_confirmed_snapshot',
                    'occurred_on' => $data->occurredOn->toDateString(),
                    'reason' => $reason,
                    'actor_id' => $data->actorId,
                    'corrected_at' => $restoredAt,
                    'before' => [
                        'order_amount_krw' => $data->originalOrderAmountKrw,
                        'commission_amount_krw' => $data->originalCommissionAmountKrw,
                        'rate_bps' => $rateBps,
                    ],
                    'after' => [
                        'order_amount_krw' => $data->orderAmountKrw,
                        'commission_amount_krw' => $commissionAmount,
                        'rate_bps' => $rateBps,
                    ],
                ],
            ];
            $snapshot['last_correction_basis'] = 'restored_with_confirmed_snapshot';
        }

        $overrideReason = $data->overrideReason === null ? null : trim($data->overrideReason);

        return [
            'snapshot' => $snapshot,
            'override_reason' => $overrideReason === '' ? null : $overrideReason,
            'rate_bps' => $rateBps,
            'commission_amount_krw' => $commissionAmount,
            'restored_at' => $restoredAt,
            'reason' => $reason,
            'basis' => 'confirmed_snapshot',
        ];
    }

    private function validateExistingRestoredCommission(OrderCommission $commission, RestoreAgentOrderCommissionData $data): int
    {
        if ((int) $commission->order_id !== $data->orderId) {
            throw new DomainException(__('settlements.errors.commission_snapshot_invalid'));
        }

        $snapshot = $this->validatedSnapshot(
            $commission,
            $data->agentId,
            $data->institutionId,
            $data->orderAmountKrw,
            allowLegacyIntdiv: true,
        );

        if ($data->occurredOnChanged) {
            $resolved = $this->resolveRateForOrder($data->agentId, $data->institutionId, $data->occurredOn);
            $expectedRate = (int) $resolved['rate_bps'];
            $expectedCommission = $this->commissionAmount($data->orderAmountKrw, $expectedRate);
            if ((int) $commission->rate_bps !== $expectedRate
                || (int) $commission->amount_krw !== $expectedCommission
                || (int) $snapshot['rate_bps'] !== $expectedRate
                || (int) $snapshot['commission_amount_krw'] !== $expectedCommission) {
                throw new DomainException(__('settlements.errors.commission_snapshot_invalid'));
            }
        } elseif ((int) $commission->rate_bps !== $data->originalRateBps
            || ! $this->commissionMatches($data->orderAmountKrw, $data->originalRateBps, (int) $commission->amount_krw, true)) {
            throw new DomainException(__('settlements.errors.commission_snapshot_invalid'));
        }

        return (int) $commission->id;
    }

    /** @return array<string, mixed> */
    private function validatedOriginalAgentSnapshot(RestoreAgentOrderCommissionData $data): array
    {
        $invalid = static fn (): DomainException => new DomainException(__('settlements.errors.commission_snapshot_invalid'));
        $snapshot = $data->ruleSnapshot;
        if (! is_array($snapshot) || $snapshot === []) {
            throw $invalid();
        }
        $rateBps = $data->originalRateBps;
        if ($rateBps < 0 || $rateBps > 10000
            || $data->originalOrderAmountKrw < 0
            || $data->originalCommissionAmountKrw < 0) {
            throw $invalid();
        }

        $ruleSource = $snapshot['rule_source'] ?? ($snapshot['source'] ?? null);
        $ruleId = $snapshot['rule_id'] ?? null;
        $effectiveMonth = $snapshot['rule_effective_month'] ?? null;
        $historicalImport = $ruleSource === 'historical_import';
        if (! is_string($ruleSource)
            || $ruleSource === ''
            || (! $historicalImport && (! is_numeric($ruleId) || (int) $ruleId < 1))
            || (! $historicalImport && (! is_string($effectiveMonth) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $effectiveMonth)))
            || ! is_numeric($snapshot['rate_bps'] ?? null)
            || (int) $snapshot['rate_bps'] !== $rateBps
            || (array_key_exists('order_amount_krw', $snapshot) && $snapshot['order_amount_krw'] !== null
                && (! is_numeric($snapshot['order_amount_krw']) || (int) $snapshot['order_amount_krw'] !== $data->originalOrderAmountKrw))
            || (array_key_exists('commission_amount_krw', $snapshot) && $snapshot['commission_amount_krw'] !== null
                && (! is_numeric($snapshot['commission_amount_krw']) || (int) $snapshot['commission_amount_krw'] !== $data->originalCommissionAmountKrw))
            || (data_get($snapshot, 'institution_id') !== null && (int) data_get($snapshot, 'institution_id') !== $data->institutionId)
            || ! $this->commissionMatches($data->originalOrderAmountKrw, $rateBps, $data->originalCommissionAmountKrw)) {
            throw $invalid();
        }

        return [
            ...$snapshot,
            'order_amount_krw' => $data->originalOrderAmountKrw,
            'commission_amount_krw' => $data->originalCommissionAmountKrw,
            'rate_bps' => $rateBps,
            'rule_source' => (string) $ruleSource,
            'rule_id' => is_numeric($ruleId) ? (int) $ruleId : null,
            'rule_effective_month' => is_string($effectiveMonth) ? $effectiveMonth : null,
        ];
    }

    private function assertNoSettlementReferences(int $orderId, ?int $orderCommissionId): void
    {
        $hasItems = DB::table('settlement_items as item')
            ->join('order_commissions as commission', 'commission.id', '=', 'item.order_commission_id')
            ->where('commission.order_id', $orderId)
            ->exists();
        $hasAdjustments = SettlementAdjustment::query()
            ->where(function ($query) use ($orderId, $orderCommissionId): void {
                $query->where('source_order_id', $orderId);
                if ($orderCommissionId !== null) {
                    $query->orWhere('order_commission_id', $orderCommissionId);
                }
            })
            ->exists();

        if ($hasItems || $hasAdjustments) {
            throw new DomainException(__('settlements.errors.order_in_settlement'));
        }
        $this->assertNoLockedLateCase($orderId, $orderCommissionId);
    }

    private function assertNoLockedLateCase(int $orderId, ?int $orderCommissionId): void
    {
        $exists = DB::table('settlement_late_cases')
            ->where(function ($query) use ($orderId, $orderCommissionId): void {
                $query->where('source_order_id', $orderId);
                if ($orderCommissionId !== null) {
                    $query->orWhere('order_commission_id', $orderCommissionId);
                }
            })
            ->whereIn('status', ['awaiting_target', 'posted', 'offline_paid'])
            ->exists();
        if ($exists) {
            throw new DomainException(__('settlements.late.errors.order_locked'));
        }
    }

    /** @return array<string, mixed> */
    private function validatedSnapshot(OrderCommission $commission, int $agentId, int $institutionId, int $currentOrderAmountKrw, bool $allowLegacyIntdiv = false): array
    {
        $snapshot = (array) $commission->rule_snapshot;
        $rateBps = $snapshot['rate_bps'] ?? null;
        $orderAmount = $snapshot['order_amount_krw'] ?? $currentOrderAmountKrw;
        $commissionAmount = $snapshot['commission_amount_krw'] ?? $commission->amount_krw;
        $ruleSource = $snapshot['rule_source'] ?? ($snapshot['source'] ?? null);
        $ruleId = $snapshot['rule_id'] ?? null;
        $effectiveMonth = $snapshot['rule_effective_month'] ?? null;
        $historicalImport = $ruleSource === 'historical_import';

        if (! is_numeric($rateBps)
            || ! is_numeric($orderAmount)
            || ! is_numeric($commissionAmount)
            || ! is_string($ruleSource)
            || $ruleSource === ''
            || (! $historicalImport && (! is_numeric($ruleId) || (int) $ruleId < 1))
            || (! $historicalImport && (! is_string($effectiveMonth) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $effectiveMonth)))
            || (int) $commission->agent_id !== $agentId
            || (data_get($snapshot, 'institution_id') !== null && (int) data_get($snapshot, 'institution_id') !== $institutionId)
            || (int) $rateBps !== (int) $commission->rate_bps
            || (int) $orderAmount !== $currentOrderAmountKrw
            || (int) $commissionAmount !== (int) $commission->amount_krw
            || ! $this->commissionMatches((int) $orderAmount, (int) $rateBps, (int) $commissionAmount, $allowLegacyIntdiv)) {
            throw new DomainException(__('settlements.errors.commission_snapshot_invalid'));
        }

        return [
            ...$snapshot,
            'order_amount_krw' => (int) $orderAmount,
            'commission_amount_krw' => (int) $commissionAmount,
            'rate_bps' => (int) $rateBps,
            'rule_source' => (string) $ruleSource,
            'rule_id' => is_numeric($ruleId) ? (int) $ruleId : null,
            'rule_effective_month' => is_string($effectiveMonth) ? $effectiveMonth : null,
        ];
    }

    private function commissionAmount(int $orderAmountKrw, int $rateBps): int
    {
        return BigDecimal::of($orderAmountKrw)
            ->multipliedBy($rateBps)
            ->dividedBy(10000, 0, RoundingMode::HalfUp)
            ->toInt();
    }

    private function legacyCommissionAmount(int $orderAmountKrw, int $rateBps): int
    {
        $product = $orderAmountKrw * $rateBps;

        return (int) (($product - ($product % 10000)) / 10000);
    }

    private function commissionMatches(int $orderAmountKrw, int $rateBps, int $commissionAmountKrw, bool $allowLegacyIntdiv = false): bool
    {
        return $this->commissionAmount($orderAmountKrw, $rateBps) === $commissionAmountKrw
            || ($allowLegacyIntdiv && $this->legacyCommissionAmount($orderAmountKrw, $rateBps) === $commissionAmountKrw);
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return (string) $exception->getCode() === '23505'
            || str_contains($exception->getMessage(), 'SQLSTATE[23505]')
            || str_contains($exception->getMessage(), 'order_commissions_order_id_unique');
    }

    public function rollbackForOrder(int $orderId): void
    {
        $deleted = DB::transaction(function () use ($orderId): bool {
            // Discover the agent + consumption month from the order row before
            // locking the commission row, so a concurrent settlement generation
            // for that month cannot miss the rollback.
            $this->lockOrderCommissionScope($orderId, null, []);
            $commission = OrderCommission::query()
                ->where('order_id', $orderId)
                ->lockForUpdate()
                ->first();
            if ($commission === null) {
                return false;
            }

            $this->assertNoSettlementReferences($orderId, (int) $commission->id);
            $commission->delete();

            return true;
        }, 3);

        if ($deleted) {
            ReportDataVersion::bumpAfterCommit();
        }
    }

    /**
     * Acquire the shared agent + consumption-month advisory mutex before any
     * commission row lock. The non-locking order pre-read only discovers scope
     * keys (the current occurred_on month plus any explicitly supplied month);
     * authoritative checks still happen after the row locks.
     *
     * @param  list<CarbonImmutable>  $dates
     * @return list<string> the normalized lock keys acquired
     */
    private function lockOrderCommissionScope(int $orderId, ?int $agentId, array $dates): array
    {
        $order = DB::table('orders')->where('id', $orderId)->first(['agent_id', 'occurred_on']);
        $resolvedAgentId = $agentId ?? ($order?->agent_id === null ? null : (int) $order->agent_id);
        if ($resolvedAgentId === null || $resolvedAgentId < 1) {
            return [];
        }
        $dates = [...$dates];
        if ($order?->occurred_on !== null && $order->occurred_on !== '') {
            $dates[] = (string) $order->occurred_on;
        }
        if ($dates === []) {
            return [];
        }

        return SettlementPeriodLock::lockScopes(SettlementPeriodLock::scopesForDates($resolvedAgentId, $dates));
    }
}
