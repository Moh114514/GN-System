<?php

namespace App\Modules\Order\Presentation\Livewire;

use App\Modules\Order\Application\Data\OrderActionData;
use App\Modules\Order\Application\Data\OrderEvidenceUploadData;
use App\Modules\Order\Application\Data\OrderStatusChangeData;
use App\Modules\Order\Application\Services\OrderManagementWorkspace;
use App\Modules\Order\Application\Services\OrderStatusTransitionService;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeImmutable;
use DomainException;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Throwable;

#[Layout('layouts.app')]
class OrderDetail extends Component
{
    use WithFileUploads;

    /** @var list<string> */
    private const REASON_CODES = ['duplicate', 'misentry', 'test', 'wrong_link', 'other'];

    public int $orderId;

    /** @var array<string, mixed> */
    public array $orderDetails = [];

    public string $reason = '';

    public string $reasonCode = 'other';

    public string $statusSelection = '';

    public string $expectedVersion = '';

    public string $requestId = '';

    /** @var array<string, mixed> */
    public array $actionPreview = [];

    public string $previewError = '';

    /** @var array<int, TemporaryUploadedFile> */
    public array $communicationScreenshots = [];

    /** @var array<int, TemporaryUploadedFile> */
    public array $settlementReceipts = [];

    public string $occurredOn = '';

    /** Unified status transition target selected in the "change status" panel. */
    public string $targetStatus = '';

    public string $selectedAppointmentId = '';

    public string $appointmentArrivedAt = '';

    public string $statusTransitionError = '';

    public function mount(int $order, OrderManagementWorkspace $workspace): void
    {
        $this->orderId = $order;
        $this->load($workspace);
        $this->requestId = (string) Str::uuid();
        $this->expectedVersion = (string) ($this->orderDetails['version'] ?? $this->orderDetails['updated_at'] ?? '');
        $this->occurredOn = (string) ($this->orderDetails['occurred_on'] ?? '');
    }

    public function preview(string $action, OrderManagementWorkspace $workspace): void
    {
        $this->resetValidation();
        $this->previewError = '';

        try {
            $this->actionPreview = $workspace->previewAction($this->orderId, $action);
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (DomainException $exception) {
            $this->actionPreview = [];
            $this->previewError = $exception->getMessage();
        }
    }

    public function cancelPreview(): void
    {
        $this->actionPreview = [];
        $this->previewError = '';
        $this->resetValidation();
    }

    public function cancel(OrderManagementWorkspace $workspace): void
    {
        $this->validateReason();
        $this->runAction(fn (): int => $workspace->cancel(
            $this->orderId,
            $this->actorId(),
            $this->reason,
            request()->ip(),
            $this->expectedVersionOrNull(),
            $this->requestId,
            $this->reasonCodeOrNull(),
        ), 'orders.messages.cancelled', $workspace);
    }

    public function reopen(OrderManagementWorkspace $workspace): void
    {
        $this->validateReason();
        $this->runAction(fn (): int => $workspace->reopen(
            $this->orderId,
            $this->actorId(),
            $this->reason,
            request()->ip(),
            $this->expectedVersionOrNull(),
            $this->requestId,
            $this->reasonCodeOrNull(),
        ), 'orders.messages.reopened', $workspace);
    }

    public function softDelete(OrderManagementWorkspace $workspace): void
    {
        $this->validateReason();
        $this->runAction(fn (): int => $workspace->softDelete(
            $this->orderId,
            $this->actorId(),
            $this->reason,
            request()->ip(),
            $this->expectedVersionOrNull(),
            $this->requestId,
            $this->reasonCodeOrNull(),
        ), 'orders.messages.soft_deleted', $workspace);
    }

    public function restore(OrderManagementWorkspace $workspace): void
    {
        $this->runAction(fn (): int => $workspace->restore(
            $this->orderId,
            $this->actorId(),
            request()->ip(),
            $this->expectedVersionOrNull(),
            $this->requestId,
        ), 'orders.messages.restored', $workspace);
    }

    public function rollbackCompleted(OrderManagementWorkspace $workspace): void
    {
        $this->validateReason();
        $this->runAction(fn (): int => $workspace->rollbackCompleted(
            $this->orderId,
            $this->actorId(),
            $this->reason,
            request()->ip(),
            $this->expectedVersionOrNull(),
            $this->requestId,
            $this->reasonCodeOrNull(),
        ), 'orders.messages.rolled_back', $workspace);
    }

    public function voidCompleted(OrderManagementWorkspace $workspace): void
    {
        $this->validateReason();
        $this->runAction(fn (): int => $workspace->voidCompleted(
            $this->actionData(),
        ), 'orders.messages.voided', $workspace);
    }

    public function deleteWithEffects(OrderManagementWorkspace $workspace): void
    {
        $this->validateReason();
        $this->runAction(fn (): int => $workspace->deleteWithEffects(
            $this->actionData(),
        ), 'orders.messages.deleted_with_effects', $workspace);
    }

    public function restoreCompletion(OrderManagementWorkspace $workspace): void
    {
        $this->validateReason();
        $fromRecycleBin = ($this->orderDetails['deleted_at'] ?? null) !== null
            || ($this->actionPreview['action'] ?? null) === 'restore_original';
        $this->runAction(fn (): int => $workspace->restoreCompletion(
            $this->actionData(),
        ), $fromRecycleBin ? 'orders.messages.restored_original' : 'orders.messages.restored_completion', $workspace);
    }

    public function completeExisting(OrderManagementWorkspace $workspace): void
    {
        $this->resetValidation();
        $existingEvidence = (int) ($this->orderDetails['evidence_count'] ?? count($this->orderDetails['evidence'] ?? []));
        $occurredOnRequired = trim((string) ($this->orderDetails['occurred_on'] ?? '')) === '';

        $rules = [
            'reasonCode' => ['required', 'string', 'in:'.implode(',', self::REASON_CODES)],
            'reason' => ['required', 'string', 'max:1000'],
            'communicationScreenshots' => ['nullable', 'array'],
            'communicationScreenshots.*' => ['file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:20480'],
            'settlementReceipts' => ['nullable', 'array'],
            'settlementReceipts.*' => ['file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:20480'],
            'occurredOn' => [
                $occurredOnRequired ? 'required' : 'nullable',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if ($value === null || $value === '') {
                        return;
                    }
                    $value = (string) $value;
                    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1
                        ? DateTimeImmutable::createFromFormat('!Y-m-d', $value)
                        : false;
                    if ($date === false || $date->format('Y-m-d') !== $value) {
                        $fail(__('orders.errors.invalid_date'));
                    }
                },
            ],
        ];

        $this->validate($rules, $this->completeExistingMessages(), [
            'occurredOn' => __('orders.fields.occurred_on'),
            'reasonCode' => __('orders.fields.reason_code'),
            'reason' => __('orders.fields.reason'),
            'communicationScreenshots' => __('orders.registration.communication_screenshot'),
            'settlementReceipts' => __('orders.registration.settlement_receipt'),
        ]);

        $uploads = count($this->communicationScreenshots) + count($this->settlementReceipts);
        if ($existingEvidence + $uploads < 1) {
            $this->addError('evidence', __('orders.errors.order_evidence_required'));

            return;
        }

        try {
            $evidence = [
                ...$this->evidence($this->communicationScreenshots, 'communication_screenshot'),
                ...$this->evidence($this->settlementReceipts, 'settlement_receipt'),
            ];
        } catch (DomainException $exception) {
            $this->requestId = (string) Str::uuid();
            Flux::toast(variant: 'danger', text: __('orders.errors.unexpected', ['message' => $exception->getMessage()]));

            return;
        }

        $occurredOn = trim($this->occurredOn) === '' ? null : $this->occurredOn;

        $this->runAction(
            fn (): int => $workspace->completeExisting($this->actionData($evidence, $occurredOn)),
            'orders.messages.completed_existing',
            $workspace,
        );
    }

