<?php

namespace App\Modules\Settlement\Application\Services;

use App\Modules\Settlement\Infrastructure\Models\Settlement;
use App\Modules\Settlement\Infrastructure\Models\SettlementAdjustment;
use App\Modules\Settlement\Infrastructure\Models\SettlementLateCase;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Computes posting progress for posted/reversed late cases from the actual
 * adjustment records and target attribution. Batch preloads all facts so list,
 * detail and export pages never query per case or per adjustment.
 */
final class SettlementLateProgressService
{
    private const ALLOWED_TARGET_STATUSES = ['pending_review', 'rejected', 'approved', 'settled', 'paid', 'reconciled'];

    /**
     * @param  iterable<SettlementLateCase>  $cases
     * @return array<int, array<string, mixed>|null> keyed by case id
     */
    public function forCases(iterable $cases): array
    {
        $list = [];
        foreach ($cases as $case) {
            $list[(int) $case->id] = $case;
        }
        $result = [];
        $eligible = [];
        foreach ($list as $id => $case) {
            if (in_array((string) $case->status, ['posted', 'reversed'], true)) {
                $eligible[$id] = $case;
            } else {
                $result[$id] = null;
            }
        }
        if ($eligible === []) {
            ksort($result);

            return $result;
        }

        $adjustmentsByCase = [];
        foreach (SettlementAdjustment::query()->whereIn('late_case_id', array_keys($eligible))->orderBy('id')->get() as $adjustment) {
            $adjustmentsByCase[(int) $adjustment->late_case_id][] = $adjustment;
        }

        $needed = [];
        foreach ($eligible as $case) {
            if ($case->target_settlement_id !== null) {
                $needed[(int) $case->target_settlement_id] = true;
            }
            foreach ($adjustmentsByCase[(int) $case->id] ?? [] as $adjustment) {
                if ($adjustment->target_settlement_id !== null) {
                    $needed[(int) $adjustment->target_settlement_id] = true;
                }
                if ($adjustment->reserved_target_settlement_id !== null) {
                    $needed[(int) $adjustment->reserved_target_settlement_id] = true;
                }
            }
        }

        $settlements = [];
        $itemsAgg = [];
        $targetedBySettlement = [];
        $carryBySettlement = [];
        $loadedSettlements = [];
        $loadedTargeted = [];
        $loadedCarry = [];
        $frontier = array_keys($needed);
        while ($frontier !== []) {
            $newIds = array_values(array_diff($frontier, $loadedSettlements));
            if ($newIds === []) {
                break;
            }
            foreach ($newIds as $id) {
                $loadedSettlements[$id] = true;
            }
            foreach (Settlement::query()->whereIn('id', $newIds)->get() as $settlement) {
                $settlements[(int) $settlement->id] = $settlement;
            }
            foreach (DB::table('settlement_items')
                ->selectRaw('settlement_id, count(*) as item_rows, coalesce(sum(consumption_krw), 0) as consumption_krw, coalesce(sum(commission_krw), 0) as commission_krw')
                ->whereIn('settlement_id', $newIds)
                ->groupBy('settlement_id')
                ->get() as $row) {
                $itemsAgg[(int) $row->settlement_id] = [
                    'rows' => (int) $row->item_rows,
                    'consumption_krw' => (int) $row->consumption_krw,
                    'commission_krw' => (int) $row->commission_krw,
                ];
            }
            $targetNew = array_values(array_diff($newIds, $loadedTargeted));
            if ($targetNew !== []) {
                foreach ($targetNew as $id) {
                    $loadedTargeted[$id] = true;
                    $targetedBySettlement[$id] = [];
                }
                foreach (SettlementAdjustment::query()->whereIn('target_settlement_id', $targetNew)->orderBy('id')->get() as $adjustment) {
                    $targetedBySettlement[(int) $adjustment->target_settlement_id][] = $adjustment;
                }
            }
            $carryNew = array_values(array_diff($newIds, $loadedCarry));
            $next = [];
            if ($carryNew !== []) {
                foreach ($carryNew as $id) {
                    $loadedCarry[$id] = true;
                }
                $carryKeys = array_map(static fn (int $id): string => 'carry:settlement:'.$id, $carryNew);
                $carryRows = SettlementAdjustment::query()
                    ->where(function ($query) use ($carryKeys, $carryNew): void {
                        $query->whereIn('adjustment_key', $carryKeys)
                            ->orWhere(function ($inner) use ($carryNew): void {
                                $inner->whereIn('original_settlement_id', $carryNew)
                                    ->where('adjustment_key', 'like', 'carry:settlement:%');
                            });
                    })
                    ->orderBy('id')
                    ->get();
                foreach ($carryRows as $carry) {
                    $originalId = $carry->original_settlement_id !== null
                        ? (int) $carry->original_settlement_id
                        : (int) preg_replace('/\D+/', '', substr((string) $carry->adjustment_key, strlen('carry:settlement:')));
                    if ($originalId <= 0) {
                        continue;
                    }
                    if (! isset($carryBySettlement[$originalId])) {
                        $carryBySettlement[$originalId] = $carry;
                    }
                    if ($carry->target_settlement_id !== null) {
                        $next[(int) $carry->target_settlement_id] = true;
                    }
                }
            }
            $frontier = array_keys($next);
        }

        foreach ($eligible as $id => $case) {
            $result[$id] = $this->computeCase(
                $case,
                $adjustmentsByCase[$id] ?? [],
                $settlements,
                $itemsAgg,
                $targetedBySettlement,
                $carryBySettlement,
            );
        }
        ksort($result);

        return $result;
    }

