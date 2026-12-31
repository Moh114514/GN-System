<?php

namespace App\Modules\Order\Presentation\Livewire;

use App\Modules\Order\Application\Data\InstitutionReturnUploadData;
use App\Modules\Order\Application\Data\OrderEvidenceUploadData;
use App\Modules\Order\Application\Services\CustomerOrderRegistrationWorkspace;
use App\Modules\Order\Application\Services\InstitutionFormTemplateService;
use App\Modules\Order\Application\Services\InstitutionReturnAccess;
use App\Modules\Order\Application\Services\InstitutionReturnProcessor;
use DomainException;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

#[Layout('layouts.app')]
class InstitutionReturnCenter extends Component
{
    use WithFileUploads;

    public string $institutionId = '';

    public string $customerSearch = '';

    public string $customerId = '';

    /** @var array<string, mixed>|null */
    public ?array $selectedCustomer = null;

    /** @var array<int, array<string, mixed>> */
    public array $customerCandidates = [];

    public ?TemporaryUploadedFile $upload = null;

    /** @var array<int, TemporaryUploadedFile> */
    public array $communicationScreenshots = [];

    /** @var array<int, TemporaryUploadedFile> */
    public array $settlementReceipts = [];

    /** @var array<int, array{id: int, code: string, name: string}> */
    public array $institutions = [];

    public int $uploadResetKey = 0;

    public bool $uploadsClearedNotice = false;

    public function mount(InstitutionReturnAccess $access): void
    {
        $this->institutions = array_values($access->activeInstitutions());
    }

    public function updatedInstitutionId(): void
    {
        $this->clearPendingUploads();
    }

    public function updatedUpload(): void
    {
        $this->uploadsClearedNotice = false;
    }

    public function updatedCommunicationScreenshots(): void
    {
        $this->uploadsClearedNotice = false;
    }

    public function updatedSettlementReceipts(): void
    {
        $this->uploadsClearedNotice = false;
    }

    public function updatedCustomerSearch(InstitutionReturnAccess $access): void
    {
        $this->customerCandidates = $access->searchCustomers($this->customerSearch);
    }

    public function selectCustomer(int $customerId, InstitutionReturnAccess $access): void
    {
        if ((string) $customerId !== $this->customerId || $this->hasPendingUploads()) {
            $this->clearPendingUploads();
        }
        $this->selectedCustomer = $access->customer($customerId);
        $this->customerId = (string) $customerId;
        $this->customerSearch = '';
        $this->customerCandidates = [];
        $this->resetValidation('customerId');
    }

    public function clearCustomer(): void
    {
        $this->clearPendingUploads();
        $this->reset('customerId', 'selectedCustomer');
        $this->customerCandidates = [];
    }

    public function downloadTemplate(InstitutionFormTemplateService $templates): BinaryFileResponse
    {
        $this->validate([
            'institutionId' => ['required', 'integer'],
            'customerId' => ['required', 'integer'],
        ]);
        $generated = $templates->generate((int) $this->institutionId, (int) $this->customerId);

        return response()->download($generated['path'], $generated['filename'])->deleteFileAfterSend();
    }

    public function uploadReturn(InstitutionReturnProcessor $processor): void
    {
        $this->validate([
            'institutionId' => ['required', 'integer'],
            'customerId' => ['required', 'integer'],
            'upload' => ['required', 'file', 'mimes:xlsx,xlsm,xls', 'max:20480'],
            'communicationScreenshots' => ['required_without:settlementReceipts', 'array'],
            'communicationScreenshots.*' => ['file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:20480'],
            'settlementReceipts' => ['required_without:communicationScreenshots', 'array'],
            'settlementReceipts.*' => ['file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:20480'],
        ], [
            'communicationScreenshots.required_without' => __('orders.errors.order_evidence_required'),
            'settlementReceipts.required_without' => __('orders.errors.order_evidence_required'),
        ]);
        $actorId = Auth::id();
        abort_unless(is_int($actorId), 403);
        $contents = $this->upload?->get();
        if ($contents === false || $contents === null) {
            $this->addError('upload', __('orders.errors.institution_form_unreadable'));

            return;
        }

        try {
            $orderId = $processor->upload(new InstitutionReturnUploadData(
                institutionId: (int) $this->institutionId,
                customerId: (int) $this->customerId,
                originalName: $this->upload->getClientOriginalName(),
                extension: strtolower($this->upload->getClientOriginalExtension()),
                mimeType: $this->upload->getMimeType(),
                contents: $contents,
                actorId: $actorId,
                ipAddress: request()->ip(),
                evidence: [
                    ...$this->evidence($this->communicationScreenshots, 'communication_screenshot'),
                    ...$this->evidence($this->settlementReceipts, 'settlement_receipt'),
                ],
            ));
        } catch (DomainException $exception) {
            $this->addError('upload', $exception->getMessage());

            return;
        }

        $this->reset('upload', 'communicationScreenshots', 'settlementReceipts');
        $this->uploadsClearedNotice = false;
        $this->uploadResetKey++;
        Flux::toast(variant: 'success', text: __('orders.messages.institution_return_processed', ['id' => $orderId]));
    }

    public function render(CustomerOrderRegistrationWorkspace $workspace, InstitutionReturnAccess $access): View
    {
        $capabilities = $this->selectedCustomer !== null
            ? $workspace->capabilities((int) $this->selectedCustomer['id'])
            : $workspace->globalReturnCapabilities();

        if ($access->allowsAny(['direct.orders.view', 'offline.orders.view'])) {
            $backHref = route('orders.index');
            $backLabel = __('orders.back.order_center');
        } elseif ($access->allows('dashboard.view')) {
            $backHref = route('dashboard');
            $backLabel = __('orders.back.dashboard');
        } else {
            $backHref = route('access.index');
            $backLabel = __('orders.back.access');
        }

        return view('livewire.orders.institution-return-center', [
            'capabilities' => $capabilities,
            'hasPendingUploads' => $this->hasPendingUploads(),
            'backHref' => $backHref,
            'backLabel' => $backLabel,
        ])->title(__('orders.institution_return.title'));
    }

    private function hasPendingUploads(): bool
    {
        return $this->upload !== null
            || $this->communicationScreenshots !== []
            || $this->settlementReceipts !== [];
    }

    private function clearPendingUploads(): void
    {
        $hadUploads = $this->hasPendingUploads();
        $this->reset('upload', 'communicationScreenshots', 'settlementReceipts');
        $this->resetValidation([
            'upload',
            'communicationScreenshots',
            'communicationScreenshots.*',
            'settlementReceipts',
            'settlementReceipts.*',
        ]);
        $this->uploadResetKey++;
        if ($hadUploads) {
            $this->uploadsClearedNotice = true;
        }
    }

    /**
     * @param  array<int, TemporaryUploadedFile>  $files
     * @return array<int, OrderEvidenceUploadData>
     */
    private function evidence(array $files, string $type): array
    {
        return array_map(function (TemporaryUploadedFile $file) use ($type): OrderEvidenceUploadData {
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
        }, $files);
    }
}
