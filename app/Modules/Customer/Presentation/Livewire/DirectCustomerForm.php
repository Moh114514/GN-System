<?php

namespace App\Modules\Customer\Presentation\Livewire;

use App\Modules\Customer\Application\Data\CustomerProfileData;
use App\Modules\Customer\Application\Exceptions\CustomerCodeChanged;
use App\Modules\Customer\Application\Services\CustomerDirectory;
use App\Modules\Customer\Application\Services\CustomerPermissionAccess;
use App\Modules\Customer\Application\Services\CustomerProfileManager;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('layouts.app')]
class DirectCustomerForm extends Component
{
    #[Locked]
    public ?int $customerId = null;

    public string $name = '';

    public string $gender = '';

    public string $birthDate = '';

    public string $channelId = '';

    public string $ownerId = '';

    public string $contact = '';

    public string $identityDocument = '';

    public string $projectIntention = '';

    public string $notes = '';

    public string $institutionId = '';

    public string $arrivalAt = '';

    public string $translatorName = '';

    public bool $automaticCode = true;

    public string $confirmedCode = '';

    public bool $codeConfirmed = false;

    public bool $duplicateConfirmed = false;

    public bool $sensitiveConfirmation = false;

    /** @var array<int, int> */
    public array $duplicateIds = [];

    /** @var array<string, mixed> */
    public array $options = [];

    #[Locked]
    public bool $canChooseOwner = false;

    public string $originalContact = '';

    public string $originalIdentityDocument = '';

    public function mount(CustomerDirectory $directory, CustomerProfileManager $manager, CustomerPermissionAccess $access, ?int $customer = null): void
    {
        $this->customerId = $customer;
        $access->authorize($customer === null ? 'direct.customers.create' : 'direct.customers.update');
        $this->canChooseOwner = $customer === null
            && ($access->isSuperAdmin() || ($access->hasScope('direct.customers.create', 'organization_read')
                && $access->hasScope('direct.customers.view', 'organization_read')));
        $this->options = $directory->directCustomerOptions(
            $access->isSuperAdmin() || $access->hasScope('direct.customers.view', 'organization_read'),
        );

        if ($customer === null) {
            $this->ownerId = $access->hasScope('direct.customers.create', 'own')
                && ! $access->hasScope('direct.customers.create', 'organization_read')
                    ? (string) $access->userId()
                    : '';
            $this->confirmedCode = $manager->previewDirectCode();

            return;
        }

        $profile = $directory->profile($customer, 'update');
        abort_unless(($profile['source_type'] ?? null) === 'direct', 404);
        $this->name = (string) $profile['name'];
        $this->gender = (string) ($profile['gender'] ?? '');
        $this->birthDate = (string) ($profile['birth_date'] ?? '');
        $this->channelId = (string) ($profile['direct_channel_id'] ?? '');
        if (! in_array((int) $this->channelId, array_column($this->options['direct_channels'], 'id'), true)) {
            $this->options['direct_channels'][] = [
                'id' => (int) $this->channelId,
                'name' => (string) $profile['direct_channel_name'],
            ];
        }
        $this->ownerId = (string) ($profile['owner_id'] ?? '');
        $this->contact = (string) ($profile['contact'] ?? '');
        $this->identityDocument = (string) ($profile['identity_document'] ?? '');
        $this->projectIntention = (string) ($profile['project_intention'] ?? '');
        $this->notes = (string) ($profile['notes'] ?? '');
        $this->confirmedCode = (string) $profile['code'];
        $this->originalContact = $this->contact;
        $this->originalIdentityDocument = $this->identityDocument;
    }

    public function refreshCode(CustomerProfileManager $manager): void
    {
        $this->confirmedCode = $manager->previewDirectCode();
        $this->codeConfirmed = false;
    }