    public function updatedTargetStatus(): void
    {
        $this->resetValidation();
        $this->statusTransitionError = '';
        $this->selectedAppointmentId = '';
        $this->appointmentArrivedAt = '';
        $this->actionPreview = [];
        $this->previewError = '';
        if ($this->targetStatus !== '') {
            try {
                $panel = app(OrderStatusTransitionService::class)->panel($this->orderId, $this->targetStatus, $this->occurredOn);
                $expected = $panel['selected_target']['summary']['occurred_on_expected'] ?? null;
                if (trim($this->occurredOn) === '' && is_string($expected) && $expected !== '') {
                    $this->occurredOn = $expected;
                }
            } catch (Throwable) {
                // The server still validates on submit; a preview failure must
                // not prevent the panel from rendering.
            }
        }
        $this->syncStatusAppointment();
    }

    public function updatedOccurredOn(): void
    {
        if ($this->targetStatus !== '') {
            $this->statusTransitionError = '';
            $this->syncStatusAppointment();
        }
    }

    public function updatedSelectedAppointmentId(): void
    {
        $this->statusTransitionError = '';
        if ($this->targetStatus !== 'completed' || $this->selectedAppointmentId === '') {
            return;
        }
        try {
            $candidates = app(OrderStatusTransitionService::class)->candidates($this->orderId);
        } catch (Throwable) {
            return;
        }
        foreach ($candidates as $candidate) {
            if ((int) ($candidate['id'] ?? 0) === (int) $this->selectedAppointmentId && is_string($candidate['occurred_on'] ?? null)) {
                $this->occurredOn = $candidate['occurred_on'];

                return;
            }
        }
    }