    /** @return array<string, mixed>|null */
    public function forCase(SettlementLateCase $case): ?array
    {
        return $this->forCases([$case])[(int) $case->id] ?? null;
    }

    /**
     * Throw when a posted/reversed case has structural, reference or detail
     * anomalies that make it unsafe for a further financial write.
     */
    public function assertCaseStructureValid(SettlementLateCase $case): void
    {
        $progress = $this->forCase($case);
        if ($progress !== null && $progress['anomalies'] !== []) {
            throw new DomainException(__('settlements.late.errors.case_needs_review'));
        }
    }

    /**
     * @param  list<SettlementAdjustment>  $adjustments
     * @param  array<int, Settlement>  $settlements
     * @param  array<int, array{rows:int,consumption_krw:int,commission_krw:int}>  $itemsAgg
     * @param  array<int, list<SettlementAdjustment>>  $targetedBySettlement
     * @param  array<int, SettlementAdjustment>  $carryBySettlement
     * @return array<string, mixed>
     */
    private function computeCase(
        SettlementLateCase $case,
        array $adjustments,
        array $settlements,
        array $itemsAgg,
        array $targetedBySettlement,
        array $carryBySettlement,
    ): array {
        $isReversed = (string) $case->status === 'reversed';
        $prefix = $isReversed ? 'reversal' : 'revision';
        $anomalies = [];
        $addAnomaly = function (string $code, ?int $adjustmentId, ?int $targetId) use (&$anomalies): void {
            $key = $code.'|'.($adjustmentId ?? 'n').'|'.($targetId ?? 'n');
            if (! isset($anomalies[$key])) {
                $anomalies[$key] = [
                    'code' => $code,
                    'adjustment_id' => $adjustmentId,
                    'target_settlement_id' => $targetId,
                    'message_key' => 'settlements.late.posting_progress.anomalies.'.$code,
                ];
            }
        };

        $principalKey = 'late:order:'.(int) $case->source_order_id.':principal';
        $principal = null;
        $revisionAdjustments = [];
        $extra = [];
        foreach ($adjustments as $adjustment) {
            $key = (string) $adjustment->adjustment_key;
            if ($key === $principalKey) {
                if ($principal === null) {
                    $principal = $adjustment;
                } else {
                    $extra[] = $adjustment;
                }

                continue;
            }
            if (preg_match('/^late:case:'.preg_quote((string) $case->id, '/').':revision:(\d+)$/', $key, $matches) === 1) {
                $revision = (int) $matches[1];
                if ($revision >= 2 && $revision <= (int) $case->revision && ! isset($revisionAdjustments[$revision])) {
                    $revisionAdjustments[$revision] = $adjustment;

                    continue;
                }
            }
            $extra[] = $adjustment;
        }

        if ($principal === null) {
            $addAnomaly('missing_adjustment', null, $case->target_settlement_id === null ? null : (int) $case->target_settlement_id);
        } elseif (! $this->adjustmentReferenceValid($case, $principal)
            || (int) $principal->revision !== 1
            || (string) $principal->kind !== 'late_order') {
            $addAnomaly('adjustment_reference_mismatch', (int) $principal->id, $principal->target_settlement_id === null ? null : (int) $principal->target_settlement_id);
        }
        for ($revision = 2; $revision <= (int) $case->revision; $revision++) {
            if (! isset($revisionAdjustments[$revision])) {
                $addAnomaly('missing_adjustment', null, $case->target_settlement_id === null ? null : (int) $case->target_settlement_id);
            } elseif ((int) $revisionAdjustments[$revision]->revision !== $revision
                || ! $this->adjustmentReferenceValid($case, $revisionAdjustments[$revision])) {
                $addAnomaly('adjustment_reference_mismatch', (int) $revisionAdjustments[$revision]->id, $revisionAdjustments[$revision]->target_settlement_id === null ? null : (int) $revisionAdjustments[$revision]->target_settlement_id);
            }
        }
        foreach ($extra as $adjustment) {
            $addAnomaly('unexpected_adjustment', (int) $adjustment->id, $adjustment->target_settlement_id === null ? null : (int) $adjustment->target_settlement_id);
        }
        foreach ($adjustments as $adjustment) {
            if (! $this->adjustmentReferenceValid($case, $adjustment)) {
                $addAnomaly('adjustment_reference_mismatch', (int) $adjustment->id, $adjustment->target_settlement_id === null ? null : (int) $adjustment->target_settlement_id);
            }
        }

        $netConsumption = (int) collect($adjustments)->sum('consumption_delta_krw');
        $netCommission = (int) collect($adjustments)->sum('commission_delta_krw');
        if ($isReversed) {
            if ($netConsumption !== 0 || $netCommission !== 0) {
                $addAnomaly('net_mismatch', null, $case->target_settlement_id === null ? null : (int) $case->target_settlement_id);
            }
        } elseif ($netConsumption !== (int) $case->confirmed_consumption_krw || $netCommission !== (int) $case->confirmed_commission_krw) {
            $addAnomaly('net_mismatch', null, $case->target_settlement_id === null ? null : (int) $case->target_settlement_id);
        }

        $caseTargetId = $case->target_settlement_id === null ? null : (int) $case->target_settlement_id;
        if ($caseTargetId === null) {
            $addAnomaly('case_target_invalid', null, null);
        } else {
            $caseTarget = $settlements[$caseTargetId] ?? null;
            if ($caseTarget === null
                || (int) $caseTarget->agent_id !== (int) $case->agent_id
                || $caseTarget->period_start->toDateString() <= $case->source_period_end->toDateString()
                || ! in_array((string) $caseTarget->status, self::ALLOWED_TARGET_STATUSES, true)) {
                $addAnomaly('case_target_invalid', null, $caseTargetId);
            }
        }

        $items = [];
        $targetBuckets = [];
        foreach ($adjustments as $adjustment) {
            $consumptionDelta = (int) $adjustment->consumption_delta_krw;
            $commissionDelta = (int) $adjustment->commission_delta_krw;
            $targetId = $adjustment->target_settlement_id === null ? null : (int) $adjustment->target_settlement_id;
            $reservedId = $adjustment->reserved_target_settlement_id === null ? null : (int) $adjustment->reserved_target_settlement_id;
            $state = 'pending_posting';
            $reasonCode = null;
            $itemTargetId = $targetId;
            $itemReservedId = $reservedId;
            $targetStatus = null;
            $targetGeneration = null;
            $targetPeriodStart = null;
            $targetPeriodEnd = null;
            $attributedSettlementId = null;

            if ($targetId !== null) {
                $attributedSettlementId = $targetId;
                if ($reservedId !== null && $reservedId !== $targetId) {
                    $addAnomaly('target_reference_invalid', (int) $adjustment->id, $targetId);
                    $reasonCode = 'target_reference_invalid';
                }
                $target = $settlements[$targetId] ?? null;
                if ($target === null
                    || (int) $target->agent_id !== (int) $case->agent_id
                    || $target->period_start->toDateString() <= $case->source_period_end->toDateString()) {
                    $addAnomaly('target_reference_invalid', (int) $adjustment->id, $targetId);
                    $state = 'pending_posting';
                    $reasonCode = 'target_reference_invalid';
                } elseif (! in_array((string) $target->status, self::ALLOWED_TARGET_STATUSES, true)) {
                    $addAnomaly('target_status_invalid', (int) $adjustment->id, $targetId);
                    $state = 'pending_posting';
                    $reasonCode = 'target_status_invalid';
                    $targetStatus = (string) $target->status;
                    $targetGeneration = (string) $target->generation_status;
                    $targetPeriodStart = $target->period_start->toDateString();
                    $targetPeriodEnd = $target->period_end->toDateString();
                } else {
                    $targetStatus = (string) $target->status;
                    $targetGeneration = (string) $target->generation_status;
                    $targetPeriodStart = $target->period_start->toDateString();
                    $targetPeriodEnd = $target->period_end->toDateString();
                    $settledLike = in_array($targetStatus, ['settled', 'paid', 'reconciled'], true);
                    $pendingLike = in_array($targetStatus, ['pending_review', 'rejected', 'approved'], true);
                    $rolledBack = $this->isRolledBackTarget($target, $itemsAgg[$targetId] ?? null);
                    if ($targetGeneration !== 'generated') {
                        if ($rolledBack) {
                            $state = 'pending_posting';
                            $reasonCode = 'target_rolled_back';
                        } else {
                            $addAnomaly('target_detail_mismatch', (int) $adjustment->id, $targetId);
                            $state = $pendingLike ? 'pending_posting' : ($settledLike ? 'settled' : 'pending_posting');
                            $reasonCode = 'target_detail_mismatch';
                        }
                    } else {
                        $detailError = $this->targetDetailError($target, $itemsAgg[$targetId] ?? null, $targetedBySettlement[$targetId] ?? []);
                        if ($detailError !== null) {
                            $addAnomaly($detailError, (int) $adjustment->id, $targetId);
                            $state = $pendingLike ? 'posted_pending_settlement' : ($settledLike ? 'settled' : 'pending_posting');
                            $reasonCode = $detailError;
                        } else {
                            $state = $settledLike ? 'settled' : 'posted_pending_settlement';
                        }
                    }
                }
            } elseif ($reservedId !== null) {
                $reserved = $settlements[$reservedId] ?? null;
                if ($reserved === null || (int) $reserved->agent_id !== (int) $case->agent_id) {
                    $addAnomaly('target_reference_invalid', (int) $adjustment->id, $reservedId);
                    $state = 'pending_posting';
                    $reasonCode = 'target_reference_invalid';
                } else {
                    $state = 'pending_posting';
                    $reasonCode = 'reserved_only';
                    $attributedSettlementId = $reservedId;
                    $targetStatus = (string) $reserved->status;
                    $targetGeneration = (string) $reserved->generation_status;
                    $targetPeriodStart = $reserved->period_start->toDateString();
                    $targetPeriodEnd = $reserved->period_end->toDateString();
                }
            } else {
                $state = 'pending_posting';
                $reasonCode = 'unassigned';
            }

            $items[] = [
                'adjustment_id' => (int) $adjustment->id,
                'adjustment_key' => (string) $adjustment->adjustment_key,
                'kind' => (string) $adjustment->kind,
                'revision' => (int) $adjustment->revision,
                'consumption_delta_krw' => $consumptionDelta,
                'commission_delta_krw' => $commissionDelta,
                'target_settlement_id' => $itemTargetId,
                'reserved_target_settlement_id' => $itemReservedId,
                'target_period_start' => $targetPeriodStart,
                'target_period_end' => $targetPeriodEnd,
                'target_status' => $targetStatus,
                'target_generation_status' => $targetGeneration,
                'eligible_period_start' => $adjustment->eligible_period_start->toDateString(),
                'state' => $state,
                'reason_code' => $reasonCode,
            ];

            if ($attributedSettlementId !== null) {
                if (! isset($targetBuckets[$attributedSettlementId])) {
                    $targetBuckets[$attributedSettlementId] = ['states' => [], 'adjustment_ids' => []];
                }
                $targetBuckets[$attributedSettlementId]['states'][] = $state;
                $targetBuckets[$attributedSettlementId]['adjustment_ids'][] = (int) $adjustment->id;
            }
        }

        $targets = [];
        $carryEntries = [];
        $carryPending = false;
        foreach ($targetBuckets as $settlementId => $bucket) {
            $settlement = $settlements[$settlementId] ?? null;
            $targetAnomaly = false;
            foreach ($anomalies as $anomaly) {
                if ($anomaly['target_settlement_id'] !== null && (int) $anomaly['target_settlement_id'] === $settlementId) {
                    $targetAnomaly = true;
                    break;
                }
            }
            if ($targetAnomaly) {
                $targetState = 'needs_review';
            } elseif (in_array('pending_posting', $bucket['states'], true)) {
                $targetState = 'pending_posting';
            } elseif (in_array('posted_pending_settlement', $bucket['states'], true)) {
                $targetState = 'posted_pending_settlement';
            } else {
                $targetState = 'settled';
            }
            $carryState = null;
            if ($targetState === 'settled' && $settlement !== null) {
                $visited = [];
                $resolution = $this->evaluateCarry(
                    $settlementId,
                    $settlements,
                    $itemsAgg,
                    $targetedBySettlement,
                    $carryBySettlement,
                    $anomalies,
                    $addAnomaly,
                    $visited,
                );
                $carryState = $resolution['state'];
                array_push($carryEntries, ...$resolution['entries']);
                if ($resolution['state'] === 'pending_unclaimed' || $resolution['state'] === 'pending_unsettled') {
                    $carryPending = true;
                }
            }
            $targets[$settlementId] = [
                'settlement_id' => $settlementId,
                'period_start' => $settlement?->period_start?->toDateString(),
                'period_end' => $settlement?->period_end?->toDateString(),
                'status' => $settlement === null ? null : (string) $settlement->status,
                'generation_status' => $settlement === null ? null : (string) $settlement->generation_status,
                'state' => $targetState,
                'adjustment_ids' => array_values(array_unique($bucket['adjustment_ids'])),
                'carry_chain_state' => $carryState,
            ];
        }
        ksort($targets);

        $anomalyList = array_values($anomalies);
        $pendingNet = ['consumption_krw' => 0, 'commission_krw' => 0];
        $postedUnsettledNet = ['consumption_krw' => 0, 'commission_krw' => 0];
        $settledNet = ['consumption_krw' => 0, 'commission_krw' => 0];
        foreach ($items as $item) {
            $bucket = match ($item['state']) {
                'settled' => 'settled',
                'posted_pending_settlement' => 'posted_unsettled',
                default => 'pending',
            };
            if ($bucket === 'settled') {
                $settledNet['consumption_krw'] += $item['consumption_delta_krw'];
                $settledNet['commission_krw'] += $item['commission_delta_krw'];
            } elseif ($bucket === 'posted_unsettled') {
                $postedUnsettledNet['consumption_krw'] += $item['consumption_delta_krw'];
                $postedUnsettledNet['commission_krw'] += $item['commission_delta_krw'];
            } else {
                $pendingNet['consumption_krw'] += $item['consumption_delta_krw'];
                $pendingNet['commission_krw'] += $item['commission_delta_krw'];
            }
        }

        if ($anomalyList !== []) {
            $state = 'needs_review';
            $labelKey = 'settlements.late.posting_progress.needs_review';
        } elseif (in_array('pending_posting', array_column($items, 'state'), true)) {
            $state = 'pending_posting';
            $labelKey = 'settlements.late.posting_progress.'.$prefix.'.pending_posting';
        } elseif (in_array('posted_pending_settlement', array_column($items, 'state'), true) || $carryPending) {
            $state = 'posted_pending_settlement';
            $labelKey = 'settlements.late.posting_progress.'.$prefix.'.posted_pending_settlement';
        } else {
            $state = 'settled';
            $labelKey = 'settlements.late.posting_progress.'.$prefix.'.settled';
        }

        return [
            'state' => $state,
            'label_key' => $labelKey,
            'is_reversed' => $isReversed,
            'pending_net' => $pendingNet,
            'posted_unsettled_net' => $postedUnsettledNet,
            'settled_net' => $settledNet,
            'items' => $items,
            'targets' => array_values($targets),
            'anomalies' => $anomalyList,
            'carry' => $carryEntries,
        ];
    }

