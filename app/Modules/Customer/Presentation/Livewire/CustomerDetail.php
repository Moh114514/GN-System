<?php

namespace App\Modules\Customer\Presentation\Livewire;

use App\Infrastructure\Time\BusinessClock;
use App\Modules\Customer\Application\Services\CustomerDirectory;
use App\Modules\Customer\Application\Services\CustomerFollowupManager;
use App\Modules\Customer\Application\Services\CustomerPermissionAccess;
use App\Modules\Customer\Application\Services\CustomerStatusApprovalManager;
use App\Modules\Customer\Application\Services\CustomerStatusManager;
use App\Modules\Customer\Application\Services\CustomerTransferManager;
use Carbon\CarbonImmutable;
use DomainException;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Component;

#[Layout('layouts.app')]
class CustomerDetail extends Component
{
    public int $customerId;

    public string $timelineType = '';

    public string $targetStatusId = '';

    public string $statusArrivedAt = '';

    public string $statusReason = '';

    public string $followupType = '';

    public string $followedUpOn = '';

    public string $followupContent = '';

    public string $followupResult = '';

    public string $nextFollowupAt = '';

    public ?int $activeReminderId = null;

    public string $transferTargetOwnerId = '';

    public string $transferReason = '';

    public string $transferReviewReason = '';

    public string $rollbackReviewReason = '';

    /** @var array<string, mixed> */
    public array $options = [];

    public function mount(int $customer, CustomerDirectory $directory, BusinessClock $clock): void
    {
        $profile = $directory->profile($customer);
        $isDirectCustomer = $profile['source_type'] === 'direct';
        if (request()->routeIs('direct-customers.show')) {
            abort_unless($isDirectCustomer, 404);
        }
        $this->customerId = $customer;
        $this->activeReminderId = request()->integer('reminder') ?: null;
        $this->options = $isDirectCustomer ? $directory->directCustomerOptions() : $directory->options();
        $this->followedUpOn = $clock->now()->toDateString();
        $this->followupType = __('customers.detail.followup.default_type');
        if ($isDirectCustomer && request()->routeIs('customers.show')) {
            $this->redirectRoute('direct-customers.show', array_filter([
                'customer' => $customer,
                'reminder' => $this->activeReminderId,
            ]), navigate: true);
        }
    }

    public function changeStatus(CustomerStatusManager $manager): void
    {
        $this->validate([
            'targetStatusId' => ['required', 'integer'],
            'statusArrivedAt' => ['nullable', 'date'],
            'statusReason' => ['required', 'string', 'max:1000'],
        ]);
        $arrivedAt = trim($this->statusArrivedAt) === ''
            ? null
            : CarbonImmutable::parse($this->statusArrivedAt, config('app.timezone'));
        $manager->change(
            customerId: $this->customerId,
            targetStatusId: (int) $this->targetStatusId,
            reason: $this->statusReason,
            actor: Auth::user(),
            ipAddress: request()->ip(),
            arrivedAt: $arrivedAt,
        );
        $this->reset('targetStatusId', 'statusArrivedAt', 'statusReason');
        $this->dispatch('customer-status-updated', customerId: $this->customerId);
        Flux::toast(variant: 'success', text: __('customers.toasts.status_updated'));
    }

    public function recordFollowup(CustomerFollowupManager $manager, CustomerDirectory $directory): void
    {
        $this->validate([
            'followupType' => ['required', 'string', 'max:32'],
            'followedUpOn' => ['required', 'date'],
            'followupContent' => ['required', 'string', 'max:5000'],
            'followupResult' => ['required', 'string', 'max:2000'],
            'nextFollowupAt' => ['nullable', 'date'],
        ]);
        try {
            $manager->record(
                customerId: $this->customerId,
                type: $this->followupType,
                followedUpOn: CarbonImmutable::parse($this->followedUpOn),
                content: $this->followupContent,
                actorId: (int) Auth::id(),
                ipAddress: request()->ip(),
                result: $this->followupResult,
                reminderId: $this->activeReminderId,
                nextFollowupAt: $this->nextFollowupAt === '' ? null : CarbonImmutable::parse($this->nextFollowupAt),
            );
        } catch (DomainException $exception) {
            Flux::toast(variant: 'danger', text: $exception->getMessage());

            return;
        }
        $this->reset('followupContent', 'followupResult', 'nextFollowupAt', 'activeReminderId');
        Flux::toast(variant: 'success', text: __('customers.toasts.followup_saved'));
        $route = $directory->profile($this->customerId)['source_type'] === 'direct' ? 'direct-customers.show' : 'customers.show';
        $this->redirectRoute($route, ['customer' => $this->customerId], navigate: true);
    }