    /**
     * Unified "change status" entry point for unsettled orders.
     */
    public function changeOrderStatus(OrderManagementWorkspace $workspace): void
    {
        $this->resetValidation();
        $this->statusTransitionError = '';
        $rules = [
            'targetStatus' => ['required', 'string', 'in:'.implode(',', OrderStatusTransitionService::STATUSES)],
            'reasonCode' => ['required', 'string', 'in:'.implode(',', self::REASON_CODES)],
            'reason' => ['required', 'string', 'max:1000'],
            'occurredOn' => [
                'nullable',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if ($value === null || $value === '') {
                        return;
                    }
                    $value = (string) $value;
                    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1
                        ? DateTimeImmutable::createFromFormat('!Y-m-d', $value)
                        : false;
                    if ($date === false || $date->format('Y-m-d') !== $value) {
                        $fail(__('orders.errors.invalid_date'));
                    }
                },
            ],
            'selectedAppointmentId' => ['nullable', 'integer', 'min:1'],
            'appointmentArrivedAt' => ['nullable', 'date'],
            'communicationScreenshots' => ['nullable', 'array'],
            'communicationScreenshots.*' => ['file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:20480'],
            'settlementReceipts' => ['nullable', 'array'],
            'settlementReceipts.*' => ['file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:20480'],
        ];
        $this->validate($rules, [
            'targetStatus.required' => __('orders.detail.status_target_required'),
            'targetStatus.in' => __('order_lifecycle.errors.invalid_state'),
            'reasonCode.required' => __('orders.errors.reason_code_required'),
            'reasonCode.in' => __('orders.errors.invalid_reason_code'),
            'reason.required' => __('orders.errors.reason_required'),
            'reason.max' => __('orders.errors.reason_too_long'),
            'occurredOn.*' => __('orders.errors.invalid_date'),
            'selectedAppointmentId.integer' => __('order_lifecycle.errors.appointment_missing'),
            'appointmentArrivedAt.date' => __('orders.errors.invalid_date'),
            'communicationScreenshots.*.file' => __('orders.errors.evidence_invalid'),
            'communicationScreenshots.*.mimes' => __('orders.errors.evidence_invalid'),
            'communicationScreenshots.*.max' => __('orders.errors.evidence_invalid'),
            'settlementReceipts.*.file' => __('orders.errors.evidence_invalid'),
            'settlementReceipts.*.mimes' => __('orders.errors.evidence_invalid'),
            'settlementReceipts.*.max' => __('orders.errors.evidence_invalid'),
        ], [
            'targetStatus' => __('orders.fields.status'),
            'reasonCode' => __('orders.fields.reason_code'),
            'reason' => __('orders.fields.reason'),
            'occurredOn' => __('orders.fields.occurred_on'),
            'selectedAppointmentId' => __('orders.detail.appointment_record'),
            'appointmentArrivedAt' => __('orders.detail.appointment_arrived_at'),
            'communicationScreenshots' => __('orders.registration.communication_screenshot'),
            'settlementReceipts' => __('orders.registration.settlement_receipt'),
        ]);

        $current = (string) ($this->orderDetails['status'] ?? '');
        if ($this->targetStatus === $current) {
            $this->addError('targetStatus', __('order_lifecycle.errors.invalid_state'));

            return;
        }

        $panel = $workspace->statusTransitionPanel($this->orderId, $this->targetStatus, trim($this->occurredOn));
        if (($panel['locked'] ?? false) === true) {
            $this->addError('targetStatus', $this->blockerMessages($panel['locked_blockers'] ?? [])[0] ?? __('settlements.errors.order_in_settlement'));

            return;
        }
        $selected = is_array($panel['selected_target'] ?? null) ? $panel['selected_target'] : null;
        if ($selected === null || ($selected['is_current'] ?? false) === true) {
            $this->addError('targetStatus', __('order_lifecycle.errors.invalid_state'));

            return;
        }
        if (($selected['allowed'] ?? false) !== true) {
            $blockers = $this->blockerMessages($selected['blockers'] ?? []);
            $this->addError('targetStatus', $blockers[0] ?? __('order_lifecycle.errors.invalid_state'));

            return;
        }

        $appointmentId = $this->selectedAppointmentId !== '' ? (int) $this->selectedAppointmentId : null;
        $arrivedAt = null;
        if (trim($this->appointmentArrivedAt) !== '') {
            try {
                $arrivedAt = CarbonImmutable::parse(trim($this->appointmentArrivedAt), (string) config('app.timezone', 'Asia/Shanghai'));
            } catch (Throwable) {
                $this->addError('appointmentArrivedAt', __('orders.errors.invalid_date'));

                return;
            }
        }
        if (($selected['requires_appointment'] ?? false) === true && $appointmentId === null && $arrivedAt === null) {
            $this->addError('appointment', __('order_lifecycle.errors.appointment_missing'));

            return;
        }

        $occurredOn = trim($this->occurredOn);
        if ($this->targetStatus === 'completed') {
            $expectedOccurred = $selected['summary']['occurred_on_expected'] ?? null;
            $expectedOccurred = is_string($expectedOccurred) ? trim($expectedOccurred) : '';
            if ($occurredOn === ''
                && $expectedOccurred === ''
                && $appointmentId === null
                && $arrivedAt === null
                && trim((string) ($this->orderDetails['occurred_on'] ?? '')) === '') {
                $this->addError('occurredOn', __('orders.errors.occurred_on_required'));

                return;
            }
            $existingEvidence = (int) ($this->orderDetails['evidence_count'] ?? count($this->orderDetails['evidence'] ?? []));
            $uploads = count($this->communicationScreenshots) + count($this->settlementReceipts);
            if ($existingEvidence + $uploads < 1) {
                $this->addError('evidence', __('orders.errors.order_evidence_required'));

                return;
            }
        }

        try {
            $evidence = [
                ...$this->evidence($this->communicationScreenshots, 'communication_screenshot'),
                ...$this->evidence($this->settlementReceipts, 'settlement_receipt'),
            ];
        } catch (DomainException $exception) {
            $this->addError('evidence', $exception->getMessage());

            return;
        }

        $data = new OrderStatusChangeData(
            orderId: $this->orderId,
            targetStatus: $this->targetStatus,
            expectedVersion: $this->expectedVersion,
            requestId: $this->requestId,
            reasonCode: $this->reasonCodeOrNull(),
            reason: $this->reason,
            actorId: $this->actorId(),
            ipAddress: request()->ip(),
            occurredOn: $occurredOn === '' ? null : $occurredOn,
            evidence: $evidence,
            appointmentId: $appointmentId,
            appointmentArrivedAt: $arrivedAt,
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

        $this->reset(
            'reason',
            'communicationScreenshots',
            'settlementReceipts',
            'actionPreview',
            'previewError',
            'targetStatus',
            'selectedAppointmentId',
            'appointmentArrivedAt',
            'statusTransitionError',
        );
        $this->reasonCode = 'other';
        $this->requestId = (string) Str::uuid();
        $this->load($workspace);
        $this->resetValidation();
        Flux::toast(variant: 'success', text: __('orders.messages.status_changed'));
    }

