<?php

namespace App\Modules\Order\Application\Services;

use App\Infrastructure\Time\BusinessClock;
use App\Modules\Agent\Application\Contracts\AgentReferenceReader;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Data\AccessContext;
use App\Modules\Customer\Application\Contracts\CustomerOrderReferenceReader;
use App\Modules\Order\Application\Contracts\CustomerOrderGateway;
use App\Modules\Order\Infrastructure\Models\Appointment;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Order\Infrastructure\Models\OrderLifecycleSnapshot;
use App\Modules\Reminder\Application\Contracts\OrderReminderReader;
use App\Modules\Settlement\Application\Contracts\DailyCommissionGateway;
use App\Modules\Settlement\Application\Contracts\DirectCommissionConfigurationGateway;
use App\Modules\Settlement\Application\Contracts\OrderFinancialReader;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use DomainException;

/**
 * Single source of truth for order lifecycle action availability, blockers and
 * preview summaries. Both the read-only previews (detail()/previewAction()) and
 * the write actions use the same rules so buttons cannot drift from the server.
 */
final readonly class OrderLifecycleActionEvaluator
{
    /** @var list<string> */
    public const ACTIONS = [
        'rollback_completed', 'void_completed', 'delete_with_effects', 'complete_existing',
        'restore_completion', 'restore_original', 'cancel', 'reopen', 'soft_delete', 'restore',
    ];

    /** Missing inputs the "确认完成" form can still supply; they do not hide the action. */
    public const SOFT_BLOCKERS = [
        'evidence_required', 'occurred_on_required', 'occurred_on_arrival_mismatch', 'occurred_on_in_future',
    ];

    /** @var array<string, string> */
    private const MESSAGE_KEYS = [
        'feature_disabled' => 'order_lifecycle.errors.lifecycle_recovery_disabled',
        'forbidden' => 'order_lifecycle.errors.forbidden',
        'invalid_state' => 'order_lifecycle.errors.invalid_state',
        'order_in_settlement' => 'settlements.errors.order_in_settlement',
        'bd_locked' => 'order_lifecycle.errors.bd_locked',
        'snapshot_unavailable' => 'order_lifecycle.errors.snapshot_unavailable',
        'reconfirmation_required' => 'order_lifecycle.errors.reconfirmation_required',
        'first_registration_time_missing' => 'order_lifecycle.errors.first_registration_time_missing',
        'appointment_missing' => 'order_lifecycle.errors.appointment_missing',
        'customer_status_review_required' => 'order_lifecycle.errors.customer_status_review_required',
        'customer_not_arrived' => 'orders.errors.customer_not_arrived',
        'commission_snapshot_invalid' => 'settlements.errors.commission_snapshot_invalid',
        'commission_rate_missing' => 'settlements.errors.commission_rate_missing',
        'direct_rate_missing' => 'settlements.direct_commission.errors.rate_missing',
        'duplicate_active_commission' => 'order_lifecycle.errors.duplicate_active_commission',
        'evidence_required' => 'orders.errors.order_evidence_required',
        'occurred_on_required' => 'orders.errors.occurred_on_required',
        'occurred_on_arrival_mismatch' => 'orders.errors.occurred_on_arrival_mismatch',
        'occurred_on_in_future' => 'orders.errors.business_date_in_future',
        'order_items_amount_mismatch' => 'orders.errors.order_items_amount_mismatch',
        'direct_customer_owner_required' => 'orders.errors.direct_customer_owner_required',
        'agent_required' => 'orders.errors.agent_required',
        'agent_ineligible' => 'agents.validation.ineligible_for_order_month',
    ];

    public function __construct(
        private AccessContextResolver $access,
        private CustomerOrderReferenceReader $customers,
        private CustomerOrderGateway $appointments,
        private OrderFinancialReader $financials,
        private OrderReminderReader $reminders,
        private AgentReferenceReader $agents,
        private DirectCommissionConfigurationGateway $directRates,
        private DailyCommissionGateway $commissions,
        private BusinessClock $clock,
        private OrderLifecycleSnapshotter $snapshots,
    ) {}

    /**
     * @return array{
     *     action: string,
     *     order_id: int,
     *     allowed: bool,
     *     reason_code: string|null,
     *     blockers: list<array{code: string, message_key: string, parameters: array<string, int|string>}>,
     *     summary: array<string, mixed>,
     *     snapshot: array{available: bool, operation_id: string|null, original_status: string|null, captured_at: string|null, diff: array<string, mixed>}
     * }
     */
    public function evaluate(Order $order, string $action): array
    {
        if (! in_array($action, self::ACTIONS, true)) {
            throw new DomainException(__('order_lifecycle.errors.invalid_action'));
        }

        $state = $this->state($order);

        return ['action' => $action, 'order_id' => (int) $order->id] + $this->evaluateWithState($order, $action, $state);
    }

    /**
     * @return array<string, array{allowed: bool, reason_code: string|null, blockers: list<array{code: string, message_key: string, parameters: array<string, int|string>}>, summary: array<string, mixed>, snapshot: array{available: bool, operation_id: string|null, original_status: string|null, captured_at: string|null, diff: array<string, mixed>}}>
     */
    public function describeAll(Order $order): array
    {
        $state = $this->state($order);
        $actions = [];
        foreach (self::ACTIONS as $action) {
            $actions[$action] = $this->evaluateWithState($order, $action, $state);
        }

        return $actions;
    }

    /**
     * @return array<string, mixed>
     */
    public function state(Order $order): array
    {
        $context = $this->access->current();
        $customer = $this->customers->customerForOrder((int) $order->customer_id);
        $prefix = AccessContext::businessPrefix((string) $order->source_type);
        $ownerId = $customer['owner_id'] === null ? null : (int) $customer['owner_id'];
        $agentId = $order->agent_id === null ? null : (int) $order->agent_id;
        $facts = $this->financials->lifecycleLockFacts((int) $order->id);
        $items = $this->snapshots->itemsFromOrder($order);
        $evidenceCount = (int) $order->evidenceFiles()->count();
        $snapshot = $this->snapshots->latestUnconsumedCompletedSnapshot((int) $order->id);
        $reminders = $this->reminders->forOrder((int) $order->id);
        $appointmentModel = $order->appointment_id === null
            ? null
            : Appointment::query()->find((int) $order->appointment_id);
        $appointment = $appointmentModel === null ? null : [
            'id' => (int) $appointmentModel->id,
            'status' => (string) $appointmentModel->status,
            'arrived_at' => $appointmentModel->arrived_at?->toIso8601String(),
            'scheduled_at' => $appointmentModel->scheduled_at?->toIso8601String(),
            'customer_id' => (int) $appointmentModel->customer_id,
            'institution_id' => (int) $appointmentModel->institution_id,
            'exists' => true,
        ];
        $others = $appointmentModel === null
            ? []
            : $this->appointments->validCompletedOrdersForAppointment((int) $appointmentModel->id, (int) $order->id);
        $diff = $snapshot === null ? [] : $this->snapshots->diff($order, $items, $snapshot);

        return [
            'context' => $context,
            'prefix' => $prefix,
            'customer' => $customer,
            'customer_status_key' => $customer['current_status_key'] ?? null,
            'owner_id' => $ownerId,
            'agent_id' => $agentId,
            'facts' => $facts,
            'items' => $items,
            'evidence_count' => $evidenceCount,
            'snapshot' => $snapshot,
            'reminders' => $reminders,
            'appointment' => $appointment,
            'others' => $others,
            'diff' => $diff,
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array{allowed: bool, reason_code: string|null, blockers: list<array{code: string, message_key: string, parameters: array<string, int|string>}>, summary: array<string, mixed>, snapshot: array{available: bool, operation_id: string|null, original_status: string|null, captured_at: string|null, diff: array<string, mixed>}}
     */
    private function evaluateWithState(Order $order, string $action, array $state): array
    {
        /** @var list<array{code: string, message_key: string, parameters: array<string, int|string>}> $blockers */
        $blockers = [];
        $add = function (string $code, ?string $messageKey = null, array $parameters = []) use (&$blockers): void {
            $blockers[] = [
                'code' => $code,
                'message_key' => $messageKey ?? self::MESSAGE_KEYS[$code] ?? 'order_lifecycle.errors.'.$code,
                'parameters' => $parameters,
            ];
        };

        $context = $state['context'];
        $prefix = (string) $state['prefix'];
        $ownerId = $state['owner_id'];
        $agentId = $state['agent_id'];
        $can = fn (string $operation): bool => $context->canAccess($prefix.'.orders.'.$operation, $ownerId, $agentId);
        $canEvidenceUpload = fn (): bool => $context->canAccess($prefix.'.order_evidence.upload', $ownerId, $agentId);

        $summary = $this->baseSummary($order, $state);
        $trashed = $order->trashed();
        $status = (string) $order->status;
        $active = $order->record_status === 'active';
        $recoveryEnabled = (bool) config('order_lifecycle.recovery_enabled', false);
        $combinedEnabled = (bool) config('order_lifecycle.combined_actions_enabled', false);

        $required = [];
        $missing = [];
        $requireOperation = function (string $operation) use (&$required, &$missing, $prefix, $can): void {
            $key = $prefix.'.orders.'.$operation;
            if (! in_array($key, $required, true)) {
                $required[] = $key;
            }
            if (! $can($operation)) {
                $missing[] = $key;
            }
        };
        $requireEvidenceUpload = function () use (&$required, &$missing, $prefix, $canEvidenceUpload): void {
            $key = $prefix.'.order_evidence.upload';
            if (! in_array($key, $required, true)) {
                $required[] = $key;
            }
            if (! $canEvidenceUpload()) {
                $missing[] = $key;
            }
        };

        $finish = function () use (&$blockers, &$summary, $action, $state, &$required, &$missing): array {
            $summary['requires_permissions'] = $required;
            if ($missing !== [] && ! in_array('forbidden', array_column($blockers, 'code'), true)) {
                // Permission failures are already appended below; this guard is defensive.
                $blockers[] = ['code' => 'forbidden', 'message_key' => self::MESSAGE_KEYS['forbidden'], 'parameters' => []];
            }
            $soft = $action === 'complete_existing' ? self::SOFT_BLOCKERS : [];
            $hard = array_values(array_filter(
                $blockers,
                static fn (array $blocker): bool => ! in_array($blocker['code'], $soft, true),
            ));
            $allowed = $hard === [];

            return [
                'allowed' => $allowed,
                'reason_code' => $allowed ? null : $hard[0]['code'],
                'blockers' => $blockers,
                'summary' => $summary,
                'snapshot' => $this->snapshotPreview($state),
            ];
        };

        // Inapplicable state is reported alone; UI hides the action without extra noise.
        $invalidState = match ($action) {
            'rollback_completed', 'void_completed' => ! $active || $trashed || $status !== 'completed',
            'delete_with_effects' => ! $active || $trashed,
            'complete_existing' => ! $active || $trashed || $status !== 'pending',
            'restore_completion' => ! $active || $trashed || $status !== 'pending',
            'restore_original' => ! $active || ! $trashed || $status !== 'cancelled',
            'cancel' => ! $active || $trashed || $status !== 'pending',
            'reopen' => ! $active || $trashed || $status !== 'cancelled',
            'soft_delete' => ! $active || $trashed || $status !== 'cancelled',
            'restore' => ! $active || ! $trashed || $status !== 'cancelled',
            default => true,
        };
        if ($invalidState) {
            $add('invalid_state');

            return $finish();
        }

        // Feature flags are checked before permissions so a disabled action never
        // exposes financial or settlement details to the preview.
        $featureBlocker = null;
        if (in_array($action, ['rollback_completed', 'complete_existing', 'restore_completion', 'restore_original'], true) && ! $recoveryEnabled) {
            $featureBlocker = 'order_lifecycle.errors.lifecycle_recovery_disabled';
        } elseif (in_array($action, ['void_completed', 'delete_with_effects'], true)) {
            if (! $combinedEnabled) {
                $featureBlocker = 'order_lifecycle.errors.lifecycle_combined_actions_disabled';
            } elseif ($action === 'void_completed' || $status === 'completed') {
                if (! $recoveryEnabled) {
                    $featureBlocker = 'order_lifecycle.errors.lifecycle_recovery_disabled';
                }
            }
        }
        if ($featureBlocker !== null) {
            $add('feature_disabled', $featureBlocker);

            return $finish();
        }

        $snapshot = $state['snapshot'];
        $diff = $state['diff'];
        $isReconfirm = $snapshot !== null;
        $financialDiff = $isReconfirm && (bool) ($diff['financial_fields_changed'] ?? false);

        $requiredMap = match ($action) {
            'rollback_completed' => ['rollback_completed'],
            'void_completed' => ['rollback_completed', 'cancel'],
            'delete_with_effects' => match ($status) {
                'completed' => ['rollback_completed', 'cancel', 'delete'],
                'pending' => ['cancel', 'delete'],
                default => ['delete'],
            },
            'complete_existing' => $isReconfirm
                ? array_values(array_filter([
                    'restore_completion',
                    $financialDiff ? 'correct' : null,
                    $state['evidence_count'] === 0 ? 'order_evidence' : null,
                ]))
                : array_filter([
                    'complete',
                    $state['evidence_count'] === 0 ? 'order_evidence' : null,
                ]),
            'restore_completion' => ['restore_completion'],
            'restore_original' => ['restore', 'reopen', 'restore_completion'],
            'cancel' => ['cancel'],
            'reopen' => ['reopen'],
            'soft_delete' => ['delete'],
            'restore' => ['restore'],
            default => [],
        };
        foreach ($requiredMap as $entry) {
            $entry === 'order_evidence' ? $requireEvidenceUpload() : $requireOperation($entry);
        }

        if ($missing !== []) {
            $add('forbidden');

            return $finish();
        }

        $facts = $state['facts'];
        $addFinancialBlockers = function () use (&$add, $facts): void {
            $refs = is_array($facts['settlement_refs'] ?? null) ? $facts['settlement_refs'] : [];
            $adjustments = is_array($facts['settlement_adjustments'] ?? null) ? $facts['settlement_adjustments'] : [];
            if ($refs !== [] || $adjustments !== []) {
                $add('order_in_settlement');
            }
            if (($facts['bd_locked'] ?? false) === true) {
                $add('bd_locked');
            }
        };

        $directActive = is_array($facts['direct_commission']['active'] ?? null) ? $facts['direct_commission']['active'] : [];
        $orderCommission = is_array($facts['order_commission'] ?? null) ? $facts['order_commission'] : null;
        $sourceType = (string) $order->source_type;
        $currentCommission = $this->currentCommission($order, $facts);

        switch ($action) {
            case 'rollback_completed':
                $addFinancialBlockers();
                if ($sourceType === 'direct' && count($directActive) > 1) {
                    $add('duplicate_active_commission');
                }
                $summary['snapshot_will_be_created'] = true;
                $summary['will_rollback'] = true;
                $summary = $this->applyRemoveCommissionSummary($summary, $currentCommission);
                break;

            case 'void_completed':
                $addFinancialBlockers();
                if ($sourceType === 'direct' && count($directActive) > 1) {
                    $add('duplicate_active_commission');
                }
                $summary['snapshot_will_be_created'] = true;
                $summary['will_rollback'] = true;
                $summary['will_cancel'] = true;
                $summary = $this->applyRemoveCommissionSummary($summary, $currentCommission);
                break;

            case 'delete_with_effects':
                $addFinancialBlockers();
                if ($status === 'completed') {
                    if ($sourceType === 'direct' && count($directActive) > 1) {
                        $add('duplicate_active_commission');
                    }
                    $summary['snapshot_will_be_created'] = true;
                    $summary['will_rollback'] = true;
                    $summary = $this->applyRemoveCommissionSummary($summary, $currentCommission);
                } else {
                    if ($sourceType === 'direct' && count($directActive) > 0) {
                        $add('commission_snapshot_invalid');
                    }
                    if ($sourceType !== 'direct' && $orderCommission !== null) {
                        $add('commission_snapshot_invalid');
                    }
                }
                $summary['will_cancel'] = $status !== 'cancelled';
                $summary['will_delete'] = true;
                break;

            case 'complete_existing':
                $summary['requires_correct'] = $financialDiff;
                if ($isReconfirm) {
                    $addFinancialBlockers();
                    $summary = $this->evaluateReconfirm($order, $state, $add, $summary);
                } else {
                    $summary = $this->evaluateFirstCompletion($order, $state, $add, $summary);
                }
                break;

            case 'restore_completion':
            case 'restore_original':
                $addFinancialBlockers();
                if ($sourceType === 'direct' && count($directActive) > 0) {
                    $add('commission_snapshot_invalid');
                }
                if ($sourceType !== 'direct' && $orderCommission !== null) {
                    $add('commission_snapshot_invalid');
                }
                if ($snapshot === null) {
                    $add('snapshot_unavailable');
                    break;
                }
                if (($diff['changed_fields'] ?? []) !== []) {
                    $add('reconfirmation_required');
                }
                $summary['snapshot_operation_id'] = $snapshot->operation_id;
                $summary = $this->evaluateRestoreIntegrity($order, $state, $snapshot, $add, $summary);
                break;

            case 'restore':
                $summary['will_delete'] = false;
                $summary['deleted'] = true;
                break;

            case 'cancel':
                $summary['will_cancel'] = true;
                break;

            case 'reopen':
                $summary['will_reopen'] = true;
                break;

            case 'soft_delete':
                $summary['will_delete'] = true;
                break;
        }

        return $finish();
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  callable(string, ?string=, array<string, int|string>=): void  $add
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    private function evaluateFirstCompletion(Order $order, array $state, callable $add, array $summary): array
    {
        $appointment = $state['appointment'];
        $appointmentValid = $appointment !== null
            && (int) $appointment['customer_id'] === (int) $order->customer_id
            && (int) $appointment['institution_id'] === (int) $order->institution_id
            && in_array((string) $appointment['status'], ['arrived', 'completed'], true)
            && $appointment['arrived_at'] !== null;
        if (! $appointmentValid) {
            $add('appointment_missing');
        }
        $arrivedOn = $appointmentValid ? CarbonImmutable::parse((string) $appointment['arrived_at'])->startOfDay() : null;

        if (! in_array($state['customer_status_key'], ['arrived', 'treatment_completed'], true)) {
            $add('customer_not_arrived');
        }

        $sourceType = (string) $order->source_type;
        if ($sourceType === 'direct') {
            if ($state['owner_id'] === null) {
                $add('direct_customer_owner_required');
            }
        } else {
            $customerAgentId = $state['customer']['source_agent_id'];
            if ($order->agent_id === null || $customerAgentId === null || (int) $customerAgentId !== (int) $order->agent_id) {
                $add('agent_required');
            } elseif ($arrivedOn !== null && $this->agentIneligible((int) $order->agent_id, $arrivedOn)) {
                $add('agent_ineligible');
            }
        }

        $currentOccurredOn = $order->occurred_on?->format('Y-m-d');
        $today = $this->clock->now()->startOfDay();
        $expectedOccurredOn = $arrivedOn?->format('Y-m-d');
        $summary['occurred_on_expected'] = $expectedOccurredOn;
        if ($currentOccurredOn === null) {
            $add('occurred_on_required');
            $summary['occurred_on_required'] = true;
        } else {
            if ($expectedOccurredOn !== null && $currentOccurredOn !== $expectedOccurredOn) {
                $add('occurred_on_arrival_mismatch');
            }
            if (CarbonImmutable::parse($currentOccurredOn)->startOfDay()->gt($today)) {
                $add('occurred_on_in_future');
            }
        }

        $amount = (int) $order->amount_krw;
        $items = $state['items'];
        if ($amount < 1 || ($items !== [] && $this->snapshots->itemsAmount($items) !== $amount)) {
            $add('order_items_amount_mismatch');
        }

        if ($state['evidence_count'] === 0) {
            $add('evidence_required');
            $summary['evidence_required'] = true;
        }

        $occurredForRate = $expectedOccurredOn !== null
            ? CarbonImmutable::parse($expectedOccurredOn)
            : ($currentOccurredOn !== null ? CarbonImmutable::parse($currentOccurredOn) : $today);

        if ($sourceType === 'direct') {
            $rate = $this->directRates->rateForDate($this->clock->now());
            if ($rate === null) {
                $add('direct_rate_missing');
            } else {
                $expected = [
                    'rate_bps' => (int) $rate['rate_bps'],
                    'amount_krw' => $this->commissionAmount($amount, (int) $rate['rate_bps']),
                    'owner_id' => $state['owner_id'],
                    'agent_id' => null,
                ];
                $summary = $this->applyExpectedCommissionSummary($summary, null, $expected);
            }
        } elseif ($order->agent_id !== null) {
            try {
                $preview = $this->commissions->previewForOrder((int) $order->agent_id, (int) $order->institution_id, $occurredForRate);
                $expected = [
                    'rate_bps' => (int) $preview['rate_bps'],
                    'amount_krw' => $this->commissionAmount($amount, (int) $preview['rate_bps']),
                    'owner_id' => $order->owner_id === null ? null : (int) $order->owner_id,
                    'agent_id' => (int) $order->agent_id,
                ];
                $summary = $this->applyExpectedCommissionSummary($summary, null, $expected);
            } catch (DomainException) {
                $add('commission_rate_missing');
            }
        }

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  callable(string, ?string=, array<string, int|string>=): void  $add
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    private function evaluateReconfirm(Order $order, array $state, callable $add, array $summary): array
    {
        $snapshot = $state['snapshot'];
        if (! $snapshot instanceof OrderLifecycleSnapshot) {
            $add('snapshot_unavailable');

            return $summary;
        }

        $summary = $this->inspectSnapshot($order, $state, $snapshot, $add, $summary);
        if ($state['evidence_count'] === 0) {
            $add('evidence_required');
            $summary['evidence_required'] = true;
        }

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  callable(string, ?string=, array<string, int|string>=): void  $add
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    private function evaluateRestoreIntegrity(Order $order, array $state, OrderLifecycleSnapshot $snapshot, callable $add, array $summary): array
    {
        if ($state['evidence_count'] === 0) {
            $add('evidence_required');
            $summary['evidence_required'] = true;
        }

        return $this->inspectSnapshot($order, $state, $snapshot, $add, $summary);
    }

    /**
     * Shared integrity checks for restored/reconfirmed snapshots: appointment,
     * customer status (only when the order would be the first effective order
     * for the visit), commission snapshot self-consistency and expected amounts.
     *
     * @param  array<string, mixed>  $state
     * @param  callable(string, ?string=, array<string, int|string>=): void  $add
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    private function inspectSnapshot(Order $order, array $state, OrderLifecycleSnapshot $snapshot, callable $add, array $summary): array
    {
        $payload = is_array($snapshot->snapshot) ? $snapshot->snapshot : [];
        /** @var array<string, mixed> $snapOrder */
        $snapOrder = is_array($payload['order'] ?? null) ? $payload['order'] : [];
        /** @var array<string, mixed> $snapFinancial */
        $snapFinancial = is_array($payload['financial'] ?? null) ? $payload['financial'] : [];

        $snapshotCompletedAt = data_get($snapOrder, 'completed_at');
        if (! is_string($snapshotCompletedAt) || trim($snapshotCompletedAt) === '') {
            $add('first_registration_time_missing');
        }

        $currentOccurredOn = $order->occurred_on?->format('Y-m-d');
        $originalOccurredOn = is_string($snapOrder['occurred_on'] ?? null) ? $snapOrder['occurred_on'] : null;
        $resolvedOccurredOn = $currentOccurredOn ?? $originalOccurredOn;
        $summary['occurred_on_expected'] = $resolvedOccurredOn;
        if ($resolvedOccurredOn === null) {
            $add('occurred_on_required');
            $summary['occurred_on_required'] = true;
        } elseif (CarbonImmutable::parse($resolvedOccurredOn)->startOfDay()->gt($this->clock->now()->startOfDay())) {
            $add('occurred_on_in_future');
        }

        $appointmentId = $snapOrder['appointment_id'] ?? null;
        $appointment = $state['appointment'];
        $appointmentValid = $appointmentId !== null
            && $appointment !== null
            && (int) $appointment['id'] === (int) $appointmentId
            && (int) $appointment['customer_id'] === (int) $order->customer_id
            && (int) $appointment['institution_id'] === (int) $order->institution_id
            && in_array((string) $appointment['status'], ['arrived', 'completed'], true)
            && $appointment['arrived_at'] !== null;
        if (! $appointmentValid) {
            $add('appointment_missing');
        }

        if ($state['others'] === [] && ! in_array($state['customer_status_key'], [null, 'booked', 'arrived', 'treatment_completed'], true)) {
            $add('customer_status_review_required');
        }

        $amount = (int) $order->amount_krw;
        $items = $state['items'];
        if ($amount < 1 || ($items !== [] && $this->snapshots->itemsAmount($items) !== $amount)) {
            $add('order_items_amount_mismatch');
        }

        $sourceType = (string) $order->source_type;
        $originalCommission = null;
        $expectedCommission = null;
        if ($sourceType === 'direct') {
            $active = is_array($snapFinancial['direct_commission']['active'] ?? null) ? $snapFinancial['direct_commission']['active'] : [];
            $originalOwner = $snapOrder['owner_id'] ?? null;
            if (count($active) !== 1) {
                $add('commission_snapshot_invalid');
            } else {
                $row = $active[0];
                $rate = (int) ($row['rate_bps'] ?? 0);
                $commission = (int) ($row['commission_amount_krw'] ?? 0);
                $orderAmount = (int) ($row['order_amount_krw'] ?? 0);
                $rowOwner = $row['owner_id'] ?? null;
                $consistent = $rate >= 0 && $rate <= 10000
                    && $orderAmount > 0
                    && $commission === $this->commissionAmount($orderAmount, $rate)
                    && $originalOwner !== null
                    && $rowOwner !== null
                    && (int) $rowOwner === (int) $originalOwner;
                if (! $consistent) {
                    $add('commission_snapshot_invalid');
                } else {
                    $originalCommission = [
                        'source' => 'direct',
                        'id' => (int) ($row['id'] ?? 0),
                        'rate_bps' => $rate,
                        'amount_krw' => $commission,
                        'order_amount_krw' => $orderAmount,
                        'owner_id' => (int) $rowOwner,
                        'agent_id' => null,
                    ];
                    $expectedCommission = [
                        'rate_bps' => $rate,
                        'amount_krw' => $this->commissionAmount($amount, $rate),
                        'owner_id' => (int) $rowOwner,
                        'agent_id' => null,
                    ];
                }
            }
        } else {
            $row = is_array($snapFinancial['order_commission'] ?? null) ? $snapFinancial['order_commission'] : null;
            if ($row === null) {
                $add('commission_snapshot_invalid');
            } else {
                $rate = (int) ($row['rate_bps'] ?? 0);
                $commission = (int) ($row['amount_krw'] ?? 0);
                $snapshotRule = is_array($row['rule_snapshot'] ?? null) ? $row['rule_snapshot'] : [];
                $orderAmount = isset($snapshotRule['order_amount_krw']) && is_numeric($snapshotRule['order_amount_krw'])
                    ? (int) $snapshotRule['order_amount_krw']
                    : (int) ($snapOrder['amount_krw'] ?? 0);
                $consistent = $rate >= 0 && $rate <= 10000
                    && $orderAmount > 0
                    && $order->agent_id !== null
                    && (int) ($row['agent_id'] ?? 0) === (int) $order->agent_id
                    && $commission === $this->commissionAmount($orderAmount, $rate);
                if (! $consistent) {
                    $add('commission_snapshot_invalid');
                } else {
                    $originalCommission = [
                        'source' => 'agent',
                        'id' => (int) ($row['id'] ?? 0),
                        'rate_bps' => $rate,
                        'amount_krw' => $commission,
                        'order_amount_krw' => $orderAmount,
                        'owner_id' => $order->owner_id === null ? null : (int) $order->owner_id,
                        'agent_id' => (int) $order->agent_id,
                    ];
                    $occurredOnChanged = $resolvedOccurredOn !== null && $originalOccurredOn !== null && $resolvedOccurredOn !== $originalOccurredOn;
                    if ($occurredOnChanged) {
                        try {
                            $preview = $this->commissions->previewForOrder((int) $order->agent_id, (int) $order->institution_id, CarbonImmutable::parse($resolvedOccurredOn));
                            $newRate = (int) $preview['rate_bps'];
                            $expectedCommission = [
                                'rate_bps' => $newRate,
                                'amount_krw' => $this->commissionAmount($amount, $newRate),
                                'owner_id' => $order->owner_id === null ? null : (int) $order->owner_id,
                                'agent_id' => (int) $order->agent_id,
                            ];
                        } catch (DomainException) {
                            $add('commission_rate_missing');
                        }
                    } else {
                        $expectedCommission = [
                            'rate_bps' => $rate,
                            'amount_krw' => $this->commissionAmount($amount, $rate),
                            'owner_id' => $order->owner_id === null ? null : (int) $order->owner_id,
                            'agent_id' => (int) $order->agent_id,
                        ];
                    }
                }
            }
        }

        if ($originalCommission !== null || $expectedCommission !== null) {
            $summary = $this->applyExpectedCommissionSummary($summary, $originalCommission, $expectedCommission);
        }

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function baseSummary(Order $order, array $state): array
    {
        $facts = $state['facts'];
        $snapshot = $state['snapshot'];
        $diff = $state['diff'];
        $factsDirectActive = is_array($facts['direct_commission']['active'] ?? null) ? $facts['direct_commission']['active'] : [];
        $factsDirectVoided = is_array($facts['direct_commission']['voided'] ?? null) ? $facts['direct_commission']['voided'] : [];

        return [
            'previous_status' => (string) $order->status,
            'original_status' => $snapshot instanceof OrderLifecycleSnapshot
                ? ($snapshot->snapshot['original_status'] ?? null)
                : null,
            'deleted' => $order->trashed(),
            'amount_krw' => (int) $order->amount_krw,
            'occurred_on' => $order->occurred_on?->format('Y-m-d'),
            'occurred_on_expected' => $order->occurred_on?->format('Y-m-d'),
            'project_name' => (string) $order->project_name,
            'evidence_count' => (int) $state['evidence_count'],
            'evidence_required' => false,
            'occurred_on_required' => false,
            'reminder_count' => count($state['reminders']),
            'commission_delta_krw' => 0,
            'commission' => [
                'source' => (string) $order->source_type,
                'original' => null,
                'expected' => null,
                'delta_krw' => 0,
                'direct_active_count' => count($factsDirectActive),
                'direct_voided_count' => count($factsDirectVoided),
            ],
            'original_commission_krw' => 0,
            'expected_commission_krw' => 0,
            'requires_permissions' => [],
            'requires_correct' => false,
            'snapshot_will_be_created' => false,
            'snapshot_operation_id' => $snapshot instanceof OrderLifecycleSnapshot ? $snapshot->operation_id : null,
            'will_rollback' => false,
            'will_cancel' => false,
            'will_reopen' => false,
            'will_delete' => false,
            'appointment' => $state['appointment'],
            'customer_status_key' => $state['customer_status_key'],
            'diff' => $diff === [] ? null : $diff,
        ];
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array{id: int|null, rate_bps: int, amount_krw: int, owner_id: int|null, agent_id: int|null}
     */
    private function currentCommission(Order $order, array $facts): array
    {
        if ((string) $order->source_type === 'direct') {
            $active = is_array($facts['direct_commission']['active'] ?? null) ? $facts['direct_commission']['active'] : [];
            if ($active === []) {
                return ['id' => null, 'rate_bps' => 0, 'amount_krw' => 0, 'owner_id' => null, 'agent_id' => null];
            }
            $first = $active[0];
            $amount = 0;
            foreach ($active as $row) {
                $amount += (int) ($row['commission_amount_krw'] ?? 0);
            }

            return [
                'id' => (int) ($first['id'] ?? 0),
                'rate_bps' => (int) ($first['rate_bps'] ?? 0),
                'amount_krw' => $amount,
                'owner_id' => isset($first['owner_id']) ? (int) $first['owner_id'] : null,
                'agent_id' => null,
            ];
        }

        $commission = is_array($facts['order_commission'] ?? null) ? $facts['order_commission'] : null;
        if ($commission === null) {
            return ['id' => null, 'rate_bps' => 0, 'amount_krw' => 0, 'owner_id' => null, 'agent_id' => null];
        }

        return [
            'id' => (int) ($commission['id'] ?? 0),
            'rate_bps' => (int) ($commission['rate_bps'] ?? 0),
            'amount_krw' => (int) ($commission['amount_krw'] ?? 0),
            'owner_id' => null,
            'agent_id' => (int) ($commission['agent_id'] ?? 0),
        ];
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  array{id: int|null, rate_bps: int, amount_krw: int, owner_id: int|null, agent_id: int|null}  $current
     * @return array<string, mixed>
     */
    private function applyRemoveCommissionSummary(array $summary, array $current): array
    {
        $original = [
            'id' => $current['id'],
            'rate_bps' => $current['rate_bps'],
            'amount_krw' => $current['amount_krw'],
            'owner_id' => $current['owner_id'],
            'agent_id' => $current['agent_id'],
        ];
        $summary['commission']['original'] = $original;
        $summary['commission']['expected'] = null;
        $summary['commission']['delta_krw'] = -$current['amount_krw'];
        $summary['commission_delta_krw'] = -$current['amount_krw'];
        $summary['original_commission_krw'] = $current['amount_krw'];
        $summary['expected_commission_krw'] = 0;

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>|null  $original
     * @param  array{rate_bps: int, amount_krw: int, owner_id: int|null, agent_id: int|null}|null  $expected
     * @return array<string, mixed>
     */
    private function applyExpectedCommissionSummary(array $summary, ?array $original, ?array $expected): array
    {
        $originalAmount = (int) ($original['amount_krw'] ?? 0);
        $expectedAmount = (int) ($expected['amount_krw'] ?? 0);
        $delta = $expectedAmount - $originalAmount;
        $summary['commission']['original'] = $original;
        $summary['commission']['expected'] = $expected;
        $summary['commission']['delta_krw'] = $delta;
        $summary['commission_delta_krw'] = $delta;
        $summary['original_commission_krw'] = $originalAmount;
        $summary['expected_commission_krw'] = $expectedAmount;

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array{available: bool, operation_id: string|null, original_status: string|null, captured_at: string|null, diff: array<string, mixed>}
     */
    private function snapshotPreview(array $state): array
    {
        $snapshot = $state['snapshot'];

        return [
            'available' => $snapshot instanceof OrderLifecycleSnapshot,
            'operation_id' => $snapshot instanceof OrderLifecycleSnapshot ? $snapshot->operation_id : null,
            'original_status' => $snapshot instanceof OrderLifecycleSnapshot
                ? ($snapshot->snapshot['original_status'] ?? null)
                : null,
            'captured_at' => $snapshot instanceof OrderLifecycleSnapshot
                ? ($snapshot->snapshot['captured_at'] ?? null)
                : null,
            'diff' => $state['diff'],
        ];
    }

    private function commissionAmount(int $orderAmountKrw, int $rateBps): int
    {
        return BigDecimal::of($orderAmountKrw)
            ->multipliedBy($rateBps)
            ->dividedBy(10000, 0, RoundingMode::HalfUp)
            ->toInt();
    }

    private function agentIneligible(int $agentId, CarbonImmutable $occurredOn): bool
    {
        $eligibility = $this->agents->orderEligibility($agentId);
        $startedOn = $eligibility['cooperation_started_on'] === null
            ? null
            : CarbonImmutable::parse($eligibility['cooperation_started_on'])->startOfDay();
        $endedOn = $eligibility['cooperation_ended_on'] === null
            ? null
            : CarbonImmutable::parse($eligibility['cooperation_ended_on'])->startOfDay();
        if (($startedOn !== null && $occurredOn->lt($startedOn)) || ($endedOn !== null && $occurredOn->gt($endedOn))) {
            return true;
        }

        return ! $occurredOn->lt($this->clock->now()->startOfDay()) && $eligibility['cooperation_status'] !== 'active';
    }
}
