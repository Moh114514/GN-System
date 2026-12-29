<?php

namespace App\Modules\Settlement\Application\Services;

use App\Infrastructure\Time\BusinessClock;
use App\Modules\Agent\Application\Contracts\AgentReferenceReader;
use App\Modules\Agent\Application\Contracts\SettlementAgentGateway;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Data\AccessContext;
use App\Modules\Order\Application\Data\SettlementPeriodOrderFactData;
use App\Modules\Settlement\Domain\SettlementDueDate;
use App\Modules\Settlement\Infrastructure\Models\OrderCommission;
use App\Modules\Settlement\Infrastructure\Models\Settlement;
use App\Modules\Settlement\Infrastructure\Models\SettlementAdjustment;
use App\Modules\Settlement\Infrastructure\Models\SettlementRun;
use App\Modules\Settlement\Infrastructure\Models\SettlementRunMember;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Pure row builder for monthly reconciliation: classifies integrity, compares
 * per-order and adjustment facts, and produces stable preview fingerprints.
 */
final readonly class SettlementRowInspector
{
    public function __construct(
        private SettlementAgentGateway $agents,
        private AgentReferenceReader $agentReferences,
        private SettlementRunReconciler $reconciler,
        private SettlementPeriodCalculator $periods,
        private BusinessClock $clock,
        private AccessContextResolver $access,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function buildRow(int $agentId, CarbonImmutable $periodStart, CarbonImmutable $periodEnd, ?SettlementRun $run, array $data): array
    {
        $context = $this->access->current();
        $settlement = $data['exact_settlement_by_agent'][$agentId] ?? null;
        $settlement = $settlement instanceof Settlement ? $settlement : null;
        $settlementId = $settlement === null ? null : (int) $settlement->id;
        $member = $data['members_by_agent'][$agentId] ?? null;
        $member = $member instanceof SettlementRunMember ? $member : null;
        $itemsRaw = $settlementId === null ? [] : ($data['items_by_settlement'][$settlementId] ?? []);
        /** @var Collection<int, object> $items */
        $items = collect(is_array($itemsRaw) ? $itemsRaw : []);
        /** @var array<int, OrderCommission> $commissionsById */
        $commissionsById = is_array($data['commissions_by_id'] ?? null) ? $data['commissions_by_id'] : [];
        /** @var array<int, OrderCommission> $commissionsByOrder */
        $commissionsByOrder = is_array($data['commissions_by_order'] ?? null) ? $data['commissions_by_order'] : [];
        $ordersRaw = $data['orders_by_agent'][$agentId] ?? [];
        /** @var Collection<int, SettlementPeriodOrderFactData> $orders */
        $orders = collect(is_array($ordersRaw) ? $ordersRaw : []);
        $adjustmentsRaw = $data['adjustments_by_agent'][$agentId] ?? [];
        /** @var Collection<int, SettlementAdjustment> $agentAdjustments */
        $agentAdjustments = collect(is_array($adjustmentsRaw) ? $adjustmentsRaw : []);
        $issues = [];
        $addIssue = function (string $code, array $parameters = [], ?string $messageKey = null) use (&$issues): void {
            $issues[] = [
                'code' => $code,
                'message_key' => $messageKey ?? 'settlements.reconciliation.issues.'.$code,
                'parameters' => $parameters,
            ];
        };

        $validOrders = $orders->filter(static fn (SettlementPeriodOrderFactData $order): bool => $order->qualifiesForAgentSettlement())
            ->sortBy(static fn (SettlementPeriodOrderFactData $order): string => ($order->occurredOn?->toDateString() ?? '').'|'.str_pad((string) $order->orderId, 12, '0', STR_PAD_LEFT))
            ->values();
        $ordersById = [];
        foreach ($orders as $orderFact) {
            $ordersById[$orderFact->orderId] = $orderFact;
        }

        $historicalImportDraft = $settlement !== null
            && $settlement->status === 'draft'
            && $settlement->generation_status === 'not_applicable'
            && $settlement->settlement_run_id === null
            && $settlement->import_batch_id !== null
            && data_get($settlement->snapshot, 'source') === 'historical_import';

        $memberMismatch = $this->memberMismatch($settlement, $member, $run, $data);
        if ($memberMismatch !== null) {
            $addIssue($memberMismatch['code'], $memberMismatch['parameters']);
        }

        // ----- Stored before facts -----
        [$beforeOrders, $storedSnapshotAdjs] = $this->beforeFacts(
            $agentId, $settlement, $items, $commissionsById, $addIssue,
        );
        $beforeAssigned = $this->assignedAdjustments($agentAdjustments, $settlement);
        $beforeAdjustmentEntries = array_map(
            fn (SettlementAdjustment $adjustment): array => $this->adjustmentEntry($adjustment, $settlement),
            $beforeAssigned,
        );
        $headerAdjustmentDeltas = array_map(static fn (array $a): array => [
            'consumption_delta_krw' => (int) $a['consumption_delta_krw'],
            'commission_delta_krw' => (int) $a['commission_delta_krw'],
        ], $beforeAdjustmentEntries);
        if ($storedSnapshotAdjs !== null) {
            $snapshotDeltas = [];
            $snapshotValid = true;
            foreach ($storedSnapshotAdjs['adjustments'] as $snapshotAdjustment) {
                if (! is_array($snapshotAdjustment)
                    || ! array_key_exists('consumption_delta_krw', $snapshotAdjustment)
                    || ! array_key_exists('commission_delta_krw', $snapshotAdjustment)) {
                    $snapshotValid = false;
                    break;
                }
                $snapshotDeltas[] = [
                    'consumption_delta_krw' => (int) $snapshotAdjustment['consumption_delta_krw'],
                    'commission_delta_krw' => (int) $snapshotAdjustment['commission_delta_krw'],
                ];
            }
            if ($snapshotValid) {
                $headerAdjustmentDeltas = $snapshotDeltas;
            }
        }
        $beforeConsumptionSum = array_sum(array_map(static fn (array $o): int => (int) $o['consumption_krw'], $beforeOrders))
            + array_sum(array_map(static fn (array $a): int => (int) $a['consumption_delta_krw'], $beforeAdjustmentEntries));
        $beforeCommissionSum = array_sum(array_map(static fn (array $o): int => (int) $o['commission_krw'], $beforeOrders))
            + array_sum(array_map(static fn (array $a): int => (int) $a['commission_delta_krw'], $beforeAdjustmentEntries));
        $beforeCount = count($beforeOrders) + count($beforeAdjustmentEntries);
        $headerConsumptionSum = array_sum(array_map(static fn (array $o): int => (int) $o['consumption_krw'], $beforeOrders))
            + array_sum(array_map(static fn (array $a): int => (int) $a['consumption_delta_krw'], $headerAdjustmentDeltas));
        $headerCommissionSum = array_sum(array_map(static fn (array $o): int => (int) $o['commission_krw'], $beforeOrders))
            + array_sum(array_map(static fn (array $a): int => (int) $a['commission_delta_krw'], $headerAdjustmentDeltas));
        $headerCount = count($beforeOrders) + count($headerAdjustmentDeltas);
        if ($settlement !== null) {
            $headerMatches = (int) $settlement->total_consumption_krw === $headerConsumptionSum
                && (int) $settlement->total_commission_krw === $headerCommissionSum
                && (int) $settlement->item_count === $headerCount;
            if (! $headerMatches) {
                $addIssue('header_items_mismatch', [
                    'settlement_id' => (int) $settlement->id,
                    'header_consumption_krw' => (int) $settlement->total_consumption_krw,
                    'computed_consumption_krw' => $headerConsumptionSum,
                    'header_commission_krw' => (int) $settlement->total_commission_krw,
                    'computed_commission_krw' => $headerCommissionSum,
                    'header_item_count' => (int) $settlement->item_count,
                    'computed_item_count' => $headerCount,
                ]);
            }
            if ($beforeOrders === [] && $beforeAdjustmentEntries === [] && $beforeCount === 0
                && ((int) $settlement->total_consumption_krw !== 0 || (int) $settlement->total_commission_krw !== 0 || (int) $settlement->item_count !== 0)) {
                $addIssue('missing_item_basis', ['settlement_id' => (int) $settlement->id]);
            }
        }
        $beforeHeader = $settlement === null ? [
            'order_count' => 0,
            'adjustment_count' => 0,
            'item_count' => 0,
            'consumption_krw' => 0,
            'commission_krw' => 0,
            'computable' => true,
        ] : [
            'order_count' => count($beforeOrders),
            'adjustment_count' => count($beforeAdjustmentEntries),
            'item_count' => (int) $settlement->item_count,
            'consumption_krw' => (int) $settlement->total_consumption_krw,
            'commission_krw' => (int) $settlement->total_commission_krw,
            'computable' => true,
            'stored_item_count' => count($beforeOrders) + count($beforeAdjustmentEntries),
            'stored_consumption_krw' => $beforeConsumptionSum,
            'stored_commission_krw' => $beforeCommissionSum,
        ];

        // ----- Live after facts -----
        $afterOrders = [];
        $afterOrderEntries = [];
        $missingCommissions = [];
        $commissionByOrderForRows = [];
        $eligibilityCache = [];
        foreach ($validOrders as $orderFact) {
            $orderId = $orderFact->orderId;
            $commission = $commissionsByOrder[$orderId] ?? null;
            if (! $commission instanceof OrderCommission) {
                $missingCommissions[] = $orderId;
                $addIssue('missing_commission_snapshot', ['order_id' => $orderId]);

                continue;
            }
            $commissionByOrderForRows[$orderId] = $commission;
            if ((int) $commission->agent_id !== $agentId) {
                $addIssue('commission_agent_mismatch', ['order_id' => $orderId, 'commission_agent_id' => (int) $commission->agent_id]);
            }
            $occurredOn = $orderFact->occurredOn?->toDateString();
            if ($occurredOn !== null) {
                $cacheKey = $agentId.'|'.$occurredOn;
                if (! array_key_exists($cacheKey, $eligibilityCache)) {
                    $eligibilityCache[$cacheKey] = in_array($agentId, $this->agents->eligibleForPeriod(
                        CarbonImmutable::parse($occurredOn), CarbonImmutable::parse($occurredOn),
                    ), true);
                }
                if (! $eligibilityCache[$cacheKey]) {
                    $addIssue('order_agent_ineligible', ['order_id' => $orderId, 'occurred_on' => $occurredOn]);
                }
            }
            $entry = [
                'order_id' => $orderId,
                'commission_id' => (int) $commission->id,
                'consumption_krw' => (int) $orderFact->amountKrw,
                'commission_krw' => (int) $commission->amount_krw,
                'occurred_on' => $occurredOn,
                'rate_bps' => (int) data_get($commission->rule_snapshot, 'rate_bps', $commission->rate_bps),
                'rule_snapshot_normalized' => SettlementFactHasher::normaliseSnapshot($commission->rule_snapshot),
                'project_name' => $orderFact->projectName,
                'completed_on' => $orderFact->completedOn?->toDateString(),
                'registered_at' => $orderFact->registeredAt?->toDateTimeString(),
                'order_status' => $orderFact->status,
                'record_status' => $orderFact->recordStatus,
                'settlement_excluded' => $orderFact->settlementExcluded,
                'deleted_at' => $orderFact->deletedAt?->toDateTimeString(),
            ];
            $afterOrderEntries[] = $entry;
            $afterOrders[$orderId] = $this->orderOutcomeFields($entry);

            $external = $data['external_items_by_commission'][(int) $commission->id] ?? [];
            foreach ($external as $externalItem) {
                if ($settlement === null || (int) $externalItem->settlement_id !== (int) $settlement->id) {
                    $addIssue('other_settlement_occupation', [
                        'order_id' => $orderId,
                        'settlement_id' => (int) $externalItem->settlement_id,
                    ]);
                    break;
                }
            }
            foreach ($data['late_cases_by_order'][$orderId] ?? [] as $lateCase) {
                if ((string) $lateCase->status !== 'dismissed') {
                    $addIssue('late_case_occupation', ['order_id' => $orderId, 'case_id' => (int) $lateCase->id, 'status' => (string) $lateCase->status]);
                    break;
                }
            }
            foreach ($data['late_adjustments_by_order'][$orderId] ?? [] as $lateAdjustment) {
                if (in_array((string) $lateAdjustment->kind, ['late_order', 'late_reversal'], true)) {
                    $addIssue('late_adjustment_occupation', ['order_id' => $orderId, 'adjustment_id' => (int) $lateAdjustment->id]);
                    break;
                }
            }
        }

        $claimable = $agentAdjustments->filter(fn (SettlementAdjustment $a): bool => $this->isClaimable($a, $agentId, $periodStart, $settlement))->values();
        $claimableEntries = $claimable->map(fn (SettlementAdjustment $a): array => $this->adjustmentEntry($a, $settlement))->values()->all();
        $toClaimEntries = array_values(array_filter($claimableEntries, static fn (array $entry): bool => $entry['effective_target'] === 'none'));

        $afterConsumption = null;
        $afterCommission = null;
        if ($missingCommissions === []) {
            $afterConsumption = array_sum(array_map(static fn (array $o): int => (int) $o['consumption_krw'], $afterOrderEntries))
                + array_sum(array_map(static fn (array $a): int => (int) $a['consumption_delta_krw'], $claimableEntries));
            $afterCommission = array_sum(array_map(static fn (array $o): int => (int) $o['commission_krw'], $afterOrderEntries))
                + array_sum(array_map(static fn (array $a): int => (int) $a['commission_delta_krw'], $claimableEntries));
        }
        $afterHeader = [
            'order_count' => count($afterOrderEntries),
            'adjustment_count' => count($claimableEntries),
            'item_count' => count($afterOrderEntries) + count($claimableEntries),
            'consumption_krw' => $afterConsumption,
            'commission_krw' => $afterCommission,
            'computable' => $missingCommissions === [],
        ];

        // ----- Per-order and adjustment differences -----
        $addedOrders = [];
        $removedOrders = [];
        $changedOrders = [];
        $unchangedOrderIds = [];
        $allOrderIds = array_values(array_unique(array_merge(array_keys($beforeOrders), array_keys($afterOrders))));
        sort($allOrderIds);
        foreach ($allOrderIds as $orderId) {
            $beforeOrder = $beforeOrders[$orderId] ?? null;
            $afterOrder = $afterOrders[$orderId] ?? null;
            if ($beforeOrder === null && $afterOrder !== null) {
                $addedOrders[] = $afterOrderEntries[array_search($orderId, array_column($afterOrderEntries, 'order_id'), true)];
            } elseif ($beforeOrder !== null && $afterOrder === null) {
                $fact = $ordersById[$orderId] ?? null;
                $reason = 'not_in_current_period_or_scope';
                if ($fact !== null) {
                    $reason = match (true) {
                        $fact->deletedAt !== null => 'order_soft_deleted',
                        $fact->settlementExcluded => 'order_excluded',
                        $fact->status !== 'completed' => 'order_status_'.$fact->status,
                        $fact->recordStatus !== 'active' => 'order_record_status_'.$fact->recordStatus,
                        $fact->occurredOn === null => 'occurred_on_missing',
                        default => 'order_no_longer_qualifies',
                    };
                }
                $removedOrders[] = ['order' => $beforeOrder, 'reason' => $reason] + $beforeOrder;
            } elseif ($beforeOrder !== null) {
                $fields = [];
                foreach (['commission_id', 'consumption_krw', 'commission_krw', 'occurred_on', 'rate_bps', 'rule_snapshot_normalized'] as $field) {
                    if (($beforeOrder[$field] ?? null) !== ($afterOrder[$field] ?? null)) {
                        $fields[$field] = ['before' => $beforeOrder[$field] ?? null, 'after' => $afterOrder[$field] ?? null];
                    }
                }
                if ($fields !== []) {
                    $changedOrders[] = [
                        'order_id' => $orderId,
                        'fields' => $fields,
                        'before' => $beforeOrder,
                        'after' => $afterOrder,
                        'reason' => isset($fields['commission_id']) ? 'commission_replaced' : (isset($fields['occurred_on']) ? 'occurred_on_changed' : (isset($fields['rule_snapshot_normalized']) || isset($fields['rate_bps']) ? 'commission_snapshot_changed' : 'amount_changed')),
                    ];
                } else {
                    $unchangedOrderIds[] = $orderId;
                }
            }
        }

        $beforeByAdjustmentId = [];
        foreach ($beforeAdjustmentEntries as $entry) {
            $beforeByAdjustmentId[$entry['id']] = $entry;
        }
        $afterByAdjustmentId = [];
        foreach ($claimableEntries as $entry) {
            $afterByAdjustmentId[$entry['id']] = $entry;
        }
        $addedAdjustments = [];
        $changedAdjustments = [];
        foreach ($afterByAdjustmentId as $id => $entry) {
            if (! isset($beforeByAdjustmentId[$id])) {
                $addedAdjustments[] = $entry;
            } elseif ($this->adjustmentComparable($beforeByAdjustmentId[$id]) !== $this->adjustmentComparable($entry)) {
                $changedAdjustments[] = ['before' => $beforeByAdjustmentId[$id], 'after' => $entry];
            }
        }
        $snapshotAdjustmentChanged = $this->snapshotAdjustmentsChanged($storedSnapshotAdjs, $beforeAdjustmentEntries);
        if ($snapshotAdjustmentChanged && $addedAdjustments === [] && $changedAdjustments === []) {
            // Snapshot list/write mismatch is still a refreshable difference.
        }

        $settlementConsumption = $settlement === null ? 0 : (int) $settlement->total_consumption_krw;
        $settlementCommission = $settlement === null ? 0 : (int) $settlement->total_commission_krw;
        $changesDetected = $addedOrders !== [] || $removedOrders !== [] || $changedOrders !== []
            || $addedAdjustments !== [] || $changedAdjustments !== [] || $snapshotAdjustmentChanged
            || $beforeHeader['item_count'] !== $afterHeader['item_count']
            || ($afterConsumption !== null && $settlementConsumption !== $afterConsumption)
            || ($afterCommission !== null && $settlementCommission !== $afterCommission);

        // Commission id replaced is not an ordinary refresh: snapshot chain is broken.
        foreach ($changedOrders as $changed) {
            if (isset($changed['fields']['commission_id'])) {
                $addIssue('commission_replaced', ['order_id' => $changed['order_id']]);
            }
        }
        if ($settlement !== null && $this->hasUnresolvedPeriodOverlap($settlement, $data['overlap_by_agent'][$agentId] ?? [])) {
            $addIssue('period_overlap', ['settlement_id' => (int) $settlement->id]);
        }

        $settlementRunRelation = 'none';
        if ($settlement !== null && $settlement->settlement_run_id !== null) {
            $settlementRunRelation = $run !== null && (string) $settlement->settlement_run_id === (string) $run->id ? 'self' : 'other';
        }
        $runProjection = $run === null ? null : [
            'id' => (string) $run->id,
            'status' => (string) $run->status,
            'total_agents' => (int) $run->total_agents,
            'processed_agents' => (int) $run->processed_agents,
            'existing_agents' => (int) $run->existing_agents,
            'failed_agents' => (int) $run->failed_agents,
            'existing_agent_ids' => array_values(array_map('intval', is_array($run->existing_agent_ids) ? $run->existing_agent_ids : [])),
            'notification_status' => (string) $run->notification_status,
        ];
        if ($runProjection !== null) {
            sort($runProjection['existing_agent_ids']);
        }
        $memberCanonical = [
            'exists' => $member !== null,
            'outcome' => $member?->outcome,
            'linked_self' => $member !== null && $settlement !== null && $member->settlement_id !== null && (int) $member->settlement_id === (int) $settlement->id,
        ];
        $carryAdjustment = $this->findCarryAdjustment($agentAdjustments, $settlement);
        $carryTarget = null;
        if ($carryAdjustment !== null && $carryAdjustment->target_settlement_id !== null) {
            $carryTarget = Settlement::query()->find($carryAdjustment->target_settlement_id);
        }
        $nextPeriodStart = $periodEnd->addDay()->startOfMonth()->toDateString();
        $carryCurrent = [
            'exists' => $carryAdjustment !== null,
            'id' => $carryAdjustment?->id === null ? null : (int) $carryAdjustment->id,
            'commission_delta_krw' => $carryAdjustment === null ? 0 : (int) $carryAdjustment->commission_delta_krw,
            'eligible_period_start' => $carryAdjustment?->eligible_period_start?->toDateString() ?? $nextPeriodStart,
            'target_settlement_id' => $carryAdjustment?->target_settlement_id === null ? null : (int) $carryAdjustment->target_settlement_id,
            'target_status' => $carryTarget?->status,
            'target_locked' => $carryTarget !== null && ! in_array($carryTarget->status, ['pending_review', 'rejected'], true),
        ];
        if ($carryAdjustment !== null && $carryCurrent['target_locked'] && $afterCommission !== null) {
            $expectedCarry = min(0, $afterCommission);
            if ((int) $carryAdjustment->commission_delta_krw !== $expectedCarry
                && $carryCurrent['target_settlement_id'] !== null) {
                $addIssue('downstream_carry_locked', [
                    'settlement_id' => $settlementId ?? 0,
                    'target_settlement_id' => (int) $carryCurrent['target_settlement_id'],
                ]);
            }
        }
        $carryOutcomeCurrent = [
            'exists' => $carryAdjustment !== null,
            'commission_delta_krw' => $carryCurrent['commission_delta_krw'],
            'eligible_period_start' => $carryCurrent['eligible_period_start'],
            'target_linked' => $carryCurrent['target_settlement_id'] !== null,
        ];
        $carryOutcomeProjected = $carryCurrent;
        if ($afterCommission !== null) {
            $expectedCarry = min(0, $afterCommission);
            $carryOutcomeProjected = [
                'exists' => $carryAdjustment !== null || $expectedCarry < 0,
                'commission_delta_krw' => $expectedCarry,
                'eligible_period_start' => $nextPeriodStart,
                'target_linked' => $carryOutcomeCurrent['target_linked'],
            ];
        }

        // ----- Action classification -----
        [$action, $linkOutcome] = $this->classifyAction(
            $agentId, $periodStart, $periodEnd, $run, $settlement, $member, $issues, $changesDetected,
            $historicalImportDraft, $agentAdjustments,
        );
        $locked = $settlement !== null && in_array($settlement->status, ['approved', 'settled', 'paid', 'reconciled'], true);
        $requiresConfirmReasons = $this->confirmReasons(
            $action, $settlement, $historicalImportDraft, $addedOrders, $removedOrders, $changedOrders,
            $addedAdjustments, $changedAdjustments, $snapshotAdjustmentChanged, $toClaimEntries,
            $beforeAdjustmentEntries, $afterConsumption, $afterCommission, $claimableEntries,
        );
        $requiresConfirm = $requiresConfirmReasons !== [];

        $canGenerate = $this->canGeneratePeriod($periodEnd, $context, $agentId);
        $can = [
            'refresh' => $context->canAccess('settlements.refresh', agentId: $agentId),
            'refresh_batch' => $context->canAccess('settlements.refresh.batch', agentId: $agentId),
            'supplement' => $context->canAccess('settlements.runs.supplement', agentId: $agentId) && $canGenerate,
            'link' => $context->canAccess('settlements.runs.supplement', agentId: $agentId) && $canGenerate,
            'correct' => $context->canAccess('settlements.status.correct', agentId: $agentId),
            'regenerate' => $context->canAccess('settlements.generation.regenerate', agentId: $agentId),
            'retry_failed' => $context->canAccess('settlements.runs.retry', agentId: $agentId),
            'redispatch' => $context->canAccess('settlements.runs.redispatch', agentId: $agentId),
            'generate' => $canGenerate,
            'detail' => $context->canAccess('settlements.detail.view', agentId: $agentId),
            'recover_historical' => $context->canAccess('settlements.recovery.historical', agentId: $agentId),
            'recover_batch' => $context->canAccess('settlements.recovery.batch', agentId: $agentId) && $context->isSuperAdmin(),
            'paid_order_correct' => $context->canAccess('settlements.paid_orders.correct', agentId: $agentId) && $context->isSuperAdmin(),
        ];
        $canExecute = match ($action) {
            'refresh', 'historical_refresh' => $can['refresh'],
            'supplement' => $can['supplement'],
            'link' => $can['link'],
            'correct' => $can['correct'],
            'regenerate' => $can['regenerate'],
            'retry_failed' => $can['retry_failed'],
            'redispatch' => $can['redispatch'],
            'verify' => $can['recover_historical'] || $can['recover_batch'],
            default => false,
        };
        $blockedReasonKey = null;
        if (! $canExecute && in_array($action, ['refresh', 'historical_refresh', 'supplement', 'link', 'correct', 'regenerate', 'retry_failed', 'redispatch', 'verify'], true)) {
            $blockedReasonKey = match ($action) {
                'refresh', 'historical_refresh' => 'settlements.reconciliation.permissions.refresh',
                'supplement' => 'settlements.reconciliation.permissions.supplement',
                'link' => 'settlements.reconciliation.permissions.supplement',
                'correct' => 'settlements.reconciliation.permissions.correct',
                'regenerate' => 'settlements.reconciliation.permissions.regenerate',
                'retry_failed' => 'settlements.reconciliation.permissions.retry_failed',
                'redispatch' => 'settlements.reconciliation.permissions.redispatch',
                default => 'settlements.reconciliation.permissions.recovery',
            };
        }

        $agentReference = $this->agentReferences->agentsByIds([$agentId])[$agentId] ?? null;
        $delta = [
            'order_count' => $afterHeader['order_count'] - $beforeHeader['order_count'],
            'adjustment_count' => $afterHeader['adjustment_count'] - $beforeHeader['adjustment_count'],
            'item_count' => $afterHeader['item_count'] - $beforeHeader['item_count'],
            'consumption_krw' => $afterHeader['computable']
                ? (int) $afterHeader['consumption_krw'] - (int) $beforeHeader['consumption_krw'] : null,
            'commission_krw' => $afterHeader['computable']
                ? (int) $afterHeader['commission_krw'] - (int) $beforeHeader['commission_krw'] : null,
        ];
        $impact = $action === 'supplement' ? $delta : ($action === 'link' ? [
            'order_count' => 0, 'adjustment_count' => 0, 'item_count' => 0,
            'consumption_krw' => 0, 'commission_krw' => 0,
        ] : $delta);
        $impact['consumption_krw'] = $action === 'link' ? 0 : ($impact['consumption_krw'] ?? null);
        $impact['commission_krw'] = $action === 'link' ? 0 : ($impact['commission_krw'] ?? null);
        $netChangeConsumption = $action === 'link' ? 0 : ($impact['consumption_krw'] ?? null);
        $netChangeCommission = $action === 'link' ? 0 : ($impact['commission_krw'] ?? null);

        $settlementSummary = $settlement === null ? null : [
            'id' => (int) $settlement->id,
            'status' => (string) $settlement->status,
            'generation_status' => (string) $settlement->generation_status,
            'settlement_run_id' => $settlement->settlement_run_id,
            'import_batch_id' => $settlement->import_batch_id,
            'source' => data_get($settlement->snapshot, 'source'),
            'total_consumption_krw' => (int) $settlement->total_consumption_krw,
            'total_commission_krw' => (int) $settlement->total_commission_krw,
            'item_count' => (int) $settlement->item_count,
            'payment_due_on' => $settlement->payment_due_on?->toDateString(),
            'settled_on' => $settlement->settled_on?->toDateString(),
            'settled_by' => $settlement->settled_by === null ? null : (int) $settlement->settled_by,
            'reviewed_by' => $settlement->reviewed_by === null ? null : (int) $settlement->reviewed_by,
            'reviewed_at' => $settlement->reviewed_at?->toIso8601String(),
            'rejection_reason' => $settlement->rejection_reason,
        ];

        $row = [
            'agent_id' => $agentId,
            'agent' => [
                'id' => $agentId,
                'code' => (string) ($agentReference['code'] ?? ''),
                'name' => (string) ($agentReference['name'] ?? __('settlements.labels.unknown_agent').' #'.$agentId),
            ],
            'period_start' => $periodStart->toDateString(),
            'period_end' => $periodEnd->toDateString(),
            'run' => $run === null ? null : [
                'id' => (string) $run->id,
                'status' => (string) $run->status,
                'period_start' => $run->period_start->toDateString(),
                'period_end' => $run->period_end->toDateString(),
                'completed_at' => $run->completed_at === null ? null : CarbonImmutable::parse((string) $run->completed_at)->toIso8601String(),
                'notification_status' => (string) $run->notification_status,
            ],
            'run_projection' => $runProjection,
            'run_anomalous' => $run !== null && $member?->outcome === 'pending' ? $this->reconciler->isAnomalous($run) : false,
            'settlement' => $settlementSummary,
            'settlement_run_relation' => $settlementRunRelation,
            'member' => $member === null ? null : [
                'id' => (int) $member->id,
                'outcome' => (string) $member->outcome,
                'settlement_id' => $member->settlement_id === null ? null : (int) $member->settlement_id,
                'error_message_key' => $member->error_message_key,
                'error_parameters' => $member->error_parameters ?? [],
            ],
            'member_canonical' => $memberCanonical,
            'before' => [
                ...$beforeHeader,
                'orders' => array_values($beforeOrders),
                'adjustments' => $beforeAdjustmentEntries,
            ],
            'after' => [
                ...$afterHeader,
                'orders' => $afterOrderEntries,
                'adjustments' => $claimableEntries,
                'to_claim_adjustments' => $toClaimEntries,
            ],
            'changes' => [
                'added_orders' => $addedOrders,
                'removed_orders' => $removedOrders,
                'changed_orders' => $changedOrders,
                'unchanged_order_ids' => $unchangedOrderIds,
                'added_adjustments' => $addedAdjustments,
                'changed_adjustments' => $changedAdjustments,
                'snapshot_adjustment_changed' => $snapshotAdjustmentChanged,
            ],
            'added_order_ids' => array_column($addedOrders, 'order_id'),
            'removed_order_ids' => array_column($removedOrders, 'order_id'),
            'changed_order_ids' => array_column($changedOrders, 'order_id'),
            'delta' => $delta,
            'impact' => $impact,
            'net_change_consumption_krw' => $netChangeConsumption,
            'net_change_commission_krw' => $netChangeCommission,
            'carry' => [
                ...$carryCurrent,
                'outcome_current' => $carryOutcomeCurrent,
                'outcome_projected' => $carryOutcomeProjected,
            ],
            'changes_detected' => $changesDetected,
            'issues' => $issues,
            'action' => $action,
            'action_label_key' => 'settlements.reconciliation.actions.'.$action,
            'locked' => $locked,
            'historical_import_draft' => $historicalImportDraft,
            'requires_confirm' => $requiresConfirm,
            'confirm_reasons' => $requiresConfirmReasons,
            'link_outcome' => $linkOutcome,
            'can' => $can,
            'can_execute' => $canExecute,
            'blocked_reason_key' => $blockedReasonKey,
        ];
        $row['outcome_hash'] = $this->outcomeHash($row, null);
        $row['input_hash'] = $this->inputHash($row);
        $row['projected_outcome_hash'] = in_array($action, ['refresh', 'historical_refresh', 'supplement', 'link'], true)
            ? $this->outcomeHash($row, $this->categoryForAction($action)) : null;

        return $row;
    }

    /**
     * @param  Collection<int, object>  $items
     * @param  array<int, OrderCommission>  $commissionsById
     * @return array{0: array<int, array<string, mixed>>, 1: array{adjustments: list<mixed>, adjustment_count: mixed}|null}
     */
    private function beforeFacts(int $agentId, ?Settlement $settlement, Collection $items, array $commissionsById, callable $addIssue): array
    {
        $settlementId = $settlement === null ? 0 : (int) $settlement->id;
        $beforeOrders = [];
        $seenOrders = [];
        $seenCommissions = [];
        foreach ($items as $item) {
            $snapshot = is_string($item->rule_snapshot) ? json_decode($item->rule_snapshot, true) : $item->rule_snapshot;
            $snapshot = is_array($snapshot) ? $snapshot : [];
            $orderId = (int) data_get($snapshot, 'order.id');
            $commissionId = (int) $item->order_commission_id;
            $commission = $commissionsById[$commissionId] ?? null;
            if ($orderId <= 0 || $commission === null) {
                $addIssue('missing_commission_chain', ['settlement_id' => $settlementId, 'item_id' => (int) $item->id]);

                continue;
            }
            if ((int) $commission->order_id !== $orderId) {
                $addIssue('snapshot_conflict', ['settlement_id' => $settlementId, 'order_id' => $orderId, 'commission_order_id' => (int) $commission->order_id]);
            }
            if ((int) $commission->agent_id !== $agentId) {
                $addIssue('commission_agent_mismatch', ['order_id' => $orderId, 'commission_agent_id' => (int) $commission->agent_id]);
            }
            if (isset($seenOrders[$orderId]) || isset($seenCommissions[$commissionId])) {
                $addIssue('duplicate_item', ['settlement_id' => $settlementId, 'order_id' => $orderId]);
            }
            $seenOrders[$orderId] = true;
            $seenCommissions[$commissionId] = true;
            $storedOccurred = data_get($snapshot, 'order.occurred_on', data_get($snapshot, 'order.completed_on'));
            $storedRate = data_get($snapshot, 'rate_bps');
            $validSnapshot = is_numeric($storedRate)
                && is_string($storedOccurred)
                && preg_match('/^\d{4}-\d{2}-\d{2}$/', $storedOccurred) === 1;
            if (! $validSnapshot) {
                $addIssue('snapshot_conflict', ['settlement_id' => $settlementId, 'order_id' => $orderId]);
            }
            $storedSnapshot = $snapshot;
            unset($storedSnapshot['order']);
            if (($storedSnapshot['source'] ?? null) === 'historical_import') {
                unset($storedSnapshot['source']);
            }
            $beforeOrders[$orderId] = [
                'order_id' => $orderId,
                'commission_id' => $commissionId,
                'consumption_krw' => (int) $item->consumption_krw,
                'commission_krw' => (int) $item->commission_krw,
                'occurred_on' => is_string($storedOccurred) ? $storedOccurred : null,
                'rate_bps' => is_numeric($storedRate) ? (int) $storedRate : null,
                'rule_snapshot_normalized' => SettlementFactHasher::normaliseSnapshot($storedSnapshot),
                'project_name' => data_get($snapshot, 'order.project_name'),
                'completed_on' => data_get($snapshot, 'order.completed_on'),
                'valid_snapshot' => $validSnapshot,
            ];
        }
        ksort($beforeOrders);
        $storedSnapshotAdjs = null;
        if ($settlement !== null && is_array($settlement->snapshot) && array_key_exists('adjustments', $settlement->snapshot)) {
            $storedSnapshotAdjs = [
                'adjustments' => is_array($settlement->snapshot['adjustments']) ? $settlement->snapshot['adjustments'] : [],
                'adjustment_count' => $settlement->snapshot['adjustment_count'] ?? null,
            ];
        }

        return [$beforeOrders, $storedSnapshotAdjs];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{code: string, parameters: array<string, scalar|null>}|null
     */
    private function memberMismatch(?Settlement $settlement, ?SettlementRunMember $member, ?SettlementRun $run, array $data): ?array
    {
        if ($run === null) {
            return null;
        }
        if ($member !== null) {
            $memberOutcome = (string) $member->outcome;
            if ($settlement === null) {
                if (in_array($memberOutcome, ['generated', 'existing'], true)) {
                    return ['code' => 'member_settlement_missing', 'parameters' => ['member_id' => (int) $member->id, 'agent_id' => (int) $member->agent_id]];
                }
                if ($memberOutcome === 'failed') {
                    return null;
                }

                return null;
            }
            if ($settlement->settlement_run_id !== null && (string) $settlement->settlement_run_id !== (string) $run->id) {
                return ['code' => 'member_settlement_mismatch', 'parameters' => ['member_id' => (int) $member->id, 'settlement_id' => (int) $settlement->id, 'run_id' => (string) $run->id]];
            }
            if ($member->settlement_id !== null && (int) $member->settlement_id !== (int) $settlement->id) {
                return ['code' => 'member_settlement_mismatch', 'parameters' => ['member_id' => (int) $member->id, 'settlement_id' => (int) $settlement->id, 'linked_settlement_id' => (int) $member->settlement_id]];
            }
            if ($memberOutcome === 'pending' && $settlement->generation_status !== 'pending' && $settlement->generation_status !== 'unverified') {
                return ['code' => 'member_settlement_mismatch', 'parameters' => ['member_id' => (int) $member->id, 'settlement_id' => (int) $settlement->id]];
            }
            if ($memberOutcome === 'failed') {
                return ['code' => 'member_settlement_mismatch', 'parameters' => ['member_id' => (int) $member->id, 'settlement_id' => (int) $settlement->id]];
            }

            return null;
        }
        if ($settlement === null) {
            return null;
        }
        $linkedMembers = $data['members_by_settlement'][(int) $settlement->id] ?? [];
        if ($linkedMembers !== []) {
            return ['code' => 'member_linked_other_run', 'parameters' => ['settlement_id' => (int) $settlement->id, 'run_id' => (string) $run->id]];
        }
        if ($settlement->settlement_run_id !== null && (string) $settlement->settlement_run_id !== (string) $run->id) {
            return ['code' => 'member_linked_other_run', 'parameters' => ['settlement_id' => (int) $settlement->id, 'run_id' => (string) $run->id]];
        }
        if ($settlement->settlement_run_id === $run->id) {
            $proven = $settlement->generation_status === 'generated'
                && data_get($settlement->snapshot, 'source') === 'phase_five_generation'
                && $settlement->generated_at !== null;
            if (! $proven) {
                return ['code' => $settlement->generation_status === 'pending' || $settlement->generation_status === 'unverified'
                    ? 'member_missing_for_regeneration'
                    : 'member_missing_evidence_insufficient', 'parameters' => ['settlement_id' => (int) $settlement->id]];
            }
        } elseif ($settlement->settlement_run_id === null) {
            $proven = $settlement->generation_status === 'not_applicable'
                || $settlement->import_batch_id !== null
                || data_get($settlement->snapshot, 'source') === 'historical_import'
                || in_array($settlement->status, ['draft', 'paid', 'reconciled'], true);
            if (! $proven) {
                return ['code' => 'member_missing_evidence_insufficient', 'parameters' => ['settlement_id' => (int) $settlement->id]];
            }
        }

        return null;
    }

    /**
     * @param  Collection<int, SettlementAdjustment>  $adjustments
     * @return list<SettlementAdjustment>
     */
    private function assignedAdjustments(Collection $adjustments, ?Settlement $settlement): array
    {
        if ($settlement === null) {
            return [];
        }

        return $adjustments
            ->filter(fn (SettlementAdjustment $a): bool => $this->effectiveTarget($a) === (int) $settlement->id)
            ->sortBy('id')
            ->values()
            ->all();
    }

    private function isClaimable(SettlementAdjustment $adjustment, int $agentId, CarbonImmutable $periodStart, ?Settlement $settlement): bool
    {
        if ((int) $adjustment->agent_id !== $agentId
            || $adjustment->eligible_period_start->toDateString() > $periodStart->toDateString()) {
            return false;
        }
        $target = $this->effectiveTarget($adjustment);

        return $target === null || ($settlement !== null && $target === (int) $settlement->id);
    }

    private function effectiveTarget(SettlementAdjustment $adjustment): ?int
    {
        return SettlementAdjustmentEligibility::effectiveTargetId($adjustment);
    }

    /** @return array<string, mixed> */
    private function adjustmentEntry(SettlementAdjustment $adjustment, ?Settlement $settlement): array
    {
        $target = $this->effectiveTarget($adjustment);

        return [
            'id' => (int) $adjustment->id,
            'key' => (string) $adjustment->adjustment_key,
            'kind' => (string) $adjustment->kind,
            'consumption_delta_krw' => (int) $adjustment->consumption_delta_krw,
            'commission_delta_krw' => (int) $adjustment->commission_delta_krw,
            'eligible_period_start' => $adjustment->eligible_period_start->toDateString(),
            'target_settlement_id' => $adjustment->target_settlement_id === null ? null : (int) $adjustment->target_settlement_id,
            'reserved_target_settlement_id' => $adjustment->reserved_target_settlement_id === null ? null : (int) $adjustment->reserved_target_settlement_id,
            'late_case_id' => $adjustment->late_case_id === null ? null : (int) $adjustment->late_case_id,
            'revision' => $adjustment->revision === null ? null : (int) $adjustment->revision,
            'reason' => (string) $adjustment->reason,
            'effective_target' => $target === null ? 'none' : ($settlement !== null && $target === (int) $settlement->id ? 'self' : 'other'),
            'assigned_self' => $settlement !== null && $target === (int) $settlement->id,
        ];
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private function adjustmentComparable(array $entry): array
    {
        return [
            'id' => $entry['id'],
            'key' => $entry['key'],
            'kind' => $entry['kind'],
            'consumption_delta_krw' => $entry['consumption_delta_krw'],
            'commission_delta_krw' => $entry['commission_delta_krw'],
            'eligible_period_start' => $entry['eligible_period_start'],
            'late_case_id' => $entry['late_case_id'],
            'revision' => $entry['revision'],
        ];
    }

    /**
     * @param  array{adjustments: list<mixed>, adjustment_count: mixed}|null  $stored
     * @param  list<array<string, mixed>>  $assigned
     */
    private function snapshotAdjustmentsChanged(?array $stored, array $assigned): bool
    {
        if ($stored === null) {
            return false;
        }
        $expected = array_map(static fn (array $a): array => [
            'id' => $a['id'],
            'key' => $a['key'],
            'consumption_delta_krw' => $a['consumption_delta_krw'],
            'commission_delta_krw' => $a['commission_delta_krw'],
            'reason' => $a['reason'],
        ], $assigned);
        if ($stored['adjustment_count'] !== null && (int) $stored['adjustment_count'] !== count($assigned)) {
            return true;
        }

        return SettlementFactHasher::canonical($expected) !== SettlementFactHasher::canonical($stored['adjustments']);
    }

    /** @param list<Settlement> $overlaps */
    private function hasUnresolvedPeriodOverlap(Settlement $settlement, array $overlaps): bool
    {
        foreach ($overlaps as $other) {
            if ((int) $other->id === (int) $settlement->id) {
                continue;
            }
            $sameStart = $other->period_start->toDateString() === $settlement->period_start->toDateString();
            $sameEnd = $other->period_end->toDateString() === $settlement->period_end->toDateString();
            if ($sameStart && $sameEnd) {
                continue;
            }
            if ($other->period_start->toDateString() <= $settlement->period_end->toDateString()
                && $other->period_end->toDateString() >= $settlement->period_start->toDateString()) {
                return true;
            }
        }

        return false;
    }

    /** @param Collection<int, SettlementAdjustment> $adjustments */
    private function findCarryAdjustment(Collection $adjustments, ?Settlement $settlement): ?SettlementAdjustment
    {
        if ($settlement === null) {
            return null;
        }
        $key = 'carry:settlement:'.$settlement->id;

        return $adjustments->first(static fn (SettlementAdjustment $a): bool => (string) $a->adjustment_key === $key);
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private function orderOutcomeFields(array $entry): array
    {
        return [
            'order_id' => $entry['order_id'],
            'commission_id' => $entry['commission_id'],
            'consumption_krw' => $entry['consumption_krw'],
            'commission_krw' => $entry['commission_krw'],
            'occurred_on' => $entry['occurred_on'],
            'rate_bps' => $entry['rate_bps'],
            'rule_snapshot_normalized' => $entry['rule_snapshot_normalized'],
        ];
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private function adjustmentOutcomeFields(array $entry): array
    {
        return [
            'id' => $entry['id'],
            'key' => $entry['key'],
            'kind' => $entry['kind'],
            'consumption_delta_krw' => $entry['consumption_delta_krw'],
            'commission_delta_krw' => $entry['commission_delta_krw'],
            'eligible_period_start' => $entry['eligible_period_start'],
            'late_case_id' => $entry['late_case_id'],
            'revision' => $entry['revision'],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $issues
     * @param  Collection<int, SettlementAdjustment>  $agentAdjustments
     * @return array{0: string, 1: string|null}
     */
    private function classifyAction(
        int $agentId,
        CarbonImmutable $periodStart,
        CarbonImmutable $periodEnd,
        ?SettlementRun $run,
        ?Settlement $settlement,
        ?SettlementRunMember $member,
        array $issues,
        bool $changesDetected,
        bool $historicalImportDraft,
        Collection $agentAdjustments,
    ): array {
        $hasIssues = $issues !== [];
        if ($settlement !== null) {
            $status = (string) $settlement->status;
            $generation = (string) $settlement->generation_status;
            $terminal = in_array($status, ['settled', 'paid', 'reconciled'], true);
            if ($run !== null && $member === null && ! $hasIssues) {
                if ($settlement->settlement_run_id === $run->id || $settlement->settlement_run_id === null) {
                    return ['link', $settlement->settlement_run_id === $run->id ? 'generated' : 'existing'];
                }
            }
            if ($terminal) {
                return ['settled_review', null];
            }
            if ($hasIssues) {
                return ['review', null];
            }
            if (! in_array($status, ['draft', 'pending_review', 'rejected', 'approved'], true)
                || ! in_array($generation, ['pending', 'generated', 'unverified', 'not_applicable'], true)) {
                return ['review', null];
            }
            if ($status === 'approved') {
                return [$changesDetected ? 'correct' : 'none', null];
            }
            if (in_array($status, ['pending_review', 'rejected'], true)) {
                if ($generation === 'unverified' || $settlement->settlement_run_id === null) {
                    return ['verify', null];
                }
                if ($generation === 'pending') {
                    return $run !== null && $member !== null ? ['regenerate', null] : ['review', null];
                }
                if ($generation === 'generated') {
                    return $changesDetected ? ['refresh', null] : ['none', null];
                }

                return $historicalImportDraft ? [$changesDetected ? 'historical_refresh' : 'none', null] : ['review', null];
            }

            return $historicalImportDraft ? [$changesDetected ? 'historical_refresh' : 'none', null] : ['review', null];
        }

        if ($run !== null) {
            if ($member !== null) {
                if ($hasIssues) {
                    return ['review', null];
                }

                return match ((string) $member->outcome) {
                    'failed' => ['retry_failed', null],
                    'pending' => [$this->reconciler->isAnomalous($run) ? 'redispatch' : 'wait', null],
                    default => ['review', null],
                };
            }
            if ($hasIssues) {
                return ['review', null];
            }
            if ($run->status === 'completed') {
                return $this->isEligibleForPeriod($agentId, $periodStart, $periodEnd, $agentAdjustments)
                    ? ['supplement', null]
                    : ['review', null];
            }
            if (in_array($run->status, ['queued', 'running', 'stalled'], true)) {
                return ['wait', null];
            }

            return ['review', null];
        }

        if ($hasIssues) {
            return ['review', null];
        }

        return $this->isEligibleForPeriod($agentId, $periodStart, $periodEnd, $agentAdjustments)
            ? ['generate', null]
            : ['review', null];
    }

    /** @param Collection<int, SettlementAdjustment> $adjustments */
    private function isEligibleForPeriod(int $agentId, CarbonImmutable $periodStart, CarbonImmutable $periodEnd, Collection $adjustments): bool
    {
        if (in_array($agentId, $this->agents->eligibleForPeriod($periodStart, $periodEnd), true)) {
            return true;
        }

        return $adjustments->contains(fn (SettlementAdjustment $adjustment): bool => (int) $adjustment->agent_id === $agentId
            && $adjustment->eligible_period_start->toDateString() <= $periodStart->toDateString()
            && $this->effectiveTarget($adjustment) === null);
    }

    /**
     * @param  list<array<string, mixed>>  $addedOrders
     * @param  list<array<string, mixed>>  $removedOrders
     * @param  list<array<string, mixed>>  $changedOrders
     * @param  list<array<string, mixed>>  $addedAdjustments
     * @param  list<array<string, mixed>>  $changedAdjustments
     * @param  list<array<string, mixed>>  $toClaimEntries
     * @param  list<array<string, mixed>>  $beforeAdjustmentEntries
     * @param  list<array<string, mixed>>  $claimableEntries
     * @return list<string>
     */
    private function confirmReasons(
        string $action,
        ?Settlement $settlement,
        bool $historicalImportDraft,
        array $addedOrders,
        array $removedOrders,
        array $changedOrders,
        array $addedAdjustments,
        array $changedAdjustments,
        bool $snapshotAdjustmentChanged,
        array $toClaimEntries,
        array $beforeAdjustmentEntries,
        ?int $afterConsumption,
        ?int $afterCommission,
        array $claimableEntries,
    ): array {
        $reasons = [];
        if (! in_array($action, ['refresh', 'historical_refresh', 'supplement'], true)) {
            return $reasons;
        }
        if ($removedOrders !== []) {
            $reasons[] = 'removed_orders';
        }
        if ($historicalImportDraft) {
            $reasons[] = 'historical_draft';
        }
        $negative = ($afterConsumption !== null && $afterConsumption < 0)
            || ($afterCommission !== null && $afterCommission < 0);
        foreach ([...$addedAdjustments, ...$claimableEntries] as $entry) {
            if ((int) $entry['consumption_delta_krw'] < 0 || (int) $entry['commission_delta_krw'] < 0) {
                $negative = true;
                break;
            }
        }
        if ($negative) {
            $reasons[] = 'negative_amount';
        }
        if ($addedAdjustments !== [] || $changedAdjustments !== [] || $snapshotAdjustmentChanged
            || $toClaimEntries !== [] || $beforeAdjustmentEntries !== []) {
            $reasons[] = 'adjustment_change';
        }

        return array_values(array_unique($reasons));
    }

    private function canGeneratePeriod(CarbonImmutable $periodEnd, AccessContext $context, int $agentId): bool
    {
        $latestEnd = $this->periods->latestClosedPeriod($this->clock->now())->end->toDateString();
        $permission = $periodEnd->toDateString() === $latestEnd ? 'settlements.generate' : 'settlements.historical.generate';

        return $context->canAccess($permission, agentId: $agentId);
    }

    private function categoryForAction(string $action): string
    {
        return match ($action) {
            'historical_refresh', 'refresh' => 'refresh',
            'supplement' => 'supplement',
            'link' => 'link',
            default => 'none',
        };
    }

    /** @param array<string, mixed> $row */
    private function outcomeHash(array $row, ?string $projectedCategory): string
    {
        $settlement = $row['settlement'];
        if ($settlement === null) {
            $settlementOutcome = ['exists' => false];
        } else {
            $settlementOutcome = [
                'exists' => true,
                'status' => $settlement['status'],
                'generation_status' => $settlement['generation_status'],
                'run_relation' => $row['settlement_run_relation'],
                'source' => $settlement['source'],
                'import_batch_id' => $settlement['import_batch_id'],
                'total_consumption_krw' => $settlement['total_consumption_krw'],
                'total_commission_krw' => $settlement['total_commission_krw'],
                'item_count' => $settlement['item_count'],
                'payment_due_on' => $settlement['payment_due_on'],
                'orders' => array_map(fn (array $o): array => $this->orderOutcomeFields($o), $row['before']['orders']),
                'adjustments' => array_map(fn (array $a): array => $this->adjustmentOutcomeFields($a), $row['before']['adjustments']),
            ];
        }
        $carry = $row['carry']['outcome_current'];
        $member = $row['member_canonical'];
        $run = $row['run_projection'];
        if ($projectedCategory !== null) {
            $afterOrders = array_map(fn (array $o): array => $this->orderOutcomeFields($o), $row['after']['orders']);
            usort($afterOrders, static fn (array $a, array $b): int => $a['order_id'] <=> $b['order_id']);
            $afterAdjustments = [];
            foreach ([...$row['before']['adjustments'], ...$row['after']['adjustments']] as $entry) {
                $afterAdjustments[$entry['id']] = $this->adjustmentOutcomeFields($entry);
            }
            ksort($afterAdjustments);
            $carry = $row['carry']['outcome_projected'];
            if ($projectedCategory === 'refresh') {
                if ($settlement !== null) {
                    $settlementOutcome = [
                        ...$settlementOutcome,
                        'total_consumption_krw' => $row['after']['consumption_krw'] ?? 0,
                        'total_commission_krw' => $row['after']['commission_krw'] ?? 0,
                        'item_count' => $row['after']['item_count'],
                        'orders' => $afterOrders,
                        'adjustments' => array_values($afterAdjustments),
                    ];
                }
            } elseif ($projectedCategory === 'supplement') {
                $settlementOutcome = [
                    'exists' => true,
                    'status' => 'pending_review',
                    'generation_status' => 'generated',
                    'run_relation' => 'self',
                    'source' => 'phase_five_generation',
                    'import_batch_id' => null,
                    'total_consumption_krw' => $row['after']['consumption_krw'] ?? 0,
                    'total_commission_krw' => $row['after']['commission_krw'] ?? 0,
                    'item_count' => $row['after']['item_count'],
                    'payment_due_on' => SettlementDueDate::forConsumptionMonth(CarbonImmutable::parse($row['period_end'])),
                    'orders' => $afterOrders,
                    'adjustments' => array_values(array_map(fn (array $a): array => $this->adjustmentOutcomeFields($a), $row['after']['adjustments'])),
                ];
                $member = ['exists' => true, 'outcome' => 'generated', 'linked_self' => true];
                if ($run !== null) {
                    $run = [
                        ...$run,
                        'total_agents' => $run['total_agents'] + 1,
                        'processed_agents' => $run['processed_agents'] + 1,
                    ];
                }
            } elseif ($projectedCategory === 'link') {
                $outcome = (string) ($row['link_outcome'] ?? 'existing');
                $member = ['exists' => true, 'outcome' => $outcome, 'linked_self' => true];
                if ($run !== null) {
                    $run = [
                        ...$run,
                        'total_agents' => $run['total_agents'] + 1,
                        'processed_agents' => $run['processed_agents'] + ($outcome === 'generated' ? 1 : 0),
                        'existing_agents' => $run['existing_agents'] + ($outcome === 'existing' ? 1 : 0),
                    ];
                    if ($outcome === 'existing') {
                        $ids = [...$run['existing_agent_ids'], (int) $row['agent_id']];
                        sort($ids);
                        $run['existing_agent_ids'] = array_values(array_unique($ids));
                    }
                }
            }
        }

        return SettlementFactHasher::hash([
            'settlement' => $settlementOutcome,
            'carry' => $carry,
            'member' => $member,
            'run' => $run,
        ]);
    }

    /** @param array<string, mixed> $row */
    private function inputHash(array $row): string
    {
        $issues = $row['issues'];
        usort($issues, static fn (array $a, array $b): int => strcmp(
            $a['code'].'|'.json_encode($a['parameters'], JSON_THROW_ON_ERROR),
            $b['code'].'|'.json_encode($b['parameters'], JSON_THROW_ON_ERROR),
        ));
        $claimable = array_map(function (array $entry): array {
            return [
                ...$this->adjustmentOutcomeFields($entry),
                'effective_target' => $entry['effective_target'],
                'target_settlement_id' => $entry['target_settlement_id'],
                'reserved_target_settlement_id' => $entry['reserved_target_settlement_id'],
            ];
        }, $row['after']['adjustments']);
        $currentSettlement = $row['settlement'] === null ? ['exists' => false] : [
            'exists' => true,
            'status' => $row['settlement']['status'],
            'generation_status' => $row['settlement']['generation_status'],
            'run_relation' => $row['settlement_run_relation'],
            'source' => $row['settlement']['source'],
            'import_batch_id' => $row['settlement']['import_batch_id'],
            'total_consumption_krw' => $row['settlement']['total_consumption_krw'],
            'total_commission_krw' => $row['settlement']['total_commission_krw'],
            'item_count' => $row['settlement']['item_count'],
            'payment_due_on' => $row['settlement']['payment_due_on'],
            'orders' => array_map(fn (array $o): array => $this->orderOutcomeFields($o), $row['before']['orders']),
            'adjustments' => array_map(fn (array $a): array => $this->adjustmentOutcomeFields($a), $row['before']['adjustments']),
        ];

        return SettlementFactHasher::hash([
            'agent_id' => $row['agent_id'],
            'period_start' => $row['period_start'],
            'period_end' => $row['period_end'],
            'action' => $row['action'],
            'settlement' => $currentSettlement,
            'live_orders' => array_map(fn (array $o): array => $this->orderOutcomeFields($o) + [
                'project_name' => $o['project_name'],
                'registered_at' => $o['registered_at'],
                'order_status' => $o['order_status'],
                'record_status' => $o['record_status'],
                'settlement_excluded' => $o['settlement_excluded'],
                'deleted_at' => $o['deleted_at'],
            ], $row['after']['orders']),
            'claimable_adjustments' => $claimable,
            'issues' => $issues,
            'carry' => $row['carry'],
            'member' => $row['member_canonical'],
            'run' => $row['run_projection'],
        ]);
    }
}