    private function syncStatusAppointment(): void
    {
        $current = (string) ($this->orderDetails['status'] ?? '');
        $needsAppointment = $this->targetStatus === 'completed'
            || ($current === 'completed' && in_array($this->targetStatus, ['pending', 'cancelled'], true));
        if (! $needsAppointment) {
            return;
        }
        try {
            $candidates = app(OrderStatusTransitionService::class)->candidates(
                $this->orderId,
                trim($this->occurredOn) !== '' ? trim($this->occurredOn) : null,
            );
        } catch (Throwable) {
            return;
        }
        $ids = array_map(static fn (array $candidate): int => (int) ($candidate['id'] ?? 0), $candidates);
        if ($this->selectedAppointmentId !== '' && ! in_array((int) $this->selectedAppointmentId, $ids, true)) {
            $this->selectedAppointmentId = '';
        }
        if ($this->selectedAppointmentId === '' && count($candidates) === 1) {
            $this->selectedAppointmentId = (string) $candidates[0]['id'];
            if (trim($this->occurredOn) === '' && is_string($candidates[0]['occurred_on'] ?? null)) {
                $this->occurredOn = $candidates[0]['occurred_on'];
            }
        }
    }

    /**
     * Legacy status-select entry point kept for old pages and tests.
     */
    public function changeStatus(OrderManagementWorkspace $workspace): void
    {
        $target = $this->statusSelection;

        if ($target === 'completed') {
            $this->addError('statusSelection', __('orders.errors.manual_completion_disabled'));

            return;
        }

        if ($target === 'cancelled') {
            $this->cancel($workspace);

            return;
        }

        if ($target === 'pending') {
            if (($this->orderDetails['status'] ?? null) === 'completed') {
                $this->rollbackCompleted($workspace);

                return;
            }
            $this->reopen($workspace);

            return;
        }

        $this->addError('statusSelection', __('orders.errors.invalid_status'));
    }

    public function render(): View
    {
        $actions = $this->actions();
        $snapshot = $this->snapshot();
        $snapshotAvailable = $snapshot['available'];
        $status = (string) ($this->orderDetails['status'] ?? 'pending');
        $deleted = ($this->orderDetails['deleted_at'] ?? null) !== null;

        $blockerKeys = match (true) {
            $deleted => ['restore', 'restore_original'],
            $status === 'pending' => ['complete_existing', 'restore_completion', 'cancel', 'delete_with_effects'],
            $status === 'completed' => ['rollback_completed', 'void_completed', 'delete_with_effects'],
            $status === 'cancelled' => ['reopen', 'soft_delete', 'delete_with_effects'],
            default => [],
        };
        $blockers = $this->blockersFor($blockerKeys);

        $complete = $this->action('complete_existing');
        $restoreCompletion = $this->action('restore_completion');
        $restoreOriginal = $this->action('restore_original');
        $cancel = $this->action('cancel');
        $reopen = $this->action('reopen');
        $softDelete = $this->action('soft_delete');
        $delete = $this->action('delete_with_effects');
        $rollback = $this->action('rollback_completed');
        $void = $this->action('void_completed');

        $statusPanel = app(OrderStatusTransitionService::class)->panel($this->orderId, $this->targetStatus, $this->occurredOn);
        $statusTarget = is_array($statusPanel['selected_target'] ?? null) ? $statusPanel['selected_target'] : null;
        $statusTargetSelected = $statusTarget !== null;
        $statusBlockerMessages = $statusTargetSelected ? $this->blockerMessages($statusTarget['blockers'] ?? []) : [];
        $statusLockedMessages = $this->blockerMessages($statusPanel['locked_blockers'] ?? []);
        $statusImpactRows = $statusTargetSelected ? $this->summaryRows($statusTarget['summary'] ?? []) : [];

        $needsReason = (! $deleted && (
            ($status === 'pending' && ($cancel['allowed'] || $delete['allowed'] || $complete['allowed'] || ($snapshotAvailable && $restoreCompletion['allowed'])))
            || ($status === 'completed' && ($rollback['allowed'] || $void['allowed'] || $delete['allowed']))
            || ($status === 'cancelled' && ($reopen['allowed'] || $softDelete['allowed'] || $delete['allowed']))
        )) || ($deleted && $restoreOriginal['allowed']);

        return view('livewire.orders.order-detail', [
            'order' => $this->orderDetails,
            'actions' => $actions,
            'snapshot' => $snapshot,
            'blockers' => $blockers,
            'needsReason' => $needsReason,
            'showCompletePanel' => ! $deleted && $status === 'pending' && $complete['allowed'],
            'evidenceCount' => (int) ($this->orderDetails['evidence_count'] ?? count($this->orderDetails['evidence'] ?? [])),
            'preview' => $this->previewFor($snapshotAvailable),
            'snapshotDiff' => $this->diffFor($snapshot['diff']),
            'snapshotOriginal' => $this->snapshotOriginalRecord($snapshot),
            'statusPanel' => $statusPanel,
            'statusTarget' => $statusTarget,
            'statusTargetSelected' => $statusTargetSelected,
            'statusBlockerMessages' => $statusBlockerMessages,
            'statusLockedMessages' => $statusLockedMessages,
            'statusImpactRows' => $statusImpactRows,
        ])->title(__('orders.detail_title'));
    }

