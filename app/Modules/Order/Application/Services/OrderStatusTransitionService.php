<?php

namespace App\Modules\Order\Application\Services;

use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Data\AccessContext;
use App\Modules\Customer\Application\Contracts\CustomerOrderReferenceReader;
use App\Modules\Order\Application\Contracts\OrderLifecycleGateway;
use App\Modules\Order\Application\Data\OrderActionData;
use App\Modules\Order\Application\Data\OrderStatusChangeData;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Order\Infrastructure\Models\OrderLifecycleSnapshot;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Str;
use Throwable;

/**
 * Unified entry point for changing the status of an unsettled order.
 *
 * The service never writes orders.status directly. It maps the six possible
 * target transitions to the existing lifecycle actions, enforces the shared
 * unsettled guard through those actions/previews, and uses the completion
 * history classifier so that a historical rollback without a snapshot is
 * never mistaken for a first completion.
 *
 * Fifth-round panel contract:
 * - hidden actions (no permission / feature disabled) are never offered;
 * - appendable inputs (arrival, evidence, business date) keep a target usable
 *   and expose dedicated forms instead of a global "not executable" banner;
 * - hard business blockers are returned per selected target only;
 * - financial locks are exposed globally with structured reasons.
 */
final readonly class OrderStatusTransitionService
{
    /** @var list<string> */
    public const STATUSES = ['pending', 'completed', 'cancelled'];

    /** @var array<string, string> */
    private const ACTION_BY_TRANSITION = [
        'pending>completed' => 'complete_existing',
        'pending>cancelled' => 'cancel',
        'completed>pending' => 'rollback_completed',
        'completed>cancelled' => 'void_completed',
        'cancelled>pending' => 'reopen',
    ];

    /**
     * Operation rows store the audit action name; map each recorded action to
     * the gateway action and the target status it represented. A historical
     * request replay is only valid when the requested target matches the
     * recorded target, even when the order has moved on to a later state.
     *
     * restore_original is intentionally absent: changeStatus never accepts a
     * trashed order, and the trashed restore path is handled by
     * restoreOriginal/restoreCompletion. Reusing such a request id through
     * changeStatus is an idempotency conflict.
     *
     * @var array<string, array{action: string, target: string}>
     */
    private const REPLAY_ACTION_MAP = [
        'cancelled' => ['action' => 'cancel', 'target' => 'cancelled'],
        'reopened' => ['action' => 'reopen', 'target' => 'pending'],
        'rollback_completed' => ['action' => 'rollback_completed', 'target' => 'pending'],
        'void_completed' => ['action' => 'void_completed', 'target' => 'cancelled'],
        'complete_existing' => ['action' => 'complete_existing', 'target' => 'completed'],
        'reconfirmed' => ['action' => 'complete_existing', 'target' => 'completed'],
        'restore_completion' => ['action' => 'restore_completion', 'target' => 'completed'],
    ];

    /** Blockers that can be supplied on the same panel. */
    private const COMPLETION_INPUT_BLOCKERS = [
        'appointment_missing', 'evidence_required', 'occurred_on_required',
        'occurred_on_arrival_mismatch', 'occurred_on_in_future',
    ];

    /** Blockers that hide the action entirely (permission / feature / state). */
    private const HIDDEN_BLOCKERS = ['forbidden', 'feature_disabled', 'invalid_state'];

    /** Blockers caused by the global financial lock instead of the target. */
    private const LOCK_BLOCKERS = ['order_in_settlement', 'late_settlement_locked', 'bd_locked'];

    public function __construct(
        private OrderLifecycleGateway $lifecycle,
        private OrderStatusGuard $guard,
        private OrderStatusAppointmentService $appointments,
        private OrderCompletionHistoryClassifier $history,
        private OrderLifecycleSnapshotter $snapshots,
        private OrderAccessScope $access,
        private AccessContextResolver $accessContext,
        private CustomerOrderReferenceReader $customers,
    ) {}

    /**
     * Panel data for the unified status-transition modal.
     *
     * When no target is selected, only target visibility and the global
     * financial lock are computed. Reason, appointment, evidence and impact
     * data are only loaded for a selected target.
     *
     * @return array<string, mixed>
     */
    public function panel(int $orderId, ?string $targetStatus = null, ?string $occurredOn = null): array
    {
        $order = Order::withTrashed()->findOrFail($orderId);
        if ($order->trashed()) {
            return [
                'available' => false,
                'trashed' => true,
                'current_status' => (string) $order->status,
                'targets' => [],
                'visible_targets' => [],
                'can_change_status' => false,
                'selected_target' => null,
                'selected_status' => null,
                'locked' => false,
                'locked_blockers' => [],
                'lock_facts' => [],
                'current_appointment' => null,
                'appointment_candidates' => [],
            ];
        }
        $this->access->authorize($order, 'view');

        $from = (string) $order->status;
        $facts = $this->guard->facts($order);
        $lockedBlockers = OrderStatusGuard::blockersForFacts($facts);
        $locked = $lockedBlockers !== [];
        $canUploadEvidence = $this->canUploadEvidence($order);

        $targets = [];
        foreach (self::STATUSES as $status) {
            if ($status === $from) {
                $targets[$status] = $this->emptyCurrentTarget($status);

                continue;
            }
            $targets[$status] = $this->evaluateTarget($order, $status, $occurredOn, $locked, $canUploadEvidence);
        }

        $visible = [];
        foreach ($targets as $status => $target) {
            if (($target['is_current'] ?? false) !== true && ($target['visible'] ?? false) === true) {
                $visible[] = $status;
            }
        }

        $selectedStatus = is_string($targetStatus) && array_key_exists($targetStatus, $targets) ? $targetStatus : null;
        $selected = null;
        $candidates = [];
        $currentAppointment = null;
        if ($selectedStatus !== null && ! ($targets[$selectedStatus]['is_current'] ?? false)) {
            $selected = $targets[$selectedStatus];
            $selected['status'] = $selectedStatus;

            if (($selected['visible'] ?? false) === true) {
                if (($selected['requires_appointment'] ?? false) === true) {
                    $candidateDate = $this->candidateDate($order, $selectedStatus, $occurredOn, $selected);
                    $candidates = $this->normalizeCandidates($this->appointments->candidates($order, $candidateDate));
                    $selected['appointment_candidates'] = $candidates;
                }
                if (($selected['requires_appointment'] ?? false) === true) {
                    $currentAppointment = $this->appointments->validAppointmentForOrder($order);
                }
                if (in_array($from, ['completed'], true) && in_array($selectedStatus, ['pending', 'cancelled'], true)) {
                    $selected['recovery_requires_appointment'] = $this->appointments->validAppointmentForOrder($order) === null;
                    $selected['impact'] = $this->impactRows($order, $selected, $from, $selectedStatus);
                } else {
                    $selected['recovery_requires_appointment'] = false;
                    $selected['impact'] = $this->impactRows($order, $selected, $from, $selectedStatus);
                }
                $targets[$selectedStatus] = $selected;
            }
        }

        return [
            'available' => true,
            'trashed' => false,
            'current_status' => $from,
            'targets' => $targets,
            'visible_targets' => $visible,
            'can_change_status' => ! $locked && $visible !== [],
            'selected_target' => $selected,
            'selected_status' => $selectedStatus,
            'locked' => $locked,
            'locked_blockers' => $lockedBlockers,
            'lock_facts' => $locked ? $this->lockFacts($facts) : [],
            'current_appointment' => $currentAppointment,
            'appointment_candidates' => $candidates,
        ];
    }

    /**
     * Modal data for the independent delete action.
     *
     * @return array<string, mixed>
     */
    public function deletePanel(int $orderId): array
    {
        $order = Order::withTrashed()->findOrFail($orderId);
        $this->access->authorize($order, 'view');
        $from = (string) $order->status;
        $base = [
            'visible' => false,
            'allowed' => false,
            'action' => null,
            'trashed' => $order->trashed(),
            'state_changed' => $order->trashed(),
            'locked' => false,
            'locked_blockers' => [],
            'lock_facts' => [],
            'hard_blockers' => [],
            'supplementable_blockers' => [],
            'reason_required' => false,
            'reason_codes' => [],
            'reason_description_required' => false,
            'requires_recovery_appointment' => false,
            'direct_commission_affected' => false,
            'before_status' => $from,
            'impact' => [],
        ];
        if ($order->trashed()) {
            return $base;
        }

        $facts = $this->guard->facts($order);
        $lockedBlockers = OrderStatusGuard::blockersForFacts($facts);
        $base['locked'] = $lockedBlockers !== [];
        $base['locked_blockers'] = $lockedBlockers;
        $base['lock_facts'] = $lockedBlockers === [] ? [] : $this->lockFacts($facts);
        if ($lockedBlockers !== []) {
            return $base;
        }

        $action = OrderLifecycleActionEvaluator::resolveDeleteAction($order);
        if ($action === null) {
            return $base;
        }

        try {
            $preview = $this->lifecycle->previewAction($orderId, $action);
        } catch (DomainException) {
            return $base;
        }

        $blockers = $preview['blockers'];
        $codes = array_map(static fn (array $blocker): string => $blocker['code'], $blockers);
        if (array_intersect($codes, self::HIDDEN_BLOCKERS) !== []) {
            return $base;
        }

        $hard = [];
        foreach ($blockers as $blocker) {
            if (in_array($blocker['code'], self::LOCK_BLOCKERS, true)) {
                continue;
            }
            $hard[] = $blocker;
        }
        $recoveryAppointment = $action === 'delete_with_effects'
            && $from === 'completed'
            && $this->appointments->validAppointmentForOrder($order) === null;
        $summary = $preview['summary'];

        $base['visible'] = true;
        $base['allowed'] = $hard === [];
        $base['action'] = $action;
        $base['hard_blockers'] = $hard;
        $base['reason_required'] = OrderReasonPolicy::requiresCode($action);
        $base['reason_codes'] = OrderReasonPolicy::codesFor($action);
        $base['requires_recovery_appointment'] = $recoveryAppointment;
        $base['direct_commission_affected'] = ($summary['direct_commission_affected'] ?? false) === true;
        $base['impact'] = $this->deleteImpactRows($order, $from, $recoveryAppointment, $preview);

        return $base;
    }

    /**
     * Execute the unified delete entry with the action resolved server-side
     * from a recorded operation (replay) or the current state and switches.
     */
    public function delete(OrderActionData $data): int
    {
        $stored = $this->recordedOperationAction($data->orderId, $data->requestId);
        if ($stored !== null) {
            if ($stored === 'deleted') {
                return $this->lifecycle->softDelete(
                    $data->orderId,
                    $data->actorId,
                    $data->reason,
                    $data->ipAddress,
                    trim($data->expectedVersion) === '' ? null : $data->expectedVersion,
                    $data->requestId,
                    $data->reasonCode,
                );
            }
            if ($stored === 'delete_with_effects') {
                return $this->lifecycle->deleteWithEffects($data);
            }

            throw new DomainException(__('order_lifecycle.errors.idempotency_conflict'));
        }

        $order = Order::withTrashed()->find($data->orderId);
        $action = $order === null ? null : OrderLifecycleActionEvaluator::resolveDeleteAction($order);
        if ($action === 'soft_delete') {
            return $this->lifecycle->softDelete(
                $data->orderId,
                $data->actorId,
                $data->reason,
                $data->ipAddress,
                trim($data->expectedVersion) === '' ? null : $data->expectedVersion,
                $data->requestId,
                $data->reasonCode,
            );
        }
        if ($action === 'delete_with_effects') {
            return $this->lifecycle->deleteWithEffects($data);
        }

        throw new DomainException(__('order_lifecycle.errors.invalid_state'));
    }

    /**
     * Modal data for restoring a deleted order's original completion snapshot.
     *
     * @return array<string, mixed>
     */
    public function restorePanel(int $orderId): array
    {
        $order = Order::withTrashed()->findOrFail($orderId);
        $this->access->authorize($order, 'view');
        $base = [
            'available' => false,
            'visible' => false,
            'allowed' => false,
            'trashed' => $order->trashed(),
            'state_changed' => ! $order->trashed(),
            'locked' => false,
            'locked_blockers' => [],
            'hard_blockers' => [],
            'reason_required' => true,
            'reason_codes' => OrderReasonPolicy::codesFor('restore_original'),
            'reason_description_required' => false,
            'requires_appointment' => false,
            'direct_commission_affected' => false,
            'impact' => [],
        ];
        if (! $order->trashed()) {
            return $base;
        }

        $facts = $this->guard->facts($order);
        $lockedBlockers = OrderStatusGuard::blockersForFacts($facts);
        $base['available'] = true;
        $base['locked'] = $lockedBlockers !== [];
        $base['locked_blockers'] = $lockedBlockers;
        if ($lockedBlockers !== []) {
            return $base;
        }

        try {
            $preview = $this->lifecycle->previewAction($orderId, 'restore_original');
        } catch (DomainException) {
            return $base;
        }

        $blockers = $preview['blockers'];
        $codes = array_map(static fn (array $blocker): string => $blocker['code'], $blockers);
        if (array_intersect($codes, self::HIDDEN_BLOCKERS) !== []) {
            return $base;
        }
        $hard = [];
        foreach ($blockers as $blocker) {
            if (in_array($blocker['code'], self::LOCK_BLOCKERS, true)) {
                continue;
            }
            $hard[] = $blocker;
        }

        $base['visible'] = true;
        $base['allowed'] = $hard === [];
        $base['hard_blockers'] = $hard;
        $base['requires_appointment'] = in_array('appointment_missing', $codes, true);
        $summary = $preview['summary'];
        $base['direct_commission_affected'] = ($summary['direct_commission_affected'] ?? false) === true;
        $base['impact'] = $this->restoreImpactRows();

        return $base;
    }

    /**
     * Candidate arrival records for the appointment association section.
     *
     * @return list<array<string, mixed>>
     */
    public function candidates(int $orderId, ?string $occurredOn = null): array
    {
        $order = Order::withTrashed()->findOrFail($orderId);
        if ($order->trashed()) {
            return [];
        }
        $this->access->authorize($order, 'view');
        $date = trim((string) $occurredOn);
        if ($date === '') {
            $date = $order->occurred_on?->format('Y-m-d');
        }

        return $this->normalizeCandidates($this->appointments->candidates($order, $date));
    }

    /**
     * Execute one status transition through the mapped lifecycle action.
     */
    public function changeStatus(OrderStatusChangeData $data): int
    {
        $order = Order::withTrashed()->findOrFail($data->orderId);
        if ($order->trashed()) {
            $this->access->authorize($order, 'view');

            throw new DomainException(__('orders.detail.state_changed_refresh_required'));
        }
        if ($order->record_status !== 'active') {
            throw new DomainException(__('order_lifecycle.errors.invalid_state'));
        }
        $this->access->authorize($order, 'view');
        $from = (string) $order->status;
        $target = $data->targetStatus;
        if (! in_array($target, self::STATUSES, true)) {
            throw new DomainException(__('order_lifecycle.errors.invalid_state'));
        }

        // A recorded request is replayed before any new-transition planning:
        // the order may have moved on after the original operation, so the
        // stored action and its target — not the current state — decide
        // whether this is a legal retry or a conflicting reuse.
        $priorAction = $this->recordedOperationAction($data->orderId, $data->requestId);
        if ($priorAction !== null) {
            $replay = self::REPLAY_ACTION_MAP[$priorAction] ?? null;
            if ($replay === null || $replay['target'] !== $target) {
                throw new DomainException(__('order_lifecycle.errors.idempotency_conflict'));
            }
            $action = $replay['action'];
            $firstCompletion = $priorAction === 'complete_existing';
            $resolved = OrderReasonPolicy::resolve(
                $data->reasonCode,
                $data->reason,
                $action,
                $firstCompletion,
                $data->appointmentArrivedAt !== null && in_array($action, ['complete_existing', 'restore_completion'], true),
                false,
            );
            $normalized = $this->normalizedData($data, $resolved, $action);

            return $this->dispatch($normalized, $action);
        }

        if ($target === $from) {
            throw new DomainException(__('order_lifecycle.errors.invalid_state'));
        }

        $plan = $this->plan($order, $target, $data->occurredOn);
        if ($plan['legacy_manual_review']) {
            throw new DomainException(__('order_lifecycle.errors.legacy_completion_manual_review'));
        }
        $action = (string) $plan['action'];
        $firstCompletion = (bool) $plan['first_completion'];
        $backfill = $data->appointmentArrivedAt !== null
            && in_array($action, ['complete_existing', 'restore_completion'], true);
        $resolved = OrderReasonPolicy::resolve(
            $data->reasonCode,
            $data->reason,
            $action,
            $firstCompletion,
            $backfill,
            (bool) $plan['financial_correction'],
        );
        $normalized = $this->normalizedData($data, $resolved, $action);

        return $this->dispatch($normalized, $action);
    }

    /**
     * Resolve the recorded lifecycle action for one request id on this order.
     */
    public function recordedOperationAction(int $orderId, string $requestId): ?string
    {
        $requestId = trim($requestId);
        if ($requestId === '' || ! Str::isUuid($requestId)) {
            return null;
        }
        $stored = OrderLifecycleSnapshot::query()
            ->where('order_id', $orderId)
            ->where('operation_id', $requestId)
            ->value('action');

        return is_string($stored) && $stored !== '' ? $stored : null;
    }

    private function dispatch(OrderStatusChangeData $data, string $action): int
    {
        return match ($action) {
            'cancel' => $this->lifecycle->cancel(
                $data->orderId,
                $data->actorId,
                $data->reason,
                $data->ipAddress,
                $data->expectedVersion,
                $data->requestId,
                $data->reasonCode,
            ),
            'reopen' => $this->lifecycle->reopen(
                $data->orderId,
                $data->actorId,
                $data->reason,
                $data->ipAddress,
                $data->expectedVersion,
                $data->requestId,
                $data->reasonCode,
            ),
            'rollback_completed' => $this->lifecycle->rollbackCompleted(
                $data->orderId,
                $data->actorId,
                $data->reason,
                $data->ipAddress,
                $data->expectedVersion,
                $data->requestId,
                $data->reasonCode,
                null,
                null,
            ),
            'complete_existing', 'restore_completion', 'void_completed' => $this->lifecycle->{$this->methodFor($action)}(
                $this->actionData($data),
            ),
            default => throw new DomainException(__('order_lifecycle.errors.invalid_state')),
        };
    }

    /**
     * Keep only the fields applicable to the selected action before calling the
     * legacy lifecycle gateway. Rollback/void/cancel/reopen never carry
     * appointment, evidence or business-date edits through the unified entry.
     *
     * @param  array{reason_code: string|null, reason: string}  $resolved
     */
    private function normalizedData(OrderStatusChangeData $data, array $resolved, string $action): OrderStatusChangeData
    {
        $completionAction = in_array($action, ['complete_existing', 'restore_completion'], true);

        return new OrderStatusChangeData(
            orderId: $data->orderId,
            targetStatus: $data->targetStatus,
            expectedVersion: $data->expectedVersion,
            requestId: $data->requestId,
            reasonCode: $resolved['reason_code'],
            reason: $resolved['reason'],
            actorId: $data->actorId,
            ipAddress: $data->ipAddress,
            occurredOn: $completionAction ? $data->occurredOn : null,
            evidence: $completionAction ? $data->evidence : [],
            appointmentId: $completionAction ? $data->appointmentId : null,
            appointmentArrivedAt: $completionAction ? $data->appointmentArrivedAt : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function evaluateTarget(Order $order, string $target, ?string $occurredOn, bool $locked, bool $canUploadEvidence): array
    {
        $from = (string) $order->status;
        if ($locked) {
            return [
                'status' => $target,
                'is_current' => false,
                'visible' => false,
                'allowed' => false,
                'action' => self::ACTION_BY_TRANSITION[$from.'>'.$target] ?? null,
                'blockers' => [],
                'hard_blockers' => [],
                'supplementable_blockers' => [],
                'reason_required' => false,
                'reason_codes' => [],
                'reason_description_required' => false,
                'requires_appointment' => false,
                'requires_evidence' => false,
                'requires_occurred_on' => false,
                'evidence_count' => 0,
                'can_upload_evidence' => false,
                'is_first_completion' => false,
                'is_reconfirm' => false,
                'financial_correction' => false,
                'history_kind' => null,
                'legacy_inspector' => null,
                'direct_commission_affected' => false,
                'impact' => [],
                'summary' => [],
            ];
        }

        $plan = $this->plan($order, $target, $occurredOn);
        $action = (string) $plan['action'];

        try {
            $preview = $this->lifecycle->previewAction((int) $order->id, $action);
        } catch (DomainException) {
            return $this->hiddenTarget($target, $action, 'invalid_state');
        }

        $blockers = $preview['blockers'];
        $codes = array_map(static fn (array $blocker): string => $blocker['code'], $blockers);
        if (array_intersect($codes, self::HIDDEN_BLOCKERS) !== []) {
            return $this->hiddenTarget($target, $action, $codes[0] ?? 'invalid_state', $blockers, $preview['summary']);
        }

        $supplementableForAction = $action === 'complete_existing'
            ? self::COMPLETION_INPUT_BLOCKERS
            : ($action === 'restore_completion' ? ['appointment_missing'] : []);
        $hard = [];
        $supplementable = [];
        $requiresAppointment = false;
        foreach ($blockers as $blocker) {
            $code = $blocker['code'];
            if (in_array($code, self::LOCK_BLOCKERS, true)) {
                continue;
            }
            if (in_array($code, $supplementableForAction, true)) {
                $supplementable[] = $code;
                if ($code === 'appointment_missing') {
                    $requiresAppointment = true;
                }

                continue;
            }
            $hard[] = $blocker;
        }
        // An explicit business-date change on reconfirmation is a financial
        // correction. The evaluator can only inspect the order's persisted
        // diff, so enforce the "orders.correct" permission for the requested
        // date here as well; otherwise the panel would look executable and
        // only fail at submit time.
        if (
            $plan['financial_correction'] === true
            && ! in_array('forbidden', array_column($hard, 'code'), true)
            && ! $this->canOrderPermission($order, 'orders.correct')
        ) {
            $hard[] = [
                'code' => 'forbidden',
                'message_key' => 'order_lifecycle.errors.forbidden',
                'parameters' => [],
            ];
        }
        // When a hard business blocker makes the target non-executable, do not
        // offer supplementary inputs as if filling them could unblock the
        // action: the panel shows the hard blockers only. Supplementable inputs
        // are reserved for targets that are executable once they are provided
        // (allowed=true).
        if ($hard !== []) {
            $supplementable = [];
            $requiresAppointment = false;
        }
        if ($plan['legacy_manual_review'] && ! in_array('legacy_completion_manual_review', array_column($hard, 'code'), true)) {
            $hard[] = [
                'code' => 'legacy_completion_manual_review',
                'message_key' => 'order_lifecycle.errors.legacy_completion_manual_review',
                'parameters' => [],
            ];
        }

        $from = (string) $order->status;
        $reasonRequired = OrderReasonPolicy::requiresCode($action, (bool) $plan['first_completion']);
        $reasonCodes = $reasonRequired || $action === 'complete_existing'
            ? OrderReasonPolicy::codesFor($action)
            : [];
        $summary = $preview['summary'];
        $supplementableSet = array_values(array_unique($supplementable));

        return [
            'status' => $target,
            'is_current' => false,
            'visible' => true,
            'allowed' => $hard === [],
            'action' => $action,
            'blockers' => $blockers,
            'hard_blockers' => $hard,
            'supplementable_blockers' => $supplementableSet,
            'reason_required' => $reasonRequired,
            'reason_codes' => $reasonCodes,
            'reason_description_required' => (bool) $plan['financial_correction'],
            'requires_appointment' => $requiresAppointment,
            'requires_evidence' => $action === 'complete_existing' && in_array('evidence_required', $supplementableSet, true),
            'requires_occurred_on' => $action === 'complete_existing' && (
                in_array('occurred_on_required', $supplementableSet, true)
                || in_array('occurred_on_arrival_mismatch', $supplementableSet, true)
                || in_array('occurred_on_in_future', $supplementableSet, true)
            ),
            'evidence_count' => (int) ($summary['evidence_count'] ?? 0),
            'can_upload_evidence' => $target === 'completed' && $canUploadEvidence,
            'is_first_completion' => (bool) $plan['first_completion'],
            'is_reconfirm' => (bool) $plan['is_reconfirm'],
            'financial_correction' => (bool) $plan['financial_correction'],
            'history_kind' => $plan['history_kind'],
            'legacy_inspector' => $this->inspectorSummary($plan['inspector']),
            'direct_commission_affected' => ($summary['direct_commission_affected'] ?? false) === true,
            'impact' => $this->impactRows($order, [
                'action' => $action,
                'is_first_completion' => (bool) $plan['first_completion'],
                'is_reconfirm' => (bool) $plan['is_reconfirm'],
                'summary' => $summary,
            ], $from, $target),
            'summary' => $summary,
        ];
    }

    /**
     * Resolve the action and historical classification for one target. No writes.
     *
     * @return array{
     *     action: string,
     *     legacy_manual_review: bool,
     *     history_kind: string|null,
     *     inspector: array<string, mixed>|null,
     *     first_completion: bool,
     *     is_reconfirm: bool,
     *     financial_correction: bool,
     *     original_occurred_on: string|null
     * }
     */
    private function plan(Order $order, string $target, ?string $occurredOn = null): array
    {
        $from = (string) $order->status;
        $key = $from.'>'.$target;
        $requestedDate = trim((string) $occurredOn);
        $default = [
            'action' => self::ACTION_BY_TRANSITION[$key] ?? 'complete_existing',
            'legacy_manual_review' => false,
            'history_kind' => null,
            'inspector' => null,
            'first_completion' => false,
            'is_reconfirm' => false,
            'financial_correction' => false,
            'original_occurred_on' => null,
        ];
        if (isset(self::ACTION_BY_TRANSITION[$key])) {
            if ($target !== 'completed') {
                return $default;
            }
            $classification = $this->history->classify((int) $order->id);
            if ($classification['kind'] === 'legacy_audit_no_snapshot') {
                return [
                    ...$default,
                    'legacy_manual_review' => true,
                    'history_kind' => 'legacy_audit_no_snapshot',
                    'inspector' => is_array($classification['inspector'] ?? null) ? $classification['inspector'] : null,
                ];
            }
            if ($classification['kind'] === 'snapshot' && ($classification['snapshot'] ?? null) instanceof OrderLifecycleSnapshot) {
                $snapshot = $classification['snapshot'];
                $diff = $this->snapshots->diff($order, $this->snapshots->itemsFromOrder($order), $snapshot);
                $snapOrder = is_array($snapshot->snapshot['order'] ?? null) ? $snapshot->snapshot['order'] : [];
                $originalOccurredOn = is_string($snapOrder['occurred_on'] ?? null) ? trim($snapOrder['occurred_on']) : null;
                $dateChanged = $requestedDate !== '' && $requestedDate !== (string) ($originalOccurredOn ?? '');

                return [
                    ...$default,
                    'history_kind' => 'snapshot',
                    'is_reconfirm' => true,
                    'financial_correction' => (bool) ($diff['financial_fields_changed'] ?? false) || $dateChanged,
                    'original_occurred_on' => $originalOccurredOn === '' ? null : $originalOccurredOn,
                ];
            }

            return [
                ...$default,
                'history_kind' => 'never_completed',
                'first_completion' => true,
            ];
        }

        if ($key !== 'cancelled>completed') {
            return $default;
        }

        $classification = $this->history->classify((int) $order->id);
        if ($classification['kind'] === 'legacy_audit_no_snapshot') {
            return [
                ...$default,
                'legacy_manual_review' => true,
                'history_kind' => 'legacy_audit_no_snapshot',
                'inspector' => is_array($classification['inspector'] ?? null) ? $classification['inspector'] : null,
            ];
        }
        if ($classification['kind'] !== 'snapshot' || ! ($classification['snapshot'] ?? null) instanceof OrderLifecycleSnapshot) {
            return [
                ...$default,
                'history_kind' => 'never_completed',
                'first_completion' => true,
            ];
        }

        $snapshot = $classification['snapshot'];
        $snapOrder = is_array($snapshot->snapshot['order'] ?? null) ? $snapshot->snapshot['order'] : [];
        $originalOccurredOn = is_string($snapOrder['occurred_on'] ?? null) ? trim($snapOrder['occurred_on']) : '';
        $dateChanged = $requestedDate !== '' && $requestedDate !== $originalOccurredOn;
        $items = $this->snapshots->itemsFromOrder($order);
        $diff = $this->snapshots->diff($order, $items, $snapshot);
        $changed = is_array($diff['changed_fields'] ?? null) ? $diff['changed_fields'] : [];
        // Historical appointment association is not a business re-confirm.
        $changed = array_filter($changed, static fn (string $field): bool => $field !== 'appointment_id');
        $evidenceCount = $order->evidenceFiles()->count();

        if ($changed === [] && $evidenceCount > 0 && $originalOccurredOn !== '' && ! $dateChanged) {
            return [
                ...$default,
                'action' => 'restore_completion',
                'history_kind' => 'snapshot',
                'original_occurred_on' => $originalOccurredOn,
            ];
        }

        return [
            ...$default,
            'action' => 'complete_existing',
            'history_kind' => 'snapshot',
            'is_reconfirm' => true,
            'financial_correction' => (bool) ($diff['financial_fields_changed'] ?? false) || $dateChanged,
            'original_occurred_on' => $originalOccurredOn === '' ? null : $originalOccurredOn,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyCurrentTarget(string $status): array
    {
        return [
            'status' => $status,
            'is_current' => true,
            'visible' => false,
            'allowed' => false,
            'action' => null,
            'blockers' => [],
            'hard_blockers' => [],
            'supplementable_blockers' => [],
            'reason_required' => false,
            'reason_codes' => [],
            'reason_description_required' => false,
            'requires_appointment' => false,
            'requires_evidence' => false,
            'requires_occurred_on' => false,
            'evidence_count' => 0,
            'can_upload_evidence' => false,
            'is_first_completion' => false,
            'is_reconfirm' => false,
            'financial_correction' => false,
            'history_kind' => null,
            'legacy_inspector' => null,
            'direct_commission_affected' => false,
            'impact' => [],
            'summary' => [],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $blockers
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    private function hiddenTarget(string $target, string $action, string $reasonCode, array $blockers = [], array $summary = []): array
    {
        return [
            'status' => $target,
            'is_current' => false,
            'visible' => false,
            'allowed' => false,
            'action' => $action,
            'blockers' => $blockers,
            'hard_blockers' => [],
            'supplementable_blockers' => [],
            'reason_required' => false,
            'reason_codes' => [],
            'reason_description_required' => false,
            'requires_appointment' => false,
            'requires_evidence' => false,
            'requires_occurred_on' => false,
            'evidence_count' => 0,
            'can_upload_evidence' => false,
            'is_first_completion' => false,
            'is_reconfirm' => false,
            'financial_correction' => false,
            'history_kind' => null,
            'legacy_inspector' => null,
            'direct_commission_affected' => ($summary['direct_commission_affected'] ?? false) === true,
            'reason_code' => $reasonCode,
            'impact' => [],
            'summary' => $summary,
        ];
    }

    private function actionData(OrderStatusChangeData $data): OrderActionData
    {
        return new OrderActionData(
            orderId: $data->orderId,
            expectedVersion: $data->expectedVersion,
            requestId: $data->requestId,
            reasonCode: $data->reasonCode,
            reason: $data->reason,
            actorId: $data->actorId,
            ipAddress: $data->ipAddress,
            occurredOn: $data->occurredOn,
            evidence: $data->evidence,
            appointmentId: $data->appointmentId,
            appointmentArrivedAt: $data->appointmentArrivedAt,
        );
    }

    private function methodFor(string $action): string
    {
        return match ($action) {
            'complete_existing' => 'completeExisting',
            'restore_completion' => 'restoreCompletion',
            'void_completed' => 'voidCompleted',
            default => throw new DomainException(__('order_lifecycle.errors.invalid_state')),
        };
    }

    /**
     * @param  array<string, mixed>  $selected
     */
    private function candidateDate(Order $order, string $target, ?string $occurredOn, array $selected): ?string
    {
        $date = trim((string) $occurredOn);
        if ($date !== '') {
            return $date;
        }
        if ($order->occurred_on !== null) {
            return $order->occurred_on->format('Y-m-d');
        }
        $expected = $selected['summary']['occurred_on_expected'] ?? null;

        return is_string($expected) && trim($expected) !== '' ? trim($expected) : null;
    }

    /**
     * @param  list<array<string, mixed>>  $candidates
     * @return list<array<string, mixed>>
     */
    private function normalizeCandidates(array $candidates): array
    {
        return array_map(function (array $candidate): array {
            $arrived = null;
            if (is_string($candidate['arrived_at'] ?? null) && $candidate['arrived_at'] !== '') {
                try {
                    $arrived = CarbonImmutable::parse($candidate['arrived_at'])->setTimezone('Asia/Shanghai');
                } catch (Throwable) {
                    $arrived = null;
                }
            }
            $candidate['occurred_on'] = $arrived?->format('Y-m-d');
            $candidate['arrived_at_display'] = $arrived?->format('Y-m-d H:i');

            return $candidate;
        }, $candidates);
    }

    private function canUploadEvidence(Order $order): bool
    {
        return $this->canOrderPermission($order, 'order_evidence.upload');
    }

    private function canOrderPermission(Order $order, string $permission): bool
    {
        try {
            $customer = $this->customers->customerForOrder((int) $order->customer_id);
            $prefix = AccessContext::businessPrefix((string) $order->source_type);

            return $this->accessContext->current()->canAccess(
                $prefix.'.'.$permission,
                $customer['owner_id'] === null ? null : (int) $customer['owner_id'],
                $order->agent_id === null ? null : (int) $order->agent_id,
            );
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>
     */
    private function lockFacts(array $facts): array
    {
        $bdItems = is_array($facts['bd_items'] ?? null) ? $facts['bd_items'] : [];

        return [
            'settlement_refs' => is_array($facts['settlement_refs'] ?? null) ? $facts['settlement_refs'] : [],
            'settlement_adjustments' => is_array($facts['settlement_adjustments'] ?? null) ? $facts['settlement_adjustments'] : [],
            'bd_items' => array_values(array_filter(
                $bdItems,
                static fn (array $item): bool => in_array((string) ($item['status'] ?? ''), ['reviewed', 'confirmed'], true),
            )),
            'bd_adjustments' => is_array($facts['bd_adjustments'] ?? null) ? $facts['bd_adjustments'] : [],
        ];
    }

    /**
     * Concise business impact shown only after a target is selected.
     *
     * @param  array<string, mixed>  $selected
     * @return list<array{key: string, label: string, value: string}>
     */
    private function impactRows(Order $order, array $selected, string $from, string $target): array
    {
        $rows = [];
        $statusLabels = [
            'pending' => (string) __('orders.statuses.pending'),
            'completed' => (string) __('orders.statuses.completed'),
            'cancelled' => (string) __('orders.statuses.cancelled'),
        ];
        $rows[] = [
            'key' => 'status',
            'label' => (string) __('orders.detail.impact_status'),
            'value' => ($statusLabels[$from] ?? $from).' → '.($statusLabels[$target] ?? $target),
        ];

        $summary = is_array($selected['summary'] ?? null) ? $selected['summary'] : [];
        $delta = (int) ($summary['commission_delta_krw'] ?? 0);
        $expected = (int) ($summary['expected_commission_krw'] ?? 0);
        if ($delta !== 0) {
            $rows[] = [
                'key' => 'commission',
                'label' => (string) __('orders.detail.impact_commission'),
                'value' => $delta < 0
                    ? (string) __('orders.detail.impact_commission_void', ['amount' => number_format(abs($delta))])
                    : (string) __('orders.detail.impact_commission_restore', ['amount' => number_format($delta)]),
            ];
        } elseif ($target === 'completed' && $expected > 0) {
            $rows[] = [
                'key' => 'commission',
                'label' => (string) __('orders.detail.impact_commission'),
                'value' => (string) __('orders.detail.impact_commission_restore', ['amount' => number_format($expected)]),
            ];
        }

        $reminderCount = (int) ($summary['reminder_count'] ?? 0);
        if ($reminderCount > 0) {
            $rows[] = [
                'key' => 'reminders',
                'label' => (string) __('orders.detail.impact_reminders'),
                'value' => $target === 'completed'
                    ? (string) __('orders.detail.impact_reminders_keep', ['count' => $reminderCount])
                    : (string) __('orders.detail.impact_reminders_cancel', ['count' => $reminderCount]),
            ];
        } elseif ($target === 'completed') {
            $rows[] = [
                'key' => 'reminders',
                'label' => (string) __('orders.detail.impact_reminders'),
                'value' => (string) __('orders.detail.impact_reminders_create'),
            ];
        }

        if (($selected['recovery_requires_appointment'] ?? false) === true) {
            $rows[] = [
                'key' => 'recovery',
                'label' => (string) __('orders.detail.impact_recovery'),
                'value' => (string) __('orders.detail.impact_recovery_appointment'),
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $preview
     * @return list<array{key: string, label: string, value: string}>
     */
    private function deleteImpactRows(Order $order, string $from, bool $recoveryAppointment, array $preview): array
    {
        $rows = [];
        $rows[] = [
            'key' => 'status',
            'label' => (string) __('orders.detail.impact_status'),
            'value' => (string) __('orders.detail.impact_delete_status'),
        ];
        $summary = is_array($preview['summary'] ?? null) ? $preview['summary'] : [];
        $willRollback = ($summary['will_rollback'] ?? false) === true;
        $willCancel = ($summary['will_cancel'] ?? false) === true;
        $delta = (int) ($summary['commission_delta_krw'] ?? 0);
        if ($willRollback && $delta !== 0) {
            $rows[] = [
                'key' => 'commission',
                'label' => (string) __('orders.detail.impact_commission'),
                'value' => (string) __('orders.detail.impact_commission_void', ['amount' => number_format(abs($delta))]),
            ];
        }
        $reminderCount = (int) ($summary['reminder_count'] ?? 0);
        if ($willCancel && $reminderCount > 0) {
            $rows[] = [
                'key' => 'reminders',
                'label' => (string) __('orders.detail.impact_reminders'),
                'value' => (string) __('orders.detail.impact_reminders_cancel', ['count' => $reminderCount]),
            ];
        }
        if ($willRollback) {
            $rows[] = [
                'key' => 'snapshot',
                'label' => (string) __('orders.detail.impact_recovery'),
                'value' => $recoveryAppointment
                    ? (string) __('orders.detail.impact_recovery_appointment')
                    : (string) __('orders.detail.impact_snapshot_saved'),
            ];
        }

        return $rows;
    }

    /**
     * @return list<array{key: string, label: string, value: string}>
     */
    private function restoreImpactRows(): array
    {
        return [[
            'key' => 'status',
            'label' => (string) __('orders.detail.impact_status'),
            'value' => (string) __('orders.detail.impact_restore_original'),
        ]];
    }

    /**
     * @param  array<string, mixed>|null  $inspector
     * @return array<string, mixed>|null
     */
    private function inspectorSummary(?array $inspector): ?array
    {
        if (! is_array($inspector)) {
            return null;
        }

        return [
            'classification' => $inspector['classification'] ?? null,
            'missing' => is_array($inspector['missing_fields'] ?? null) ? $inspector['missing_fields'] : [],
            'blocking' => is_array($inspector['blocking_reasons'] ?? null) ? $inspector['blocking_reasons'] : [],
            'next_step' => $inspector['next_step'] ?? null,
            'candidate' => is_array($inspector['candidate'] ?? null) ? $inspector['candidate'] : [],
            'latest_rollback' => $inspector['history']['latest_rollback'] ?? null,
            'related_orders' => is_array($inspector['related_orders'] ?? null) ? $inspector['related_orders'] : [],
        ];
    }
}
