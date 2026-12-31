<?php

namespace App\Modules\Order\Presentation\Livewire;

use App\Modules\Order\Application\Data\OrderActionData;
use App\Modules\Order\Application\Data\OrderEvidenceUploadData;
use App\Modules\Order\Application\Data\OrderStatusChangeData;
use App\Modules\Order\Application\Services\OrderManagementWorkspace;
use App\Modules\Order\Application\Services\OrderStatusTransitionService;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DomainException;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Throwable;

/**
 * Order detail page (fifth round).
 *
 * The page renders the order, its items, financial snapshot, reminders and
 * audit trail. Status changes happen in one unified modal driven by
 * OrderStatusTransitionService::panel(); deletion has its own confirmation
 * modal driven by deletePanel(); deleted orders can restore the original
 * completion through restorePanel(). No legacy action list, global blocker
 * aggregation or inline completion panel is rendered any more.
 */
#[Layout('layouts.app')]
class OrderDetail extends Component
{
    use WithFileUploads;

    private const REASON_MAX = 1000;

    private const EVIDENCE_MIMES = 'jpg,jpeg,png,webp,pdf';

    private const EVIDENCE_MAX_KB = 20480;

    public int $orderId = 0;

    /** @var array<string, mixed> */
    public array $orderDetails = [];

    public string $expectedVersion = '';

    public string $requestId = '';

    // --- Unified status transition modal ---------------------------------
    public bool $statusModalOpen = false;

    public string $targetStatus = '';

    public string $reasonCode = '';

    public string $reason = '';

    public string $occurredOn = '';

    public string $selectedAppointmentId = '';

    public string $appointmentArrivedAt = '';

    /** @var array<int, TemporaryUploadedFile> */
    public array $communicationScreenshots = [];

    /** @var array<int, TemporaryUploadedFile> */
    public array $settlementReceipts = [];

    public bool $showEvidenceUpload = false;

    public string $statusTransitionError = '';

    // --- Independent delete confirmation modal ----------------------------
    public bool $deleteModalOpen = false;

    public string $deleteReasonCode = '';

    public string $deleteReason = '';

    public string $deleteError = '';

    // --- Restore original completion modal (deleted orders) ---------------
    public bool $restoreModalOpen = false;

    public string $restoreReasonCode = '';

    public string $restoreReason = '';

    public string $restoreError = '';

    /** @var array<string, mixed>|null */
    private ?array $panelCache = null;

    private ?string $panelCacheKey = null;

    /** @var array<string, mixed>|null */
    private ?array $deletePanelCache = null;

    /** @var array<string, mixed>|null */
    private ?array $restorePanelCache = null;

    public function mount(int $order, OrderManagementWorkspace $workspace): void
    {
        $this->orderId = $order;
        $this->requestId = (string) Str::uuid();
        $this->loadOrder($workspace);
    }

    // ---------------------------------------------------------------------
    // Status modal: open / close / target selection
    // ---------------------------------------------------------------------

    public function openStatusModal(): void
    {
        $this->resetStatusForm();
        $this->statusModalOpen = true;
        Flux::modal('order-status-modal')->show();
    }

    public function closeStatusModal(): void
    {
        $this->resetStatusForm();
        Flux::modal('order-status-modal')->close();
    }

    /**
     * Reset every temporary status field without writing anything. Also used
     * as the modal `@close` hook so X / Escape close leaves no stale state.
     */
    public function resetStatusForm(): void
    {
        $this->statusModalOpen = false;
        $this->targetStatus = '';
        $this->reasonCode = '';
        $this->reason = '';
        $this->occurredOn = '';
        $this->selectedAppointmentId = '';
        $this->appointmentArrivedAt = '';
        $this->communicationScreenshots = [];
        $this->settlementReceipts = [];
        $this->showEvidenceUpload = false;
        $this->statusTransitionError = '';
        $this->resetValidation();
    }

    public function selectTargetStatus(string $status): void
    {
        $this->targetStatus = $status;
        $this->applyTargetSelection();
    }

    /**
     * Fired by `wire:model.live="targetStatus"` or `Livewire::set()`.
     */
    public function updatedTargetStatus(): void
    {
        $this->applyTargetSelection();
    }

    public function updatedOccurredOn(): void
    {
        if (trim($this->targetStatus) === '') {
            return;
        }
        $this->statusTransitionError = '';
        $this->resetValidation(['occurredOn', 'selectedAppointmentId', 'appointmentArrivedAt', 'appointment']);

        $date = trim($this->occurredOn);
        if ($date !== '' && ! $this->isValidDate($date)) {
            $this->addError('occurredOn', __('orders.errors.invalid_date'));

            return;
        }

        $this->forgetPanel();
        $panel = $this->panelFor($this->targetStatus, $date === '' ? null : $date);
        $selected = is_array($panel['selected_target'] ?? null) ? $panel['selected_target'] : null;
        if ($selected === null || ($selected['visible'] ?? false) !== true) {
            return;
        }
        if (($selected['action'] ?? '') === 'restore_completion') {
            // Restoring the original completion always uses the snapshot's
            // original business date; the date is not editable here.
            $expected = $selected['summary']['occurred_on_expected'] ?? null;
            $this->occurredOn = is_string($expected) ? trim($expected) : '';
            $this->forgetPanel();

            return;
        }
        if (($selected['requires_appointment'] ?? false) !== true) {
            return;
        }

        $candidates = is_array($selected['appointment_candidates'] ?? null) ? array_values($selected['appointment_candidates']) : [];
        if ($candidates === []) {
            $this->selectedAppointmentId = '';
            if ($this->appointmentArrivedAt !== '' && $this->arrivalDate($this->appointmentArrivedAt) !== $date) {
                $this->appointmentArrivedAt = '';
            }

            return;
        }

        // Real arrival records exist for the chosen date: link one instead of
        // keeping a manual backfill time.
        $this->appointmentArrivedAt = '';
        $ids = array_map(static fn (array $candidate): string => (string) ($candidate['id'] ?? ''), $candidates);
        if (count($candidates) === 1) {
            $this->selectedAppointmentId = $ids[0];
            $candidateDate = $candidates[0]['occurred_on'] ?? null;
            if (is_string($candidateDate) && $candidateDate !== '' && $this->occurredOn !== $candidateDate) {
                $this->occurredOn = $candidateDate;
            }

            return;
        }
        if (! in_array($this->selectedAppointmentId, $ids, true)) {
            $this->selectedAppointmentId = '';
        }
    }

    public function updatedSelectedAppointmentId(): void
    {
        if (trim($this->targetStatus) === '') {
            return;
        }
        $this->statusTransitionError = '';
        $this->resetValidation(['selectedAppointmentId', 'appointment', 'appointmentArrivedAt', 'occurredOn']);

        $selectedId = trim($this->selectedAppointmentId);
        if ($selectedId === '') {
            return;
        }
        $this->appointmentArrivedAt = '';

        $panel = $this->panelFor($this->targetStatus, $this->currentOccurredOnForPanel());
        $selected = is_array($panel['selected_target'] ?? null) ? $panel['selected_target'] : null;
        if ($selected === null || ($selected['visible'] ?? false) !== true) {
            return;
        }
        $candidates = is_array($selected['appointment_candidates'] ?? null) ? array_values($selected['appointment_candidates']) : [];
        $match = $this->findCandidate($candidates, $selectedId);
        if ($match === null) {
            $this->selectedAppointmentId = '';

            return;
        }
        $candidateDate = $match['occurred_on'] ?? null;
        if (! is_string($candidateDate) || $candidateDate === '' || $this->occurredOn === $candidateDate) {
            return;
        }

        // The candidate list was unfiltered (no business date yet): adopt the
        // candidate's arrival date and re-filter so the panel matches it.
        $this->occurredOn = $candidateDate;
        $this->forgetPanel();
        $filtered = $this->panelFor($this->targetStatus, $candidateDate);
        $filteredSelected = is_array($filtered['selected_target'] ?? null) ? $filtered['selected_target'] : null;
        $filteredCandidates = $filteredSelected !== null && is_array($filteredSelected['appointment_candidates'] ?? null)
            ? array_values($filteredSelected['appointment_candidates'])
            : [];
        if ($this->findCandidate($filteredCandidates, $selectedId) === null) {
            $this->selectedAppointmentId = '';
        }
    }

