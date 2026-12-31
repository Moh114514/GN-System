<?php

namespace App\Modules\Order\Application\Services;

use App\Infrastructure\Concurrency\SettlementPeriodLock;
use App\Infrastructure\Reporting\ReportDataVersion;
use App\Infrastructure\Time\BusinessClock;
use App\Modules\Agent\Application\Contracts\AgentBusinessAttributionReader;
use App\Modules\Agent\Application\Contracts\AgentReferenceReader;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Data\AccessContext;
use App\Modules\Config\Application\Contracts\InstitutionReferenceReader;
use App\Modules\Customer\Application\Contracts\CustomerOrderReferenceReader;
use App\Modules\Order\Application\Contracts\CustomerOrderGateway;
use App\Modules\Order\Application\Contracts\OrderLifecycleGateway;
use App\Modules\Order\Application\Data\OrderActionData;
use App\Modules\Order\Application\Data\OrderEvidenceUploadData;
use App\Modules\Order\Application\Data\OrderUpdateData;
use App\Modules\Order\Infrastructure\Models\Appointment;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Order\Infrastructure\Models\OrderEvidenceFile;
use App\Modules\Order\Infrastructure\Models\OrderItem;
use App\Modules\Order\Infrastructure\Models\OrderLifecycleSnapshot;
use App\Modules\Order\Infrastructure\OrderEvidenceStorage;
use App\Modules\Reminder\Application\Contracts\OrderReminderReader;
use App\Modules\Reminder\Application\Contracts\TreatmentReminderGateway;
use App\Modules\Reminder\Application\Data\CompletedTreatmentData;
use App\Modules\Settlement\Application\Contracts\BdCommissionCorrectionGateway;
use App\Modules\Settlement\Application\Contracts\DailyCommissionGateway;
use App\Modules\Settlement\Application\Contracts\DirectOrderCommissionGateway;
use App\Modules\Settlement\Application\Contracts\OrderFinancialReader;
use App\Modules\Settlement\Application\Contracts\PaidOrderCorrectionGateway;
use App\Modules\Settlement\Application\Data\BdCommissionOrderData;
use App\Modules\Settlement\Application\Data\CompletedOrderCommissionCorrectionData;
use App\Modules\Settlement\Application\Data\CompletedOrderCommissionData;
use App\Modules\Settlement\Application\Data\DirectOrderCommissionData;
use App\Modules\Settlement\Application\Data\PaidOrderCorrectionData;
use App\Modules\Settlement\Application\Data\RestoreAgentOrderCommissionData;
use App\Modules\Settlement\Application\Data\RestoreDirectOrderCommissionData;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final readonly class DatabaseOrderLifecycleGateway implements OrderLifecycleGateway
{
    public function __construct(
        private AgentReferenceReader $agents,
        private InstitutionReferenceReader $institutions,
        private DailyCommissionGateway $commissions,
        private DirectOrderCommissionGateway $directCommissions,
        private TreatmentReminderGateway $reminders,
        private AuditRecorder $audit,
        private AccessContextResolver $access,
        private CustomerOrderReferenceReader $customers,
        private AgentBusinessAttributionReader $attributions,
        private BdCommissionCorrectionGateway $bdCommissions,
        private OrderFinancialReader $financials,
        private PaidOrderCorrectionGateway $paidCorrections,
        private BusinessClock $clock,
        private CustomerOrderGateway $appointments,
        private CompletedOrderRegistrar $registrar,
        private OrderEvidenceStorage $evidenceStorage,
        private OrderReminderReader $reminderReader,
        private OrderLifecycleSnapshotter $snapshots,
        private OrderLifecycleActionEvaluator $evaluator,
        private OrderStatusAppointmentService $statusAppointments,
        private OrderCompletionHistoryClassifier $completionHistory,
        private OrderStatusGuard $statusGuard,
    ) {}

    // ---------------------------------------------------------------------
    // Existing edit / correction action
    // ---------------------------------------------------------------------

    public function updatePending(OrderUpdateData $data, int $actorId, ?string $ipAddress): int
    {
        $replayed = false;
        $orderId = DB::transaction(function () use ($data, $actorId, $ipAddress, &$replayed): int {
            $context = $this->access->current();
            $this->assertActor($actorId, $context);
            $extraScopes = [];
            if ($data->agentId !== null) {
                // Paid-agent corrections append a settlement adjustment whose
                // eligible period starts in the current business month; lock
                // that month as well as the order's old/new consumption months.
                $extraScopes = array_values(array_unique([
                    ...OrderPeriodLock::scopesForAgentDate((int) $data->agentId, $data->occurredOn),
                    ...OrderPeriodLock::scopesForAgentDate((int) $data->agentId, $this->clock->now()),
                ]));
            }
            $lockedScopes = $this->lockOrderScope($data->orderId, false, $extraScopes);
            $order = Order::query()->lockForUpdate()->findOrFail($data->orderId);
            $lockedScopes = OrderPeriodLock::ensureOrderLocked($order, $lockedScopes);
            $this->assertVisible($order);
            $beforeStatus = (string) $order->status;
            $beforeDeletedAt = $order->deleted_at;
            $beforeVersion = $this->currentVersion($order);
            $actionName = $beforeStatus === 'completed' ? 'corrected' : 'updated';
            $requestId = $this->resolveRequestId($data->requestId, required: false);
            // Generic order edits share the original five-code set and legacy
            // callers that only send free text keep their stored "other" code.
            [$reasonCode, $reasonText] = $this->resolveReason('soft_delete', $data->reason, $data->reasonCode, legacyDefaultOther: true);
            $normalizedExpected = $this->normalizeVersionInput($data->expectedUpdatedAt);
            $hashFor = fn (string $action, ?string $legacyReason = null): string => $this->buildPayloadHash(
                $action,
                (int) $order->id,
                $normalizedExpected,
                $actorId,
                $reasonCode,
                $legacyReason ?? $reasonText,
                $this->updatePendingExtra($data),
                $legacyReason !== null,
            );
            $replay = $this->replayFor(
                $order,
                $actorId,
                $requestId,
                ['updated', 'corrected'],
                $hashFor,
                $context,
                $reasonCode,
                OrderReasonPolicy::hashText($reasonCode, $reasonText),
            );
            if ($replay !== null) {
                $replayed = true;

                return $replay;
            }

            app(OrderAccessScope::class)->authorize($order, $order->status === 'completed' ? 'correct' : 'update', $context);
            $financial = $this->financials->forOrder((int) $order->id, (int) $order->customer_id, (int) $order->amount_krw);
            if ($financial['late_locked'] === true) {
                throw new DomainException(__('settlements.late.errors.order_locked'));
            }
            $settlement = $financial['settlement'];
            $paidSettlement = is_array($settlement)
                && in_array((string) ($settlement['status'] ?? ''), ['settled', 'paid', 'reconciled'], true);
            $paidAgentCorrection = $paidSettlement && (string) $order->source_type === 'agent';
            if (is_array($settlement) && ! $paidSettlement) {
                throw new DomainException(__('settlements.errors.order_in_settlement'));
            }
            if ($paidAgentCorrection) {
                app(OrderAccessScope::class)->authorize($order, 'settlements.paid_orders.correct', $context);
                if (! $context->isSuperAdmin()) {
                    throw new AuthorizationException(__('settlements.errors.paid_order_correction_super_admin'));
                }
            }
            if (! in_array($order->status, ['pending', 'completed'], true) || $order->trashed() || $order->record_status !== 'active') {
                throw new DomainException(__('orders.errors.only_editable_order'));
            }
            if ($data->expectedUpdatedAt === null || $order->updated_at === null) {
                throw new DomainException(__('orders.errors.optimistic_lock'));
            }
            try {
                $expectedAt = CarbonImmutable::parse($data->expectedUpdatedAt);
            } catch (Throwable) {
                throw new DomainException(__('orders.errors.optimistic_lock'));
            }
            if ($expectedAt->format('Y-m-d H:i:s.u') !== CarbonImmutable::parse($order->updated_at)->format('Y-m-d H:i:s.u')) {
                throw new DomainException(__('orders.errors.optimistic_lock'));
            }
            if (trim((string) $data->reason) === '') {
                throw new DomainException(__('orders.errors.order_edit_reason_required'));
            }
            if ((int) $order->institution_id !== $data->institutionId || $order->agent_id !== $data->agentId) {
                throw new DomainException(__('orders.errors.immutable_order_reference'));
            }
            $isDirect = (string) $order->source_type === 'direct';
            $this->assertEditableReferences($data, $isDirect);

            $occurredOn = $data->occurredOn ?? ($order->occurred_on === null ? null : CarbonImmutable::parse($order->occurred_on));
            $previousOccurredOn = $order->occurred_on === null ? null : CarbonImmutable::parse($order->occurred_on);
            $occurredOnChanged = $previousOccurredOn?->toDateString() !== $occurredOn?->toDateString();
            if ($order->status === 'completed' && $occurredOn === null) {
                throw new DomainException(__('orders.errors.occurred_on_required'));
            }
            if ($occurredOn !== null && $occurredOn->startOfDay()->gt($this->clock->now()->startOfDay())) {
                throw new DomainException(__('orders.errors.business_date_in_future'));
            }
            $items = $this->normalizeItems($data);
            $totalAmount = array_sum(array_column($items, 'amount_krw'));
            if ($totalAmount !== $data->amountKrw) {
                throw new DomainException(__('orders.errors.order_items_amount_mismatch'));
            }
            $financialFieldsChanged = $totalAmount !== (int) $order->amount_krw || $occurredOnChanged;
            if ($order->status === 'completed' && ! $isDirect && $financialFieldsChanged) {
                // A reviewed/confirmed BD quarter or an existing BD adjustment
                // cannot be safely recalculated by the generic order-edit path.
                // Non-financial edits (notes, translator, project description)
                // remain allowed.
                $bdFacts = $this->financials->lifecycleLockFacts((int) $order->id);
                if ($bdFacts['bd_locked'] === true) {
                    throw new DomainException(__('order_lifecycle.errors.bd_locked'));
                }
            }

            if ($order->status === 'completed' && $paidAgentCorrection && $financialFieldsChanged) {
                $commission = $financial['commission'];
                if (! is_array($commission) || ! isset($settlement['id'])) {
                    throw new DomainException(__('settlements.errors.paid_order_correction_context_missing'));
                }
                if (($commission['snapshot_valid'] ?? false) !== true) {
                    throw new DomainException(__('settlements.errors.commission_snapshot_invalid'));
                }
                $rate = $occurredOnChanged
                    ? $this->commissions->previewForOrder((int) $data->agentId, $data->institutionId, $occurredOn)
                    : [
                        'rate_bps' => (int) $commission['rate_bps'],
                        'rule_source' => (string) $commission['rule_source'],
                        'rule_id' => $commission['rule_id'] === null ? null : (int) $commission['rule_id'],
                        'effective_month' => $commission['effective_month'] === null ? null : (string) $commission['effective_month'],
                    ];
                $newCommissionAmount = BigDecimal::of($totalAmount)
                    ->multipliedBy((int) $rate['rate_bps'])
                    ->dividedBy(10000, 0, RoundingMode::HalfUp)
                    ->toInt();
                $this->paidCorrections->record(new PaidOrderCorrectionData(
                    orderId: (int) $order->id,
                    sourceType: (string) $order->source_type,
                    customerOwnerId: $this->customers->customerForOrder((int) $order->customer_id)['owner_id'],
                    agentId: (int) $order->agent_id,
                    orderCommissionId: (int) $commission['id'],
                    originalSettlementId: (int) $settlement['id'],
                    oldAmountKrw: (int) $order->amount_krw,
                    oldCommissionKrw: (int) $commission['amount_krw'],
                    oldRateBps: (int) $commission['rate_bps'],
                    oldOccurredOn: CarbonImmutable::parse($order->occurred_on),
                    newAmountKrw: $totalAmount,
                    newCommissionKrw: $newCommissionAmount,
                    newRateBps: (int) $rate['rate_bps'],
                    newOccurredOn: $occurredOn,
                    reason: trim((string) $data->reason),
                    actorId: $actorId,
                    correctionKey: hash('sha256', 'paid-order-correction:'.$order->id.':'.$data->expectedUpdatedAt),
                    newRuleSource: (string) $rate['rule_source'],
                    newRuleId: $rate['rule_id'] === null ? null : (int) $rate['rule_id'],
                    newEffectiveMonth: $rate['effective_month'] === null ? null : (string) $rate['effective_month'],
                    oldRuleSource: (string) $commission['rule_source'],
                    oldRuleId: $commission['rule_id'] === null ? null : (int) $commission['rule_id'],
                    oldEffectiveMonth: $commission['effective_month'] === null ? null : (string) $commission['effective_month'],
                ));
            }

            if ($order->status === 'completed' && $financialFieldsChanged && ! $paidAgentCorrection) {
                if ($isDirect) {
                    $this->directCommissions->voidForOrder((int) $order->id, $actorId, (string) $data->reason);
                } else {
                    $this->commissions->correctForCompletedOrder(new CompletedOrderCommissionCorrectionData(
                        orderId: (int) $order->id,
                        agentId: (int) $order->agent_id,
                        institutionId: (int) $order->institution_id,
                        currentOrderAmountKrw: (int) $order->amount_krw,
                        newOrderAmountKrw: $totalAmount,
                        occurredOn: $occurredOn,
                        occurredOnChanged: $occurredOnChanged,
                        reason: trim((string) $data->reason),
                        actorId: $actorId,
                        ipAddress: $ipAddress,
                    ));
                }
            }
            $beforeBdCommission = $order->status === 'completed' && ! $isDirect && $financialFieldsChanged ? $this->bdCommissionData($order) : null;

            $beforeItems = $order->items()->orderBy('id')->get()->toArray();
            $before = $order->only([
                'customer_id', 'institution_id', 'agent_id', 'source_return_file_id', 'occurred_on',
                'amount_krw', 'treatment_project_id', 'treatment_project_snapshot',
                'translator_name', 'translator_language_id', 'translator_language_snapshot', 'notes',
                'business_attribution_snapshot',
                'owner_id', 'appointment_id', 'project_name', 'status', 'completed_on', 'completed_at',
                'completion_precision', 'record_status',
            ]);
            $projectName = (string) ($items[0]['project_name'] ?? trim($data->projectName));
            $projectSnapshot = $projectName;
            if ($data->treatmentProjectId !== null && (int) $order->treatment_project_id === $data->treatmentProjectId) {
                $projectName = (string) $order->project_name;
                $projectSnapshot = (string) ($order->treatment_project_snapshot ?: $order->project_name);
            }
            $languageSnapshot = $data->translatorLanguageId === null
                ? null
                : $data->translatorLanguageName;
            if ($data->translatorLanguageId !== null && (int) $order->translator_language_id === $data->translatorLanguageId) {
                $languageSnapshot = $order->translator_language_snapshot;
            }
            $newUpdatedAt = $this->nextUpdatedAt($order->updated_at);
            $order->update([
                'project_name' => $projectName,
                'amount_krw' => $data->amountKrw,
                'settlement_excluded' => $order->settlement_excluded || ($paidAgentCorrection && $financialFieldsChanged),
                'treatment_project_snapshot' => $projectSnapshot,
                'treatment_project_id' => $data->treatmentProjectId,
                'translator_language_id' => $data->translatorLanguageId,
                'translator_language_snapshot' => $languageSnapshot,
                'translator_name' => $data->translatorName,
                'notes' => $data->notes,
                'occurred_on' => $occurredOn,
                'completed_on' => $order->status === 'completed' ? $occurredOn : $order->completed_on,
                // completed_at is the first formal registration timestamp. A business-date
                // correction must not rewrite when the order was actually registered.
                'completed_at' => $order->completed_at,
                'updated_at' => $newUpdatedAt,
                'business_attribution_snapshot' => ! $occurredOnChanged || $occurredOn === null || $isDirect
                    ? $order->business_attribution_snapshot
                    : [
                        ...((array) $order->business_attribution_snapshot),
                        'agent' => $this->agents->agentById($data->agentId),
                        'business_group' => $this->attributions->forAgentOnDate($data->agentId, $occurredOn),
                        'occurred_on' => $occurredOn->toDateString(),
                    ],
            ]);
            $order->items()->delete();
            foreach ($items as $index => $item) {
                OrderItem::query()->create([
                    'order_id' => $order->id,
                    'treatment_project_id' => $item['treatment_project_id'] ?? ($index === 0 ? $data->treatmentProjectId : null),
                    'project_snapshot' => $item['project_name'],
                    'specification' => $item['specification'],
                    'quantity' => $item['quantity'],
                    'unit_price_krw' => $item['unit_price_krw'],
                    'amount_krw' => $item['amount_krw'],
                    'notes' => $item['notes'],
                ]);
            }

            if ($order->status === 'completed' && $occurredOnChanged && $isDirect) {
                // Follow-up reminders are anchored on the consumption date; a
                // corrected business date must move them away from the registration date.
                if ($order->appointment_id !== null) {
                    $this->appointments->lockedAppointmentForOrder((int) $order->appointment_id);
                }
                $this->reminders->schedule(new CompletedTreatmentData(
                    orderId: (int) $order->id,
                    customerId: (int) $order->customer_id,
                    projectName: $projectName,
                    completedOn: $occurredOn,
                    ownerId: $order->owner_id === null ? null : (int) $order->owner_id,
                    actorId: $actorId,
                    sourceType: 'direct',
                    visitId: $order->appointment_id === null ? null : (int) $order->appointment_id,
                ));
            }

            if ($order->status === 'completed') {
                if ($isDirect && $financialFieldsChanged) {
                    $this->directCommissions->recordForCompletedOrder(new DirectOrderCommissionData(
                        orderId: (int) $order->id,
                        ownerId: (int) $order->owner_id,
                        orderAmountKrw: (int) $order->amount_krw,
                        completedAt: $order->completed_at ?? $occurredOn->startOfDay(),
                        directChannel: data_get($order->business_attribution_snapshot, 'direct_channel'),
                        actorId: $actorId,
                        ipAddress: $ipAddress,
                    ));
                }
                if ($beforeBdCommission !== null) {
                    $this->bdCommissions->onOrderCorrected(
                        $beforeBdCommission,
                        $this->bdCommissionData($order),
                        $actorId,
                        $ipAddress,
                    );
                }
            }

            $after = [
                ...$order->only(array_keys($before)),
                'items' => $items,
            ];
            $isCorrected = $beforeStatus === 'completed';
            $auditDescription = $isCorrected ? __('order_lifecycle.audit.corrected') : __('orders.audit.updated');
            $this->audit->record(
                description: $auditDescription,
                properties: [
                    'before' => [...$before, 'items' => $beforeItems],
                    'after' => $after,
                    'reason' => trim((string) $data->reason),
                    'reason_code' => $reasonCode,
                    'operation_id' => $requestId,
                ],
                causerId: $actorId,
                subject: $order,
                logName: 'order',
                event: $isCorrected ? 'corrected' : 'updated',
                ipAddress: $ipAddress,
                messageKey: $isCorrected ? 'order_lifecycle.audit.corrected' : 'orders.audit.updated',
            );

            $this->persistOperation($this->operationAttributes(
                order: $order,
                operationId: $requestId,
                action: $actionName,
                payloadHash: $hashFor($actionName),
                beforeStatus: $beforeStatus,
                beforeRecordStatus: (string) $order->record_status,
                beforeDeletedAt: $beforeDeletedAt,
                beforeVersion: $beforeVersion,
                afterVersion: $newUpdatedAt->format('Y-m-d H:i:s'),
                snapshot: null,
                restoredFromSnapshotId: null,
                actorId: $actorId,
                reasonCode: $reasonCode,
                reason: trim((string) $data->reason),
                ipAddress: $ipAddress,
            ), $order, $context, ['updated', 'corrected']);

            return (int) $order->id;
        });
        if (! $replayed) {
            ReportDataVersion::bumpAfterCommit();
        }

        return $orderId;
    }

    // ---------------------------------------------------------------------
    // Legacy single-step state actions (kept compatible, now versioned/idempotent)
    // ---------------------------------------------------------------------

    public function cancel(int $orderId, int $actorId, string $reason, ?string $ipAddress, ?string $expectedVersion = null, ?string $requestId = null, ?string $reasonCode = null): int
    {
        $replayed = false;
        $id = DB::transaction(function () use ($orderId, $actorId, $reason, $ipAddress, $expectedVersion, $requestId, $reasonCode, &$replayed): int {
            $context = $this->access->current();
            $this->assertActor($actorId, $context);
            $lockedScopes = $this->lockOrderScope($orderId, false);
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);
            $lockedScopes = OrderPeriodLock::ensureOrderLocked($order, $lockedScopes);
            $this->assertVisible($order);
            $beforeStatus = (string) $order->status;
            $beforeVersion = $this->currentVersion($order);
            $resolvedRequestId = $this->resolveRequestId($requestId, required: false);
            [$code, $text] = $this->resolveReason('cancel', $reason, $reasonCode, legacyDefaultOther: true);
            $expected = $this->resolveExpectedVersion($expectedVersion, required: false);
            $hashFor = fn (string $action, ?string $legacyReason = null): string => $this->buildPayloadHash($action, (int) $order->id, $expected, $actorId, $code, $legacyReason ?? $text, [], $legacyReason !== null);
            $replay = $this->replayFor($order, $actorId, $resolvedRequestId, ['cancelled'], $hashFor, $context, $code, OrderReasonPolicy::hashText($code, $text));
            if ($replay !== null) {
                $replayed = true;

                return $replay;
            }
            app(OrderAccessScope::class)->authorize($order, 'cancel', $context);
            $this->assertUnsettled($order);
            $this->assertVersionMatches($order, $expected);
            if ($order->status !== 'pending' || $order->trashed() || $order->record_status !== 'active') {
                throw new DomainException(__('orders.errors.only_pending_cancel'));
            }
            $newUpdatedAt = $this->nextUpdatedAt($order->updated_at);
            $order->update([
                'status' => 'cancelled',
                'cancelled_at' => $this->clock->now(),
                'cancelled_by' => $actorId,
                'cancellation_reason' => $text,
                'updated_at' => $newUpdatedAt,
            ]);
            $this->audit->record(
                description: __('orders.audit.cancelled'),
                properties: ['reason' => $text, 'reason_code' => $code, 'operation_id' => $resolvedRequestId],
                causerId: $actorId,
                subject: $order,
                logName: 'order',
                event: 'cancelled',
                ipAddress: $ipAddress,
                messageKey: 'orders.audit.cancelled',
            );
            $this->persistOperation($this->operationAttributes(
                order: $order,
                operationId: $resolvedRequestId,
                action: 'cancelled',
                payloadHash: $hashFor('cancelled'),
                beforeStatus: $beforeStatus,
                beforeRecordStatus: (string) $order->record_status,
                beforeDeletedAt: $order->deleted_at,
                beforeVersion: $beforeVersion,
                afterVersion: $newUpdatedAt->format('Y-m-d H:i:s'),
                snapshot: null,
                restoredFromSnapshotId: null,
                actorId: $actorId,
                reasonCode: $code,
                reason: $text,
                ipAddress: $ipAddress,
            ), $order, $context, ['cancelled']);

            return (int) $order->id;
        });
        if (! $replayed) {
            ReportDataVersion::bumpAfterCommit();
        }

        return $id;
    }

    public function reopen(int $orderId, int $actorId, string $reason, ?string $ipAddress, ?string $expectedVersion = null, ?string $requestId = null, ?string $reasonCode = null): int
    {
        $replayed = false;
        $id = DB::transaction(function () use ($orderId, $actorId, $reason, $ipAddress, $expectedVersion, $requestId, $reasonCode, &$replayed): int {
            $context = $this->access->current();
            $this->assertActor($actorId, $context);
            $lockedScopes = $this->lockOrderScope($orderId, false);
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);
            $lockedScopes = OrderPeriodLock::ensureOrderLocked($order, $lockedScopes);
            $this->assertVisible($order);
            $beforeStatus = (string) $order->status;
            $beforeVersion = $this->currentVersion($order);
            $resolvedRequestId = $this->resolveRequestId($requestId, required: false);
            [$code, $text] = $this->resolveReason('reopen', $reason, $reasonCode, legacyDefaultOther: true);
            $expected = $this->resolveExpectedVersion($expectedVersion, required: false);
            $hashFor = fn (string $action, ?string $legacyReason = null): string => $this->buildPayloadHash($action, (int) $order->id, $expected, $actorId, $code, $legacyReason ?? $text, [], $legacyReason !== null);
            $replay = $this->replayFor($order, $actorId, $resolvedRequestId, ['reopened'], $hashFor, $context, $code, OrderReasonPolicy::hashText($code, $text));
            if ($replay !== null) {
                $replayed = true;

                return $replay;
            }
            app(OrderAccessScope::class)->authorize($order, 'reopen', $context);
            $this->assertUnsettled($order);
            $this->assertVersionMatches($order, $expected);
            if ($order->status !== 'cancelled' || $order->trashed() || $order->record_status !== 'active') {
                throw new DomainException(__('orders.errors.only_cancelled_reopen'));
            }
            $newUpdatedAt = $this->nextUpdatedAt($order->updated_at);
            $order->update([
                'status' => 'pending',
                'cancelled_at' => null,
                'cancelled_by' => null,
                'cancellation_reason' => null,
                'updated_at' => $newUpdatedAt,
            ]);
            $this->audit->record(
                description: __('orders.audit.reopened'),
                properties: ['reason' => $text, 'reason_code' => $code, 'operation_id' => $resolvedRequestId],
                causerId: $actorId,
                subject: $order,
                logName: 'order',
                event: 'reopened',
                ipAddress: $ipAddress,
                messageKey: 'orders.audit.reopened',
            );
            $this->persistOperation($this->operationAttributes(
                order: $order,
                operationId: $resolvedRequestId,
                action: 'reopened',
                payloadHash: $hashFor('reopened'),
                beforeStatus: $beforeStatus,
                beforeRecordStatus: (string) $order->record_status,
                beforeDeletedAt: $order->deleted_at,
                beforeVersion: $beforeVersion,
                afterVersion: $newUpdatedAt->format('Y-m-d H:i:s'),
                snapshot: null,
                restoredFromSnapshotId: null,
                actorId: $actorId,
                reasonCode: $code,
                reason: $text,
                ipAddress: $ipAddress,
            ), $order, $context, ['reopened']);

            return (int) $order->id;
        });
        if (! $replayed) {
            ReportDataVersion::bumpAfterCommit();
        }

        return $id;
    }

    public function softDelete(int $orderId, int $actorId, string $reason, ?string $ipAddress, ?string $expectedVersion = null, ?string $requestId = null, ?string $reasonCode = null): int
    {
        $replayed = false;
        $id = DB::transaction(function () use ($orderId, $actorId, $reason, $ipAddress, $expectedVersion, $requestId, $reasonCode, &$replayed): int {
            $context = $this->access->current();
            $this->assertActor($actorId, $context);
            $lockedScopes = $this->lockOrderScope($orderId, true);
            $order = Order::withTrashed()->lockForUpdate()->findOrFail($orderId);
            $lockedScopes = OrderPeriodLock::ensureOrderLocked($order, $lockedScopes);
            $this->assertVisible($order);
            $beforeStatus = (string) $order->status;
            $beforeVersion = $this->currentVersion($order);
            $beforeDeletedAt = $order->deleted_at;
            $resolvedRequestId = $this->resolveRequestId($requestId, required: false);
            [$code, $text] = $this->resolveReason('soft_delete', $reason, $reasonCode, legacyDefaultOther: true);
            $expected = $this->resolveExpectedVersion($expectedVersion, required: false);
            $hashFor = fn (string $action, ?string $legacyReason = null): string => $this->buildPayloadHash($action, (int) $order->id, $expected, $actorId, $code, $legacyReason ?? $text, [], $legacyReason !== null);
            $replay = $this->replayFor($order, $actorId, $resolvedRequestId, ['deleted'], $hashFor, $context, $code, OrderReasonPolicy::hashText($code, $text));
            if ($replay !== null) {
                $replayed = true;

                return $replay;
            }
            app(OrderAccessScope::class)->authorize($order, 'delete', $context);
            $this->assertUnsettled($order);
            $this->assertVersionMatches($order, $expected);
            if ($order->status !== 'cancelled' || $order->trashed() || $order->record_status !== 'active') {
                throw new DomainException(__('orders.errors.only_cancelled_delete'));
            }
            // Legacy soft delete shares the cancelled-order financial
            // protection with delete_with_effects (commission anomalies and
            // item-total consistency); the shared evaluator stays the single
            // source so preview and write cannot drift.
            $preview = $this->evaluator->evaluate($order, 'soft_delete');
            $this->throwIfBlocked($preview);
            $newUpdatedAt = $this->nextUpdatedAt($order->updated_at);
            $order->update([
                'deleted_at' => $this->clock->now(),
                'deleted_by' => $actorId,
                'deletion_reason' => $text,
                'updated_at' => $newUpdatedAt,
            ]);
            $this->audit->record(
                description: __('orders.audit.soft_deleted'),
                properties: ['reason' => $text, 'reason_code' => $code, 'operation_id' => $resolvedRequestId],
                causerId: $actorId,
                subject: $order,
                logName: 'order',
                event: 'deleted',
                ipAddress: $ipAddress,
                messageKey: 'orders.audit.soft_deleted',
            );
            $this->persistOperation($this->operationAttributes(
                order: $order,
                operationId: $resolvedRequestId,
                action: 'deleted',
                payloadHash: $hashFor('deleted'),
                beforeStatus: $beforeStatus,
                beforeRecordStatus: (string) $order->record_status,
                beforeDeletedAt: $beforeDeletedAt,
                beforeVersion: $beforeVersion,
                afterVersion: $newUpdatedAt->format('Y-m-d H:i:s'),
                snapshot: null,
                restoredFromSnapshotId: null,
                actorId: $actorId,
                reasonCode: $code,
                reason: $text,
                ipAddress: $ipAddress,
            ), $order, $context, ['deleted']);

            return (int) $order->id;
        });
        if (! $replayed) {
            ReportDataVersion::bumpAfterCommit();
        }

        return $id;
    }

    public function restore(int $orderId, int $actorId, ?string $ipAddress, ?string $expectedVersion = null, ?string $requestId = null): int
    {
        $replayed = false;
        $id = DB::transaction(function () use ($orderId, $actorId, $ipAddress, $expectedVersion, $requestId, &$replayed): int {
            $context = $this->access->current();
            $this->assertActor($actorId, $context);
            $lockedScopes = $this->lockOrderScope($orderId, true);
            $order = Order::withTrashed()->lockForUpdate()->findOrFail($orderId);
            $lockedScopes = OrderPeriodLock::ensureOrderLocked($order, $lockedScopes);
            $this->assertVisible($order);
            $beforeStatus = (string) $order->status;
            $beforeVersion = $this->currentVersion($order);
            $beforeDeletedAt = $order->deleted_at;
            $resolvedRequestId = $this->resolveRequestId($requestId, required: false);
            $expected = $this->resolveExpectedVersion($expectedVersion, required: false);
            $hashFor = fn (string $action, ?string $legacyReason = null): string => $this->buildPayloadHash($action, (int) $order->id, $expected, $actorId, null, $legacyReason ?? '', [], $legacyReason !== null);
            $replay = $this->replayFor($order, $actorId, $resolvedRequestId, ['restored'], $hashFor, $context);
            if ($replay !== null) {
                $replayed = true;

                return $replay;
            }
            app(OrderAccessScope::class)->authorize($order, 'restore', $context);
            $this->assertUnsettled($order);
            $this->assertVersionMatches($order, $expected);
            if ($order->status !== 'cancelled' || ! $order->trashed() || $order->record_status !== 'active') {
                throw new DomainException(__('orders.errors.only_cancelled_restore'));
            }
            $newUpdatedAt = $this->nextUpdatedAt($order->updated_at);
            $order->update([
                'deleted_at' => null,
                'deleted_by' => null,
                'deletion_reason' => null,
                'updated_at' => $newUpdatedAt,
            ]);
            $this->audit->record(
                description: __('orders.audit.restored'),
                properties: ['operation_id' => $resolvedRequestId],
                causerId: $actorId,
                subject: $order,
                logName: 'order',
                event: 'restored',
                ipAddress: $ipAddress,
                messageKey: 'orders.audit.restored',
            );
            $this->persistOperation($this->operationAttributes(
                order: $order,
                operationId: $resolvedRequestId,
                action: 'restored',
                payloadHash: $hashFor('restored'),
                beforeStatus: $beforeStatus,
                beforeRecordStatus: (string) $order->record_status,
                beforeDeletedAt: $beforeDeletedAt,
                beforeVersion: $beforeVersion,
                afterVersion: $newUpdatedAt->format('Y-m-d H:i:s'),
                snapshot: null,
                restoredFromSnapshotId: null,
                actorId: $actorId,
                reasonCode: null,
                reason: '',
                ipAddress: $ipAddress,
            ), $order, $context, ['restored']);

            return (int) $order->id;
        });
        if (! $replayed) {
            ReportDataVersion::bumpAfterCommit();
        }

        return $id;
    }

    // ---------------------------------------------------------------------
    // Previews
    // ---------------------------------------------------------------------

    public function previewAction(int $orderId, string $action): array
    {
        return $this->evaluator->evaluate($this->loadForPreview($orderId), $action);
    }

    public function describeActions(int $orderId): array
    {
        return $this->evaluator->describeAll($this->loadForPreview($orderId));
    }

    // ---------------------------------------------------------------------
    // Snapshot-backed completion rollback / void / delete
    // ---------------------------------------------------------------------

    public function rollbackCompleted(int $orderId, int $actorId, string $reason, ?string $ipAddress, ?string $expectedVersion = null, ?string $requestId = null, ?string $reasonCode = null, ?int $appointmentId = null, ?CarbonImmutable $appointmentArrivedAt = null): int
    {
        $replayed = false;
        $id = DB::transaction(function () use ($orderId, $actorId, $reason, $ipAddress, $expectedVersion, $requestId, $reasonCode, $appointmentId, $appointmentArrivedAt, &$replayed): int {
            $context = $this->access->current();
            $this->assertActor($actorId, $context);
            $lockedScopes = $this->lockOrderScope($orderId, false);
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);
            $lockedScopes = OrderPeriodLock::ensureOrderLocked($order, $lockedScopes);
            $this->assertVisible($order);
            $beforeStatus = (string) $order->status;
            $beforeVersion = $this->currentVersion($order);
            $originalUpdatedAt = $order->updated_at;
            $resolvedRequestId = $this->resolveRequestId($requestId, required: false);
            [$code, $text] = $this->resolveReason('rollback_completed', $reason, $reasonCode, backfill: $appointmentArrivedAt !== null);
            $expected = $this->resolveExpectedVersion($expectedVersion, required: false);
            $hashFor = fn (string $action, ?string $legacyReason = null): string => $this->buildPayloadHash($action, (int) $order->id, $expected, $actorId, $code, $legacyReason ?? $text, [
                'appointment_id' => $appointmentId,
                'appointment_arrived_at' => $appointmentArrivedAt?->setTimezone('Asia/Shanghai')->toIso8601String(),
            ], $legacyReason !== null);
            $replay = $this->replayFor($order, $actorId, $resolvedRequestId, ['rollback_completed'], $hashFor, $context, $code, OrderReasonPolicy::hashText($code, $text));
            if ($replay !== null) {
                $replayed = true;

                return $replay;
            }
            app(OrderAccessScope::class)->authorize($order, 'rollback_completed', $context);
            $this->assertUnsettled($order);
            if ($order->status !== 'completed' || $order->trashed() || $order->record_status !== 'active') {
                throw new DomainException(__('orders.errors.only_completed_rollback'));
            }
            if (! $this->recoveryEnabled()) {
                throw new DomainException(__('order_lifecycle.errors.lifecycle_recovery_disabled'));
            }
            $this->assertVersionMatches($order, $expected);
            $this->associateAppointmentForAction(
                $order,
                $appointmentId,
                $appointmentArrivedAt,
                $order->occurred_on?->format('Y-m-d'),
                $actorId,
                $ipAddress,
                $text,
            );
            $preview = $this->evaluator->evaluate($order, 'rollback_completed');
            $this->throwIfBlocked($preview);

            $newUpdatedAt = $this->nextUpdatedAt($originalUpdatedAt);
            $facts = $this->financials->lifecycleLockFacts((int) $order->id);
            $items = $this->snapshots->itemsFromOrder($order);
            $snapshot = $this->buildSnapshot(
                order: $order,
                items: $items,
                facts: $facts,
                originalStatus: 'completed',
                postState: $this->snapshots->businessState($order, $items, ['status' => 'pending', 'occurred_on' => null]),
            );
            $beforeAudit = $this->auditFields($order, $items);
            $operationRowId = $this->persistOperation($this->operationAttributes(
                order: $order,
                operationId: $resolvedRequestId,
                action: 'rollback_completed',
                payloadHash: $hashFor('rollback_completed'),
                beforeStatus: $beforeStatus,
                beforeRecordStatus: (string) $order->record_status,
                beforeDeletedAt: $order->deleted_at,
                beforeVersion: $beforeVersion,
                afterVersion: $newUpdatedAt->format('Y-m-d H:i:s'),
                snapshot: $snapshot,
                restoredFromSnapshotId: null,
                actorId: $actorId,
                reasonCode: $code,
                reason: $text,
                ipAddress: $ipAddress,
            ), $order, $context, ['rollback_completed']);

            $this->undoCompletionEffects($order, $actorId, $text);
            $order->update([
                'status' => 'pending',
                'cancelled_at' => null,
                'cancelled_by' => null,
                'cancellation_reason' => null,
                'completed_on' => null,
                'occurred_on' => null,
                'completed_at' => null,
                'completion_precision' => 'date',
                'updated_at' => $newUpdatedAt,
            ]);
            $this->audit->record(
                description: __('orders.audit.rolled_back'),
                properties: [
                    'before' => $beforeAudit,
                    'after' => $this->auditFields($order),
                    'reason' => $text,
                    'reason_code' => $code,
                    'operation_id' => $resolvedRequestId,
                    'snapshot_operation_id' => $resolvedRequestId,
                    'snapshot_id' => $operationRowId,
                ],
                causerId: $actorId,
                subject: $order,
                logName: 'order',
                event: 'completion_rolled_back',
                ipAddress: $ipAddress,
                messageKey: 'orders.audit.rolled_back',
            );

            return (int) $order->id;
        });
        if (! $replayed) {
            ReportDataVersion::bumpAfterCommit();
        }

        return $id;
    }

    public function voidCompleted(OrderActionData $data): int
    {
        $replayed = false;
        $id = DB::transaction(function () use ($data, &$replayed): int {
            $context = $this->access->current();
            $this->assertActor($data->actorId, $context);
            $lockedScopes = $this->lockOrderScope($data->orderId, false);
            $order = Order::query()->lockForUpdate()->findOrFail($data->orderId);
            $lockedScopes = OrderPeriodLock::ensureOrderLocked($order, $lockedScopes);
            $this->assertVisible($order);
            $beforeStatus = (string) $order->status;
            $beforeVersion = $this->currentVersion($order);
            $originalUpdatedAt = $order->updated_at;
            $requestId = $this->resolveRequestId($data->requestId, required: true);
            [$code, $text] = $this->resolveReason('void_completed', $data->reason, $data->reasonCode, backfill: $data->appointmentArrivedAt !== null);
            $expected = $this->resolveExpectedVersion($data->expectedVersion, required: true);
            $hashFor = fn (string $action, ?string $legacyReason = null): string => $this->actionHash($data, $action, $expected, $code, $text, $legacyReason);
            $replay = $this->replayFor($order, $data->actorId, $requestId, ['void_completed'], $hashFor, $context, $code, OrderReasonPolicy::hashText($code, $text));
            if ($replay !== null) {
                $replayed = true;

                return $replay;
            }
            $prefix = AccessContext::businessPrefix((string) $order->source_type);
            $required = [$prefix.'.orders.rollback_completed', $prefix.'.orders.cancel'];
            foreach ($required as $key) {
                $this->authorizeKey($order, $key, $context);
            }
            $this->assertUnsettled($order);
            if ($order->status !== 'completed' || $order->trashed() || $order->record_status !== 'active') {
                throw new DomainException(__('order_lifecycle.errors.invalid_state'));
            }
            if (! $this->combinedEnabled()) {
                throw new DomainException(__('order_lifecycle.errors.lifecycle_combined_actions_disabled'));
            }
            if (! $this->recoveryEnabled()) {
                throw new DomainException(__('order_lifecycle.errors.lifecycle_recovery_disabled'));
            }
            $this->assertVersionMatches($order, $expected);
            $this->associateAppointmentForAction(
                $order,
                $data->appointmentId,
                $data->appointmentArrivedAt,
                $data->occurredOn ?? $order->occurred_on?->format('Y-m-d'),
                $data->actorId,
                $data->ipAddress,
                $text,
            );
            $preview = $this->evaluator->evaluate($order, 'void_completed');
            $this->throwIfBlocked($preview);

            $newUpdatedAt = $this->nextUpdatedAt($originalUpdatedAt);
            $facts = $this->financials->lifecycleLockFacts((int) $order->id);
            $items = $this->snapshots->itemsFromOrder($order);
            $snapshot = $this->buildSnapshot(
                order: $order,
                items: $items,
                facts: $facts,
                originalStatus: 'completed',
                postState: $this->snapshots->businessState($order, $items, ['status' => 'cancelled', 'occurred_on' => null]),
            );
            $beforeAudit = $this->auditFields($order, $items);
            $operationRowId = $this->persistOperation($this->operationAttributes(
                order: $order,
                operationId: $requestId,
                action: 'void_completed',
                payloadHash: $hashFor('void_completed'),
                beforeStatus: $beforeStatus,
                beforeRecordStatus: (string) $order->record_status,
                beforeDeletedAt: $order->deleted_at,
                beforeVersion: $beforeVersion,
                afterVersion: $newUpdatedAt->format('Y-m-d H:i:s'),
                snapshot: $snapshot,
                restoredFromSnapshotId: null,
                actorId: $data->actorId,
                reasonCode: $code,
                reason: $text,
                ipAddress: $data->ipAddress,
            ), $order, $context, ['void_completed']);

            $this->undoCompletionEffects($order, $data->actorId, $text);
            $order->update([
                'status' => 'cancelled',
                'cancelled_at' => $this->clock->now(),
                'cancelled_by' => $data->actorId,
                'cancellation_reason' => $text,
                'occurred_on' => null,
                'completed_on' => null,
                'completed_at' => null,
                'completion_precision' => 'date',
                'updated_at' => $newUpdatedAt,
            ]);
            $this->audit->record(
                description: __('order_lifecycle.audit.voided'),
                properties: [
                    'before' => $beforeAudit,
                    'after' => $this->auditFields($order),
                    'reason' => $text,
                    'reason_code' => $code,
                    'operation_id' => $requestId,
                    'snapshot_operation_id' => $requestId,
                    'snapshot_id' => $operationRowId,
                ],
                causerId: $data->actorId,
                subject: $order,
                logName: 'order',
                event: 'voided',
                ipAddress: $data->ipAddress,
                messageKey: 'order_lifecycle.audit.voided',
            );

            return (int) $order->id;
        });
        if (! $replayed) {
            ReportDataVersion::bumpAfterCommit();
        }

        return $id;
    }

    public function deleteWithEffects(OrderActionData $data): int
    {
        $replayed = false;
        $id = DB::transaction(function () use ($data, &$replayed): int {
            $context = $this->access->current();
            $this->assertActor($data->actorId, $context);
            $lockedScopes = $this->lockOrderScope($data->orderId, true);
            $order = Order::withTrashed()->lockForUpdate()->findOrFail($data->orderId);
            $lockedScopes = OrderPeriodLock::ensureOrderLocked($order, $lockedScopes);
            $this->assertVisible($order);
            $beforeStatus = (string) $order->status;
            $beforeDeletedAt = $order->deleted_at;
            $beforeVersion = $this->currentVersion($order);
            $requestId = $this->resolveRequestId($data->requestId, required: true);
            [$code, $text] = $this->resolveReason('delete_with_effects', $data->reason, $data->reasonCode);
            $expected = $this->resolveExpectedVersion($data->expectedVersion, required: true);
            $hashFor = fn (string $action, ?string $legacyReason = null): string => $this->actionHash($data, $action, $expected, $code, $text, $legacyReason);
            $replay = $this->replayFor($order, $data->actorId, $requestId, ['delete_with_effects'], $hashFor, $context, $code, OrderReasonPolicy::hashText($code, $text));
            if ($replay !== null) {
                $replayed = true;

                return $replay;
            }
            $prefix = AccessContext::businessPrefix((string) $order->source_type);
            $required = match ($beforeStatus) {
                'completed' => [$prefix.'.orders.rollback_completed', $prefix.'.orders.cancel', $prefix.'.orders.delete'],
                'pending' => [$prefix.'.orders.cancel', $prefix.'.orders.delete'],
                default => [$prefix.'.orders.delete'],
            };
            foreach ($required as $key) {
                $this->authorizeKey($order, $key, $context);
            }
            $this->assertUnsettled($order);
            if ($order->trashed() || $order->record_status !== 'active' || ! in_array($beforeStatus, ['pending', 'completed', 'cancelled'], true)) {
                throw new DomainException(__('order_lifecycle.errors.invalid_state'));
            }
            if (! $this->combinedEnabled()) {
                throw new DomainException(__('order_lifecycle.errors.lifecycle_combined_actions_disabled'));
            }
            if ($beforeStatus === 'completed' && ! $this->recoveryEnabled()) {
                throw new DomainException(__('order_lifecycle.errors.lifecycle_recovery_disabled'));
            }
            $this->assertVersionMatches($order, $expected);
            $preview = $this->evaluator->evaluate($order, 'delete_with_effects');
            $this->throwIfBlocked($preview);

            $newUpdatedAt = $this->nextUpdatedAt($order->updated_at);
            $facts = $this->financials->lifecycleLockFacts((int) $order->id);
            $items = $this->snapshots->itemsFromOrder($order);
            $existingSnapshot = $this->snapshots->latestUnconsumedCompletedSnapshot((int) $order->id);
            $snapshot = null;
            $snapshotOperationId = $existingSnapshot?->operation_id;
            $operationRowId = null;
            $rolledBack = $beforeStatus === 'completed';
            $cancelled = $beforeStatus !== 'cancelled';

            if ($rolledBack) {
                $snapshot = $this->buildSnapshot(
                    order: $order,
                    items: $items,
                    facts: $facts,
                    originalStatus: 'completed',
                    postState: $this->snapshots->businessState($order, $items, ['status' => 'cancelled', 'occurred_on' => null]),
                );
                $snapshotOperationId = $requestId;
            }
            $beforeAudit = $this->auditFields($order, $items);
            $operationRowId = $this->persistOperation($this->operationAttributes(
                order: $order,
                operationId: $requestId,
                action: 'delete_with_effects',
                payloadHash: $hashFor('delete_with_effects'),
                beforeStatus: $beforeStatus,
                beforeRecordStatus: (string) $order->record_status,
                beforeDeletedAt: $beforeDeletedAt,
                beforeVersion: $beforeVersion,
                afterVersion: $newUpdatedAt->format('Y-m-d H:i:s'),
                snapshot: $snapshot,
                restoredFromSnapshotId: null,
                actorId: $data->actorId,
                reasonCode: $code,
                reason: $text,
                ipAddress: $data->ipAddress,
            ), $order, $context, ['delete_with_effects']);

            if ($rolledBack) {
                $this->undoCompletionEffects($order, $data->actorId, $text);
            }
            $attributes = [
                'deleted_at' => $this->clock->now(),
                'deleted_by' => $data->actorId,
                'deletion_reason' => $text,
                'updated_at' => $newUpdatedAt,
            ];
            if ($beforeStatus === 'pending') {
                $attributes += [
                    'status' => 'cancelled',
                    'cancelled_at' => $this->clock->now(),
                    'cancelled_by' => $data->actorId,
                    'cancellation_reason' => $text,
                ];
            } elseif ($rolledBack) {
                $attributes += [
                    'status' => 'cancelled',
                    'cancelled_at' => $this->clock->now(),
                    'cancelled_by' => $data->actorId,
                    'cancellation_reason' => $text,
                    'occurred_on' => null,
                    'completed_on' => null,
                    'completed_at' => null,
                    'completion_precision' => 'date',
                ];
            }
            $order->update($attributes);
            $this->audit->record(
                description: __('order_lifecycle.audit.deleted_with_effects'),
                properties: [
                    'previous_status' => $beforeStatus,
                    'snapshot_operation_id' => $snapshotOperationId,
                    'snapshot_id' => $operationRowId,
                    'rolled_back' => $rolledBack,
                    'cancelled' => $cancelled,
                    'effects' => [
                        'rollback' => $rolledBack,
                        'cancel' => $cancelled,
                        'delete' => true,
                        'commission_delta_krw' => (int) ($preview['summary']['commission_delta_krw'] ?? 0),
                        'reminder_count' => (int) ($preview['summary']['reminder_count'] ?? 0),
                    ],
                    'before' => $beforeAudit,
                    'after' => $this->auditFields($order),
                    'reason' => $text,
                    'reason_code' => $code,
                    'operation_id' => $requestId,
                ],
                causerId: $data->actorId,
                subject: $order,
                logName: 'order',
                event: 'deleted',
                ipAddress: $data->ipAddress,
                messageKey: 'order_lifecycle.audit.deleted_with_effects',
            );

            return (int) $order->id;
        });
        if (! $replayed) {
            ReportDataVersion::bumpAfterCommit();
        }

        return $id;
    }

    // ---------------------------------------------------------------------
    // First completion / reconfirmation of an existing pending order
    // ---------------------------------------------------------------------

    public function completeExisting(OrderActionData $data): int
    {
        $storedPaths = [];
        try {
            $replayed = false;
            $id = DB::transaction(function () use ($data, &$storedPaths, &$replayed): int {
                $context = $this->access->current();
                $this->assertActor($data->actorId, $context);
                $preview = Order::withTrashed()->find($data->orderId);
                $previewSnapshot = $this->snapshots->latestUnconsumedCompletedSnapshot($data->orderId);
                $extraScopes = $this->snapshotScopes($previewSnapshot, $preview);
                if ($preview !== null && $preview->agent_id !== null && $data->occurredOn !== null) {
                    $extraScopes = [...$extraScopes, ...OrderPeriodLock::scopesForAgentDate((int) $preview->agent_id, $data->occurredOn)];
                }
                $lockedScopes = $this->lockOrderScope($data->orderId, true, $extraScopes);
                $order = Order::query()->lockForUpdate()->findOrFail($data->orderId);
                $lockedScopes = OrderPeriodLock::ensureOrderLocked($order, $lockedScopes);
                $this->assertVisible($order);
                $beforeStatus = (string) $order->status;
                $beforeVersion = $this->currentVersion($order);
                $beforeDeletedAt = $order->deleted_at;
                $originalUpdatedAt = $order->updated_at;
                $requestId = $this->resolveRequestId($data->requestId, required: true);
                $expected = $this->resolveExpectedVersion($data->expectedVersion, required: true);
                $snapshot = $this->snapshots->latestUnconsumedCompletedSnapshot((int) $order->id);
                $isReconfirm = $snapshot !== null;
                $items = $this->snapshots->itemsFromOrder($order);
                $diff = $snapshot === null ? [] : $this->snapshots->diff($order, $items, $snapshot);
                $snapOrder = $snapshot === null ? [] : (is_array($snapshot->snapshot['order'] ?? null) ? $snapshot->snapshot['order'] : []);
                $snapshotOriginalOccurredOn = is_string($snapOrder['occurred_on'] ?? null) ? $snapOrder['occurred_on'] : null;
                $financialFieldsChanged = $isReconfirm && (bool) ($diff['financial_fields_changed'] ?? false);
                $financialChanged = $isReconfirm
                    && ($financialFieldsChanged
                        || ($data->occurredOn !== null && trim($data->occurredOn) !== '' && trim($data->occurredOn) !== $snapshotOriginalOccurredOn));
                // Reason resolution depends on the historical classification and
                // financial diff, so classify before validating the reason. A
                // recorded first completion replays with its original reason-less
                // payload even when a later rollback left a new completion
                // snapshot behind; a new request still follows the snapshot path.
                $firstCompletionReplay = $this->isFirstCompletionReplay((int) $order->id, $requestId);
                $classification = $snapshot !== null
                    ? ['kind' => 'snapshot']
                    : $this->completionHistory->classify((int) $order->id);
                $firstCompletion = $firstCompletionReplay
                    || ($snapshot === null && $classification['kind'] === 'never_completed');
                [$code, $text] = $this->resolveReason(
                    'complete_existing',
                    $data->reason,
                    $data->reasonCode,
                    firstCompletion: $firstCompletion,
                    backfill: $data->appointmentArrivedAt !== null,
                    financialCorrection: $financialChanged && ! $firstCompletionReplay,
                );
                $hashFor = fn (string $action, ?string $legacyReason = null): string => $this->actionHash($data, $action, $expected, $code, $text, $legacyReason);
                $replay = $this->replayFor($order, $data->actorId, $requestId, ['complete_existing', 'reconfirmed'], $hashFor, $context, $code, OrderReasonPolicy::hashText($code, $text));
                if ($replay !== null) {
                    $replayed = true;

                    return $replay;
                }

                $prefix = AccessContext::businessPrefix((string) $order->source_type);
                $requiredKeys = $isReconfirm
                    ? [$prefix.'.orders.restore_completion']
                    : [$prefix.'.orders.complete'];
                if ($order->status === 'cancelled') {
                    $requiredKeys[] = $prefix.'.orders.reopen';
                }
                if ($financialChanged) {
                    $requiredKeys[] = $prefix.'.orders.correct';
                }
                if ($data->evidence !== []) {
                    $requiredKeys[] = $prefix.'.order_evidence.upload';
                }
                foreach (array_values(array_unique($requiredKeys)) as $key) {
                    $this->authorizeKey($order, $key, $context);
                }
                $this->assertUnsettled($order);
                if (! $this->recoveryEnabled()) {
                    throw new DomainException(__('order_lifecycle.errors.lifecycle_recovery_disabled'));
                }
                if (! in_array($order->status, ['pending', 'cancelled'], true) || $order->trashed() || $order->record_status !== 'active') {
                    throw new DomainException(__('order_lifecycle.errors.invalid_state'));
                }
                $this->assertVersionMatches($order, $expected);
                // A reason-less first completion may still link an existing real
                // arrival candidate. The association audit needs a readable
                // reason, but the order/operation reason stays empty; a real
                // arrival backfill (appointmentArrivedAt) still requires an
                // explicit explanation from the caller.
                $appointmentReason = $text;
                if ($appointmentReason === '' && $data->appointmentId !== null && $data->appointmentArrivedAt === null) {
                    $appointmentReason = (string) __('orders.audit.appointment_associated');
                }
                $this->associateAppointmentForAction(
                    $order,
                    $data->appointmentId,
                    $data->appointmentArrivedAt,
                    $data->occurredOn ?? $order->occurred_on?->format('Y-m-d') ?? $snapshotOriginalOccurredOn,
                    $data->actorId,
                    $data->ipAddress,
                    $appointmentReason,
                    $snapshot,
                );
                if ($snapshot === null && $classification['kind'] === 'legacy_audit_no_snapshot') {
                    // Historical rollback without a snapshot cannot be completed
                    // as an ordinary first completion; manual review is required.
                    throw new DomainException(__('order_lifecycle.errors.legacy_completion_manual_review'));
                }
                $preview = $this->evaluator->evaluate($order, 'complete_existing');
                $this->throwIfBlocked($preview);

                $customer = $this->customers->customerForOrder((int) $order->customer_id);
                $sourceType = (string) $order->source_type;
                $amount = (int) $order->amount_krw;
                if ($items === [] && $amount > 0) {
                    $items = [[
                        'id' => null,
                        'treatment_project_id' => $order->treatment_project_id === null ? null : (int) $order->treatment_project_id,
                        'project_snapshot' => (string) $order->project_name,
                        'specification' => null,
                        'quantity' => '1',
                        'unit_price_krw' => $amount,
                        'amount_krw' => $amount,
                        'notes' => $order->notes,
                    ]];
                }
                if ($amount < 1 || $this->snapshots->itemsAmount($items) !== $amount) {
                    throw new DomainException(__('orders.errors.order_items_amount_mismatch'));
                }

                if ($isReconfirm) {
                    $appointmentId = $order->appointment_id === null ? null : (int) $order->appointment_id;
                    $appointment = $this->lockedValidAppointment($order, $appointmentId);
                    if ($appointment === null || $appointmentId === null) {
                        throw new DomainException(__('order_lifecycle.errors.appointment_missing'));
                    }
                    $arrivedOn = CarbonImmutable::parse((string) $appointment['arrived_at'])->setTimezone('Asia/Shanghai')->startOfDay();
                    $rawOccurred = $data->occurredOn !== null && trim($data->occurredOn) !== ''
                        ? trim($data->occurredOn)
                        : ($order->occurred_on?->format('Y-m-d') ?? $snapshotOriginalOccurredOn);
                    if ($rawOccurred === null || $rawOccurred === '') {
                        // Historical completion without a business date: the
                        // arrival date (Asia/Shanghai) is the only derivation.
                        $rawOccurred = $arrivedOn->format('Y-m-d');
                    }
                    $occurredOn = $this->parseDate($rawOccurred);
                    if ($occurredOn->gt($this->clock->now()->startOfDay())) {
                        throw new DomainException(__('orders.errors.business_date_in_future'));
                    }
                    $completedRaw = is_string($snapOrder['completed_at'] ?? null) ? $snapOrder['completed_at'] : '';
                    if ($completedRaw === '') {
                        throw new DomainException(__('order_lifecycle.errors.first_registration_time_missing'));
                    }
                    // Keep the stored wall clock unchanged: the historical
                    // timestamptz convention must not shift the first
                    // registration time by another timezone conversion.
                    $completedAt = CarbonImmutable::parse($completedRaw);
                    $precision = is_string($snapOrder['completion_precision'] ?? null) && $snapOrder['completion_precision'] !== ''
                        ? $snapOrder['completion_precision']
                        : 'datetime';
                    $ownerId = $snapOrder['owner_id'] ?? ($order->owner_id === null ? null : (int) $order->owner_id);
                    $ownerId = $ownerId === null ? ($customer['owner_id'] === null ? null : (int) $customer['owner_id']) : (int) $ownerId;
                    $originalAttribution = is_array($snapOrder['business_attribution_snapshot'] ?? null) ? $snapOrder['business_attribution_snapshot'] : null;
                    if ($occurredOn->toDateString() === $snapshotOriginalOccurredOn) {
                        $attribution = is_array($order->business_attribution_snapshot) && $order->business_attribution_snapshot !== []
                            ? $order->business_attribution_snapshot
                            : ($originalAttribution ?? []);
                        if ($attribution === []) {
                            $attribution = $this->buildAttribution($order, $customer, $occurredOn, $originalAttribution);
                        } else {
                            $attribution = [...$attribution, 'occurred_on' => $occurredOn->toDateString()];
                        }
                    } else {
                        $attribution = $this->buildAttribution($order, $customer, $occurredOn, $originalAttribution);
                    }
                } else {
                    $appointmentId = $order->appointment_id === null ? null : (int) $order->appointment_id;
                    $appointment = $this->lockedValidAppointment($order, $appointmentId);
                    if ($appointment === null || $appointmentId === null) {
                        throw new DomainException(__('order_lifecycle.errors.appointment_missing'));
                    }
                    $arrivedOn = CarbonImmutable::parse((string) $appointment['arrived_at'])->setTimezone('Asia/Shanghai')->startOfDay();
                    $rawOccurred = $data->occurredOn !== null && trim($data->occurredOn) !== ''
                        ? trim($data->occurredOn)
                        : $order->occurred_on?->format('Y-m-d');
                    if ($rawOccurred === null || $rawOccurred === '') {
                        // A linked arrival record with no explicit business date
                        // derives the consumption date from the arrival date.
                        $rawOccurred = $arrivedOn->format('Y-m-d');
                    }
                    $occurredOn = $this->parseDate($rawOccurred);
                    if ($occurredOn->gt($this->clock->now()->startOfDay())) {
                        throw new DomainException(__('orders.errors.business_date_in_future'));
                    }
                    if (! $occurredOn->equalTo($arrivedOn)) {
                        throw new DomainException(__('orders.errors.occurred_on_arrival_mismatch'));
                    }
                    $completedAt = $this->clock->now();
                    $precision = 'datetime';
                    if ($sourceType === 'direct') {
                        $ownerId = $customer['owner_id'] === null ? null : (int) $customer['owner_id'];
                        if ($ownerId === null) {
                            throw new DomainException(__('orders.errors.direct_customer_owner_required'));
                        }
                    } else {
                        $ownerId = $order->owner_id === null
                            ? ($customer['owner_id'] === null ? null : (int) $customer['owner_id'])
                            : (int) $order->owner_id;
                        if ($order->agent_id === null || (int) $customer['source_agent_id'] !== (int) $order->agent_id) {
                            throw new DomainException(__('orders.errors.agent_required'));
                        }
                        $this->registrar->assertAgentEligible((int) $order->agent_id, (int) $customer['source_agent_id'], $occurredOn);
                    }
                    $attribution = $this->buildAttribution($order, $customer, $occurredOn, is_array($order->business_attribution_snapshot) ? $order->business_attribution_snapshot : null);
                }

                if ($ownerId === null || $ownerId < 1) {
                    throw new DomainException(__('orders.errors.direct_customer_owner_required'));
                }

                $totalEvidence = (int) $order->evidenceFiles()->count() + count($data->evidence);
                if ($totalEvidence < 1) {
                    throw new DomainException(__('orders.errors.order_evidence_required'));
                }
                if ($data->evidence !== []) {
                    $this->validateEvidenceUploads($data->evidence);
                }

                $beforeAudit = $this->auditFields($order, $items);
                $newUpdatedAt = $this->nextUpdatedAt($originalUpdatedAt);
                $order->update([
                    'status' => 'completed',
                    'occurred_on' => $occurredOn,
                    'completed_on' => $occurredOn,
                    'completed_at' => $completedAt,
                    'completion_precision' => $precision,
                    'owner_id' => $ownerId,
                    'appointment_id' => $appointmentId,
                    'business_attribution_snapshot' => $attribution,
                    'cancelled_at' => null,
                    'cancelled_by' => null,
                    'cancellation_reason' => null,
                    'deleted_at' => null,
                    'deleted_by' => null,
                    'deletion_reason' => null,
                    'updated_at' => $newUpdatedAt,
                ]);
                if ($items !== [] && $order->items()->doesntExist()) {
                    foreach ($items as $item) {
                        OrderItem::query()->create([
                            'order_id' => $order->id,
                            'treatment_project_id' => $item['treatment_project_id'] ?? null,
                            'project_snapshot' => (string) $item['project_snapshot'],
                            'specification' => $item['specification'] ?? null,
                            'quantity' => (string) ($item['quantity'] ?? '1'),
                            'unit_price_krw' => (int) ($item['unit_price_krw'] ?? $item['amount_krw']),
                            'amount_krw' => (int) $item['amount_krw'],
                            'notes' => $item['notes'] ?? null,
                        ]);
                    }
                }
                $this->storeEvidenceUploads($order, $data->evidence, $storedPaths);

                if ($isReconfirm) {
                    $snapFinancial = is_array($snapshot->snapshot['financial'] ?? null) ? $snapshot->snapshot['financial'] : [];
                    if ($sourceType === 'direct') {
                        $active = is_array($snapFinancial['direct_commission']['active'] ?? null) ? $snapFinancial['direct_commission']['active'] : [];
                        if (count($active) !== 1) {
                            throw new DomainException(__('settlements.errors.commission_snapshot_invalid'));
                        }
                        $orig = $active[0];
                        $this->directCommissions->restoreForCompletedOrder(new RestoreDirectOrderCommissionData(
                            orderId: (int) $order->id,
                            ownerId: $ownerId,
                            orderAmountKrw: $amount,
                            completedAt: $completedAt,
                            originalRateBps: (int) ($orig['rate_bps'] ?? 0),
                            originalOrderAmountKrw: (int) ($orig['order_amount_krw'] ?? 0),
                            originalCommissionAmountKrw: (int) ($orig['commission_amount_krw'] ?? 0),
                            ruleSnapshot: is_array($orig['rule_snapshot'] ?? null) ? $orig['rule_snapshot'] : null,
                            actorId: $data->actorId,
                            ipAddress: $data->ipAddress,
                            reason: $text,
                            restoredFromCommissionId: isset($orig['id']) ? (int) $orig['id'] : null,
                        ));
                    } else {
                        $oc = is_array($snapFinancial['order_commission'] ?? null) ? $snapFinancial['order_commission'] : null;
                        if ($oc === null || $order->agent_id === null) {
                            throw new DomainException(__('settlements.errors.commission_snapshot_invalid'));
                        }
                        $ruleSnapshot = is_array($oc['rule_snapshot'] ?? null) ? $oc['rule_snapshot'] : null;
                        $originalOrderAmount = is_array($ruleSnapshot) && isset($ruleSnapshot['order_amount_krw']) && is_numeric($ruleSnapshot['order_amount_krw'])
                            ? (int) $ruleSnapshot['order_amount_krw']
                            : (int) ($snapOrder['amount_krw'] ?? $amount);
                        $occurredOnChanged = $occurredOn->toDateString() !== $snapshotOriginalOccurredOn;
                        $this->commissions->restoreForCompletedOrder(new RestoreAgentOrderCommissionData(
                            orderId: (int) $order->id,
                            agentId: (int) $order->agent_id,
                            institutionId: (int) $order->institution_id,
                            orderAmountKrw: $amount,
                            occurredOn: $occurredOn,
                            occurredOnChanged: $occurredOnChanged,
                            originalRateBps: (int) ($oc['rate_bps'] ?? 0),
                            originalOrderAmountKrw: $originalOrderAmount,
                            originalCommissionAmountKrw: (int) ($oc['amount_krw'] ?? 0),
                            ruleSnapshot: $ruleSnapshot,
                            overrideReason: is_string($oc['override_reason'] ?? null) ? $oc['override_reason'] : null,
                            actorId: $data->actorId,
                            ipAddress: $data->ipAddress,
                            reason: $text,
                        ));
                    }
                } elseif ($sourceType === 'direct') {
                    $this->directCommissions->recordForCompletedOrder(new DirectOrderCommissionData(
                        orderId: (int) $order->id,
                        ownerId: $ownerId,
                        orderAmountKrw: $amount,
                        completedAt: $completedAt,
                        directChannel: [
                            'id' => $customer['direct_channel_id'] ?? null,
                            'name' => $customer['direct_channel_name'] ?? null,
                        ],
                        actorId: $data->actorId,
                        ipAddress: $data->ipAddress,
                    ));
                } elseif ($order->agent_id !== null) {
                    $this->commissions->recordForCompletedOrder(new CompletedOrderCommissionData(
                        orderId: (int) $order->id,
                        agentId: (int) $order->agent_id,
                        institutionId: (int) $order->institution_id,
                        orderAmountKrw: $amount,
                        completedOn: $occurredOn,
                        actorId: $data->actorId,
                        ipAddress: $data->ipAddress,
                    ));
                }

                $this->registrar->applyCompletionEffects(
                    orderId: (int) $order->id,
                    customerId: (int) $order->customer_id,
                    institutionId: (int) $order->institution_id,
                    appointmentId: $appointmentId,
                    projectName: (string) $order->project_name,
                    occurredOn: $occurredOn,
                    ownerId: $ownerId,
                    actorId: $data->actorId,
                    ipAddress: $data->ipAddress,
                    sourceType: $sourceType,
                    rescheduleReminders: true,
                );

                $requiredFull = array_values(array_unique($requiredKeys));
                $afterAudit = $this->auditFields($order, $this->snapshots->itemsFromOrder($order));
                $event = $isReconfirm ? 'reconfirmed' : 'completed_existing';
                $messageKey = $isReconfirm ? 'order_lifecycle.audit.reconfirmed' : 'order_lifecycle.audit.completed_existing';
                $this->audit->record(
                    description: __($messageKey),
                    properties: [
                        'before' => $beforeAudit,
                        'after' => $afterAudit,
                        'occurred_on' => $occurredOn->toDateString(),
                        'completed_at' => $completedAt->format('Y-m-d H:i:s'),
                        'snapshot_operation_id' => $snapshot?->operation_id,
                        'snapshot_id' => $snapshot?->id,
                        'commission' => [
                            'expected_rate_bps' => $preview['summary']['commission']['expected']['rate_bps'] ?? null,
                            'expected_commission_krw' => $preview['summary']['expected_commission_krw'] ?? null,
                        ],
                        'reminder_count' => count($this->reminderReader->forOrder((int) $order->id)),
                        'reason' => $text,
                        'reason_code' => $code,
                        'operation_id' => $requestId,
                    ],
                    causerId: $data->actorId,
                    subject: $order,
                    logName: 'order',
                    event: $event,
                    ipAddress: $data->ipAddress,
                    messageKey: $messageKey,
                );
                $this->persistOperation($this->operationAttributes(
                    order: $order,
                    operationId: $requestId,
                    action: $isReconfirm ? 'reconfirmed' : 'complete_existing',
                    payloadHash: $hashFor($isReconfirm ? 'reconfirmed' : 'complete_existing'),
                    beforeStatus: $beforeStatus,
                    beforeRecordStatus: (string) $order->record_status,
                    beforeDeletedAt: $beforeDeletedAt,
                    beforeVersion: $beforeVersion,
                    afterVersion: $newUpdatedAt->format('Y-m-d H:i:s'),
                    snapshot: $isReconfirm
                        ? [
                            'required_permissions' => $requiredFull,
                            'restored_facts' => [
                                'occurred_on' => $occurredOn->toDateString(),
                                'completed_at' => $completedAt->format('Y-m-d H:i:s'),
                                'amount_krw' => $amount,
                                'snapshot_operation_id' => $snapshot->operation_id,
                            ],
                        ]
                        : ['required_permissions' => $requiredFull],
                    restoredFromSnapshotId: $isReconfirm ? (int) $snapshot->id : null,
                    actorId: $data->actorId,
                    reasonCode: $code,
                    reason: $text,
                    ipAddress: $data->ipAddress,
                ), $order, $context, ['complete_existing', 'reconfirmed']);

                return (int) $order->id;
            });
        } catch (Throwable $exception) {
            foreach ($storedPaths as $path) {
                $this->evidenceStorage->delete($path);
            }

            throw $exception;
        }
        if (! $replayed) {
            ReportDataVersion::bumpAfterCommit();
        }

        return $id;
    }

    // ---------------------------------------------------------------------
    // Snapshot-backed completion restore (pending or trashed cancelled)
    // ---------------------------------------------------------------------

    public function restoreCompletion(OrderActionData $data): int
    {
        $storedPaths = [];
        try {
            $replayed = false;
            $id = DB::transaction(function () use ($data, &$storedPaths, &$replayed): int {
                $context = $this->access->current();
                $this->assertActor($data->actorId, $context);
                $preview = Order::withTrashed()->find($data->orderId);
                $previewSnapshot = $this->snapshots->latestUnconsumedCompletedSnapshot($data->orderId);
                $extraScopes = $this->snapshotScopes($previewSnapshot, $preview);
                if ($preview !== null && $preview->agent_id !== null && $data->occurredOn !== null) {
                    $extraScopes = [...$extraScopes, ...OrderPeriodLock::scopesForAgentDate((int) $preview->agent_id, $data->occurredOn)];
                }
                $lockedScopes = $this->lockOrderScope($data->orderId, true, $extraScopes);
                $order = Order::withTrashed()->lockForUpdate()->findOrFail($data->orderId);
                $lockedScopes = OrderPeriodLock::ensureOrderLocked($order, $lockedScopes);
                $this->assertVisible($order);
                $beforeStatus = (string) $order->status;
                $beforeDeletedAt = $order->deleted_at;
                $beforeVersion = $this->currentVersion($order);
                $originalUpdatedAt = $order->updated_at;
                $isTrashed = $order->trashed();
                $actionName = $isTrashed ? 'restore_original' : 'restore_completion';
                $requestId = $this->resolveRequestId($data->requestId, required: true);
                [$code, $text] = $this->resolveReason(
                    $actionName,
                    $data->reason,
                    $data->reasonCode,
                    backfill: $data->appointmentArrivedAt !== null,
                );
                $expected = $this->resolveExpectedVersion($data->expectedVersion, required: true);
                $hashFor = fn (string $action, ?string $legacyReason = null): string => $this->actionHash($data, $action, $expected, $code, $text, $legacyReason);
                $replay = $this->replayFor($order, $data->actorId, $requestId, ['restore_completion', 'restore_original'], $hashFor, $context, $code, OrderReasonPolicy::hashText($code, $text));
                if ($replay !== null) {
                    $replayed = true;

                    return $replay;
                }
                $prefix = AccessContext::businessPrefix((string) $order->source_type);
                $requiredKeys = $isTrashed
                    ? [$prefix.'.orders.restore', $prefix.'.orders.reopen', $prefix.'.orders.restore_completion']
                    : [$prefix.'.orders.restore_completion'];
                if (! $isTrashed && $order->status === 'cancelled') {
                    $requiredKeys[] = $prefix.'.orders.reopen';
                }
                if ($data->evidence !== []) {
                    $requiredKeys[] = $prefix.'.order_evidence.upload';
                }
                foreach (array_values(array_unique($requiredKeys)) as $key) {
                    $this->authorizeKey($order, $key, $context);
                }
                $this->assertUnsettled($order);
                if (! $this->recoveryEnabled()) {
                    throw new DomainException(__('order_lifecycle.errors.lifecycle_recovery_disabled'));
                }
                $recoverable = $isTrashed
                    ? ($order->status === 'cancelled' && $order->record_status === 'active')
                    : (in_array($order->status, ['pending', 'cancelled'], true) && $order->record_status === 'active');
                if (! $recoverable) {
                    throw new DomainException(__('order_lifecycle.errors.only_recoverable_order'));
                }
                $this->assertVersionMatches($order, $expected);
                $snapshot = $this->snapshots->latestUnconsumedCompletedSnapshot((int) $order->id);
                $snapOrderForAssoc = $snapshot !== null && is_array($snapshot->snapshot['order'] ?? null) ? $snapshot->snapshot['order'] : [];
                $snapOccurredForAssoc = is_string($snapOrderForAssoc['occurred_on'] ?? null) && $snapOrderForAssoc['occurred_on'] !== ''
                    ? $snapOrderForAssoc['occurred_on']
                    : null;
                $assocOccurredOn = $data->occurredOn !== null && trim($data->occurredOn) !== ''
                    ? trim($data->occurredOn)
                    : ($snapOccurredForAssoc ?? $order->occurred_on?->format('Y-m-d'));
                $this->associateAppointmentForAction(
                    $order,
                    $data->appointmentId,
                    $data->appointmentArrivedAt,
                    $assocOccurredOn,
                    $data->actorId,
                    $data->ipAddress,
                    $text,
                    $snapshot,
                );
                $preview = $this->evaluator->evaluate($order, $actionName);
                $this->throwIfBlocked($preview);

                if ($snapshot === null) {
                    throw new DomainException(__('order_lifecycle.errors.snapshot_unavailable'));
                }
                $payload = is_array($snapshot->snapshot) ? $snapshot->snapshot : [];
                $snapOrder = is_array($payload['order'] ?? null) ? $payload['order'] : [];
                $snapItems = is_array($payload['items'] ?? null) ? $payload['items'] : [];
                $snapFinancial = is_array($payload['financial'] ?? null) ? $payload['financial'] : [];
                $originalOccurredOn = is_string($snapOrder['occurred_on'] ?? null) ? $snapOrder['occurred_on'] : '';
                $completedRaw = is_string($snapOrder['completed_at'] ?? null) ? $snapOrder['completed_at'] : '';
                if ($originalOccurredOn === '') {
                    throw new DomainException(__('orders.errors.occurred_on_required'));
                }
                if ($completedRaw === '') {
                    throw new DomainException(__('order_lifecycle.errors.first_registration_time_missing'));
                }
                $occurredOn = $this->parseDate($originalOccurredOn);
                if ($occurredOn->gt($this->clock->now()->startOfDay())) {
                    throw new DomainException(__('orders.errors.business_date_in_future'));
                }
                // Preserve the original registration wall clock exactly when
                // restoring a completion snapshot (no additional timezone shift).
                $completedAt = CarbonImmutable::parse($completedRaw);
                $amount = (int) ($snapOrder['amount_krw'] ?? 0);
                if ($snapItems === [] && $amount > 0) {
                    $snapItems = [[
                        'id' => null,
                        'treatment_project_id' => isset($snapOrder['treatment_project_id']) ? (int) $snapOrder['treatment_project_id'] : null,
                        'project_snapshot' => (string) ($snapOrder['project_name'] ?? $order->project_name),
                        'specification' => null,
                        'quantity' => '1',
                        'unit_price_krw' => $amount,
                        'amount_krw' => $amount,
                        'notes' => null,
                    ]];
                }
                if ($amount < 1 || $this->snapshots->itemsAmount($snapItems) !== $amount) {
                    throw new DomainException(__('orders.errors.order_items_amount_mismatch'));
                }
                $appointmentId = $order->appointment_id === null ? null : (int) $order->appointment_id;
                $appointment = $this->lockedValidAppointment($order, $appointmentId);
                if ($appointment === null || $appointmentId === null) {
                    throw new DomainException(__('order_lifecycle.errors.appointment_missing'));
                }
                if ($data->evidence !== []) {
                    $this->validateEvidenceUploads($data->evidence);
                }
                $ownerId = isset($snapOrder['owner_id'])
                    ? (int) $snapOrder['owner_id']
                    : ($order->owner_id === null ? null : (int) $order->owner_id);
                $attribution = is_array($snapOrder['business_attribution_snapshot'] ?? null) ? $snapOrder['business_attribution_snapshot'] : null;
                $precision = is_string($snapOrder['completion_precision'] ?? null) && $snapOrder['completion_precision'] !== ''
                    ? $snapOrder['completion_precision']
                    : 'datetime';
                $sourceType = (string) $order->source_type;

                $beforeAudit = $this->auditFields($order, $this->snapshots->itemsFromOrder($order));
                $newUpdatedAt = $this->nextUpdatedAt($originalUpdatedAt);
                $order->update([
                    'status' => 'completed',
                    'occurred_on' => $occurredOn,
                    'completed_on' => $occurredOn,
                    'completed_at' => $completedAt,
                    'completion_precision' => $precision,
                    'amount_krw' => $amount,
                    'project_name' => (string) ($snapOrder['project_name'] ?? $order->project_name),
                    'treatment_project_id' => isset($snapOrder['treatment_project_id']) ? (int) $snapOrder['treatment_project_id'] : null,
                    'treatment_project_snapshot' => $snapOrder['treatment_project_snapshot'] ?? null,
                    'translator_name' => $snapOrder['translator_name'] ?? null,
                    'translator_language_id' => isset($snapOrder['translator_language_id']) ? (int) $snapOrder['translator_language_id'] : null,
                    'translator_language_snapshot' => $snapOrder['translator_language_snapshot'] ?? null,
                    'notes' => $snapOrder['notes'] ?? null,
                    'owner_id' => $ownerId,
                    'appointment_id' => $appointmentId,
                    'business_attribution_snapshot' => $attribution,
                    'settlement_excluded' => (bool) ($snapOrder['settlement_excluded'] ?? false),
                    'cancelled_at' => null,
                    'cancelled_by' => null,
                    'cancellation_reason' => null,
                    'deleted_at' => null,
                    'deleted_by' => null,
                    'deletion_reason' => null,
                    'updated_at' => $newUpdatedAt,
                ]);
                $currentItems = $this->snapshots->itemsFromOrder($order);
                if ($this->snapshots->canonicalItems($currentItems) !== $this->snapshots->canonicalItems($snapItems)) {
                    $order->items()->delete();
                    foreach ($snapItems as $item) {
                        OrderItem::query()->create([
                            'order_id' => $order->id,
                            'treatment_project_id' => isset($item['treatment_project_id']) ? (int) $item['treatment_project_id'] : null,
                            'project_snapshot' => (string) ($item['project_snapshot'] ?? $item['project_name'] ?? $order->project_name),
                            'specification' => $item['specification'] ?? null,
                            'quantity' => (string) ($item['quantity'] ?? '1'),
                            'unit_price_krw' => (int) ($item['unit_price_krw'] ?? $item['amount_krw'] ?? 0),
                            'amount_krw' => (int) ($item['amount_krw'] ?? 0),
                            'notes' => $item['notes'] ?? null,
                        ]);
                    }
                }
                $this->storeEvidenceUploads($order, $data->evidence, $storedPaths);

                if ($sourceType === 'direct') {
                    $active = is_array($snapFinancial['direct_commission']['active'] ?? null) ? $snapFinancial['direct_commission']['active'] : [];
                    if (count($active) !== 1 || $order->owner_id === null) {
                        throw new DomainException(__('settlements.errors.commission_snapshot_invalid'));
                    }
                    $orig = $active[0];
                    $this->directCommissions->restoreForCompletedOrder(new RestoreDirectOrderCommissionData(
                        orderId: (int) $order->id,
                        ownerId: (int) $order->owner_id,
                        orderAmountKrw: $amount,
                        completedAt: $completedAt,
                        originalRateBps: (int) ($orig['rate_bps'] ?? 0),
                        originalOrderAmountKrw: (int) ($orig['order_amount_krw'] ?? 0),
                        originalCommissionAmountKrw: (int) ($orig['commission_amount_krw'] ?? 0),
                        ruleSnapshot: is_array($orig['rule_snapshot'] ?? null) ? $orig['rule_snapshot'] : null,
                        actorId: $data->actorId,
                        ipAddress: $data->ipAddress,
                        reason: $text,
                        restoredFromCommissionId: isset($orig['id']) ? (int) $orig['id'] : null,
                    ));
                } else {
                    $oc = is_array($snapFinancial['order_commission'] ?? null) ? $snapFinancial['order_commission'] : null;
                    if ($oc === null || $order->agent_id === null) {
                        throw new DomainException(__('settlements.errors.commission_snapshot_invalid'));
                    }
                    $ruleSnapshot = is_array($oc['rule_snapshot'] ?? null) ? $oc['rule_snapshot'] : null;
                    $originalOrderAmount = is_array($ruleSnapshot) && isset($ruleSnapshot['order_amount_krw']) && is_numeric($ruleSnapshot['order_amount_krw'])
                        ? (int) $ruleSnapshot['order_amount_krw']
                        : (int) ($snapOrder['amount_krw'] ?? $amount);
                    $this->commissions->restoreForCompletedOrder(new RestoreAgentOrderCommissionData(
                        orderId: (int) $order->id,
                        agentId: (int) $order->agent_id,
                        institutionId: (int) $order->institution_id,
                        orderAmountKrw: $amount,
                        occurredOn: $occurredOn,
                        occurredOnChanged: false,
                        originalRateBps: (int) ($oc['rate_bps'] ?? 0),
                        originalOrderAmountKrw: $originalOrderAmount,
                        originalCommissionAmountKrw: (int) ($oc['amount_krw'] ?? 0),
                        ruleSnapshot: $ruleSnapshot,
                        overrideReason: is_string($oc['override_reason'] ?? null) ? $oc['override_reason'] : null,
                        actorId: $data->actorId,
                        ipAddress: $data->ipAddress,
                        reason: $text,
                    ));
                }

                $this->registrar->applyCompletionEffects(
                    orderId: (int) $order->id,
                    customerId: (int) $order->customer_id,
                    institutionId: (int) $order->institution_id,
                    appointmentId: $appointmentId,
                    projectName: (string) $order->project_name,
                    occurredOn: $occurredOn,
                    ownerId: $ownerId,
                    actorId: $data->actorId,
                    ipAddress: $data->ipAddress,
                    sourceType: $sourceType,
                    rescheduleReminders: true,
                );

                $requiredFull = array_values(array_unique($requiredKeys));
                $afterAudit = $this->auditFields($order, $this->snapshots->itemsFromOrder($order));
                $messageKey = $isTrashed ? 'order_lifecycle.audit.restored_original' : 'order_lifecycle.audit.restored_completion';
                $this->audit->record(
                    description: __($messageKey),
                    properties: [
                        'before' => $beforeAudit,
                        'after' => $afterAudit,
                        'snapshot_operation_id' => $snapshot->operation_id,
                        'snapshot_id' => (int) $snapshot->id,
                        'occurred_on' => $occurredOn->toDateString(),
                        'completed_at' => $completedAt->format('Y-m-d H:i:s'),
                        'commission' => [
                            'expected_rate_bps' => $preview['summary']['commission']['expected']['rate_bps'] ?? null,
                            'expected_commission_krw' => $preview['summary']['expected_commission_krw'] ?? null,
                        ],
                        'reminder_count' => count($this->reminderReader->forOrder((int) $order->id)),
                        'reason' => $text,
                        'reason_code' => $code,
                        'operation_id' => $requestId,
                    ],
                    causerId: $data->actorId,
                    subject: $order,
                    logName: 'order',
                    event: $isTrashed ? 'restored_original' : 'restored_completion',
                    ipAddress: $data->ipAddress,
                    messageKey: $messageKey,
                );
                $this->persistOperation($this->operationAttributes(
                    order: $order,
                    operationId: $requestId,
                    action: $actionName,
                    payloadHash: $hashFor($actionName),
                    beforeStatus: $beforeStatus,
                    beforeRecordStatus: (string) $order->record_status,
                    beforeDeletedAt: $beforeDeletedAt,
                    beforeVersion: $beforeVersion,
                    afterVersion: $newUpdatedAt->format('Y-m-d H:i:s'),
                    snapshot: [
                        'required_permissions' => $requiredFull,
                        'restored_facts' => [
                            'occurred_on' => $occurredOn->toDateString(),
                            'completed_at' => $completedAt->format('Y-m-d H:i:s'),
                            'amount_krw' => $amount,
                            'snapshot_operation_id' => $snapshot->operation_id,
                        ],
                    ],
                    restoredFromSnapshotId: (int) $snapshot->id,
                    actorId: $data->actorId,
                    reasonCode: $code,
                    reason: $text,
                    ipAddress: $data->ipAddress,
                ), $order, $context, ['restore_completion', 'restore_original']);

                return (int) $order->id;
            });
        } catch (Throwable $exception) {
            foreach ($storedPaths as $path) {
                $this->evidenceStorage->delete($path);
            }

            throw $exception;
        }
        if (! $replayed) {
            ReportDataVersion::bumpAfterCommit();
        }

        return $id;
    }

    // ---------------------------------------------------------------------
    // Internal helpers: request identity, idempotency, versions
    // ---------------------------------------------------------------------

    private function recoveryEnabled(): bool
    {
        return (bool) config('order_lifecycle.recovery_enabled', false);
    }

    private function combinedEnabled(): bool
    {
        return (bool) config('order_lifecycle.combined_actions_enabled', false);
    }

    /**
     * Unified unsettled guard: any settlement reference, settlement adjustment
     * or locked BD quarter blocks the transition after authorization and before
     * any business write.
     */
    private function assertUnsettled(Order $order): void
    {
        $this->statusGuard->assertUnsettled($order);
    }

    /**
     * Associate/backfill the visit inside the action transaction before the
     * evaluator runs, so preview and write use the same effective appointment.
     * A missing appointment without explicit input is left to the evaluator
     * (appointment_missing); explicit input is validated strictly by the
     * appointment service.
     */
    private function associateAppointmentForAction(
        Order $order,
        ?int $explicitAppointmentId,
        ?CarbonImmutable $arrivedAt,
        ?string $occurredOn,
        int $actorId,
        ?string $ipAddress,
        string $reason,
        ?OrderLifecycleSnapshot $snapshot = null,
    ): void {
        if ($explicitAppointmentId !== null || $arrivedAt !== null) {
            $this->statusAppointments->associate($order, $explicitAppointmentId, $arrivedAt, $occurredOn, $actorId, $ipAddress, $reason);

            return;
        }
        $currentId = $order->appointment_id === null ? null : (int) $order->appointment_id;
        if ($currentId !== null && $this->statusAppointments->validAppointmentForOrder($order, $currentId) !== null) {
            $this->statusAppointments->associate($order, $currentId, null, $occurredOn, $actorId, $ipAddress, $reason);

            return;
        }
        if ($snapshot !== null) {
            $snapshotId = $this->snapshotAppointmentId($snapshot);
            if ($snapshotId !== null && $this->statusAppointments->validAppointmentForOrder($order, $snapshotId) !== null) {
                // Historical snapshot repair: link the original valid visit
                // without advancing the order version or re-judging a later
                // business-date correction against the original arrival day.
                $this->statusAppointments->associate($order, $snapshotId, null, null, $actorId, $ipAddress, $reason);
            }
        }
    }

    private function snapshotAppointmentId(OrderLifecycleSnapshot $snapshot): ?int
    {
        $payload = is_array($snapshot->snapshot) ? $snapshot->snapshot : [];
        $snapOrder = is_array($payload['order'] ?? null) ? $payload['order'] : [];
        $id = $snapOrder['appointment_id'] ?? ($payload['appointment']['id'] ?? null);

        return $id === null || $id === '' ? null : (int) $id;
    }

    private function assertActor(int $actorId, AccessContext $context): void
    {
        if ($context->systemExecution) {
            return;
        }
        if ($context->userId === null || $context->userId !== $actorId) {
            throw new AuthorizationException('Actor does not match the authenticated user.');
        }
    }

    private function resolveRequestId(?string $requestId, bool $required): string
    {
        $trimmed = $requestId === null ? '' : trim($requestId);
        if ($trimmed === '') {
            if ($required) {
                throw new DomainException(__('order_lifecycle.errors.idempotency_conflict'));
            }

            return (string) Str::uuid();
        }
        if (! Str::isUuid($trimmed)) {
            throw new DomainException(__('order_lifecycle.errors.idempotency_conflict'));
        }

        return $trimmed;
    }

    private function resolveExpectedVersion(?string $expectedVersion, bool $required): ?string
    {
        $normalized = $this->normalizeVersionInput($expectedVersion);
        if ($normalized === null) {
            if ($required || ($expectedVersion !== null && trim($expectedVersion) !== '')) {
                throw new DomainException(__('order_lifecycle.errors.stale_version'));
            }

            return null;
        }

        return $normalized;
    }

    private function normalizeVersionInput(?string $input): ?string
    {
        if ($input === null || trim($input) === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse(trim($input))->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }

    private function currentVersion(Order $order): string
    {
        return $order->updated_at?->format('Y-m-d H:i:s') ?? '';
    }

    private function assertVersionMatches(Order $order, ?string $expected): void
    {
        if ($expected === null) {
            return;
        }
        if ($this->currentVersion($order) !== $expected) {
            throw new DomainException(__('order_lifecycle.errors.stale_version'));
        }
    }

    /**
     * Resolve an action reason through OrderReasonPolicy, the single source of
     * truth for allowed codes, requiredness and canonical audit text.
     *
     * Legacy endpoints (edit, cancel, reopen, soft delete) used to default a
     * missing code to "other" when free text was present; keep that
     * compatibility (and their stored idempotency hashes) without weakening
     * the rule that selecting "other" requires an explanation.
     *
     * @return array{0: string|null, 1: string}
     */
    private function resolveReason(
        string $action,
        ?string $reason,
        ?string $reasonCode,
        bool $firstCompletion = false,
        bool $backfill = false,
        bool $financialCorrection = false,
        bool $legacyDefaultOther = false,
    ): array {
        $code = $reasonCode === null ? '' : trim($reasonCode);
        $code = $code === '' ? null : $code;
        $text = trim((string) $reason);
        if ($code === null && $legacyDefaultOther && $text !== '') {
            $code = OrderReasonPolicy::OTHER;
        }
        $resolved = OrderReasonPolicy::resolve(
            $code,
            $text,
            $action,
            $firstCompletion,
            $backfill,
            $financialCorrection,
        );

        return [$resolved['reason_code'], $resolved['reason']];
    }

    /**
     * A successful first completion stores an operation row with the
     * "complete_existing" action and no restorable snapshot. Its idempotent
     * replay must still accept the original reason-less request.
     */
    private function isFirstCompletionReplay(int $orderId, string $requestId): bool
    {
        $existing = OrderLifecycleSnapshot::query()
            ->where('operation_id', $requestId)
            ->first();

        return $existing !== null
            && (int) $existing->order_id === $orderId
            && (string) $existing->action === 'complete_existing';
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function buildPayloadHash(string $action, int $orderId, ?string $expectedVersion, int $actorId, ?string $reasonCode, string $reason, array $extra = [], bool $legacyReason = false): string
    {
        return hash('sha256', json_encode([
            'action' => $action,
            'order_id' => $orderId,
            'expected_version' => $expectedVersion,
            'actor_id' => $actorId,
            'reason_code' => $reasonCode,
            // Auto-generated localized labels are not part of request identity:
            // the same request must replay after switching locale.
            'reason' => $legacyReason ? $reason : OrderReasonPolicy::hashText($reasonCode, $reason),
            'extra' => $this->snapshots->canonicalize($extra),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private function updatePendingExtra(OrderUpdateData $data): array
    {
        return [
            'institution_id' => $data->institutionId,
            'agent_id' => $data->agentId,
            'project_name' => $data->projectName,
            'amount_krw' => $data->amountKrw,
            'translator_name' => $data->translatorName,
            'notes' => $data->notes,
            'treatment_project_id' => $data->treatmentProjectId,
            'translator_language_id' => $data->translatorLanguageId,
            'translator_language_name' => $data->translatorLanguageName,
            'occurred_on' => $data->occurredOn?->format('Y-m-d'),
            'items' => array_map(static fn (array $item): array => [
                'project_name' => trim((string) ($item['project_name'] ?? $item['projectName'] ?? '')),
                'treatment_project_id' => isset($item['treatment_project_id']) && $item['treatment_project_id'] !== '' ? (int) $item['treatment_project_id'] : null,
                'specification' => isset($item['specification']) ? trim((string) $item['specification']) : null,
                'quantity' => (string) ($item['quantity'] ?? '1'),
                'unit_price_krw' => (int) ($item['unit_price_krw'] ?? $item['unitPriceKrw'] ?? 0),
                'amount_krw' => (int) ($item['amount_krw'] ?? $item['amountKrw'] ?? 0),
                'notes' => isset($item['notes']) ? trim((string) $item['notes']) : null,
            ], $data->items),
        ];
    }

    private function actionHash(OrderActionData $data, string $action, string $expectedVersion, ?string $reasonCode, string $reasonText, ?string $legacyReason = null): string
    {
        return $this->buildPayloadHash($action, $data->orderId, $expectedVersion, $data->actorId, $reasonCode, $legacyReason ?? $reasonText, [
            'occurred_on' => $data->occurredOn === null ? null : trim($data->occurredOn),
            'evidence' => array_map(static fn (OrderEvidenceUploadData $evidence): array => [
                'type' => (string) $evidence->type,
                'original_name' => (string) $evidence->originalName,
                'sha256' => hash('sha256', $evidence->contents),
            ], $data->evidence),
            'appointment_id' => $data->appointmentId,
            'appointment_arrived_at' => $data->appointmentArrivedAt?->setTimezone('Asia/Shanghai')->toIso8601String(),
        ], $legacyReason !== null);
    }

    /**
     * @param  list<string>  $allowedStoredActions
     * @param  callable(string, ?string=): string  $hashForAction
     */
    private function replayFor(
        Order $order,
        int $actorId,
        string $requestId,
        array $allowedStoredActions,
        callable $hashForAction,
        AccessContext $context,
        ?string $currentReasonCode = null,
        string $normalizedHashReason = '',
    ): ?int {
        $existing = OrderLifecycleSnapshot::query()->where('operation_id', $requestId)->first();
        if ($existing === null) {
            return null;
        }
        $storedAction = (string) $existing->action;
        if (! in_array($storedAction, $allowedStoredActions, true)) {
            throw new DomainException(__('order_lifecycle.errors.idempotency_conflict'));
        }
        $expectedHash = $hashForAction($storedAction);
        $hashMatches = hash_equals((string) $existing->payload_hash, $expectedHash);
        if (! $hashMatches
            && $normalizedHashReason === ''
            && $currentReasonCode !== null
            && $existing->reason_code !== null
            && (string) $existing->reason_code === $currentReasonCode
            && $existing->reason !== null
            && OrderReasonPolicy::isCanonicalText($currentReasonCode, (string) $existing->reason)
        ) {
            // Historical rows hashed the first-locale canonical label for an
            // empty explanation. Accept that legacy candidate only when the
            // current request also has no explicit explanation.
            $legacyHash = $hashForAction($storedAction, (string) $existing->reason);
            $hashMatches = hash_equals((string) $existing->payload_hash, $legacyHash);
        }
        if ((int) $existing->order_id !== (int) $order->id
            || $existing->actor_id === null
            || (int) $existing->actor_id !== $actorId
            || ! $hashMatches) {
            throw new DomainException(__('order_lifecycle.errors.idempotency_conflict'));
        }
        $this->authorizeReplay($order, $existing, $context);

        return (int) $order->id;
    }

    private function authorizeReplay(Order $order, OrderLifecycleSnapshot $operation, AccessContext $context): void
    {
        $stored = $operation->snapshot['required_permissions'] ?? null;
        if (is_array($stored) && $stored !== []) {
            foreach ($stored as $key) {
                $this->authorizeKey($order, (string) $key, $context);
            }

            return;
        }
        $prefix = AccessContext::businessPrefix((string) $order->source_type);
        $operations = match ((string) $operation->action) {
            'updated' => ['update'],
            'corrected' => ['correct'],
            'cancelled' => ['cancel'],
            'reopened' => ['reopen'],
            'deleted' => ['delete'],
            'delete_with_effects' => match ((string) $operation->before_status) {
                'completed' => ['rollback_completed', 'cancel', 'delete'],
                'pending' => ['cancel', 'delete'],
                default => ['delete'],
            },
            'restored' => ['restore'],
            'restore_original' => ['restore', 'reopen', 'restore_completion'],
            'restore_completion' => ['restore_completion'],
            'restored_completion' => ['restore_completion'],
            'restored_original' => ['restore', 'reopen', 'restore_completion'],
            'rollback_completed' => ['rollback_completed'],
            'void_completed' => ['rollback_completed', 'cancel'],
            'complete_existing' => ['complete'],
            'reconfirmed' => ['restore_completion'],
            default => [],
        };
        foreach ($operations as $operationName) {
            $this->authorizeKey($order, $prefix.'.orders.'.$operationName, $context);
        }
    }

    private function authorizeKey(Order $order, string $key, AccessContext $context): void
    {
        $prefix = AccessContext::businessPrefix((string) $order->source_type);
        if ($key === $prefix.'.order_evidence.upload') {
            $customer = $this->customers->customerForOrder((int) $order->customer_id);
            $context->authorizeResource($key, $customer['owner_id'], $order->agent_id === null ? null : (int) $order->agent_id);

            return;
        }
        if (str_starts_with($key, $prefix.'.orders.')) {
            app(OrderAccessScope::class)->authorize($order, substr($key, strlen($prefix.'.orders.')), $context);

            return;
        }
        app(OrderAccessScope::class)->authorize($order, $key, $context);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $allowedStoredActions
     */
    private function persistOperation(array $attributes, Order $order, AccessContext $context, array $allowedStoredActions): int
    {
        try {
            return (int) DB::transaction(static fn (): int => (int) OrderLifecycleSnapshot::query()->create($attributes)->id);
        } catch (QueryException $exception) {
            if (! $this->isUniqueViolation($exception)) {
                throw $exception;
            }
            $existing = OrderLifecycleSnapshot::query()->where('operation_id', $attributes['operation_id'])->first();
            if ($existing === null) {
                if (! empty($attributes['restored_from_snapshot_id'])) {
                    throw new DomainException(__('order_lifecycle.errors.snapshot_unavailable'));
                }
                throw $exception;
            }
            if ((int) $existing->order_id !== (int) $attributes['order_id']
                || ! in_array((string) $existing->action, $allowedStoredActions, true)
                || $existing->actor_id === null
                || (int) $existing->actor_id !== (int) $attributes['actor_id']
                || ! hash_equals((string) $existing->payload_hash, (string) $attributes['payload_hash'])) {
                throw new DomainException(__('order_lifecycle.errors.idempotency_conflict'));
            }
            $this->authorizeReplay($order, $existing, $context);

            return (int) $existing->id;
        }
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        $sqlState = $exception->errorInfo[0] ?? $exception->getCode();

        return (string) $sqlState === '23505';
    }

    /**
     * @param  array<string, mixed>|null  $snapshot
     * @return array<string, mixed>
     */
    private function operationAttributes(
        Order $order,
        string $operationId,
        string $action,
        string $payloadHash,
        string $beforeStatus,
        string $beforeRecordStatus,
        ?\DateTimeInterface $beforeDeletedAt,
        string $beforeVersion,
        string $afterVersion,
        ?array $snapshot,
        ?int $restoredFromSnapshotId,
        int $actorId,
        ?string $reasonCode,
        string $reason,
        ?string $ipAddress,
    ): array {
        return [
            'order_id' => (int) $order->id,
            'operation_id' => $operationId,
            'action' => $action,
            'payload_hash' => $payloadHash,
            'before_status' => $beforeStatus,
            'before_record_status' => $beforeRecordStatus,
            'before_deleted_at' => $beforeDeletedAt,
            'before_version' => $beforeVersion,
            'after_version' => $afterVersion,
            'snapshot' => $snapshot,
            'provenance' => 'runtime',
            'restored_from_snapshot_id' => $restoredFromSnapshotId,
            'actor_id' => $actorId,
            'reason_code' => $reasonCode,
            'reason' => $reason === '' ? null : $reason,
            'ip_address' => $ipAddress,
            'created_at' => $this->clock->now(),
        ];
    }

    /**
     * @param  array<string, mixed>  $preview
     */
    private function throwIfBlocked(array $preview): void
    {
        if (($preview['allowed'] ?? false) === true) {
            return;
        }
        $soft = ($preview['action'] ?? '') === 'complete_existing' ? self::softBlockers() : [];
        foreach (($preview['blockers'] ?? []) as $blocker) {
            if (in_array($blocker['code'], $soft, true)) {
                continue;
            }
            if ($blocker['code'] === 'forbidden') {
                throw new AuthorizationException(__('order_lifecycle.errors.forbidden'));
            }
            throw new DomainException(__($blocker['message_key'], $blocker['parameters'] ?? []));
        }
    }

    /**
     * @return list<string>
     */
    private static function softBlockers(): array
    {
        return ['evidence_required', 'occurred_on_required', 'occurred_on_arrival_mismatch', 'occurred_on_in_future'];
    }

    private function nextUpdatedAt(?\DateTimeInterface $lastUpdatedAt): CarbonImmutable
    {
        $now = CarbonImmutable::now()->startOfSecond();
        if ($lastUpdatedAt === null) {
            return $now;
        }

        $last = CarbonImmutable::parse($lastUpdatedAt)->startOfSecond();

        return $now->gt($last) ? $now : $last->addSecond();
    }

    // ---------------------------------------------------------------------
    // Internal helpers: snapshots, effects, validation
    // ---------------------------------------------------------------------

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, mixed>  $facts
     * @param  array<string, mixed>  $postState
     * @return array<string, mixed>
     */
    private function buildSnapshot(Order $order, array $items, array $facts, string $originalStatus, array $postState): array
    {
        return [
            'schema_version' => 1,
            'captured_at' => $this->clock->now()->toIso8601String(),
            'original_status' => $originalStatus,
            'order' => $this->snapshots->orderFacts($order),
            'items' => $items,
            'evidence_summary' => $this->evidenceSummary($order),
            'appointment' => $this->appointmentFacts($order),
            'financial' => [
                'direct_commission' => [
                    'active' => is_array($facts['direct_commission']['active'] ?? null) ? $facts['direct_commission']['active'] : [],
                    'voided' => is_array($facts['direct_commission']['voided'] ?? null) ? $facts['direct_commission']['voided'] : [],
                ],
                'order_commission' => is_array($facts['order_commission'] ?? null) ? $facts['order_commission'] : null,
                'settlement_refs' => is_array($facts['settlement_refs'] ?? null) ? $facts['settlement_refs'] : [],
                'settlement_adjustments' => is_array($facts['settlement_adjustments'] ?? null) ? $facts['settlement_adjustments'] : [],
                'late_cases' => is_array($facts['late_cases'] ?? null) ? $facts['late_cases'] : [],
                'late_locked' => (bool) ($facts['late_locked'] ?? false),
                'bd_locked' => (bool) ($facts['bd_locked'] ?? false),
                'bd_items' => is_array($facts['bd_items'] ?? null) ? $facts['bd_items'] : [],
                'bd_adjustments' => is_array($facts['bd_adjustments'] ?? null) ? $facts['bd_adjustments'] : [],
            ],
            'reminders' => $this->reminderReader->forOrder((int) $order->id),
            'post_state' => $postState,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function evidenceSummary(Order $order): array
    {
        return $order->evidenceFiles()->orderBy('id')->get()->map(static fn (OrderEvidenceFile $file): array => [
            'id' => (int) $file->id,
            'type' => (string) $file->type,
            'original_name' => (string) $file->original_name,
            'mime_type' => $file->mime_type,
            'size_bytes' => (int) $file->size_bytes,
            'sha256' => (string) $file->sha256,
            'uploaded_by' => $file->uploaded_by === null ? null : (int) $file->uploaded_by,
            'uploaded_at' => $file->uploaded_at->toIso8601String(),
        ])->all();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function appointmentFacts(Order $order): ?array
    {
        if ($order->appointment_id === null) {
            return null;
        }
        $appointment = Appointment::query()->find((int) $order->appointment_id);
        if ($appointment === null) {
            return null;
        }

        return [
            'id' => (int) $appointment->id,
            'customer_id' => (int) $appointment->customer_id,
            'institution_id' => (int) $appointment->institution_id,
            'status' => (string) $appointment->status,
            'arrived_at' => $appointment->arrived_at?->toIso8601String(),
            'scheduled_at' => $appointment->scheduled_at?->toIso8601String(),
        ];
    }

    /**
     * Acquire the shared agent + consumption-month advisory lock(s) before
     * taking the order row lock. The pre-read is only used to discover the
     * scope keys; authoritative validation still happens after lockForUpdate.
     *
     * @param  list<string>  $extraScopes
     * @return list<string>
     */
    private function lockOrderScope(int $orderId, bool $withTrashed = false, array $extraScopes = []): array
    {
        $preview = ($withTrashed ? Order::withTrashed() : Order::query())->find($orderId);
        if ($preview === null) {
            return SettlementPeriodLock::lockScopes($extraScopes);
        }

        return OrderPeriodLock::lockForOrder($preview, $extraScopes);
    }

    /**
     * @return list<string>
     */
    private function snapshotScopes(?OrderLifecycleSnapshot $snapshot, ?Order $fallback = null): array
    {
        if ($snapshot === null) {
            return [];
        }
        $payload = is_array($snapshot->snapshot) ? $snapshot->snapshot : [];
        $snapOrder = is_array($payload['order'] ?? null) ? $payload['order'] : [];
        $agentId = $snapOrder['agent_id'] ?? ($fallback?->agent_id);
        $occurredOn = $snapOrder['occurred_on'] ?? null;
        if ($agentId === null || ! is_string($occurredOn) || $occurredOn === '') {
            return [];
        }

        return OrderPeriodLock::scopesForAgentDate((int) $agentId, $occurredOn);
    }

    /**
     * @param  list<array<string, mixed>>|null  $items
     * @return array<string, mixed>
     */
    private function auditFields(Order $order, ?array $items = null): array
    {
        return [
            'status' => (string) $order->status,
            'record_status' => (string) $order->record_status,
            'occurred_on' => $order->occurred_on?->format('Y-m-d'),
            'completed_on' => $order->completed_on?->format('Y-m-d'),
            'completed_at' => $order->completed_at?->format('Y-m-d H:i:s'),
            'completion_precision' => (string) $order->completion_precision,
            'amount_krw' => (int) $order->amount_krw,
            'project_name' => (string) $order->project_name,
            'owner_id' => $order->owner_id === null ? null : (int) $order->owner_id,
            'agent_id' => $order->agent_id === null ? null : (int) $order->agent_id,
            'institution_id' => (int) $order->institution_id,
            'appointment_id' => $order->appointment_id === null ? null : (int) $order->appointment_id,
            'business_attribution_snapshot' => is_array($order->business_attribution_snapshot) ? $order->business_attribution_snapshot : null,
            'items' => $items ?? $this->snapshots->itemsFromOrder($order),
        ];
    }

    /**
     * Undo completion facts for one order: void/remove the active commission and
     * keep exactly one set of post-treatment reminders for the visit.
     */
    private function undoCompletionEffects(Order $order, int $actorId, string $reason): void
    {
        if ($order->appointment_id !== null) {
            // Serialize 1->0 / many->1 reminder decisions on the visit row.
            $this->appointments->lockedAppointmentForOrder((int) $order->appointment_id);
        }
        if ((string) $order->source_type === 'direct') {
            $this->directCommissions->voidForOrder((int) $order->id, $actorId, $reason);
        } else {
            $this->commissions->rollbackForOrder((int) $order->id);
        }

        $appointmentId = $order->appointment_id === null ? null : (int) $order->appointment_id;
        if ($appointmentId !== null) {
            $remaining = $this->appointments->validCompletedOrdersForAppointment($appointmentId, (int) $order->id);
            $earliestDirect = null;
            foreach ($remaining as $row) {
                if ($row['source_type'] === 'direct' && ($row['occurred_on'] ?? null) !== null) {
                    $earliestDirect = $row;
                    break;
                }
            }
            if ($earliestDirect !== null) {
                $this->reminders->schedule(new CompletedTreatmentData(
                    orderId: (int) $earliestDirect['id'],
                    customerId: (int) $order->customer_id,
                    projectName: (string) $earliestDirect['project_name'],
                    completedOn: CarbonImmutable::parse((string) $earliestDirect['occurred_on']),
                    ownerId: $earliestDirect['owner_id'] === null ? null : (int) $earliestDirect['owner_id'],
                    actorId: $actorId,
                    sourceType: 'direct',
                    visitId: $appointmentId,
                ));

                return;
            }
        }
        $this->reminders->cancelForOrder((int) $order->id, $actorId, $reason);
    }

    /**
     * @param  array<int, mixed>  $uploads
     */
    private function validateEvidenceUploads(array $uploads): void
    {
        foreach ($uploads as $upload) {
            if (! $upload instanceof OrderEvidenceUploadData
                || ! in_array($upload->type, ['communication_screenshot', 'settlement_receipt'], true)
                || trim($upload->contents) === '') {
                throw new DomainException(__('order_lifecycle.errors.evidence_invalid'));
            }
        }
    }

    /**
     * @param  list<OrderEvidenceUploadData>  $uploads
     * @param  list<string>  $storedPaths
     */
    private function storeEvidenceUploads(Order $order, array $uploads, array &$storedPaths): void
    {
        foreach ($uploads as $upload) {
            $stored = $this->evidenceStorage->store((int) $order->id, $upload->contents);
            $storedPaths[] = $stored['path'];
            OrderEvidenceFile::query()->create([
                'order_id' => $order->id,
                'type' => $upload->type,
                'original_name' => $upload->originalName,
                'mime_type' => $upload->mimeType,
                'size_bytes' => $stored['size'],
                'sha256' => $stored['sha256'],
                'encrypted_path' => $stored['path'],
                'uploaded_by' => (int) $this->access->current()->userId,
                'uploaded_at' => $this->clock->now(),
            ]);
        }
    }

    /**
     * @return array{id: int, status: string, arrived_at: string|null, customer_id: int, institution_id: int}|null
     */
    private function lockedValidAppointment(Order $order, ?int $appointmentId): ?array
    {
        if ($appointmentId === null) {
            return null;
        }
        $appointment = $this->appointments->lockedAppointmentForOrder($appointmentId);
        if ($appointment === null
            || (int) $appointment['customer_id'] !== (int) $order->customer_id
            || (int) $appointment['institution_id'] !== (int) $order->institution_id
            || ! in_array((string) $appointment['status'], ['arrived', 'completed'], true)
            || $appointment['arrived_at'] === null) {
            return null;
        }

        return $appointment;
    }

    /**
     * @param  array<string, mixed>  $customer
     * @param  array<string, mixed>|null  $base
     * @return array<string, mixed>
     */
    private function buildAttribution(Order $order, array $customer, CarbonImmutable $occurredOn, ?array $base): array
    {
        $base ??= [];
        if ((string) $order->source_type === 'direct') {
            return [
                ...$base,
                'source' => $base['source'] ?? 'order_completion',
                'agent' => null,
                'direct_channel' => is_array($base['direct_channel'] ?? null)
                    ? $base['direct_channel']
                    : [
                        'id' => $customer['direct_channel_id'] ?? null,
                        'name' => $customer['direct_channel_name'] ?? null,
                    ],
                'institution_id' => (int) $order->institution_id,
                'occurred_on' => $occurredOn->toDateString(),
            ];
        }

        return [
            ...$base,
            'source' => $base['source'] ?? 'order_completion',
            'agent' => $order->agent_id === null ? null : $this->agents->agentById((int) $order->agent_id),
            'business_group' => $order->agent_id === null ? null : $this->attributions->forAgentOnDate((int) $order->agent_id, $occurredOn),
            'direct_channel' => null,
            'institution_id' => (int) $order->institution_id,
            'occurred_on' => $occurredOn->toDateString(),
        ];
    }

    private function parseDate(string $value): CarbonImmutable
    {
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value);
        } catch (Throwable) {
            $date = false;
        }
        if (! $date instanceof CarbonImmutable || $date->format('Y-m-d') !== $value) {
            throw new DomainException(__('orders.errors.invalid_date'));
        }

        return $date->startOfDay();
    }

    private function loadForPreview(int $orderId): Order
    {
        $order = Order::withTrashed()->findOrFail($orderId);
        $this->assertVisible($order);
        if ($order->trashed() && ! $this->access->current()->allowsAny([
            'direct.orders.recycle_bin.view',
            'offline.orders.recycle_bin.view',
        ])) {
            throw new AuthorizationException(__('orders.errors.recycle_bin_admin_only'));
        }

        return $order;
    }

    // ---------------------------------------------------------------------
    // Existing edit helpers
    // ---------------------------------------------------------------------

    private function assertEditableReferences(OrderUpdateData $data, bool $isDirect): void
    {
        if ($this->institutions->institutionsByIds([$data->institutionId]) === []) {
            throw new DomainException(__('orders.errors.institution_unavailable'));
        }
        if ($isDirect) {
            if ($data->agentId !== null) {
                throw new DomainException(__('orders.errors.agent_not_allowed_for_direct_customer'));
            }

            return;
        }
        if ($data->agentId === null || $data->agentId < 1) {
            throw new DomainException(__('orders.errors.agent_required'));
        }
        $agent = $this->agents->agentById($data->agentId);
        if ($agent['cooperation_status'] !== 'active') {
            throw new DomainException(__('orders.errors.agent_inactive_save'));
        }
    }

    /** @return array<int, array{project_name: string, treatment_project_id: int|null, specification: string|null, quantity: string, unit_price_krw: int, amount_krw: int, notes: string|null}> */
    private function normalizeItems(OrderUpdateData $data): array
    {
        $items = $data->items;
        if ($items === []) {
            $items = [[
                'project_name' => $data->projectName,
                'specification' => null,
                'quantity' => '1',
                'unit_price_krw' => $data->amountKrw,
                'amount_krw' => $data->amountKrw,
                'notes' => $data->notes,
            ]];
        }

        return array_values(array_map(function (array $item): array {
            $projectName = trim((string) ($item['project_name'] ?? $item['projectName'] ?? ''));
            $quantity = (string) ($item['quantity'] ?? '1');
            $unitPrice = (int) ($item['unit_price_krw'] ?? $item['unitPriceKrw'] ?? 0);
            $amount = (int) ($item['amount_krw'] ?? $item['amountKrw'] ?? 0);
            if ($projectName === '' || $unitPrice < 0 || $amount < 0 || ! is_numeric($quantity) || (float) $quantity <= 0) {
                throw new DomainException(__('orders.errors.order_items_invalid'));
            }
            try {
                $expectedAmount = BigDecimal::of($quantity)
                    ->multipliedBy($unitPrice)
                    ->toScale(0, RoundingMode::HalfUp)
                    ->toInt();
            } catch (Throwable $exception) {
                throw new DomainException(__('orders.errors.order_items_invalid'), previous: $exception);
            }
            if ($expectedAmount !== $amount) {
                throw new DomainException(__('orders.errors.order_item_amount_mismatch'));
            }

            $treatmentProjectId = isset($item['treatment_project_id']) && $item['treatment_project_id'] !== ''
                ? (int) $item['treatment_project_id']
                : null;

            return [
                'project_name' => $projectName,
                'treatment_project_id' => $treatmentProjectId,
                'specification' => isset($item['specification']) ? trim((string) $item['specification']) : null,
                'quantity' => $quantity,
                'unit_price_krw' => $unitPrice,
                'amount_krw' => $amount,
                'notes' => isset($item['notes']) ? trim((string) $item['notes']) : null,
            ];
        }, $items));
    }

    private function assertVisible(Order $order): void
    {
        try {
            app(OrderAccessScope::class)->authorize($order, 'view', $this->access->current());
        } catch (AuthorizationException) {
            abort(404);
        }
    }

    private function bdCommissionData(Order $order): BdCommissionOrderData
    {
        return new BdCommissionOrderData(
            orderId: (int) $order->id,
            amountKrw: (int) $order->amount_krw,
            occurredOn: CarbonImmutable::parse($order->occurred_on ?? $order->completed_on),
            attributionSnapshot: is_array($order->business_attribution_snapshot)
                ? $order->business_attribution_snapshot
                : null,
        );
    }
}