    public function requestTransfer(CustomerTransferManager $manager): void
    {
        $this->validate([
            'transferTargetOwnerId' => ['required', 'integer'],
            'transferReason' => ['required', 'string', 'max:1000'],
        ]);
        $manager->request(
            customerId: $this->customerId,
            toOwnerId: (int) $this->transferTargetOwnerId,
            reason: $this->transferReason,
            actor: Auth::user(),
            ipAddress: request()->ip(),
        );
        $this->reset('transferTargetOwnerId', 'transferReason');
        Flux::toast(variant: 'success', text: __('customers.toasts.transfer_requested'));
    }

    public function withdrawTransfer(CustomerTransferManager $manager): void
    {
        $pending = $manager->pendingForCustomer($this->customerId);
        if ($pending !== null) {
            $manager->withdraw((int) $pending['id'], Auth::user(), request()->ip());
        }
        Flux::toast(variant: 'success', text: __('customers.toasts.transfer_withdrawn'));
    }

    public function approveTransfer(CustomerTransferManager $manager): void
    {
        $this->validate(['transferReviewReason' => ['required', 'string', 'max:1000']]);
        $pending = $manager->pendingForCustomer($this->customerId);
        abort_if($pending === null, 422, __('customers.transfer.errors.not_pending'));
        $manager->approve((int) $pending['id'], $this->transferReviewReason, Auth::user(), request()->ip());
        $this->reset('transferReviewReason');
        Flux::toast(variant: 'success', text: __('customers.toasts.transfer_approved'));
    }

    public function rejectTransfer(CustomerTransferManager $manager): void
    {
        $this->validate(['transferReviewReason' => ['required', 'string', 'max:1000']]);
        $pending = $manager->pendingForCustomer($this->customerId);
        abort_if($pending === null, 422, __('customers.transfer.errors.not_pending'));
        $manager->reject((int) $pending['id'], $this->transferReviewReason, Auth::user(), request()->ip());
        $this->reset('transferReviewReason');
        Flux::toast(variant: 'success', text: __('customers.toasts.transfer_rejected'));
    }

    public function directTransfer(CustomerTransferManager $manager): void
    {
        $this->validate([
            'transferTargetOwnerId' => ['required', 'integer'],
            'transferReason' => ['required', 'string', 'max:1000'],
        ]);
        $manager->direct(
            customerId: $this->customerId,
            toOwnerId: (int) $this->transferTargetOwnerId,
            reason: $this->transferReason,
            actor: Auth::user(),
            ipAddress: request()->ip(),
        );
        $this->reset('transferTargetOwnerId', 'transferReason');
        Flux::toast(variant: 'success', text: __('customers.toasts.transfer_completed'));
    }

    public function requestRollback(CustomerStatusApprovalManager $manager): void
    {
        $this->validate([
            'targetStatusId' => ['required', 'integer'],
            'statusReason' => ['required', 'string', 'max:1000'],
        ]);
        $manager->requestRollback(
            customerId: $this->customerId,
            targetStatusId: (int) $this->targetStatusId,
            reason: $this->statusReason,
            actor: Auth::user(),
            ipAddress: request()->ip(),
        );
        $this->reset('targetStatusId', 'statusReason');
        Flux::toast(variant: 'success', text: __('customers.toasts.rollback_requested'));
    }

    public function withdrawRollback(CustomerStatusApprovalManager $manager): void
    {
        $pending = $manager->pendingForCustomer($this->customerId);
        if ($pending !== null) {
            $manager->withdraw((int) $pending['id'], Auth::user());
        }
        Flux::toast(variant: 'success', text: __('customers.toasts.rollback_withdrawn'));
    }

    public function approveRollback(CustomerStatusApprovalManager $manager): void
    {
        $this->validate(['rollbackReviewReason' => ['required', 'string', 'max:1000']]);
        $pending = $manager->pendingForCustomer($this->customerId);
        abort_if($pending === null, 422, __('customers.status_approval.errors.not_pending'));
        $manager->approve((int) $pending['id'], $this->rollbackReviewReason, Auth::user(), request()->ip());
        $this->reset('rollbackReviewReason');
        Flux::toast(variant: 'success', text: __('customers.toasts.rollback_approved'));
    }