    public function updatedAppointmentArrivedAt(): void
    {
        if (trim($this->targetStatus) === '') {
            return;
        }
        $this->statusTransitionError = '';
        $this->resetValidation(['appointmentArrivedAt', 'appointment', 'selectedAppointmentId', 'occurredOn', 'reason']);

        $this->selectedAppointmentId = '';
        $value = trim($this->appointmentArrivedAt);
        if ($value === '') {
            return;
        }
        $date = $this->arrivalDate($value);
        if ($date === null) {
            $this->addError('appointmentArrivedAt', __('orders.errors.invalid_date'));

            return;
        }

        if ($this->selectedActionIsRestoreCompletion()) {
            // A backfilled arrival for a snapshot restore must match the
            // snapshot's original business date.
            if ($date !== trim($this->occurredOn)) {
                $this->addError('appointmentArrivedAt', __('orders.errors.occurred_on_arrival_mismatch'));

                return;
            }
            $panel = $this->panelFor($this->targetStatus, $date);
            $selected = is_array($panel['selected_target'] ?? null) ? $panel['selected_target'] : null;
            $candidates = $selected !== null && is_array($selected['appointment_candidates'] ?? null)
                ? array_values($selected['appointment_candidates'])
                : [];
            if ($candidates !== []) {
                // Real arrival records exist for this date: link one instead of
                // keeping a manual backfill time.
                $this->appointmentArrivedAt = '';
                if (count($candidates) === 1) {
                    $this->selectedAppointmentId = (string) ($candidates[0]['id'] ?? '');
                }
            }

            return;
        }

        if ($this->occurredOn !== $date) {
            $this->occurredOn = $date;
            $this->forgetPanel();
        }
        $panel = $this->panelFor($this->targetStatus, $date);
        $selected = is_array($panel['selected_target'] ?? null) ? $panel['selected_target'] : null;
        if ($selected === null || ($selected['visible'] ?? false) !== true) {
            return;
        }
        if (($selected['requires_appointment'] ?? false) !== true) {
            return;
        }
        $candidates = is_array($selected['appointment_candidates'] ?? null) ? array_values($selected['appointment_candidates']) : [];
        if ($candidates === []) {
            return;
        }

        // The chosen arrival date already has real arrival records: prefer
        // linking one over creating another appointment record.
        $this->appointmentArrivedAt = '';
        if (count($candidates) === 1) {
            $this->selectedAppointmentId = (string) ($candidates[0]['id'] ?? '');
            $candidateDate = $candidates[0]['occurred_on'] ?? null;
            if (is_string($candidateDate) && $candidateDate !== '' && $this->occurredOn !== $candidateDate) {
                $this->occurredOn = $candidateDate;
            }

            return;
        }
        $this->selectedAppointmentId = '';
    }

    public function updatedReasonCode(): void
    {
        $this->statusTransitionError = '';
        $this->resetValidation(['reasonCode', 'reason']);
    }

    // ---------------------------------------------------------------------
    // Status modal: submit
    // ---------------------------------------------------------------------