    private function adjustmentReferenceValid(SettlementLateCase $case, SettlementAdjustment $adjustment): bool
    {
        if ((int) ($adjustment->late_case_id ?? 0) !== (int) $case->id) {
            return false;
        }
        if ((int) $adjustment->agent_id !== (int) $case->agent_id) {
            return false;
        }
        if ((int) ($adjustment->source_order_id ?? 0) !== (int) $case->source_order_id) {
            return false;
        }
        $caseCommission = $case->order_commission_id === null ? null : (int) $case->order_commission_id;
        $adjustmentCommission = $adjustment->order_commission_id === null ? null : (int) $adjustment->order_commission_id;
        if ($caseCommission === null ? $adjustmentCommission !== null : $adjustmentCommission !== $caseCommission) {
            return false;
        }
        if (! in_array((string) $adjustment->kind, ['late_order', 'late_reversal'], true)) {
            return false;
        }
        $snapshot = $adjustment->snapshot;
        if (array_key_exists('late_case_id', $snapshot) && (int) $snapshot['late_case_id'] !== (int) $case->id) {
            return false;
        }
        if (array_key_exists('late_case_revision', $snapshot) && $adjustment->revision !== null && (int) $snapshot['late_case_revision'] !== (int) $adjustment->revision) {
            return false;
        }
        if (array_key_exists('adjustment_kind', $snapshot) && (string) $snapshot['adjustment_kind'] !== (string) $adjustment->kind) {
            return false;
        }

        return true;
    }

