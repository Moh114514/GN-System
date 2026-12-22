<?php

namespace App\Modules\Settlement\Application\Services;

use App\Infrastructure\Reporting\ReportDataVersion;
use App\Infrastructure\Time\BusinessClock;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Settlement\Application\Contracts\DirectCommissionConfigurationGateway;
use App\Modules\Settlement\Application\Contracts\DirectOrderCommissionGateway;
use App\Modules\Settlement\Application\Data\DirectOrderCommissionData;
use App\Modules\Settlement\Application\Data\RestoreDirectOrderCommissionData;
use App\Modules\Settlement\Infrastructure\Models\DirectOrderCommission;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

final readonly class DatabaseDirectOrderCommissionGateway implements DirectOrderCommissionGateway
{
    public function __construct(
        private DirectCommissionConfigurationGateway $configuration,
        private AccessContextResolver $access,
        private AuditRecorder $audit,
        private BusinessClock $clock,
    ) {}

    public function recordForCompletedOrder(DirectOrderCommissionData $data): int
    {
        $attempt = 0;
        while (true) {
            try {
                $commissionId = DB::transaction(function () use ($data): int {
                    // Lock all rows, including voided history, so a concurrent restore/void
                    // cannot change the active set between the duplicate check and the insert.
                    $commissions = DirectOrderCommission::query()
                        ->where('order_id', $data->orderId)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();
                    $active = $commissions->where('status', 'active')->values();
                    if ($active->count() > 1) {
                        throw new DomainException(__('settlements.direct_commission.errors.multiple_active'));
                    }

                    $rate = $this->configuration->rateForDate($data->completedAt);
                    if ($rate === null) {
                        throw new DomainException(__('settlements.direct_commission.errors.rate_missing'));
                    }
                    $rateBps = (int) $rate['rate_bps'];
                    $commissionAmount = $this->commissionAmount($data->orderAmountKrw, $rateBps);

                    if ($active->count() === 1) {
                        $existing = $active->first();
                        if (! $this->matchesTarget($existing, $data->ownerId, $rateBps, $data->orderAmountKrw, $commissionAmount)) {
                            throw new DomainException(__('settlements.direct_commission.errors.active_conflict'));
                        }

                        return (int) $existing->id;
                    }

                    $commission = DirectOrderCommission::query()->create([
                        'order_id' => $data->orderId,
                        'owner_id' => $data->ownerId,
                        'rate_bps' => $rateBps,
                        'order_amount_krw' => $data->orderAmountKrw,
                        'commission_amount_krw' => $commissionAmount,
                        'completed_at' => $data->completedAt,
                        'status' => 'active',
                        'rule_snapshot' => [
                            'rate_id' => $rate['id'],
                            'rate_bps' => $rateBps,
                            'effective_from' => $rate['effective_from'],
                            'effective_until' => $rate['effective_until'],
                            'order_amount_krw' => $data->orderAmountKrw,
                            'commission_amount_krw' => $commissionAmount,
                            'owner_id_at_completion' => $data->ownerId,
                            'completed_at' => $data->completedAt->toIso8601String(),
                            'direct_channel' => $data->directChannel,
                        ],
                    ]);
                    $this->audit->record(
                        description: __('settlements.direct_commission.audit.commission_created'),
                        properties: $commission->rule_snapshot,
                        causerId: $data->actorId,
                        subject: $commission,
                        logName: 'direct-commission',
                        event: 'calculated',
                        ipAddress: $data->ipAddress,
                    );

                    return (int) $commission->id;
                }, 3);

                app(ReportDataVersion::class)->bump();

                return $commissionId;
            } catch (QueryException $exception) {
                if ($attempt >= 1 || ! $this->isUniqueViolation($exception)) {
                    throw $exception;
                }
                // A concurrent completion inserted the active row after our lock read.
                // Retry once: the next pass locks it and validates it against this input.
                $attempt++;
            }
        }
    }

    public function restoreForCompletedOrder(RestoreDirectOrderCommissionData $data): int
    {
        $attempt = 0;
        while (true) {
            try {
                $commissionId = DB::transaction(function () use ($data): int {
                    $commissions = DirectOrderCommission::query()
                        ->where('order_id', $data->orderId)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();
                    $active = $commissions->where('status', 'active')->values();
                    if ($active->count() > 1) {
                        throw new DomainException(__('settlements.direct_commission.errors.multiple_active'));
                    }

                    $targetCommission = $this->commissionAmount($data->orderAmountKrw, $data->originalRateBps);
                    if ($active->count() === 1) {
                        $existing = $active->first();
                        if (! $this->matchesTarget($existing, $data->ownerId, $data->originalRateBps, $data->orderAmountKrw, $targetCommission)) {
                            throw new DomainException(__('settlements.direct_commission.errors.active_conflict'));
                        }

                        return (int) $existing->id;
                    }

                    $prepared = $this->prepareRestoredSnapshot($data, $commissions);
                    $restoredAt = $prepared['restored_at'];
                    $reason = $prepared['reason'];
                    $restoredFromId = $prepared['restored_from_commission_id'];

                    $commission = DirectOrderCommission::query()->create([
                        'order_id' => $data->orderId,
                        'owner_id' => $data->ownerId,
                        'rate_bps' => $data->originalRateBps,
                        'order_amount_krw' => $data->orderAmountKrw,
                        'commission_amount_krw' => $targetCommission,
                        'completed_at' => $data->completedAt,
                        'status' => 'active',
                        'rule_snapshot' => $prepared['snapshot'],
                    ]);

                    $this->audit->record(
                        description: __('settlements.direct_commission.audit.commission_restored'),
                        properties: [
                            'before' => [
                                'owner_id' => $prepared['snapshot_owner_id'],
                                'rate_bps' => $data->originalRateBps,
                                'order_amount_krw' => $data->originalOrderAmountKrw,
                                'commission_amount_krw' => $data->originalCommissionAmountKrw,
                                'completed_at' => $data->completedAt->toIso8601String(),
                            ],
                            'after' => [
                                'owner_id' => $data->ownerId,
                                'rate_bps' => $data->originalRateBps,
                                'order_amount_krw' => $data->orderAmountKrw,
                                'commission_amount_krw' => $targetCommission,
                                'completed_at' => $data->completedAt->toIso8601String(),
                            ],
                            'restored_from_commission_id' => $restoredFromId,
                            'restored_at' => $restoredAt,
                            'reason' => $reason,
                            'actor_id' => $data->actorId,
                            'restore_basis' => 'confirmed_snapshot',
                        ],
                        causerId: $data->actorId,
                        subject: $commission,
                        logName: 'direct-commission',
                        event: 'restored',
                        ipAddress: $data->ipAddress,
                    );

                    return (int) $commission->id;
                }, 3);

                app(ReportDataVersion::class)->bump();

                return $commissionId;
            } catch (QueryException $exception) {
                if ($attempt >= 1 || ! $this->isUniqueViolation($exception)) {
                    throw $exception;
                }
                // A concurrent restore created the active row first; retry once to
                // validate that row against the same restore target and return its ID.
                $attempt++;
            }
        }
    }

    public function voidForOrder(int $orderId, int $actorId, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new DomainException(__('settlements.direct_commission.errors.void_reason_required'));
        }

        $voided = DB::transaction(function () use ($orderId, $actorId, $reason): int {
            $commissions = DirectOrderCommission::query()
                ->where('order_id', $orderId)
                ->where('status', 'active')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($commissions as $commission) {
                $commission->update([
                    'status' => 'voided',
                    'voided_at' => $this->clock->now(),
                    'voided_by' => $actorId,
                    'void_reason' => $reason,
                ]);
                $this->audit->record(
                    description: __('settlements.direct_commission.audit.commission_voided'),
                    properties: ['reason' => $reason, 'commission_id' => $commission->id],
                    causerId: $actorId,
                    subject: $commission,
                    logName: 'direct-commission',
                    event: 'voided',
                    ipAddress: null,
                );
            }

            return $commissions->count();
        }, 3);

        if ($voided > 0) {
            app(ReportDataVersion::class)->bump();
        }
    }

    public function recordsForViewer(?CarbonImmutable $from = null, ?CarbonImmutable $to = null, ?int $ownerId = null): array
    {
        $context = $this->access->current();
        $context->authorize('direct.commissions.view');
        $organizationRead = $context->isSuperAdmin() || $context->hasScope('direct.commissions.view', 'organization_read');
        if (! $organizationRead && ! $context->hasScope('direct.commissions.view', 'own')) {
            abort(403);
        }
        $query = DirectOrderCommission::query()->orderByDesc('completed_at')->orderByDesc('id');
        if ($from !== null && $to !== null) {
            $query->whereBetween('completed_at', [$from, $to]);
        }
        if ($ownerId !== null) {
            $query->where('owner_id', $ownerId);
        }
        if (! $organizationRead) {
            $query->where('owner_id', $context->userId);
        }

        return $query->get()->map(fn (DirectOrderCommission $commission): array => [
            'id' => (int) $commission->id,
            'order_id' => (int) $commission->order_id,
            'owner_id' => $commission->owner_id === null ? null : (int) $commission->owner_id,
            'rate_bps' => (int) $commission->rate_bps,
            'order_amount_krw' => (int) $commission->order_amount_krw,
            'commission_amount_krw' => (int) $commission->commission_amount_krw,
            'completed_at' => $commission->completed_at->format('Y-m-d H:i'),
            'status' => (string) $commission->status,
            'direct_channel' => data_get($commission->rule_snapshot, 'direct_channel.name'),
        ])->all();
    }

    private function commissionAmount(int $orderAmountKrw, int $rateBps): int
    {
        return BigDecimal::of($orderAmountKrw)
            ->multipliedBy($rateBps)
            ->dividedBy(10000, 0, RoundingMode::HalfUp)
            ->toInt();
    }

    /**
     * Historical direct rows may have been calculated with truncation. They are
     * accepted only as restore evidence; every newly created row uses HALF_UP.
     */
    private function legacyCommissionAmount(int $orderAmountKrw, int $rateBps): int
    {
        $product = $orderAmountKrw * $rateBps;

        return (int) (($product - ($product % 10000)) / 10000);
    }

    private function directCommissionAmountMatches(int $orderAmountKrw, int $rateBps, int $commissionAmountKrw): bool
    {
        return $this->commissionAmount($orderAmountKrw, $rateBps) === $commissionAmountKrw
            || $this->legacyCommissionAmount($orderAmountKrw, $rateBps) === $commissionAmountKrw;
    }

    private function matchesTarget(
        DirectOrderCommission $commission,
        int $ownerId,
        int $rateBps,
        int $orderAmountKrw,
        int $commissionAmountKrw,
    ): bool {
        return (string) $commission->status === 'active'
            && $commission->owner_id !== null
            && (int) $commission->owner_id === $ownerId
            && (int) $commission->rate_bps === $rateBps
            && (int) $commission->order_amount_krw === $orderAmountKrw
            && (int) $commission->commission_amount_krw === $commissionAmountKrw;
    }

    /**
     * @param  Collection<int, DirectOrderCommission>  $commissions
     * @return array{
     *     snapshot: array<string, mixed>,
     *     restored_from_commission_id: int|null,
     *     restored_at: string,
     *     reason: string,
     *     snapshot_owner_id: int
     * }
     */
    private function prepareRestoredSnapshot(RestoreDirectOrderCommissionData $data, Collection $commissions): array
    {
        $invalid = static fn (): DomainException => new DomainException(__('settlements.direct_commission.errors.snapshot_invalid'));
        $snapshot = $data->ruleSnapshot;
        if (! is_array($snapshot) || $snapshot === []) {
            throw $invalid();
        }
        $originalRate = $data->originalRateBps;
        if ($originalRate < 0 || $originalRate > 10000
            || $data->originalOrderAmountKrw < 0
            || $data->originalCommissionAmountKrw < 0) {
            throw $invalid();
        }

        $snapshotOrderAmount = $snapshot['order_amount_krw'] ?? null;
        $snapshotCommission = $snapshot['commission_amount_krw'] ?? null;
        if (! is_numeric($snapshotOrderAmount)
            || ! is_numeric($snapshotCommission)
            || (int) $snapshotOrderAmount !== $data->originalOrderAmountKrw
            || (int) $snapshotCommission !== $data->originalCommissionAmountKrw) {
            throw $invalid();
        }
        if (array_key_exists('rate_bps', $snapshot)
            && (! is_numeric($snapshot['rate_bps']) || (int) $snapshot['rate_bps'] !== $originalRate)) {
            throw $invalid();
        }
        if (! $this->directCommissionAmountMatches($data->originalOrderAmountKrw, $originalRate, $data->originalCommissionAmountKrw)) {
            throw $invalid();
        }

        $snapshotOwnerId = null;
        if (array_key_exists('owner_id_at_completion', $snapshot) && $snapshot['owner_id_at_completion'] !== null) {
            if (! is_numeric($snapshot['owner_id_at_completion']) || (int) $snapshot['owner_id_at_completion'] !== $data->ownerId) {
                throw $invalid();
            }
            $snapshotOwnerId = (int) $snapshot['owner_id_at_completion'];
        }
        if (array_key_exists('completed_at', $snapshot) && is_string($snapshot['completed_at']) && trim($snapshot['completed_at']) !== '') {
            try {
                $snapshotCompletedAt = CarbonImmutable::parse($snapshot['completed_at']);
            } catch (Throwable) {
                throw $invalid();
            }
            // The historical rule snapshot stores the Shanghai wall clock at
            // registration, while the database round-trip returns the same
            // wall clock in UTC (the legacy timestamptz storage convention).
            // Compare the intended local wall clock, not the instant, so the
            // original first-registration time can be preserved unchanged.
            if ($snapshotCompletedAt->format('Y-m-d H:i:s') !== $data->completedAt->format('Y-m-d H:i:s')) {
                throw $invalid();
            }
        }

        $sourceRow = null;
        if ($data->restoredFromCommissionId !== null) {
            $sourceRow = $commissions->firstWhere('id', $data->restoredFromCommissionId);
            if ($sourceRow === null) {
                throw $invalid();
            }
        } else {
            $sourceRow = $commissions->where('status', 'voided')->sortByDesc('id')->first();
        }
        if ($sourceRow !== null) {
            if ($sourceRow->owner_id !== null) {
                if ((int) $sourceRow->owner_id !== $data->ownerId) {
                    throw $invalid();
                }
                $snapshotOwnerId ??= (int) $sourceRow->owner_id;
            }
            if ((int) $sourceRow->rate_bps !== $originalRate) {
                throw $invalid();
            }
        }

        $restoredFromId = $data->restoredFromCommissionId ?? $sourceRow?->id;
        $restoredFromId = $restoredFromId === null ? null : (int) $restoredFromId;
        $restoredAt = now()->toIso8601String();
        $reason = trim($data->reason);

        return [
            'snapshot' => [
                ...$snapshot,
                'owner_id_at_completion' => $snapshot['owner_id_at_completion'] ?? $data->ownerId,
                'rate_bps' => $originalRate,
                'order_amount_krw' => $data->orderAmountKrw,
                'commission_amount_krw' => $this->commissionAmount($data->orderAmountKrw, $originalRate),
                'restored_from_commission_id' => $restoredFromId,
                'restored_at' => $restoredAt,
                'restore_reason' => $reason,
                'replaced_order_amount_krw' => $data->originalOrderAmountKrw,
                'replaced_commission_amount_krw' => $data->originalCommissionAmountKrw,
                'original_rate_bps' => $originalRate,
                'original_order_amount_krw' => $data->originalOrderAmountKrw,
                'original_commission_amount_krw' => $data->originalCommissionAmountKrw,
                'restore_basis' => 'confirmed_snapshot',
            ],
            'restored_from_commission_id' => $restoredFromId,
            'restored_at' => $restoredAt,
            'reason' => $reason,
            'snapshot_owner_id' => $snapshotOwnerId ?? $data->ownerId,
        ];
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return (string) $exception->getCode() === '23505'
            || str_contains($exception->getMessage(), 'SQLSTATE[23505]')
            || str_contains($exception->getMessage(), 'direct_order_commissions_active_order_unique');
    }
}
