<?php

namespace App\Modules\Order\Application\Services;

use App\Modules\Order\Application\Contracts\OrderLifecycleGateway;
use App\Modules\Order\Application\Data\OrderActionData;
use App\Modules\Order\Application\Data\OrderStatusChangeData;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Order\Infrastructure\Models\OrderLifecycleSnapshot;
use Carbon\CarbonImmutable;
use DomainException;
use Throwable;

/**
 * Unified entry point for changing the status of an unsettled order.
 *
 * The service never writes orders.status directly. It maps the six possible
 * target transitions to the existing lifecycle actions, enforces the shared
 * unsettled guard through those actions/previews, and uses the completion
 * history classifier so that a historical rollback without a snapshot is
 * never mistaken for a first completion.
 */
final readonly class OrderStatusTransitionService
{
    /** @var list<string> */
    public const STATUSES = ['pending', 'completed', 'cancelled'];

    /** @var list<string> */
    private const REASON_CODES = ['duplicate', 'misentry', 'test', 'wrong_link', 'other'];

    /** @var array<string, string> */
    private const ACTION_BY_TRANSITION = [
        'pending>completed' => 'complete_existing',
        'pending>cancelled' => 'cancel',
        'completed>pending' => 'rollback_completed',
        'completed>cancelled' => 'void_completed',
        'cancelled>pending' => 'reopen',
    ];

    /**
     * Operation rows store the audit action name; map them back to the gateway
     * action so an idempotent replay of a successful transition can reach the
     * gateway's replay/hash check even though the order already has the target
     * status (target === current status on retry).
     *
     * @var array<string, string>
     */
    private const REPLAY_ACTION_MAP = [
        'cancelled' => 'cancel',
        'reopened' => 'reopen',
        'rollback_completed' => 'rollback_completed',
        'void_completed' => 'void_completed',
        'complete_existing' => 'complete_existing',
        'reconfirmed' => 'complete_existing',
        'restore_completion' => 'restore_completion',
    ];

    /** @var list<string> */
    private const APPOINTMENT_ACTIONS = [
        'complete_existing', 'restore_completion', 'rollback_completed', 'void_completed',
    ];

    /** @var list<string> */
    private const INPUT_BLOCKERS = [
        'evidence_required', 'occurred_on_required', 'occurred_on_arrival_mismatch', 'occurred_on_in_future',
    ];

    public function __construct(
        private OrderLifecycleGateway $lifecycle,
        private OrderStatusGuard $guard,
        private OrderStatusAppointmentService $appointments,
        private OrderCompletionHistoryClassifier $history,
        private OrderLifecycleSnapshotter $snapshots,
        private OrderAccessScope $access,
    ) {}

    /**
     * Panel data for the unified status-transition section on the order detail page.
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
                'selected_target' => null,
                'locked' => false,
                'locked_blockers' => [],
                'current_appointment' => null,
                'appointment_candidates' => [],
            ];
        }
        $this->access->authorize($order, 'view');

        $from = (string) $order->status;
        $lockedBlockers = $this->guard->blockers($order);
        $targets = [];
        foreach (self::STATUSES as $status) {
            if ($status === $from) {
                $targets[$status] = [
                    'status' => $status,
                    'is_current' => true,
                    'allowed' => false,
                    'reason_code' => null,
                    'action' => null,
                    'blockers' => [],
                    'requires_permissions' => [],
                    'requires_appointment' => false,
                    'requires_evidence' => false,
                    'requires_occurred_on' => false,
                    'history_kind' => null,
                    'legacy_inspector' => null,
                    'summary' => [],
                ];

                continue;
            }
            $targets[$status] = $this->evaluateTarget($order, $status, $occurredOn, $lockedBlockers);
        }

        $selected = null;
        $candidates = [];
        $currentAppointment = $this->appointments->validAppointmentForOrder($order);
        $selectedStatus = is_string($targetStatus) && array_key_exists($targetStatus, $targets) ? $targetStatus : null;
        if ($selectedStatus !== null && ! ($targets[$selectedStatus]['is_current'] ?? false)) {
            $selected = $targets[$selectedStatus];
            $selected['status'] = $selectedStatus;
            if (($selected['requires_appointment'] ?? false) === true) {
                $candidateDate = $this->candidateDate($order, $from, $selectedStatus, $occurredOn);
                $candidates = $this->normalizeCandidates($this->appointments->candidates($order, $candidateDate));
            }
        }

        return [
            'available' => true,
            'trashed' => false,
            'current_status' => $from,
            'targets' => $targets,
            'selected_target' => $selected,
            'selected_status' => $selectedStatus,
            'locked' => $lockedBlockers !== [],
            'locked_blockers' => $lockedBlockers,
            'current_appointment' => $currentAppointment,
            'appointment_candidates' => $candidates,
        ];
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
        $order = Order::query()->findOrFail($data->orderId);
        if ($order->trashed() || $order->record_status !== 'active') {
            throw new DomainException(__('order_lifecycle.errors.invalid_state'));
        }
        $this->access->authorize($order, 'view');
        $from = (string) $order->status;
        $target = $data->targetStatus;
        if (! in_array($target, self::STATUSES, true)) {
            throw new DomainException(__('order_lifecycle.errors.invalid_state'));
        }
        if (trim($data->reason) === '') {
            throw new DomainException(__('order_lifecycle.errors.status_reason_required'));
        }
        if ($data->reasonCode !== null && ! in_array($data->reasonCode, self::REASON_CODES, true)) {
            throw new DomainException(__('orders.errors.invalid_reason_code'));
        }

        if ($target === $from) {
            // A retry of an already-applied transition: resolve the recorded
            // action for this request id and let the gateway replay it (or
            // reject a different payload with idempotency_conflict).
            $priorAction = OrderLifecycleSnapshot::query()
                ->where('order_id', $data->orderId)
                ->where('operation_id', $data->requestId)
                ->value('action');
            if (! is_string($priorAction) || $priorAction === '') {
                throw new DomainException(__('order_lifecycle.errors.invalid_state'));
            }
            $action = self::REPLAY_ACTION_MAP[$priorAction] ?? null;
            if ($action === null) {
                throw new DomainException(__('order_lifecycle.errors.idempotency_conflict'));
            }

            return $this->dispatch($data, $action);
        }

        $plan = $this->plan($order, $target);
        if ($plan['legacy_manual_review']) {
            throw new DomainException(__('order_lifecycle.errors.legacy_completion_manual_review'));
        }

        return $this->dispatch($data, (string) $plan['action']);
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
                $data->appointmentId,
                $data->appointmentArrivedAt,
            ),
            'complete_existing', 'restore_completion', 'void_completed' => $this->lifecycle->{$this->methodFor($action)}(
                $this->actionData($data),
            ),
            default => throw new DomainException(__('order_lifecycle.errors.invalid_state')),
        };
    }

    /**
     * @param  list<array{code: string, message_key: string, parameters: array<string, int|string>}>  $lockedBlockers
     * @return array<string, mixed>
     */
    private function evaluateTarget(Order $order, string $target, ?string $occurredOn, array $lockedBlockers): array
    {
        $from = (string) $order->status;

        if ($lockedBlockers !== []) {
            return [
                'status' => $target,
                'is_current' => false,
                'allowed' => false,
                'reason_code' => $lockedBlockers[0]['code'],
                'action' => null,
                'blockers' => $lockedBlockers,
                'requires_permissions' => [],
                'requires_appointment' => false,
                'requires_evidence' => false,
                'requires_occurred_on' => false,
                'history_kind' => null,
                'legacy_inspector' => null,
                'summary' => [],
            ];
        }

        $plan = $this->plan($order, $target);
        if ($plan['legacy_manual_review']) {
            return $this->legacyResult($target, $plan);
        }
        $action = (string) $plan['action'];

        try {
            $preview = $this->lifecycle->previewAction((int) $order->id, $action);
        } catch (DomainException) {
            return $this->blockedResult($target, $action, 'invalid_state');
        }

        $blockers = $preview['blockers'];
        $requiresAppointment = false;
        foreach ($blockers as $blocker) {
            if ($blocker['code'] === 'appointment_missing' && in_array($action, self::APPOINTMENT_ACTIONS, true)) {
                $requiresAppointment = true;
            }
        }

        $hard = [];
        $codes = [];
        foreach ($blockers as $blocker) {
            $code = $blocker['code'];
            $codes[] = $code;
            if ($code === 'appointment_missing' && $requiresAppointment) {
                continue;
            }
            if ($target === 'completed' && in_array($code, self::INPUT_BLOCKERS, true)) {
                continue;
            }
            $hard[] = $blocker;
        }
        $allowed = $hard === [];

        return [
            'status' => $target,
            'is_current' => false,
            'allowed' => $allowed,
            'reason_code' => $allowed ? null : $hard[0]['code'],
            'action' => $action,
            'blockers' => $blockers,
            'requires_permissions' => is_array($preview['summary']['requires_permissions'] ?? null)
                ? array_values($preview['summary']['requires_permissions'])
                : [],
            'requires_appointment' => $requiresAppointment,
            'requires_evidence' => $target === 'completed' && in_array('evidence_required', $codes, true),
            'requires_occurred_on' => $target === 'completed' && (
                in_array('occurred_on_required', $codes, true)
                || in_array('occurred_on_arrival_mismatch', $codes, true)
            ),
            'history_kind' => $plan['history_kind'],
            'legacy_inspector' => null,
            'summary' => $preview['summary'],
        ];
    }

    /**
     * Resolve the action and historical classification for one target. No writes.
     *
     * @return array{action: string|null, legacy_manual_review: bool, history_kind: string|null, inspector: array<string, mixed>|null}
     */
    private function plan(Order $order, string $target): array
    {
        $from = (string) $order->status;
        $key = $from.'>'.$target;
        if (isset(self::ACTION_BY_TRANSITION[$key])) {
            $action = self::ACTION_BY_TRANSITION[$key];
            if ($target === 'completed') {
                // A pending order may also carry a historical rollback without
                // a snapshot; never silently treat it as a first completion.
                $classification = $this->history->classify((int) $order->id);
                if ($classification['kind'] === 'legacy_audit_no_snapshot') {
                    return [
                        'action' => null,
                        'legacy_manual_review' => true,
                        'history_kind' => 'legacy_audit_no_snapshot',
                        'inspector' => is_array($classification['inspector'] ?? null) ? $classification['inspector'] : null,
                    ];
                }

                return [
                    'action' => $action,
                    'legacy_manual_review' => false,
                    'history_kind' => $classification['kind'],
                    'inspector' => null,
                ];
            }

            return [
                'action' => $action,
                'legacy_manual_review' => false,
                'history_kind' => null,
                'inspector' => null,
            ];
        }

        if ($key !== 'cancelled>completed') {
            return [
                'action' => null,
                'legacy_manual_review' => false,
                'history_kind' => null,
                'inspector' => null,
            ];
        }

        $classification = $this->history->classify((int) $order->id);
        if ($classification['kind'] === 'legacy_audit_no_snapshot') {
            return [
                'action' => null,
                'legacy_manual_review' => true,
                'history_kind' => 'legacy_audit_no_snapshot',
                'inspector' => is_array($classification['inspector'] ?? null) ? $classification['inspector'] : null,
            ];
        }

        $action = 'complete_existing';
        $historyKind = $classification['kind'];
        if ($classification['kind'] === 'snapshot' && ($classification['snapshot'] ?? null) !== null) {
            $snapshot = $classification['snapshot'];
            $items = $this->snapshots->itemsFromOrder($order);
            $diff = $this->snapshots->diff($order, $items, $snapshot);
            $changed = is_array($diff['changed_fields'] ?? null) ? $diff['changed_fields'] : [];
            // Historical appointment association is not a business re-confirm.
            $changed = array_values(array_filter($changed, static fn (string $field): bool => $field !== 'appointment_id'));
            $evidenceCount = $order->evidenceFiles()->count();
            $action = ($changed === [] && $evidenceCount > 0) ? 'restore_completion' : 'complete_existing';
        }

        return [
            'action' => $action,
            'legacy_manual_review' => false,
            'history_kind' => $historyKind,
            'inspector' => null,
        ];
    }

    private function actionData(OrderStatusChangeData $data): OrderActionData
    {
        $occurredOn = trim((string) $data->occurredOn);

        return new OrderActionData(
            orderId: $data->orderId,
            expectedVersion: $data->expectedVersion,
            requestId: $data->requestId,
            reasonCode: $data->reasonCode,
            reason: $data->reason,
            actorId: $data->actorId,
            ipAddress: $data->ipAddress,
            occurredOn: $occurredOn === '' ? null : $occurredOn,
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

    private function candidateDate(Order $order, string $from, string $target, ?string $occurredOn): ?string
    {
        if ($from === 'completed' && in_array($target, ['pending', 'cancelled'], true)) {
            return $order->occurred_on?->format('Y-m-d');
        }
        $date = trim((string) $occurredOn);
        if ($date !== '') {
            return $date;
        }

        return $order->occurred_on?->format('Y-m-d');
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

    /**
     * @param  array{action: string|null, legacy_manual_review: bool, history_kind: string|null, inspector: array<string, mixed>|null}  $plan
     * @return array<string, mixed>
     */
    private function legacyResult(string $target, array $plan): array
    {
        $blocker = [
            'code' => 'legacy_completion_manual_review',
            'message_key' => 'order_lifecycle.errors.legacy_completion_manual_review',
            'parameters' => [],
        ];

        return [
            'status' => $target,
            'is_current' => false,
            'allowed' => false,
            'reason_code' => 'legacy_completion_manual_review',
            'action' => null,
            'blockers' => [$blocker],
            'requires_permissions' => [],
            'requires_appointment' => false,
            'requires_evidence' => false,
            'requires_occurred_on' => false,
            'history_kind' => $plan['history_kind'],
            'legacy_inspector' => $this->inspectorSummary($plan['inspector']),
            'summary' => [],
        ];
    }

    /** @return array<string, mixed> */
    private function blockedResult(string $target, string $action, string $code): array
    {
        return [
            'status' => $target,
            'is_current' => false,
            'allowed' => false,
            'reason_code' => $code,
            'action' => $action,
            'blockers' => [[
                'code' => $code,
                'message_key' => 'order_lifecycle.errors.'.$code,
                'parameters' => [],
            ]],
            'requires_permissions' => [],
            'requires_appointment' => false,
            'requires_evidence' => false,
            'requires_occurred_on' => false,
            'history_kind' => null,
            'legacy_inspector' => null,
            'summary' => [],
        ];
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