    /** @param array{rows:int,consumption_krw:int,commission_krw:int}|null $agg */
    private function isRolledBackTarget(Settlement $target, ?array $agg): bool
    {
        $rows = $agg['rows'] ?? 0;
        $itemConsumption = $agg['consumption_krw'] ?? 0;
        $itemCommission = $agg['commission_krw'] ?? 0;

        return in_array((string) $target->status, ['pending_review', 'rejected'], true)
            && in_array((string) $target->generation_status, ['pending', 'unverified'], true)
            && (int) $target->item_count === 0
            && $rows === 0
            && $itemConsumption === 0
            && $itemCommission === 0
            && (int) $target->total_consumption_krw === 0
            && (int) $target->total_commission_krw === 0
            && $target->generated_at === null;
    }

    /**
     * @param  array{rows:int,consumption_krw:int,commission_krw:int}|null  $agg
     * @param  list<SettlementAdjustment>  $targeted
     */
    private function targetDetailError(Settlement $target, ?array $agg, array $targeted): ?string
    {
        $rows = $agg['rows'] ?? 0;
        $itemConsumption = $agg['consumption_krw'] ?? 0;
        $itemCommission = $agg['commission_krw'] ?? 0;
        $adjustmentConsumption = (int) collect($targeted)->sum('consumption_delta_krw');
        $adjustmentCommission = (int) collect($targeted)->sum('commission_delta_krw');
        if ((int) $target->total_consumption_krw !== $itemConsumption + $adjustmentConsumption
            || (int) $target->total_commission_krw !== $itemCommission + $adjustmentCommission
            || (int) $target->item_count !== $rows + count($targeted)) {
            return 'target_detail_mismatch';
        }
        $snapshot = is_array($target->snapshot) ? $target->snapshot : [];
        $snapshotAdjustments = (array) ($snapshot['adjustments'] ?? []);
        $expected = $targeted === []
            ? []
            : collect($targeted)->map(static fn (SettlementAdjustment $a): array => [
                'id' => (int) $a->id,
                'key' => (string) $a->adjustment_key,
                'consumption_delta_krw' => (int) $a->consumption_delta_krw,
                'commission_delta_krw' => (int) $a->commission_delta_krw,
                'reason' => (string) $a->reason,
            ])->values()->all();
        $actualNormalized = collect($snapshotAdjustments)->map(static function (mixed $entry): array {
            $entry = is_array($entry) ? $entry : [];

            return [
                'id' => (int) ($entry['id'] ?? 0),
                'key' => (string) ($entry['key'] ?? ''),
                'consumption_delta_krw' => (int) ($entry['consumption_delta_krw'] ?? 0),
                'commission_delta_krw' => (int) ($entry['commission_delta_krw'] ?? 0),
                'reason' => (string) ($entry['reason'] ?? ''),
            ];
        })->values()->all();
        if (SettlementFactHasher::hash($actualNormalized) !== SettlementFactHasher::hash($expected)) {
            return 'target_detail_mismatch';
        }
        if ((int) ($snapshot['adjustment_count'] ?? -1) !== count($snapshotAdjustments) || count($snapshotAdjustments) !== count($targeted)) {
            return 'target_detail_mismatch';
        }

        return null;
    }