    private function load(OrderManagementWorkspace $workspace): void
    {
        $this->orderDetails = $workspace->detail($this->orderId);
        $this->statusSelection = (string) ($this->orderDetails['status'] ?? '');
        $this->expectedVersion = (string) ($this->orderDetails['version'] ?? $this->orderDetails['updated_at'] ?? '');
        $this->occurredOn = (string) ($this->orderDetails['occurred_on'] ?? '');
    }

    /** @param callable(): int $action */
    private function runAction(callable $action, string $message, OrderManagementWorkspace $workspace): void
    {
        $this->actionPreview = [];
        $this->previewError = '';

        try {
            $action();
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (DomainException $exception) {
            $this->requestId = (string) Str::uuid();
            Flux::toast(variant: 'danger', text: __('orders.errors.unexpected', ['message' => $exception->getMessage()]));

            return;
        }

        $this->reset('reason', 'communicationScreenshots', 'settlementReceipts', 'actionPreview', 'previewError');
        $this->reasonCode = 'other';
        $this->requestId = (string) Str::uuid();
        $this->load($workspace);
        Flux::toast(variant: 'success', text: __($message));
    }

    private function validateReason(): void
    {
        $this->validate([
            'reasonCode' => ['required', 'string', 'in:'.implode(',', self::REASON_CODES)],
            'reason' => ['required', 'string', 'max:1000'],
        ], [
            'reasonCode.required' => __('orders.errors.reason_code_required'),
            'reasonCode.in' => __('orders.errors.invalid_reason_code'),
            'reason.required' => __('orders.errors.reason_required'),
            'reason.max' => __('orders.errors.reason_too_long'),
        ], [
            'reasonCode' => __('orders.fields.reason_code'),
            'reason' => __('orders.fields.reason'),
        ]);
    }

    /** @return array<string, string> */
    private function completeExistingMessages(): array
    {
        return [
            'reasonCode.required' => __('orders.errors.reason_code_required'),
            'reasonCode.in' => __('orders.errors.invalid_reason_code'),
            'reason.required' => __('orders.errors.reason_required'),
            'reason.max' => __('orders.errors.reason_too_long'),
            'occurredOn.required' => __('orders.errors.occurred_on_required'),
            'communicationScreenshots.*.file' => __('orders.errors.evidence_invalid'),
            'communicationScreenshots.*.mimes' => __('orders.errors.evidence_invalid'),
            'communicationScreenshots.*.max' => __('orders.errors.evidence_invalid'),
            'settlementReceipts.*.file' => __('orders.errors.evidence_invalid'),
            'settlementReceipts.*.mimes' => __('orders.errors.evidence_invalid'),
            'settlementReceipts.*.max' => __('orders.errors.evidence_invalid'),
        ];
    }

    /**
     * @param  array<int, OrderEvidenceUploadData>  $evidence
     */
    private function actionData(array $evidence = [], ?string $occurredOn = null): OrderActionData
    {
        return new OrderActionData(
            orderId: $this->orderId,
            expectedVersion: $this->expectedVersion,
            requestId: $this->requestId,
            reasonCode: $this->reasonCodeOrNull(),
            reason: $this->reason,
            actorId: $this->actorId(),
            ipAddress: request()->ip(),
            occurredOn: $occurredOn,
            evidence: $evidence,
        );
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

    private function actorId(): int
    {
        return (int) Auth::id();
    }

    private function expectedVersionOrNull(): ?string
    {
        return $this->expectedVersion === '' ? null : $this->expectedVersion;
    }

    private function reasonCodeOrNull(): ?string
    {
        return in_array($this->reasonCode, self::REASON_CODES, true) ? $this->reasonCode : null;
    }

    /** @return array<string, mixed> */
    private function actions(): array
    {
        $actions = $this->orderDetails['actions'] ?? [];

        return is_array($actions) ? $actions : [];
    }

    /**
     * @return array{allowed: bool, reason_code: string|null, blockers: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    private function action(string $key): array
    {
        $action = $this->actions()[$key] ?? null;
        if (! is_array($action)) {
            return ['allowed' => false, 'reason_code' => 'invalid_state', 'blockers' => [], 'summary' => []];
        }

        return [
            'allowed' => (bool) ($action['allowed'] ?? false),
            'reason_code' => isset($action['reason_code']) && $action['reason_code'] !== '' ? (string) $action['reason_code'] : null,
            'blockers' => is_array($action['blockers'] ?? null) ? array_values($action['blockers']) : [],
            'summary' => is_array($action['summary'] ?? null) ? $action['summary'] : [],
        ];
    }

    /**
     * @return array{available: bool, operation_id: string|null, original_status: string|null, captured_at: string|null, diff: array<string, mixed>}
     */
    private function snapshot(): array
    {
        $snapshot = $this->orderDetails['snapshot'] ?? null;
        if (! is_array($snapshot)) {
            return ['available' => false, 'operation_id' => null, 'original_status' => null, 'captured_at' => null, 'diff' => []];
        }

        $capturedAt = isset($snapshot['captured_at']) && $snapshot['captured_at'] !== '' ? (string) $snapshot['captured_at'] : null;
        if ($capturedAt !== null) {
            try {
                $capturedAt = CarbonImmutable::parse($capturedAt)->format('Y-m-d H:i');
            } catch (Throwable) {
                // Keep the raw value when the payload is not a parsable timestamp.
            }
        }

        return [
            'available' => (bool) ($snapshot['available'] ?? false),
            'operation_id' => isset($snapshot['operation_id']) && $snapshot['operation_id'] !== '' ? (string) $snapshot['operation_id'] : null,
            'original_status' => isset($snapshot['original_status']) && $snapshot['original_status'] !== '' ? (string) $snapshot['original_status'] : null,
            'captured_at' => $capturedAt,
            'diff' => is_array($snapshot['diff'] ?? null) ? $snapshot['diff'] : [],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $blockers
     * @return list<string>
     */
    private function blockerMessages(array $blockers): array
    {
        $messages = [];
        foreach ($blockers as $blocker) {
            $message = $this->blockerMessage($blocker);
            if ($message !== null && $message !== '') {
                $messages[$message] = true;
            }
        }

        return array_keys($messages);
    }

    /** @param array<string, mixed> $blocker */
    private function blockerMessage(array $blocker): ?string
    {
        $key = isset($blocker['message_key']) ? (string) $blocker['message_key'] : '';
        $parameters = is_array($blocker['parameters'] ?? null) ? $blocker['parameters'] : [];
        if ($key !== '' && Lang::has($key)) {
            return (string) __($key, $parameters);
        }
        $code = isset($blocker['code']) ? (string) $blocker['code'] : '';
        if ($code !== '' && Lang::has('order_lifecycle.errors.'.$code)) {
            return (string) __('order_lifecycle.errors.'.$code, $parameters);
        }

        return null;
    }

    /**
     * @param  list<string>  $actionKeys
     * @return list<string>
     */
    private function blockersFor(array $actionKeys): array
    {
        $messages = [];
        foreach ($actionKeys as $key) {
            $action = $this->action($key);
            if (in_array($action['reason_code'], ['feature_disabled', 'forbidden', 'invalid_state'], true)) {
                continue;
            }
            foreach ($this->blockerMessages($action['blockers']) as $message) {
                $messages[$message] = true;
            }
        }

        return array_keys($messages);
    }

    /**
     * @return array<string, mixed>
     */
    private function previewFor(bool $snapshotAvailable): array
    {
        if ($this->actionPreview === []) {
            return [];
        }
        $action = (string) ($this->actionPreview['action'] ?? '');
        $allowed = (bool) ($this->actionPreview['allowed'] ?? false);
        $blockers = is_array($this->actionPreview['blockers'] ?? null) ? array_values($this->actionPreview['blockers']) : [];
        $summary = is_array($this->actionPreview['summary'] ?? null) ? $this->actionPreview['summary'] : [];
        $previewSnapshot = is_array($this->actionPreview['snapshot'] ?? null) ? $this->actionPreview['snapshot'] : [];
        $diff = is_array($summary['diff'] ?? null) && $summary['diff'] !== []
            ? $summary['diff']
            : (is_array($previewSnapshot['diff'] ?? null) ? $previewSnapshot['diff'] : []);
        $method = match ($action) {
            'rollback_completed' => 'rollbackCompleted',
            'void_completed' => 'voidCompleted',
            'delete_with_effects' => 'deleteWithEffects',
            'restore_completion', 'restore_original' => 'restoreCompletion',
            default => null,
        };

        return [
            'action' => $action,
            'label' => $this->actionLabel($action, $snapshotAvailable),
            'allowed' => $allowed,
            'blockers' => $this->blockerMessages($blockers),
            'rows' => $this->summaryRows($summary),
            'diff' => $this->diffFor($diff),
            'confirm_method' => $allowed ? $method : null,
        ];
    }

    private function actionLabel(string $action, bool $snapshotAvailable): string
    {
        if ($action === 'complete_existing' && $snapshotAvailable) {
            return (string) __('orders.actions.reconfirm');
        }
        $key = 'orders.actions.'.$action;
        if ($action !== '' && Lang::has($key)) {
            return (string) __($key);
        }
        $fallback = 'order_lifecycle.actions.'.$action;
        if ($action !== '' && Lang::has($fallback)) {
            return (string) __($fallback);
        }

        return $action;
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return list<array{label: string, value: string}>
     */
    private function summaryRows(array $summary): array
    {
        $order = [
            'previous_status', 'original_status', 'deleted', 'project_name', 'amount_krw',
            'occurred_on', 'occurred_on_expected', 'evidence_count', 'evidence_required', 'occurred_on_required',
            'reminder_count', 'commission',
            'appointment', 'customer_status_key', 'requires_correct', 'requires_permissions',
            'snapshot_will_be_created', 'snapshot_operation_id', 'will_rollback', 'will_cancel', 'will_reopen', 'will_delete',
        ];
        $keys = array_values(array_unique([...$order, ...array_keys($summary)]));
        $rows = [];
        $commission = is_array($summary['commission'] ?? null) ? $summary['commission'] : null;

        if ($commission !== null) {
            $source = isset($commission['source']) ? (string) $commission['source'] : '';
            $originalCommission = is_array($commission['original'] ?? null) ? $commission['original'] : null;
            $expectedCommission = is_array($commission['expected'] ?? null) ? $commission['expected'] : null;
            if (($originalCommission !== null || $expectedCommission !== null) && ($source === 'direct' || $source === 'agent')) {
                $rows[] = [
                    'label' => $this->previewFieldLabel('commission_source'),
                    'value' => $source === 'direct' ? (string) __('orders.preview.values.direct_commission') : (string) __('orders.preview.values.agent_commission'),
                ];
            }
            if ($originalCommission !== null) {
                $rows[] = ['label' => $this->previewFieldLabel('commission_original'), 'value' => $this->commissionFact($originalCommission)];
            }
            if ($expectedCommission !== null) {
                $rows[] = ['label' => $this->previewFieldLabel('commission_expected'), 'value' => $this->commissionFact($expectedCommission)];
            }
            if (isset($commission['delta_krw']) && is_numeric($commission['delta_krw'])
                && ($originalCommission !== null && $expectedCommission !== null || ($originalCommission !== null || $expectedCommission !== null) && (int) $commission['delta_krw'] !== 0)) {
                $rows[] = ['label' => $this->previewFieldLabel('commission_delta'), 'value' => $this->signedKrw((int) $commission['delta_krw'])];
            }
        }

        foreach ($keys as $key) {
            if (! array_key_exists($key, $summary) || in_array($key, ['diff', 'commission', 'original_commission_krw', 'expected_commission_krw', 'commission_delta_krw'], true)) {
                continue;
            }
            if ($key === 'appointment') {
                $rows[] = $this->appointmentRow($summary[$key]);

                continue;
            }
            if ($key === 'project_name') {
                continue;
            }
            if ($key === 'requires_permissions') {
                $permissions = is_array($summary[$key]) ? array_values(array_filter($summary[$key], 'is_string')) : [];
                if ($permissions !== []) {
                    $rows[] = [
                        'label' => $this->previewFieldLabel('requires_permissions'),
                        'value' => implode('、', array_map(fn (string $permission): string => $this->permissionLabel($permission), $permissions)),
                    ];
                }

                continue;
            }
            if ($key === 'customer_status_key') {
                if (is_string($summary[$key]) && $summary[$key] !== '') {
                    $rows[] = ['label' => $this->previewFieldLabel('customer_status_key'), 'value' => $this->customerStatusLabel($summary[$key])];
                }

                continue;
            }
            $value = $summary[$key];
            if ($value === null || $value === '') {
                continue;
            }
            if ($key === 'occurred_on_expected' && array_key_exists('occurred_on', $summary) && $summary['occurred_on'] === $value) {
                continue;
            }
            if ($key === 'evidence_count' && (int) $value === 0) {
                continue;
            }
            if (is_bool($value)) {
                if ($value) {
                    $rows[] = ['label' => $this->previewFieldLabel($key), 'value' => (string) __('orders.preview.values.yes')];
                }

                continue;
            }
            $rows[] = ['label' => $this->previewFieldLabel($key), 'value' => $this->formatPreviewValue($key, $value)];
        }

        return $rows;
    }

    /** @param array<string, mixed> $fact */
    private function commissionFact(array $fact): string
    {
        $amount = isset($fact['amount_krw']) && is_numeric($fact['amount_krw']) ? number_format((int) $fact['amount_krw']) : '—';
        $rate = isset($fact['rate_bps']) && is_numeric($fact['rate_bps']) ? number_format(((int) $fact['rate_bps']) / 100, 2).'%' : '—';
        $value = (string) __('orders.preview.values.commission_summary', ['amount' => $amount, 'rate' => $rate]);
        $details = [];
        if (isset($fact['owner_id'])) {
            $details[] = (string) __('orders.preview.values.owner', ['id' => (int) $fact['owner_id']]);
        }
        if (isset($fact['agent_id'])) {
            $details[] = (string) __('orders.preview.values.agent', ['id' => (int) $fact['agent_id']]);
        }
        if (isset($fact['id'])) {
            $details[] = (string) __('orders.preview.values.commission_id', ['id' => (int) $fact['id']]);
        }
        if ($details !== []) {
            $value .= ' · '.implode(' · ', $details);
        }

        return $value;
    }

    private function signedKrw(int $amount): string
    {
        return ($amount > 0 ? '+' : ($amount < 0 ? '-' : '')).'₩ '.number_format(abs($amount));
    }

    /** @return array{label: string, value: string} */
    private function appointmentRow(mixed $appointment): array
    {
        $label = $this->previewFieldLabel('appointment');
        if (! is_array($appointment) || ($appointment['exists'] ?? true) === false || ($appointment['id'] ?? null) === null) {
            return ['label' => $label, 'value' => (string) __('orders.preview.values.no_appointment')];
        }
        $parts = ['#'.(int) $appointment['id']];
        if (isset($appointment['arrived_at']) && $appointment['arrived_at'] !== '') {
            try {
                $arrivedAt = CarbonImmutable::parse((string) $appointment['arrived_at'])->format('Y-m-d H:i');
            } catch (Throwable) {
                $arrivedAt = (string) $appointment['arrived_at'];
            }
            $parts[] = (string) __('orders.preview.values.appointment_arrived_at', ['arrived_at' => $arrivedAt]);
        }

        return ['label' => $label, 'value' => implode(' · ', $parts)];
    }

    private function formatPreviewValue(string $key, mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? (string) __('orders.preview.values.yes') : (string) __('orders.preview.values.no');
        }
        if (is_int($value) || is_float($value)) {
            if (str_ends_with($key, '_krw')) {
                return '₩ '.number_format((int) $value);
            }
            if (str_ends_with($key, '_bps')) {
                return number_format(((int) $value) / 100, 2).'%';
            }

            return (string) $value;
        }
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $subKey => $subValue) {
                $subLabel = is_string($subKey) ? $this->previewFieldLabel($subKey) : '#'.((int) $subKey + 1);
                $parts[] = $subLabel.'：'.$this->formatPreviewValue(is_string($subKey) ? $subKey : $key, $subValue);
            }

            return $parts === [] ? '—' : implode('；', $parts);
        }
        $value = (string) $value;
        if ($key === 'previous_status' || $key === 'original_status') {
            return $this->statusLabel($value);
        }
        if ($key === 'customer_status_key') {
            return $this->customerStatusLabel($value);
        }

        return $value;
    }

    /** @return array{available: bool, changed: bool, rows: list<array{field: string, label: string, before: string, after: string}>, flags: list<string>} */
    private function diffFor(mixed $diff): array
    {
        if (! is_array($diff) || $diff === []) {
            return ['available' => false, 'changed' => false, 'rows' => [], 'flags' => []];
        }
        $changedFields = is_array($diff['changed_fields'] ?? null)
            ? array_values(array_filter($diff['changed_fields'], 'is_string'))
            : [];
        $changedMap = is_array($diff['changed'] ?? null) ? $diff['changed'] : [];
        $rows = [];
        $seen = [];
        $flags = [];
        foreach ($changedMap as $field => $pair) {
            if (! is_string($field) || ! is_array($pair)) {
                continue;
            }
            if ($field === 'items') {
                $seen[$field] = true;

                continue;
            }
            if ($field === 'business_attribution_snapshot') {
                $flags[] = (string) __('orders.preview.values.attribution_changed');
                $seen[$field] = true;

                continue;
            }
            $rows[] = [
                'field' => $field,
                'label' => $this->previewFieldLabel($field),
                'before' => $this->diffValue($field, $pair['snapshot'] ?? null),
                'after' => $this->diffValue($field, $pair['current'] ?? null),
            ];
            $seen[$field] = true;
        }
        foreach ($changedFields as $field) {
            if (isset($seen[$field])) {
                continue;
            }
            if ($field === 'items') {
                $seen[$field] = true;

                continue;
            }
            if ($field === 'business_attribution_snapshot') {
                $flags[] = (string) __('orders.preview.values.attribution_changed');
                $seen[$field] = true;

                continue;
            }
            $pair = is_array($diff[$field] ?? null) ? $diff[$field] : null;
            $rows[] = [
                'field' => $field,
                'label' => $this->previewFieldLabel($field),
                'before' => $pair === null ? '—' : $this->diffValue($field, $pair['original'] ?? $pair['snapshot'] ?? null),
                'after' => $pair === null ? '—' : $this->diffValue($field, $pair['current'] ?? null),
            ];
            $seen[$field] = true;
        }
        if (($diff['items_changed'] ?? false) === true) {
            $flags[] = (string) __('orders.preview.fields.items_changed');
        }
        if (($diff['financial_fields_changed'] ?? false) === true) {
            $flags[] = (string) __('orders.preview.fields.financial_fields_changed');
        }

        return [
            'available' => true,
            'changed' => $changedFields !== [] || $changedMap !== [],
            'rows' => $rows,
            'flags' => $flags,
        ];
    }

    private function diffValue(string $field, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }
        if ($field === 'amount_krw') {
            return '₩ '.number_format((int) $value);
        }
        if (in_array($field, ['owner_id', 'agent_id', 'appointment_id', 'institution_id'], true)) {
            return '#'.(int) $value;
        }
        if ($field === 'items' && is_array($value)) {
            return (string) __('orders.preview.values.item_count', ['count' => count($value)]);
        }
        if (is_bool($value)) {
            return $value ? (string) __('orders.preview.values.yes') : (string) __('orders.preview.values.no');
        }
        if (is_array($value)) {
            return (string) __('orders.preview.values.recorded');
        }

        return (string) $value;
    }

    /**
     * @param  array{available: bool, diff: array<string, mixed>}  $snapshot
     * @return array{occurred_on: string, amount_krw: string}|null
     */
    private function snapshotOriginalRecord(array $snapshot): ?array
    {
        if (! $snapshot['available']) {
            return null;
        }
        $diff = $snapshot['diff'];
        $occurredOn = $diff['occurred_on']['original'] ?? null;
        $amount = $diff['amount_krw']['original'] ?? null;
        if ($occurredOn === null && $amount === null) {
            return null;
        }

        return [
            'occurred_on' => $occurredOn === null || $occurredOn === '' ? '—' : (string) $occurredOn,
            'amount_krw' => $amount === null ? '—' : number_format((int) $amount),
        ];
    }

    private function previewFieldLabel(string $key): string
    {
        $langKey = 'orders.preview.fields.'.$key;
        if (Lang::has($langKey)) {
            return (string) __($langKey);
        }

        return Str::headline($key);
    }

    private function permissionLabel(string $permission): string
    {
        $key = 'permissions.items.'.$permission;
        if (Lang::has($key)) {
            return (string) __($key);
        }
        $alt = 'permissions.actions.'.$permission;
        if (Lang::has($alt)) {
            return (string) __($alt);
        }

        return $permission;
    }

    private function statusLabel(string $status): string
    {
        $key = 'orders.statuses.'.$status;
        if ($status !== '' && Lang::has($key)) {
            return (string) __($key);
        }

        return $status === '' ? '—' : $status;
    }

    private function customerStatusLabel(string $status): string
    {
        $key = 'customers.statuses.'.$status;
        if ($status !== '' && Lang::has($key)) {
            return (string) __($key);
        }

        return $status === '' ? '—' : $status;
    }
}