    public function changeOrderStatus(OrderManagementWorkspace $workspace): void
    {
        $this->resetValidation();
        $this->statusTransitionError = '';

        $target = trim($this->targetStatus);
        if ($target === '') {
            $this->addError('targetStatus', __('orders.detail.status_target_required'));

            return;
        }
        if (! in_array($target, OrderStatusTransitionService::STATUSES, true)) {
            $this->addError('targetStatus', __('orders.errors.invalid_status'));

            return;
        }

        $recorded = $workspace->recordedOperationAction($this->orderId, $this->requestId);
        if ($recorded !== null) {
            $this->submitRecordedStatusTransition($workspace, $target);

            return;
        }

        $occurredOn = trim($this->occurredOn);
        $panelDate = $occurredOn !== '' && $this->isValidDate($occurredOn) ? $occurredOn : null;
        $this->forgetPanel();
        $panel = $this->panelFor($target, $panelDate);

        if (($panel['trashed'] ?? false) === true
            || (string) ($panel['current_status'] ?? '') !== (string) ($this->orderDetails['status'] ?? '')) {
            $this->handleStatusStateChanged($workspace);

            return;
        }
        if (($panel['locked'] ?? false) === true) {
            $lockReasons = $this->lockReasons($panel);
            $this->addError('targetStatus', $lockReasons[0] ?? __('settlements.errors.order_in_settlement'));

            return;
        }
        $selected = is_array($panel['selected_target'] ?? null) ? $panel['selected_target'] : null;
        if ($selected === null || ($selected['is_current'] ?? false) === true || ($selected['visible'] ?? false) !== true) {
            $this->addError('targetStatus', __('order_lifecycle.errors.invalid_state'));

            return;
        }
        if (($selected['allowed'] ?? false) !== true) {
            $hard = is_array($selected['hard_blockers'] ?? null) ? array_values($selected['hard_blockers']) : [];
            $message = $this->blockerMessages($hard)[0] ?? __('order_lifecycle.errors.invalid_state');
            $this->addError('targetStatus', $message);
            $this->statusTransitionError = $message;

            return;
        }

        $reasonRequired = ($selected['reason_required'] ?? false) === true;
        $reasonCodes = is_array($selected['reason_codes'] ?? null)
            ? array_values(array_filter($selected['reason_codes'], 'is_string'))
            : [];
        $requiresAppointment = ($selected['requires_appointment'] ?? false) === true;
        $requiresEvidence = ($selected['requires_evidence'] ?? false) === true;
        $evidenceCount = (int) ($selected['evidence_count'] ?? $this->evidenceCount());
        $reasonCode = trim($this->reasonCode);
        $reason = trim($this->reason);
        $arrivedAtRaw = trim($this->appointmentArrivedAt);
        $backfill = $requiresAppointment && $arrivedAtRaw !== '';
        $descriptionRequired = $reasonCode === 'other'
            || ($selected['reason_description_required'] ?? false) === true
            || $backfill;

        // Uploaded files are validated first: an invalid file stops the submit
        // before any manual field error is collected.
        if ($target === 'completed') {
            $this->validate(
                $this->evidenceRules(),
                $this->evidenceMessages(),
                $this->evidenceAttributes(),
            );
        }

        $valid = true;
        if ($reasonRequired) {
            if ($reasonCode === '') {
                $this->addError('reasonCode', __('orders.errors.reason_code_required'));
                $valid = false;
            } elseif (! in_array($reasonCode, $reasonCodes, true)) {
                $this->addError('reasonCode', __('orders.errors.invalid_reason_code'));
                $valid = false;
            }
        } elseif ($reasonCode !== '' && ! in_array($reasonCode, $reasonCodes, true)) {
            $this->addError('reasonCode', __('orders.errors.invalid_reason_code'));
            $valid = false;
        }
        if ($descriptionRequired && $reason === '') {
            $this->addError('reason', __('orders.errors.reason_description_required'));
            $valid = false;
        }
        if (mb_strlen($reason) > self::REASON_MAX) {
            $this->addError('reason', __('orders.errors.reason_too_long'));
            $valid = false;
        }

        $appointmentId = null;
        $arrivedAt = null;
        if ($requiresAppointment) {
            $selectedAppointmentId = trim($this->selectedAppointmentId);
            if ($selectedAppointmentId !== '') {
                if (! ctype_digit($selectedAppointmentId) || (int) $selectedAppointmentId < 1) {
                    $this->addError('selectedAppointmentId', __('order_lifecycle.errors.appointment_missing'));
                    $valid = false;
                } else {
                    $appointmentId = (int) $selectedAppointmentId;
                }
            }
            if ($appointmentId === null) {
                if ($arrivedAtRaw === '') {
                    $this->addError('appointment', __('order_lifecycle.errors.appointment_missing'));
                    $valid = false;
                } else {
                    try {
                        $arrivedAt = CarbonImmutable::parse($arrivedAtRaw, (string) config('app.timezone', 'Asia/Shanghai'));
                    } catch (Throwable) {
                        $this->addError('appointmentArrivedAt', __('orders.errors.invalid_date'));
                        $valid = false;
                    }
                }
            }
        }

        if ($target === 'completed') {
            if (($selected['action'] ?? '') === 'restore_completion') {
                // Restoring the original completion restores the snapshot's
                // original business date; the submitted date must match it.
                $expectedOccurredOn = $selected['summary']['occurred_on_expected'] ?? null;
                if (is_string($expectedOccurredOn) && trim($expectedOccurredOn) !== '') {
                    $occurredOn = trim($expectedOccurredOn);
                }
            }
            if ($occurredOn === '' && $arrivedAt !== null) {
                $occurredOn = $arrivedAt->setTimezone('Asia/Shanghai')->format('Y-m-d');
            }
            if ($occurredOn === '' && $appointmentId !== null) {
                $candidates = is_array($selected['appointment_candidates'] ?? null) ? array_values($selected['appointment_candidates']) : [];
                $match = $this->findCandidate($candidates, (string) $appointmentId);
                $candidateDate = $match['occurred_on'] ?? null;
                if (is_string($candidateDate) && $candidateDate !== '') {
                    $occurredOn = $candidateDate;
                }
            }
            if ($occurredOn === '') {
                $this->addError('occurredOn', __('orders.errors.occurred_on_required'));
                $valid = false;
            } elseif (! $this->isValidDate($occurredOn)) {
                $this->addError('occurredOn', __('orders.errors.invalid_date'));
                $valid = false;
            } elseif ($arrivedAt !== null && $arrivedAt->setTimezone('Asia/Shanghai')->format('Y-m-d') !== $occurredOn) {
                $this->addError('occurredOn', __('orders.errors.occurred_on_arrival_mismatch'));
                $valid = false;
            }

            $uploads = count($this->communicationScreenshots) + count($this->settlementReceipts);
            if ($requiresEvidence && $evidenceCount + $uploads < 1) {
                $this->addError('evidence', __('orders.errors.order_evidence_required'));
                $valid = false;
            }
        } else {
            $occurredOn = '';
        }

        if (! $valid) {
            return;
        }

        $evidence = [];
        if ($target === 'completed' && (count($this->communicationScreenshots) + count($this->settlementReceipts)) > 0) {
            try {
                $evidence = [
                    ...$this->evidence($this->communicationScreenshots, 'communication_screenshot'),
                    ...$this->evidence($this->settlementReceipts, 'settlement_receipt'),
                ];
            } catch (DomainException $exception) {
                $this->addError('evidence', $exception->getMessage());

                return;
            }
        }

        $sendReasonCode = $reasonCode !== '' && in_array($reasonCode, $reasonCodes, true) ? $reasonCode : null;
        $completionTarget = $target === 'completed';

        $data = new OrderStatusChangeData(
            orderId: $this->orderId,
            targetStatus: $target,
            expectedVersion: $this->expectedVersion,
            requestId: $this->requestId,
            reasonCode: $sendReasonCode,
            reason: $reason,
            actorId: $this->actorId(),
            ipAddress: request()->ip(),
            occurredOn: $completionTarget && $occurredOn !== '' ? $occurredOn : null,
            evidence: $completionTarget ? $evidence : [],
            appointmentId: $completionTarget && $requiresAppointment ? $appointmentId : null,
            appointmentArrivedAt: $completionTarget && $requiresAppointment ? $arrivedAt : null,
        );

        try {
            $workspace->changeStatus($data);
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (DomainException $exception) {
            $this->requestId = (string) Str::uuid();
            $this->statusTransitionError = $exception->getMessage();
            Flux::toast(variant: 'danger', text: __('orders.errors.unexpected', ['message' => $exception->getMessage()]));

            return;
        }

        $this->resetStatusForm();
        $this->requestId = (string) Str::uuid();
        $loaded = $this->refreshAfterMutation($workspace);
        Flux::toast(variant: 'success', text: __('orders.messages.status_changed'));
        Flux::modal('order-status-modal')->close();
        if (! $loaded) {
            $this->redirectRoute('orders.index', navigate: true);
        }
    }

    // ---------------------------------------------------------------------
    // Delete modal
    // ---------------------------------------------------------------------

    public function openDeleteModal(): void
    {
        $this->resetDeleteForm();
        if (($this->orderDetails['deleted_at'] ?? null) !== null || ($this->orderDetails['can_delete'] ?? false) !== true) {
            return;
        }
        $panel = $this->deletePanelFor();
        if (($panel['visible'] ?? false) !== true || ($panel['locked'] ?? false) === true) {
            return;
        }
        $this->deleteModalOpen = true;
        Flux::modal('delete-order-modal')->show();
    }

    public function closeDeleteModal(): void
    {
        $this->resetDeleteForm();
        Flux::modal('delete-order-modal')->close();
    }

    public function resetDeleteForm(): void
    {
        $this->deleteModalOpen = false;
        $this->deleteReasonCode = '';
        $this->deleteReason = '';
        $this->deleteError = '';
        $this->resetValidation();
    }

    public function updatedDeleteReasonCode(): void
    {
        $this->deleteError = '';
        $this->resetValidation(['deleteReasonCode', 'deleteReason']);
    }

    public function deleteOrder(OrderManagementWorkspace $workspace): void
    {
        $this->resetValidation();
        $this->deleteError = '';

        $recorded = $workspace->recordedOperationAction($this->orderId, $this->requestId);
        if ($recorded !== null) {
            $deleteAction = match ($recorded) {
                'deleted' => 'soft_delete',
                'delete_with_effects' => 'delete_with_effects',
                default => null,
            };
            if ($deleteAction === null) {
                $this->requestId = (string) Str::uuid();
                $this->deleteError = __('order_lifecycle.errors.idempotency_conflict');
                Flux::toast(variant: 'danger', text: __('orders.errors.unexpected', ['message' => $this->deleteError]));

                return;
            }
            $code = trim($this->deleteReasonCode);
            $data = new OrderActionData(
                orderId: $this->orderId,
                expectedVersion: $this->expectedVersion,
                requestId: $this->requestId,
                reasonCode: $code === '' ? null : $code,
                reason: trim($this->deleteReason),
                actorId: $this->actorId(),
                ipAddress: request()->ip(),
            );

            try {
                $workspace->deleteOrder($data);
            } catch (AuthorizationException $exception) {
                throw $exception;
            } catch (DomainException $exception) {
                $this->requestId = (string) Str::uuid();
                $this->deleteError = $exception->getMessage();
                Flux::toast(variant: 'danger', text: __('orders.errors.unexpected', ['message' => $exception->getMessage()]));

                return;
            }

            $this->afterDeleteSuccess($workspace, $deleteAction);

            return;
        }

        if (($this->orderDetails['deleted_at'] ?? null) !== null || ($this->orderDetails['can_delete'] ?? false) !== true) {
            $this->deleteError = __('orders.detail.action_unavailable');

            return;
        }

        $panel = $this->deletePanelFor();
        $staleStatus = is_string($panel['before_status'] ?? null)
            && $panel['before_status'] !== (string) ($this->orderDetails['status'] ?? '');
        if (($panel['state_changed'] ?? false) === true || ($panel['trashed'] ?? false) === true || $staleStatus) {
            $this->handleDeleteStateChanged($workspace);

            return;
        }
        if (($panel['visible'] ?? false) !== true || ($panel['locked'] ?? false) === true) {
            $this->deleteError = __('orders.detail.action_unavailable');

            return;
        }
        if (($panel['allowed'] ?? false) !== true) {
            $hard = is_array($panel['hard_blockers'] ?? null) ? array_values($panel['hard_blockers']) : [];
            $message = $this->blockerMessages($hard)[0] ?? __('order_lifecycle.errors.invalid_state');
            $this->deleteError = $message;
            $this->addError('delete', $message);

            return;
        }

        $reasonCodes = is_array($panel['reason_codes'] ?? null)
            ? array_values(array_filter($panel['reason_codes'], 'is_string'))
            : [];
        $code = trim($this->deleteReasonCode);
        $reason = trim($this->deleteReason);
        $reasonRequired = ($panel['reason_required'] ?? false) === true;
        $descriptionRequired = $code === 'other' || ($panel['reason_description_required'] ?? false) === true;
        $deleteAction = (string) ($panel['action'] ?? 'delete_with_effects');

        $valid = true;
        if ($reasonRequired && $code === '') {
            $this->addError('deleteReasonCode', __('orders.errors.reason_code_required'));
            $valid = false;
        } elseif ($code !== '' && ! in_array($code, $reasonCodes, true)) {
            $this->addError('deleteReasonCode', __('orders.errors.invalid_reason_code'));
            $valid = false;
        }
        if ($descriptionRequired && $reason === '') {
            $this->addError('deleteReason', __('orders.errors.reason_description_required'));
            $valid = false;
        }
        if (mb_strlen($reason) > self::REASON_MAX) {
            $this->addError('deleteReason', __('orders.errors.reason_too_long'));
            $valid = false;
        }
        if (! $valid) {
            return;
        }

        $data = new OrderActionData(
            orderId: $this->orderId,
            expectedVersion: $this->expectedVersion,
            requestId: $this->requestId,
            reasonCode: $code === '' ? null : $code,
            reason: $reason,
            actorId: $this->actorId(),
            ipAddress: request()->ip(),
        );

        try {
            $workspace->deleteOrder($data);
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (DomainException $exception) {
            $this->requestId = (string) Str::uuid();
            $this->deleteError = $exception->getMessage();
            Flux::toast(variant: 'danger', text: __('orders.errors.unexpected', ['message' => $exception->getMessage()]));

            return;
        }

        $this->afterDeleteSuccess($workspace, $deleteAction);
    }

    // ---------------------------------------------------------------------
    // Deleted orders: restore order / restore original completion
    // ---------------------------------------------------------------------

    public function restoreOrder(OrderManagementWorkspace $workspace): void
    {
        $this->resetValidation();
        $recorded = $workspace->recordedOperationAction($this->orderId, $this->requestId);
        if ($recorded === null
            && (($this->orderDetails['deleted_at'] ?? null) === null || ($this->orderDetails['can_restore'] ?? false) !== true)) {
            Flux::toast(variant: 'danger', text: __('orders.detail.action_unavailable'));

            return;
        }

        try {
            $workspace->restore(
                $this->orderId,
                $this->actorId(),
                request()->ip(),
                $this->expectedVersion === '' ? null : $this->expectedVersion,
                $this->requestId,
            );
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (DomainException $exception) {
            $this->requestId = (string) Str::uuid();
            Flux::toast(variant: 'danger', text: __('orders.errors.unexpected', ['message' => $exception->getMessage()]));

            return;
        }

        $this->requestId = (string) Str::uuid();
        $loaded = $this->refreshAfterMutation($workspace);
        if ($loaded && ($this->orderDetails['deleted_at'] ?? null) !== null) {
            Flux::toast(variant: 'danger', text: $this->stateChangedMessage());
        } else {
            Flux::toast(variant: 'success', text: __('orders.messages.restored'));
        }
        if (! $loaded) {
            $this->redirectRoute('orders.index', navigate: true);
        }
    }

    public function openRestoreModal(): void
    {
        $this->resetRestoreForm();
        if (($this->orderDetails['deleted_at'] ?? null) === null || ($this->orderDetails['can_restore'] ?? false) !== true) {
            return;
        }
        $panel = $this->restorePanelFor();
        if (($panel['available'] ?? false) !== true || ($panel['visible'] ?? false) !== true) {
            return;
        }
        $this->restoreModalOpen = true;
        Flux::modal('restore-completion-modal')->show();
    }

    public function closeRestoreModal(): void
    {
        $this->resetRestoreForm();
        Flux::modal('restore-completion-modal')->close();
    }

    public function resetRestoreForm(): void
    {
        $this->restoreModalOpen = false;
        $this->restoreReasonCode = '';
        $this->restoreReason = '';
        $this->restoreError = '';
        $this->resetValidation();
    }

    public function updatedRestoreReasonCode(): void
    {
        $this->restoreError = '';
        $this->resetValidation(['restoreReasonCode', 'restoreReason']);
    }

    public function restoreOriginal(OrderManagementWorkspace $workspace): void
    {
        $this->resetValidation();
        $this->restoreError = '';

        $recorded = $workspace->recordedOperationAction($this->orderId, $this->requestId);
        if ($recorded !== null) {
            $this->submitRecordedRestoreOriginal($workspace);

            return;
        }

        if (($this->orderDetails['deleted_at'] ?? null) === null || ($this->orderDetails['can_restore'] ?? false) !== true) {
            $this->restoreError = __('orders.detail.action_unavailable');

            return;
        }

        $panel = $this->restorePanelFor();
        if (($panel['state_changed'] ?? false) === true) {
            $this->handleRestoreStateChanged($workspace);

            return;
        }
        if (($panel['available'] ?? false) !== true || ($panel['visible'] ?? false) !== true) {
            $this->restoreError = __('orders.detail.action_unavailable');

            return;
        }
        if (($panel['locked'] ?? false) === true) {
            $lockReasons = $this->lockReasons($panel);
            $this->restoreError = $lockReasons[0] ?? __('settlements.errors.order_in_settlement');

            return;
        }
        if (($panel['allowed'] ?? false) !== true) {
            $hard = is_array($panel['hard_blockers'] ?? null) ? array_values($panel['hard_blockers']) : [];
            $message = $this->blockerMessages($hard)[0] ?? __('order_lifecycle.errors.invalid_state');
            $this->restoreError = $message;
            $this->addError('restore', $message);

            return;
        }

        $reasonCodes = is_array($panel['reason_codes'] ?? null)
            ? array_values(array_filter($panel['reason_codes'], 'is_string'))
            : [];
        $code = trim($this->restoreReasonCode);
        $reason = trim($this->restoreReason);
        $descriptionRequired = $code === 'other' || ($panel['reason_description_required'] ?? false) === true;

        $valid = true;
        if ($code === '') {
            $this->addError('restoreReasonCode', __('orders.errors.reason_code_required'));
            $valid = false;
        } elseif (! in_array($code, $reasonCodes, true)) {
            $this->addError('restoreReasonCode', __('orders.errors.invalid_reason_code'));
            $valid = false;
        }
        if ($descriptionRequired && $reason === '') {
            $this->addError('restoreReason', __('orders.errors.reason_description_required'));
            $valid = false;
        }
        if (mb_strlen($reason) > self::REASON_MAX) {
            $this->addError('restoreReason', __('orders.errors.reason_too_long'));
            $valid = false;
        }
        if (! $valid) {
            return;
        }

        $data = new OrderActionData(
            orderId: $this->orderId,
            expectedVersion: $this->expectedVersion,
            requestId: $this->requestId,
            reasonCode: $code,
            reason: $reason,
            actorId: $this->actorId(),
            ipAddress: request()->ip(),
        );

        try {
            $workspace->restoreCompletion($data);
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (DomainException $exception) {
            $this->requestId = (string) Str::uuid();
            $this->restoreError = $exception->getMessage();
            Flux::toast(variant: 'danger', text: __('orders.errors.unexpected', ['message' => $exception->getMessage()]));

            return;
        }

        $this->resetRestoreForm();
        $this->requestId = (string) Str::uuid();
        $loaded = $this->refreshAfterMutation($workspace);
        Flux::toast(variant: 'success', text: __('orders.messages.restored_original'));
        Flux::modal('restore-completion-modal')->close();
        if (! $loaded) {
            $this->redirectRoute('orders.index', navigate: true);
        }
    }

    /**
     * Replay path for a recorded restore-original request: the order may
     * already be active again, so the restore panel precheck is skipped and
     * the gateway validates the stored action, payload hash, actor and permissions.
     */
    private function submitRecordedRestoreOriginal(OrderManagementWorkspace $workspace): void
    {
        $code = trim($this->restoreReasonCode);
        $data = new OrderActionData(
            orderId: $this->orderId,
            expectedVersion: $this->expectedVersion,
            requestId: $this->requestId,
            reasonCode: $code === '' ? null : $code,
            reason: trim($this->restoreReason),
            actorId: $this->actorId(),
            ipAddress: request()->ip(),
        );

        try {
            $workspace->restoreCompletion($data);
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (DomainException $exception) {
            $this->requestId = (string) Str::uuid();
            $this->restoreError = $exception->getMessage();
            Flux::toast(variant: 'danger', text: __('orders.errors.unexpected', ['message' => $exception->getMessage()]));

            return;
        }

        $this->resetRestoreForm();
        $this->requestId = (string) Str::uuid();
        $loaded = $this->refreshAfterMutation($workspace);
        $restoredCompleted = $loaded
            && ($this->orderDetails['deleted_at'] ?? null) === null
            && (string) ($this->orderDetails['status'] ?? '') === 'completed';
        if ($loaded && ! $restoredCompleted) {
            $this->restoreError = $this->stateChangedMessage();
            Flux::toast(variant: 'danger', text: $this->restoreError);
        } else {
            Flux::toast(variant: 'success', text: __('orders.messages.restored_original'));
        }
        Flux::modal('restore-completion-modal')->close();
        if (! $loaded) {
            $this->redirectRoute('orders.index', navigate: true);
        }
    }

    /**
     * Replay path for a recorded status transition request: skip panel and
     * form prechecks, let the service/gateway validate the recorded action,
     * target, payload, actor and permissions, then verify the final state.
     */
    private function submitRecordedStatusTransition(OrderManagementWorkspace $workspace, string $target): void
    {
        $evidence = [];
        if ($target === 'completed' && (count($this->communicationScreenshots) + count($this->settlementReceipts)) > 0) {
            try {
                $evidence = [
                    ...$this->evidence($this->communicationScreenshots, 'communication_screenshot'),
                    ...$this->evidence($this->settlementReceipts, 'settlement_receipt'),
                ];
            } catch (DomainException $exception) {
                $this->statusTransitionError = $exception->getMessage();
                Flux::toast(variant: 'danger', text: __('orders.errors.unexpected', ['message' => $exception->getMessage()]));

                return;
            }
        }
        $arrivedAt = null;
        $arrivedRaw = trim($this->appointmentArrivedAt);
        if ($target === 'completed' && $arrivedRaw !== '') {
            try {
                $arrivedAt = CarbonImmutable::parse($arrivedRaw, (string) config('app.timezone', 'Asia/Shanghai'));
            } catch (Throwable) {
                $arrivedAt = null;
            }
        }
        $reasonCode = trim($this->reasonCode);
        $occurredOn = trim($this->occurredOn);
        $selectedAppointment = trim($this->selectedAppointmentId);
        $data = new OrderStatusChangeData(
            orderId: $this->orderId,
            targetStatus: $target,
            expectedVersion: $this->expectedVersion,
            requestId: $this->requestId,
            reasonCode: $reasonCode === '' ? null : $reasonCode,
            reason: trim($this->reason),
            actorId: $this->actorId(),
            ipAddress: request()->ip(),
            occurredOn: $target === 'completed' && $occurredOn !== '' ? $occurredOn : null,
            evidence: $target === 'completed' ? $evidence : [],
            appointmentId: $target === 'completed' && ctype_digit($selectedAppointment) ? (int) $selectedAppointment : null,
            appointmentArrivedAt: $target === 'completed' ? $arrivedAt : null,
        );

        try {
            $workspace->changeStatus($data);
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (DomainException $exception) {
            $this->requestId = (string) Str::uuid();
            $message = $exception->getMessage();
            if ($message === $this->stateChangedMessage()) {
                $this->resetStatusForm();
                $this->statusTransitionError = $message;
                Flux::toast(variant: 'danger', text: $message);
                Flux::modal('order-status-modal')->close();

                return;
            }
            $this->statusTransitionError = $message;
            Flux::toast(variant: 'danger', text: __('orders.errors.unexpected', ['message' => $message]));

            return;
        }

        $this->resetStatusForm();
        $this->requestId = (string) Str::uuid();
        $loaded = $this->refreshAfterMutation($workspace);
        $reached = $loaded
            && ($this->orderDetails['deleted_at'] ?? null) === null
            && (string) ($this->orderDetails['status'] ?? '') === $target;
        if ($loaded && ! $reached) {
            $this->statusTransitionError = $this->stateChangedMessage();
            Flux::toast(variant: 'danger', text: $this->statusTransitionError);
        } else {
            Flux::toast(variant: 'success', text: __('orders.messages.status_changed'));
        }
        Flux::modal('order-status-modal')->close();
        if (! $loaded) {
            $this->redirectRoute('orders.index', navigate: true);
        }
    }

    // ---------------------------------------------------------------------
    // Render
    // ---------------------------------------------------------------------

    public function render(): View
    {
        $order = $this->orderDetails;
        $deleted = ($order['deleted_at'] ?? null) !== null;
        $status = (string) ($order['status'] ?? 'pending');
        $statusTone = match ($status) {
            'completed' => 'tone-green',
            'cancelled' => 'tone-red',
            default => 'tone-amber',
        };

        $statusPanel = $this->panelFor(
            $this->targetStatus !== '' ? $this->targetStatus : null,
            $this->currentOccurredOnForPanel(),
        );
        $locked = ($statusPanel['locked'] ?? false) === true;
        $stalePage = ! $deleted && ($statusPanel['trashed'] ?? false) === true;
        $canEdit = ! $deleted && ! $stalePage && ! $locked && (bool) ($order['can_edit'] ?? false);
        $canChangeStatus = ! $deleted && ! $stalePage && ($statusPanel['can_change_status'] ?? false) === true;
        $canDelete = ! $deleted && ! $stalePage && (bool) ($order['can_delete'] ?? false);
        $canRestore = $deleted && (bool) ($order['can_restore'] ?? false);

        $deletePanel = $canDelete && ! $locked ? $this->deletePanelFor() : [];
        $deleteVisible = $canDelete && ! $locked && (($deletePanel['visible'] ?? false) === true);

        $restorePanel = $canRestore ? $this->restorePanelFor() : [];
        $restoreOriginalVisible = $canRestore
            && (($restorePanel['available'] ?? false) === true)
            && (($restorePanel['visible'] ?? false) === true);

        $moreMenuVisible = $deleteVisible || $canRestore;

        // --- Status modal view data --------------------------------------
        $statusSelected = $deleted ? null : (is_array($statusPanel['selected_target'] ?? null) ? $statusPanel['selected_target'] : null);
        if ($statusSelected !== null && (($statusSelected['visible'] ?? false) !== true || ($statusSelected['is_current'] ?? false) === true)) {
            $statusSelected = null;
        }
        $statusBodyVisible = $this->statusModalOpen
            || $statusSelected !== null
            || $this->statusTransitionError !== ''
            || $this->getErrorBag()->has('targetStatus');
        if ($stalePage) {
            $statusBodyVisible = false;
        }
        $statusVisibleKeys = $deleted || $locked
            ? []
            : (is_array($statusPanel['visible_targets'] ?? null) ? array_values(array_filter($statusPanel['visible_targets'], 'is_string')) : []);
        $statusTargets = is_array($statusPanel['targets'] ?? null) ? $statusPanel['targets'] : [];
        $statusTargetCards = [];
        foreach ($statusVisibleKeys as $targetKey) {
            $info = is_array($statusTargets[$targetKey] ?? null) ? $statusTargets[$targetKey] : [];
            $statusTargetCards[] = [
                'status' => $targetKey,
                'label' => $this->statusLabel($targetKey),
                'action_label' => $this->targetActionLabel($info),
                'tone' => match ($targetKey) {
                    'completed' => 'tone-green',
                    'cancelled' => 'tone-red',
                    default => 'tone-amber',
                },
            ];
        }
        $statusSelectedLabel = $statusSelected !== null ? $this->statusLabel((string) ($statusSelected['status'] ?? '')) : '';
        $statusSelectedTone = match ((string) ($statusSelected['status'] ?? '')) {
            'completed' => 'tone-green',
            'cancelled' => 'tone-red',
            default => 'tone-amber',
        };
        $statusActionLabel = $statusSelected !== null ? $this->targetActionLabel($statusSelected) : '';
        $statusAllowed = $statusSelected !== null && ($statusSelected['allowed'] ?? false) === true;
        $statusRequiresAppointment = $statusSelected !== null && ($statusSelected['requires_appointment'] ?? false) === true;
        $statusBackfillMode = $statusRequiresAppointment && trim($this->appointmentArrivedAt) !== '';
        $statusReasonRequired = $statusSelected !== null && ($statusSelected['reason_required'] ?? false) === true;
        $statusReasonCodes = $statusSelected !== null && is_array($statusSelected['reason_codes'] ?? null)
            ? array_values(array_filter($statusSelected['reason_codes'], 'is_string'))
            : [];
        $statusFinancialCorrection = $statusSelected !== null && ($statusSelected['financial_correction'] ?? false) === true;
        $statusDescriptionRequired = $statusReasonRequired || $statusBackfillMode
            ? (trim($this->reasonCode) === 'other' || $statusFinancialCorrection || $statusBackfillMode)
            : false;
        $statusReasonVisible = $statusSelected !== null && ($statusReasonRequired || $statusBackfillMode);
        $statusReasonLabel = $statusReasonRequired ? __('orders.fields.reason') : __('orders.detail.status_backfill_reason_label');
        $statusHardBlockers = $statusSelected !== null && ! $statusAllowed
            ? $this->blockerMessages(is_array($statusSelected['hard_blockers'] ?? null) ? $statusSelected['hard_blockers'] : [])
            : [];
        $statusLegacyInspector = $statusSelected !== null && is_array($statusSelected['legacy_inspector'] ?? null)
            ? $this->legacyInspectorView($statusSelected['legacy_inspector'])
            : null;
        $statusImpact = $statusSelected !== null && is_array($statusSelected['impact'] ?? null)
            ? array_values($statusSelected['impact'])
            : [];
        $statusAppointmentCandidates = $statusSelected !== null && is_array($statusSelected['appointment_candidates'] ?? null)
            ? array_values($statusSelected['appointment_candidates'])
            : [];
        $statusCurrentAppointment = is_array($statusPanel['current_appointment'] ?? null) ? $statusPanel['current_appointment'] : null;
        $statusEvidenceCount = $statusSelected !== null ? (int) ($statusSelected['evidence_count'] ?? $this->evidenceCount()) : $this->evidenceCount();
        $statusRequiresEvidence = $statusSelected !== null && ($statusSelected['requires_evidence'] ?? false) === true;
        $statusCanUploadEvidence = $statusSelected !== null && ($statusSelected['can_upload_evidence'] ?? false) === true;
        $statusEvidencePanelVisible = $statusSelected !== null
            && $statusCanUploadEvidence
            && ($this->showEvidenceUpload || $statusRequiresEvidence);
        $statusEvidenceToggleVisible = $statusSelected !== null
            && $statusCanUploadEvidence
            && ! $statusRequiresEvidence
            && $statusEvidenceCount > 0;
        $statusRequiresOccurredOn = $statusSelected !== null && (($statusSelected['status'] ?? '') === 'completed');
        $statusOccurredOnLocked = $statusSelected !== null && ($statusSelected['action'] ?? '') === 'restore_completion';

        // --- Delete modal view data --------------------------------------
        $deleteAllowed = ($deletePanel['allowed'] ?? false) === true;
        $deleteAction = is_string($deletePanel['action'] ?? null) ? $deletePanel['action'] : null;
        $deleteActionLabel = $deleteAction === 'soft_delete'
            ? __('orders.actions.soft_delete')
            : __('orders.actions.delete_with_effects');
        $deleteDescription = $deleteAction === 'soft_delete'
            ? __('orders.detail.delete_modal_soft_description')
            : __('orders.detail.delete_modal_description');
        $deleteDirectCommissionAffected = ($deletePanel['direct_commission_affected'] ?? false) === true;
        $deleteHardBlockers = $this->blockerMessages(is_array($deletePanel['hard_blockers'] ?? null) ? $deletePanel['hard_blockers'] : []);
        $deleteImpact = is_array($deletePanel['impact'] ?? null) ? array_values($deletePanel['impact']) : [];
        $deleteReasonCodes = is_array($deletePanel['reason_codes'] ?? null)
            ? array_values(array_filter($deletePanel['reason_codes'], 'is_string'))
            : [];
        $deleteRecoveryHint = ($deletePanel['requires_recovery_appointment'] ?? false) === true;
        $deleteDescriptionRequired = trim($this->deleteReasonCode) === 'other' || ($deletePanel['reason_description_required'] ?? false) === true;

        // --- Restore original modal view data -----------------------------
        $restoreAllowed = ($restorePanel['allowed'] ?? false) === true;
        $restoreDirectCommissionAffected = ($restorePanel['direct_commission_affected'] ?? false) === true;
        $restoreHardBlockers = $this->blockerMessages(is_array($restorePanel['hard_blockers'] ?? null) ? $restorePanel['hard_blockers'] : []);
        $restoreImpact = is_array($restorePanel['impact'] ?? null) ? array_values($restorePanel['impact']) : [];
        $restoreReasonCodes = is_array($restorePanel['reason_codes'] ?? null)
            ? array_values(array_filter($restorePanel['reason_codes'], 'is_string'))
            : [];
        $restoreDescriptionRequired = trim($this->restoreReasonCode) === 'other' || ($restorePanel['reason_description_required'] ?? false) === true;
        $statusDirectCommissionAffected = $statusSelected !== null && ($statusSelected['direct_commission_affected'] ?? false) === true;

        // --- Header / info view data --------------------------------------
        $financial = is_array($order['financial'] ?? null) ? $order['financial'] : [];
        $corrections = is_array($financial['corrections'] ?? null) ? array_values($financial['corrections']) : [];
        $settlementState = is_array($order['settlement_state'] ?? null) ? $order['settlement_state'] : [];
        $settlementLabel = '';
        if (isset($settlementState['label_key']) && is_string($settlementState['label_key'])) {
            $settlementLabel = Lang::has($settlementState['label_key'])
                ? (string) __($settlementState['label_key'])
                : (string) __('orders.detail.settlement_na');
        }
        $settlementTone = match ((string) ($settlementState['tone'] ?? 'zinc')) {
            'amber' => 'tone-amber',
            'green' => 'tone-green',
            'red' => 'tone-red',
            'blue' => 'tone-blue',
            default => 'tone-gray',
        };
        $settlementDetail = isset($settlementState['detail']) && is_string($settlementState['detail']) ? $settlementState['detail'] : '';
        $precision = (string) ($order['completion_precision'] ?? 'date');
        $precisionLabel = $precision === 'datetime'
            ? (string) __('orders.detail.precision_datetime')
            : (string) __('orders.detail.precision_date');
        $ownerId = $order['customer']['owner_id'] ?? null;
        $ownerName = isset($order['owner_name']) && is_string($order['owner_name']) ? trim($order['owner_name']) : '';
        $ownerLabel = $ownerName !== ''
            ? $ownerName
            : (is_int($ownerId) || is_string($ownerId)
                ? (string) __('orders.detail.owner_ref', ['id' => (int) $ownerId])
                : (string) __('orders.detail.owner_unassigned'));
        $items = is_array($order['items'] ?? null) ? array_values($order['items']) : [];
        $evidenceCount = $this->evidenceCount();

        return view('livewire.orders.order-detail', [
            'order' => $order,
            'deleted' => $deleted,
            'status' => $status,
            'statusLabel' => $this->statusLabel($status),
            'statusTone' => $statusTone,
            'financial' => $financial,
            'corrections' => $corrections,
            'settlementLabel' => $settlementLabel,
            'settlementTone' => $settlementTone,
            'settlementDetail' => $settlementDetail,
            'settlementKey' => (string) ($settlementState['key'] ?? ''),
            'ownerLabel' => $ownerLabel,
            'precisionLabel' => $precisionLabel,
            'items' => $items,
            'evidenceCount' => $evidenceCount,
            'canEdit' => $canEdit,
            'canChangeStatus' => $canChangeStatus,
            'canDelete' => $canDelete,
            'canRestore' => $canRestore,
            'canUploadEvidence' => (bool) ($order['can_upload_evidence'] ?? false),
            'locked' => $locked,
            'lockReasons' => $locked ? $this->lockReasons($statusPanel) : [],
            'stalePage' => $stalePage,
            'moreMenuVisible' => $moreMenuVisible,
            'deleteVisible' => $deleteVisible,
            'deleteAllowed' => $deleteAllowed,
            'deleteActionLabel' => $deleteActionLabel,
            'deleteDescription' => $deleteDescription,
            'deleteDirectCommissionAffected' => $deleteDirectCommissionAffected,
            'deleteHardBlockers' => $deleteHardBlockers,
            'deleteImpact' => $deleteImpact,
            'deleteReasonCodes' => $deleteReasonCodes,
            'deleteRecoveryHint' => $deleteRecoveryHint,
            'deleteDescriptionRequired' => $deleteDescriptionRequired,
            'restoreOriginalVisible' => $restoreOriginalVisible,
            'restoreAllowed' => $restoreAllowed,
            'restoreDirectCommissionAffected' => $restoreDirectCommissionAffected,
            'restoreHardBlockers' => $restoreHardBlockers,
            'restoreImpact' => $restoreImpact,
            'restoreReasonCodes' => $restoreReasonCodes,
            'restoreDescriptionRequired' => $restoreDescriptionRequired,
            'statusBodyVisible' => $statusBodyVisible,
            'statusLocked' => $locked,
            'statusTarget' => $statusSelected,
            'statusTargetCards' => $statusTargetCards,
            'statusSelectedLabel' => $statusSelectedLabel,
            'statusSelectedTone' => $statusSelectedTone,
            'statusActionLabel' => $statusActionLabel,
            'statusAllowed' => $statusAllowed,
            'statusDirectCommissionAffected' => $statusDirectCommissionAffected,
            'statusReasonRequired' => $statusReasonRequired,
            'statusReasonCodes' => $statusReasonCodes,
            'statusReasonVisible' => $statusReasonVisible,
            'statusReasonLabel' => $statusReasonLabel,
            'statusReasonMandatory' => $statusDescriptionRequired,
            'statusBackfillMode' => $statusBackfillMode,
            'statusHardBlockers' => $statusHardBlockers,
            'statusLegacyInspector' => $statusLegacyInspector,
            'statusImpact' => $statusImpact,
            'statusRequiresAppointment' => $statusRequiresAppointment,
            'statusAppointmentCandidates' => $statusAppointmentCandidates,
            'statusCurrentAppointment' => $statusCurrentAppointment,
            'statusRequiresOccurredOn' => $statusRequiresOccurredOn,
            'statusOccurredOnLocked' => $statusOccurredOnLocked,
            'statusEvidenceCount' => $statusEvidenceCount,
            'statusRequiresEvidence' => $statusRequiresEvidence,
            'statusCanUploadEvidence' => $statusCanUploadEvidence,
            'statusEvidencePanelVisible' => $statusEvidencePanelVisible,
            'statusEvidenceToggleVisible' => $statusEvidenceToggleVisible,
        ])->title(__('orders.detail_title'));
    }

    // ---------------------------------------------------------------------
    // Target selection helpers
    // ---------------------------------------------------------------------

    /**
     * Reset target-specific temporary state and initialise the fields from the
     * freshly selected target. Called for both card clicks and model updates.
     */
    private function applyTargetSelection(): void
    {
        $this->resetValidation();
        $this->statusTransitionError = '';
        $this->reasonCode = '';
        $this->reason = '';
        $this->occurredOn = '';
        $this->selectedAppointmentId = '';
        $this->appointmentArrivedAt = '';
        $this->communicationScreenshots = [];
        $this->settlementReceipts = [];
        $this->showEvidenceUpload = false;

        $target = trim($this->targetStatus);
        if ($target === '') {
            $this->forgetPanel();

            return;
        }
        if (! in_array($target, OrderStatusTransitionService::STATUSES, true)) {
            $this->targetStatus = '';
            $this->forgetPanel();

            return;
        }

        $this->forgetPanel();
        $orderDate = $this->orderOccurredOn();
        if ($orderDate !== '' && ! $this->isValidDate($orderDate)) {
            $orderDate = '';
        }
        $panel = $this->panelFor($target, $orderDate === '' ? null : $orderDate);
        $selected = is_array($panel['selected_target'] ?? null) ? $panel['selected_target'] : null;
        $visibleTargets = is_array($panel['visible_targets'] ?? null) ? $panel['visible_targets'] : [];
        if ($selected === null
            || ($selected['visible'] ?? false) !== true
            || ($selected['is_current'] ?? false) === true
            || ! in_array($target, $visibleTargets, true)) {
            $this->targetStatus = '';
            $this->forgetPanel();

            return;
        }

        $expected = $selected['summary']['occurred_on_expected'] ?? null;
        $expected = is_string($expected) ? trim($expected) : '';
        if ($expected !== '' && ! $this->isValidDate($expected)) {
            $expected = '';
        }
        $initialDate = $expected !== '' ? $expected : $orderDate;
        $requiresAppointment = ($selected['requires_appointment'] ?? false) === true;

        // The panel evaluated candidates for `order.occurred_on ?? expected`.
        // When the prefill comes from a different date, re-evaluate once for
        // that date so candidate matching follows the prefilled business date.
        $effectiveCandidateDate = $orderDate !== '' ? $orderDate : $expected;
        if ($requiresAppointment && $initialDate !== '' && $initialDate !== $effectiveCandidateDate) {
            $panel = $this->panelFor($target, $initialDate);
            $selected = is_array($panel['selected_target'] ?? null) ? $panel['selected_target'] : null;
            if ($selected === null || ($selected['visible'] ?? false) !== true) {
                $this->targetStatus = '';
                $this->forgetPanel();

                return;
            }
            $this->rememberPanel($target, $initialDate, $panel);
        } else {
            $this->rememberPanel($target, $initialDate, $panel);
        }

        $this->occurredOn = $initialDate;
        if (! $requiresAppointment) {
            return;
        }

        $candidates = is_array($selected['appointment_candidates'] ?? null) ? array_values($selected['appointment_candidates']) : [];
        if (count($candidates) !== 1) {
            return;
        }
        $this->selectedAppointmentId = (string) ($candidates[0]['id'] ?? '');
        $candidateDate = $candidates[0]['occurred_on'] ?? null;
        if ($this->occurredOn === '' && is_string($candidateDate) && $candidateDate !== '') {
            $this->occurredOn = $candidateDate;
            $this->rememberPanel($target, $candidateDate, $panel);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $candidates
     * @return array<string, mixed>|null
     */
    private function findCandidate(array $candidates, string $selectedId): ?array
    {
        foreach ($candidates as $candidate) {
            if ((string) ($candidate['id'] ?? '') === $selectedId) {
                return $candidate;
            }
        }

        return null;
    }

    // ---------------------------------------------------------------------
    // Panel / cache helpers
    // ---------------------------------------------------------------------

    private function stateChangedMessage(): string
    {
        return (string) __('orders.detail.state_changed_refresh_required');
    }

    private function afterDeleteSuccess(OrderManagementWorkspace $workspace, string $deleteAction): void
    {
        $this->resetDeleteForm();
        $this->requestId = (string) Str::uuid();
        $loaded = $this->refreshAfterMutation($workspace);
        $isDeletedNow = $loaded && ($this->orderDetails['deleted_at'] ?? null) !== null;
        if (! $loaded || $isDeletedNow) {
            Flux::toast(variant: 'success', text: $deleteAction === 'soft_delete'
                ? __('orders.messages.soft_deleted')
                : __('orders.messages.deleted_with_effects'));
        } else {
            $this->deleteError = $this->stateChangedMessage();
            Flux::toast(variant: 'danger', text: $this->deleteError);
        }
        Flux::modal('delete-order-modal')->close();
        if (! $loaded) {
            $this->redirectRoute('orders.index', navigate: true);
        }
    }

    private function handleDeleteStateChanged(OrderManagementWorkspace $workspace): void
    {
        $this->resetDeleteForm();
        $this->requestId = (string) Str::uuid();
        $message = $this->stateChangedMessage();
        $loaded = $this->refreshAfterMutation($workspace);
        if ($loaded) {
            $this->deleteError = $message;
        }
        Flux::toast(variant: 'danger', text: $message);
        if (! $loaded) {
            $this->redirectRoute('orders.index', navigate: true);
        }
    }

    private function handleStatusStateChanged(OrderManagementWorkspace $workspace): void
    {
        $this->resetStatusForm();
        $this->requestId = (string) Str::uuid();
        $message = $this->stateChangedMessage();
        $loaded = $this->refreshAfterMutation($workspace);
        if ($loaded) {
            $this->statusTransitionError = $message;
        }
        Flux::toast(variant: 'danger', text: $message);
        Flux::modal('order-status-modal')->close();
        if (! $loaded) {
            $this->redirectRoute('orders.index', navigate: true);
        }
    }

    private function handleRestoreStateChanged(OrderManagementWorkspace $workspace): void
    {
        $this->resetRestoreForm();
        $this->requestId = (string) Str::uuid();
        $message = $this->stateChangedMessage();
        $loaded = $this->refreshAfterMutation($workspace);
        if ($loaded) {
            $this->restoreError = $message;
        }
        Flux::toast(variant: 'danger', text: $message);
        Flux::modal('restore-completion-modal')->close();
        if (! $loaded) {
            $this->redirectRoute('orders.index', navigate: true);
        }
    }

    /** @return array<string, mixed> */
    private function panelFor(?string $targetStatus = null, ?string $occurredOn = null): array
    {
        $target = $targetStatus === null ? '' : trim($targetStatus);
        $date = $occurredOn === null ? '' : trim($occurredOn);
        $key = $target.'|'.$date;
        if ($this->panelCache !== null && $this->panelCacheKey === $key) {
            return $this->panelCache;
        }
        $panel = app(OrderStatusTransitionService::class)->panel(
            $this->orderId,
            $target === '' ? null : $target,
            $date === '' ? null : $date,
        );
        $this->panelCache = $panel;
        $this->panelCacheKey = $key;

        return $panel;
    }

    /** @param array<string, mixed> $panel */
    private function rememberPanel(string $target, string $date, array $panel): void
    {
        $this->panelCache = $panel;
        $this->panelCacheKey = $target.'|'.$date;
    }

    private function forgetPanel(): void
    {
        $this->panelCache = null;
        $this->panelCacheKey = null;
    }

    /** @return array<string, mixed> */
    private function deletePanelFor(): array
    {
        if ($this->deletePanelCache === null) {
            $this->deletePanelCache = app(OrderStatusTransitionService::class)->deletePanel($this->orderId);
        }

        return $this->deletePanelCache;
    }

    /** @return array<string, mixed> */
    private function restorePanelFor(): array
    {
        if ($this->restorePanelCache === null) {
            $this->restorePanelCache = app(OrderStatusTransitionService::class)->restorePanel($this->orderId);
        }

        return $this->restorePanelCache;
    }

    private function invalidateCaches(): void
    {
        $this->panelCache = null;
        $this->panelCacheKey = null;
        $this->deletePanelCache = null;
        $this->restorePanelCache = null;
    }

    /**
     * Refresh the order after a write. A user who may delete/restore an order
     * but may not view the recycle bin cannot load the mutated order; in that
     * case the caller redirects to the order center instead of surfacing a 404.
     */
    private function refreshAfterMutation(OrderManagementWorkspace $workspace): bool
    {
        $this->invalidateCaches();
        try {
            $this->loadOrder($workspace);

            return true;
        } catch (ModelNotFoundException|AuthorizationException) {
            return false;
        }
    }

    private function loadOrder(OrderManagementWorkspace $workspace): void
    {
        $this->orderDetails = $workspace->detail($this->orderId, withActions: false);
        $this->expectedVersion = (string) ($this->orderDetails['version'] ?? $this->orderDetails['updated_at'] ?? '');
    }

    // ---------------------------------------------------------------------
    // Labels / translation helpers
    // ---------------------------------------------------------------------

    private function statusLabel(string $status): string
    {
        $key = 'orders.statuses.'.$status;
        if ($status !== '' && Lang::has($key)) {
            return (string) __($key);
        }

        return $status === '' ? (string) __('orders.values.empty') : $status;
    }

    /** @param array<string, mixed> $target */
    private function targetActionLabel(array $target): string
    {
        $action = isset($target['action']) && is_string($target['action']) ? $target['action'] : '';
        if ($action === '') {
            return '';
        }
        if ($action === 'complete_existing' && ($target['is_reconfirm'] ?? false) === true) {
            return (string) __('orders.actions.reconfirm');
        }
        $key = 'orders.actions.'.$action;
        if (Lang::has($key)) {
            return (string) __($key);
        }
        $fallback = 'order_lifecycle.actions.'.$action;
        if (Lang::has($fallback)) {
            return (string) __($fallback);
        }

        return $action;
    }

    /**
     * Business-facing lock explanation: translated blocker messages plus the
     * concrete settlement / BD facts that caused the lock.
     *
     * @param  array<string, mixed>  $panel
     * @return list<string>
     */
    private function lockReasons(array $panel): array
    {
        $lines = [];
        $blockers = is_array($panel['locked_blockers'] ?? null) ? $panel['locked_blockers'] : [];
        foreach ($blockers as $blocker) {
            if (! is_array($blocker)) {
                continue;
            }
            $message = $this->blockerMessage($blocker);
            if ($message !== null && $message !== '' && ! in_array($message, $lines, true)) {
                $lines[] = $message;
            }
        }

        $facts = is_array($panel['lock_facts'] ?? null) ? $panel['lock_facts'] : [];
        $refs = is_array($facts['settlement_refs'] ?? null) ? $facts['settlement_refs'] : [];
        if ($refs !== []) {
            $periods = [];
            foreach ($refs as $ref) {
                if (! is_array($ref)) {
                    continue;
                }
                $start = is_string($ref['period_start'] ?? null) ? $ref['period_start'] : '';
                $end = is_string($ref['period_end'] ?? null) ? $ref['period_end'] : '';
                if ($start !== '' && $end !== '') {
                    $periods[$start.' ~ '.$end] = true;
                }
            }
            $periodText = $periods === []
                ? (string) __('orders.values.empty')
                : implode(', ', array_map('strval', array_keys($periods)));
            $lines[] = (string) __('orders.detail.lock_fact_settlement_refs', [
                'count' => count($refs),
                'periods' => $periodText,
            ]);
        }

        $adjustments = is_array($facts['settlement_adjustments'] ?? null) ? $facts['settlement_adjustments'] : [];
        if ($adjustments !== []) {
            $periods = [];
            foreach ($adjustments as $adjustment) {
                if (! is_array($adjustment)) {
                    continue;
                }
                $start = is_string($adjustment['eligible_period_start'] ?? null) ? $adjustment['eligible_period_start'] : '';
                if ($start !== '') {
                    $periods[$start] = true;
                }
            }
            $periodText = $periods === []
                ? (string) __('orders.values.empty')
                : implode(', ', array_map('strval', array_keys($periods)));
            $lines[] = (string) __('orders.detail.lock_fact_settlement_adjustments', [
                'count' => count($adjustments),
                'periods' => $periodText,
            ]);
        }

        $lateCases = is_array($facts['late_cases'] ?? null) ? $facts['late_cases'] : [];
        if ($lateCases !== []) {
            $lines[] = (string) __('orders.detail.lock_fact_late_cases', ['count' => count($lateCases)]);
        }

        $bdItems = is_array($facts['bd_items'] ?? null) ? $facts['bd_items'] : [];
        if ($bdItems !== []) {
            $quarters = [];
            foreach ($bdItems as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $quarter = is_string($item['quarter_start'] ?? null) ? $item['quarter_start'] : '';
                if ($quarter !== '') {
                    $quarters[$quarter] = true;
                }
            }
            $quarterText = $quarters === []
                ? (string) __('orders.values.empty')
                : implode(', ', array_map('strval', array_keys($quarters)));
            $lines[] = (string) __('orders.detail.lock_fact_bd_items', [
                'count' => count($bdItems),
                'quarters' => $quarterText,
            ]);
        }

        $bdAdjustments = is_array($facts['bd_adjustments'] ?? null) ? $facts['bd_adjustments'] : [];
        if ($bdAdjustments !== []) {
            $lines[] = (string) __('orders.detail.lock_fact_bd_adjustments', ['count' => count($bdAdjustments)]);
        }

        return $lines;
    }

    /**
     * @param  list<mixed>  $blockers
     * @return list<string>
     */
    private function blockerMessages(array $blockers): array
    {
        $messages = [];
        foreach ($blockers as $blocker) {
            if (! is_array($blocker)) {
                continue;
            }
            $message = $this->blockerMessage($blocker);
            if ($message !== null && $message !== '' && ! in_array($message, $messages, true)) {
                $messages[] = $message;
            }
        }

        return $messages;
    }

    /** @param array<string, mixed> $blocker */
    private function blockerMessage(array $blocker): ?string
    {
        $key = isset($blocker['message_key']) && is_string($blocker['message_key']) ? $blocker['message_key'] : '';
        $parameters = is_array($blocker['parameters'] ?? null) ? $blocker['parameters'] : [];
        if ($key !== '' && Lang::has($key)) {
            return (string) __($key, $parameters);
        }
        $code = isset($blocker['code']) && is_string($blocker['code']) ? $blocker['code'] : '';
        if ($code !== '' && Lang::has('order_lifecycle.errors.'.$code)) {
            return (string) __('order_lifecycle.errors.'.$code, $parameters);
        }

        return null;
    }

    /**
     * Business view of the legacy read-only inspector payload.
     *
     * @param  array<string, mixed>  $inspector
     * @return array{classification: string, occurred_on: string, completed_at: string, missing: list<string>, review_step: string}
     */
    private function legacyInspectorView(array $inspector): array
    {
        $classification = isset($inspector['classification']) && is_string($inspector['classification']) ? $inspector['classification'] : '';
        $classificationKey = 'orders.detail.legacy_classification_'.$classification;
        $classificationLabel = $classification !== '' && Lang::has($classificationKey)
            ? (string) __($classificationKey)
            : ($classification !== '' ? $classification : (string) __('orders.values.empty'));

        $missing = [];
        $rawMissing = is_array($inspector['missing'] ?? null) ? $inspector['missing'] : [];
        foreach ($rawMissing as $field) {
            if (is_string($field) && $field !== '') {
                $missing[] = $this->fieldLabel($field);
            }
        }
        $candidate = is_array($inspector['candidate'] ?? null) ? $inspector['candidate'] : [];
        $occurredOn = is_string($candidate['occurred_on'] ?? null) && $candidate['occurred_on'] !== ''
            ? $candidate['occurred_on']
            : (string) __('orders.values.empty');
        $completedAt = is_string($candidate['completed_at'] ?? null) && $candidate['completed_at'] !== ''
            ? $candidate['completed_at']
            : (string) __('orders.values.empty');

        return [
            'classification' => $classificationLabel,
            'occurred_on' => $occurredOn,
            'completed_at' => $completedAt,
            'missing' => $missing,
            'review_step' => (string) __('orders.detail.status_legacy_review_step'),
        ];
    }

    private function fieldLabel(string $field): string
    {
        $key = 'orders.preview.fields.'.$field;
        if (Lang::has($key)) {
            return (string) __($key);
        }

        return Str::headline($field);
    }

    // ---------------------------------------------------------------------
    // Evidence helpers
    // ---------------------------------------------------------------------

    /**
     * @return array<string, list<string>>
     */
    private function evidenceRules(): array
    {
        return [
            'communicationScreenshots' => ['nullable', 'array'],
            'communicationScreenshots.*' => ['file', 'mimes:'.self::EVIDENCE_MIMES, 'max:'.self::EVIDENCE_MAX_KB],
            'settlementReceipts' => ['nullable', 'array'],
            'settlementReceipts.*' => ['file', 'mimes:'.self::EVIDENCE_MIMES, 'max:'.self::EVIDENCE_MAX_KB],
        ];
    }

    /** @return array<string, string> */
    private function evidenceMessages(): array
    {
        return [
            'communicationScreenshots.*.file' => __('orders.errors.evidence_invalid'),
            'communicationScreenshots.*.mimes' => __('orders.errors.evidence_invalid'),
            'communicationScreenshots.*.max' => __('orders.errors.evidence_invalid'),
            'settlementReceipts.*.file' => __('orders.errors.evidence_invalid'),
            'settlementReceipts.*.mimes' => __('orders.errors.evidence_invalid'),
            'settlementReceipts.*.max' => __('orders.errors.evidence_invalid'),
        ];
    }

    /** @return array<string, string> */
    private function evidenceAttributes(): array
    {
        return [
            'communicationScreenshots' => __('orders.registration.communication_screenshot'),
            'communicationScreenshots.*' => __('orders.registration.communication_screenshot'),
            'settlementReceipts' => __('orders.registration.settlement_receipt'),
            'settlementReceipts.*' => __('orders.registration.settlement_receipt'),
        ];
    }

    /**
     * @param  array<int, TemporaryUploadedFile>  $files
     * @return list<OrderEvidenceUploadData>
     */
    private function evidence(array $files, string $type): array
    {
        return array_values(array_map(function (TemporaryUploadedFile $file) use ($type): OrderEvidenceUploadData {
            $contents = $file->get();
            if ($contents === false) {
                throw new DomainException(__('orders.errors.order_evidence_unreadable'));
            }

            return new OrderEvidenceUploadData(
                type: $type,
                originalName: $file->getClientOriginalName(),
                mimeType: $file->getMimeType(),
                contents: $contents,
            );
        }, $files));
    }

    private function evidenceCount(): int
    {
        return (int) ($this->orderDetails['evidence_count'] ?? count(is_array($this->orderDetails['evidence'] ?? null) ? $this->orderDetails['evidence'] : []));
    }

    // ---------------------------------------------------------------------
    // Small value helpers
    // ---------------------------------------------------------------------

    private function orderOccurredOn(): string
    {
        return trim((string) ($this->orderDetails['occurred_on'] ?? ''));
    }

    private function selectedActionIsRestoreCompletion(): bool
    {
        if (trim($this->targetStatus) === '') {
            return false;
        }
        $panel = $this->panelFor($this->targetStatus, $this->currentOccurredOnForPanel());
        $selected = is_array($panel['selected_target'] ?? null) ? $panel['selected_target'] : null;

        return $selected !== null && ($selected['action'] ?? '') === 'restore_completion';
    }

    private function currentOccurredOnForPanel(): ?string
    {
        $date = trim($this->occurredOn);

        return $date !== '' && $this->isValidDate($date) ? $date : null;
    }

    private function actorId(): int
    {
        return (int) Auth::id();
    }

    private function isValidDate(string $value): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return false;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }

    private function arrivalDate(string $value): ?string
    {
        $value = trim($value);
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[T ]\d{2}:\d{2}/', $value, $matches) !== 1) {
            return null;
        }

        return $this->isValidDate($matches[1]) ? $matches[1] : null;
    }
}