    /**
     * @param  array<int, Settlement>  $settlements
     * @param  array<int, array{rows:int,consumption_krw:int,commission_krw:int}>  $itemsAgg
     * @param  array<int, list<SettlementAdjustment>>  $targetedBySettlement
     * @param  array<int, SettlementAdjustment>  $carryBySettlement
     * @param  list<array<string, mixed>>  $anomalies
     * @param  callable(string, ?int, ?int): void  $addAnomaly
     * @param  list<int>  $visited
     * @return array{state: string, entries: list<array<string, mixed>>}
     */
    private function evaluateCarry(
        int $sourceId,
        array $settlements,
        array $itemsAgg,
        array $targetedBySettlement,
        array $carryBySettlement,
        array &$anomalies,
        callable $addAnomaly,
        array &$visited,
    ): array {
        if (in_array($sourceId, $visited, true)) {
            $addAnomaly('carry_cycle', null, $sourceId);

            return [
                'state' => 'invalid',
                'entries' => [$this->carryEntry($sourceId, null, $settlements[$sourceId] ?? null, null, 'invalid')],
            ];
        }
        $visited[] = $sourceId;
        $source = $settlements[$sourceId] ?? null;
        $carry = $carryBySettlement[$sourceId] ?? null;
        if ($source !== null && (int) $source->total_commission_krw >= 0
            && ($carry === null || (int) $carry->commission_delta_krw === 0)) {
            return [
                'state' => 'resolved',
                'entries' => $carry === null ? [] : [$this->carryEntry($sourceId, $carry, $source, null, 'resolved')],
            ];
        }
        if ($source === null || $carry === null
            || (string) $carry->kind !== 'negative_balance_carry'
            || (int) $carry->agent_id !== (int) $source->agent_id
            || (int) ($carry->original_settlement_id ?? 0) !== $sourceId
            || (int) $carry->consumption_delta_krw !== 0
            || (int) $carry->commission_delta_krw !== min(0, (int) $source->total_commission_krw)) {
            $addAnomaly('carry_invalid', null, $sourceId);

            return [
                'state' => 'invalid',
                'entries' => [$this->carryEntry($sourceId, $carry, $source, null, 'invalid')],
            ];
        }
        $targetId = $carry->target_settlement_id === null ? null : (int) $carry->target_settlement_id;
        if ($targetId === null) {
            return [
                'state' => 'pending_unclaimed',
                'entries' => [$this->carryEntry($sourceId, $carry, $source, null, 'pending_unclaimed')],
            ];
        }
        $target = $settlements[$targetId] ?? null;
        if ($target === null
            || (int) $target->agent_id !== (int) $source->agent_id
            || $target->period_start->toDateString() <= $source->period_end->toDateString()) {
            $addAnomaly('carry_invalid', null, $sourceId);

            return [
                'state' => 'invalid',
                'entries' => [$this->carryEntry($sourceId, $carry, $source, $target, 'invalid')],
            ];
        }
        if ((string) $target->generation_status !== 'generated') {
            if ($this->isRolledBackTarget($target, $itemsAgg[$targetId] ?? null)) {
                return [
                    'state' => 'pending_unsettled',
                    'entries' => [$this->carryEntry($sourceId, $carry, $source, $target, 'pending_unsettled')],
                ];
            }
            $addAnomaly('carry_detail_mismatch', null, $sourceId);

            return [
                'state' => 'invalid',
                'entries' => [$this->carryEntry($sourceId, $carry, $source, $target, 'invalid')],
            ];
        }
        $targeted = $targetedBySettlement[$targetId] ?? [];
        $containsCarry = false;
        foreach ($targeted as $adjustment) {
            if ((int) $adjustment->id === (int) $carry->id) {
                $containsCarry = true;
                break;
            }
        }
        if (! $containsCarry || $this->targetDetailError($target, $itemsAgg[$targetId] ?? null, $targeted) !== null) {
            $addAnomaly('carry_detail_mismatch', null, $sourceId);

            return [
                'state' => 'invalid',
                'entries' => [$this->carryEntry($sourceId, $carry, $source, $target, 'invalid')],
            ];
        }
        if (! in_array((string) $target->status, ['settled', 'paid', 'reconciled'], true)) {
            return [
                'state' => 'pending_unsettled',
                'entries' => [$this->carryEntry($sourceId, $carry, $source, $target, 'pending_unsettled')],
            ];
        }
        $next = $this->evaluateCarry(
            $targetId,
            $settlements,
            $itemsAgg,
            $targetedBySettlement,
            $carryBySettlement,
            $anomalies,
            $addAnomaly,
            $visited,
        );

        return [
            'state' => $next['state'],
            'entries' => [
                $this->carryEntry($sourceId, $carry, $source, $target, $next['state'] === 'invalid' ? 'invalid' : $next['state']),
                ...$next['entries'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function carryEntry(int $sourceId, ?SettlementAdjustment $carry, ?Settlement $source, ?Settlement $target, string $state): array
    {
        return [
            'source_settlement_id' => $sourceId,
            'carry_adjustment_id' => $carry === null ? null : (int) $carry->id,
            'carry_delta_krw' => $carry === null ? null : (int) $carry->commission_delta_krw,
            'target_settlement_id' => $carry?->target_settlement_id === null ? null : (int) $carry->target_settlement_id,
            'target_status' => $target === null ? null : (string) $target->status,
            'target_period_start' => $target?->period_start?->toDateString(),
            'target_period_end' => $target?->period_end?->toDateString(),
            'state' => $state,
        ];
    }
}