    public function save(CustomerProfileManager $manager, CustomerDirectory $directory): mixed
    {
        $currentChannelId = $this->customerId === null ? null : $directory->profile($this->customerId)['direct_channel_id'];
        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'gender' => ['nullable', 'string', 'max:16'],
            'birthDate' => ['nullable', 'date'],
            'channelId' => [
                'required',
                'integer',
                Rule::exists('direct_customer_channels', 'id')
                    ->where(fn ($query) => $query->where('is_active', true)->orWhere('id', $currentChannelId)),
            ],
            'contact' => ['nullable', 'string', 'max:255'],
            'identityDocument' => ['required', 'string', 'max:255'],
            'projectIntention' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
        if ($this->customerId === null) {
            $rules += [
                'institutionId' => ['required', 'integer'],
                'arrivalAt' => ['required', 'date_format:Y-m-d\\TH:i'],
                'translatorName' => ['nullable', 'string', 'max:255'],
                'confirmedCode' => ['required', 'string', 'max:48'],
                'codeConfirmed' => ['accepted'],
            ];
            if ($this->canChooseOwner) {
                $rules['ownerId'] = [
                    'nullable',
                    'integer',
                    Rule::in(array_map('intval', array_column($this->options['users'] ?? [], 'id'))),
                ];
            }
        }
        $this->validate($rules);

        $duplicates = $manager->duplicateCandidateIds($this->contact, $this->identityDocument, $this->customerId);
        if ($duplicates !== [] && ! $this->duplicateConfirmed) {
            $this->duplicateIds = $duplicates;
            $this->addError('duplicateConfirmed', __('customers.form.validation.duplicate'));

            return null;
        }

        $profile = new CustomerProfileData(
            name: $this->name,
            gender: $this->gender === '' ? null : $this->gender,
            birthDate: trim($this->birthDate) === '' ? null : CarbonImmutable::parse($this->birthDate),
            sourceAgentId: null,
            contactValue: $this->contact,
            identityDocument: $this->identityDocument,
            projectIntention: $this->projectIntention,
            notes: $this->notes === '' ? null : $this->notes,
            sourceType: 'direct',
            directChannelId: (int) $this->channelId,
        );
        $actorId = (int) Auth::id();

        if ($this->customerId !== null) {
            $manager->update(
                customerId: $this->customerId,
                profile: $profile,
                actorId: $actorId,
                sensitiveChangeConfirmed: $this->sensitiveConfirmation,
                ipAddress: request()->ip(),
            );
            Flux::toast(variant: 'success', text: __('customers.toasts.updated'));

            return $this->redirectRoute('direct-customers.show', ['customer' => $this->customerId], navigate: true);
        }

        try {
            $customerId = $manager->create(
                profile: $profile,
                institutionId: (int) $this->institutionId,
                arrivalAt: CarbonImmutable::parse($this->arrivalAt, (string) config('app.timezone')),
                translatorName: $this->translatorName === '' ? null : $this->translatorName,
                actorId: $actorId,
                ownerId: $this->ownerId === '' ? null : (int) $this->ownerId,
                confirmedCode: $this->confirmedCode,
                automaticCode: $this->automaticCode,
                ipAddress: request()->ip(),
            );
        } catch (CustomerCodeChanged) {
            $this->confirmedCode = $manager->previewDirectCode();
            $this->codeConfirmed = false;
            $this->addError('confirmedCode', __('customers.form.validation.code_changed'));

            return null;
        }

        Flux::toast(variant: 'success', text: __('customers.toasts.created'));

        return $this->redirectRoute('direct-customers.show', ['customer' => $customerId], navigate: true);
    }

    public function render(): View
    {
        $access = app(CustomerPermissionAccess::class);
        $access->authorize($this->customerId === null ? 'direct.customers.create' : 'direct.customers.update');
        $this->options = app(CustomerDirectory::class)->directCustomerOptions(
            $access->isSuperAdmin() || $access->hasScope('direct.customers.view', 'organization_read'),
        );
        if ($this->customerId !== null) {
            $profile = app(CustomerDirectory::class)->profile($this->customerId);
            $channelId = (int) ($profile['direct_channel_id'] ?? 0);
            if ($channelId > 0 && ! in_array($channelId, array_column($this->options['direct_channels'], 'id'), true)) {
                $this->options['direct_channels'][] = [
                    'id' => $channelId,
                    'name' => (string) $profile['direct_channel_name'],
                ];
            }
        }
        $this->canChooseOwner = $this->customerId === null
            && ($access->isSuperAdmin() || ($access->hasScope('direct.customers.create', 'organization_read')
                && $access->hasScope('direct.customers.view', 'organization_read')));

        return view('livewire.customers.direct-customer-form')
            ->title($this->customerId === null ? __('customers.direct.title.create') : __('customers.direct.title.edit'));
    }
}