    public function rejectRollback(CustomerStatusApprovalManager $manager): void
    {
        $this->validate(['rollbackReviewReason' => ['required', 'string', 'max:1000']]);
        $pending = $manager->pendingForCustomer($this->customerId);
        abort_if($pending === null, 422, __('customers.status_approval.errors.not_pending'));
        $manager->reject((int) $pending['id'], $this->rollbackReviewReason, Auth::user());
        $this->reset('rollbackReviewReason');
        Flux::toast(variant: 'success', text: __('customers.toasts.rollback_rejected'));
    }

    #[On('customer-order-registered')]
    public function refreshAfterOrderRegistered(): void
    {
        // The event intentionally exists as a refresh boundary for the aggregated detail view.
    }

    public function render(
        CustomerDirectory $directory,
        CustomerTransferManager $transfers,
        CustomerStatusApprovalManager $approvals,
        CustomerPermissionAccess $access,
    ): View {
        $customer = $directory->profile($this->customerId);
        $sourceType = (string) $customer['source_type'];
        $prefix = $sourceType === 'direct' ? 'direct' : 'offline';
        $ownerId = $customer['owner_id'] === null ? null : (int) $customer['owner_id'];
        $agentId = $customer['source_agent_id'] === null ? null : (int) $customer['source_agent_id'];
        $canAccess = fn (string $permission): bool => $access->canAccess($permission, $ownerId, $agentId);
        $canReadTransferRequest = $canAccess($prefix.'.transfers.request')
            || $canAccess($prefix.'.transfers.withdraw')
            || $canAccess($prefix.'.transfers.review')
            || $canAccess($prefix.'.transfers.execute');
        $canReadRollbackRequest = $canAccess($prefix.'.customer_status.rollback.request')
            || $canAccess($prefix.'.customer_status.rollback.withdraw')
            || $canAccess($prefix.'.customer_status.rollback.review');
        $transferRequest = $canReadTransferRequest ? $transfers->pendingForCustomer($this->customerId) : null;
        $rollbackRequest = $canReadRollbackRequest ? $approvals->pendingForCustomer($this->customerId) : null;
        $canRequestTransfer = $canAccess($prefix.'.transfers.request') && $ownerId === $access->userId();
        $canWithdrawTransfer = $transferRequest !== null
            && (int) $transferRequest['requested_by'] === $access->userId()
            && $canAccess($prefix.'.transfers.withdraw');
        $canReviewTransfer = $transferRequest !== null && $canAccess($prefix.'.transfers.review');
        $canExecuteTransfer = $canAccess($prefix.'.transfers.execute');
        $canRequestRollback = $canAccess($prefix.'.customer_status.rollback.request') && $ownerId === $access->userId();
        $canWithdrawRollback = $rollbackRequest !== null
            && (int) $rollbackRequest['requested_by'] === $access->userId()
            && $canAccess($prefix.'.customer_status.rollback.withdraw');
        $canReviewRollback = $rollbackRequest !== null && $canAccess($prefix.'.customer_status.rollback.review');
        $ownerCandidates = ($canRequestTransfer || $canReviewTransfer || $canExecuteTransfer)
            ? $transfers->ownerCandidates($sourceType)
            : [];

        return view('livewire.customers.customer-detail', [
            'customer' => $customer,
            'statusFlow' => $directory->statusFlow($this->customerId),
            'timeline' => $directory->timeline($this->customerId, $this->timelineType),
            'ownerCandidates' => $ownerCandidates,
            'transferRequest' => $transferRequest,
            'rollbackRequest' => $rollbackRequest,
            'canEditProfile' => $canAccess($prefix.'.customers.update'),
            'canViewAppointment' => $canAccess($prefix.'.appointments.view'),
            'canChangeStatus' => $canAccess($prefix.'.customer_status.change'),
            'canCreateFollowup' => $canAccess($prefix.'.followups.create'),
            'canCreateReminder' => $canAccess('reminders.create'),
            'canCreateOrder' => $canAccess($prefix.'.orders.create'),
            'canRequestTransfer' => $canRequestTransfer,
            'canWithdrawTransfer' => $canWithdrawTransfer,
            'canReviewTransfer' => $canReviewTransfer,
            'canExecuteTransfer' => $canExecuteTransfer,
            'canRequestRollback' => $canRequestRollback,
            'canWithdrawRollback' => $canWithdrawRollback,
            'canReviewRollback' => $canReviewRollback,
        ])->title(__('customers.title.detail'));
    }
}
