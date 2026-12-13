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
class CustomerForm extends Component
{
    public ?int $customerId = null;

    public string $name = '';

    public string $gender = '';

    public string $birthDate = '';

    public string $sourceAgentId = '';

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

    #[Locked]
    public bool $ownerIsSelf = false;

    public string $originalContact = '';

    public string $originalIdentityDocument = '';

    public function mount(CustomerDirectory $directory, CustomerPermissionAccess $access, ?int $customer = null): void
    {
        $access->authorize($customer === null ? 'offline.customers.create' : 'offline.customers.update');
        $this->options = $directory->options();
        $this->customerId = $customer;
        if ($customer === null) {
            $this->ownerIsSelf = $access->hasScope('offline.customers.create', 'own')
                && ! $access->hasScope('offline.customers.create', 'group')
                && ! $access->hasScope('offline.customers.create', 'organization_read');
            $this->canChooseOwner = ! $this->ownerIsSelf
                && ($access->isSuperAdmin()
                    || $access->hasScope('offline.customers.create', 'group')
                    || $access->hasScope('offline.customers.create', 'organization_read'));
            if ($this->canChooseOwner) {
                $this->options['users'] = $directory->ownerCandidates();
            }
            $this->ownerId = $this->ownerIsSelf ? (string) $access->userId() : '';

            return;
        }

        $profile = $directory->profile($customer, 'update');
        abort_unless($profile['source_type'] === 'agent', 404);
        $this->name = (string) $profile['name'];
        $this->gender = (string) ($profile['gender'] ?? '');
        $this->birthDate = (string) ($profile['birth_date'] ?? '');
        $this->sourceAgentId = (string) ($profile['source_agent_id'] ?? '');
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
        $sourceId = (int) $this->sourceAgentId;
        if ($sourceId < 1) {
            $this->addError('confirmedCode', __('customers.form.validation.select_source'));

            return;
        }
        $this->confirmedCode = $manager->previewCode($sourceId);
        $this->codeConfirmed = false;
    }

    public function save(CustomerProfileManager $manager): mixed
    {
        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'gender' => ['nullable', 'string', 'max:16'],
            'birthDate' => ['nullable', 'date'],
            'sourceAgentId' => ['required', 'integer'],
            'contact' => ['nullable', 'string', 'max:255'],
            'identityDocument' => ['required', 'string', 'max:255'],
            'projectIntention' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
        if ($this->customerId === null) {
            $rules += [
                'ownerId' => [
                    'nullable',
                    'integer',
                    Rule::in(array_map('intval', array_column($this->options['users'] ?? [], 'id'))),
                ],
                'institutionId' => ['required', 'integer'],
                'arrivalAt' => ['required', 'date_format:Y-m-d\\TH:i'],
                'translatorName' => ['nullable', 'string', 'max:255'],
                'confirmedCode' => ['required', 'string', 'max:48'],
                'codeConfirmed' => ['accepted'],
            ];
        }
        $this->validate($rules);

        $duplicates = $manager->duplicateCandidateIds(
            $this->contact,
            $this->identityDocument,
            $this->customerId,
        );
        if ($duplicates !== [] && ! $this->duplicateConfirmed) {
            $this->duplicateIds = $duplicates;
            $this->addError('duplicateConfirmed', __('customers.form.validation.duplicate'));

            return null;
        }

        $profile = new CustomerProfileData(
            name: $this->name,
            gender: $this->gender === '' ? null : $this->gender,
            birthDate: trim($this->birthDate) === '' ? null : CarbonImmutable::parse($this->birthDate),
            sourceAgentId: (int) $this->sourceAgentId,
            contactValue: $this->contact,
            identityDocument: $this->identityDocument,
            projectIntention: $this->projectIntention,
            notes: $this->notes === '' ? null : $this->notes,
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

            return $this->redirectRoute('customers.show', ['customer' => $this->customerId], navigate: true);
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
            $this->confirmedCode = $manager->previewCode((int) $this->sourceAgentId);
            $this->codeConfirmed = false;
            $this->addError('confirmedCode', __('customers.form.validation.code_changed'));

            return null;
        }

        Flux::toast(variant: 'success', text: __('customers.toasts.created'));

        return $this->redirectRoute('customers.show', ['customer' => $customerId], navigate: true);
    }

    public function render(CustomerDirectory $directory): View
    {
        $access = app(CustomerPermissionAccess::class);
        $access->authorize($this->customerId === null ? 'offline.customers.create' : 'offline.customers.update');
        $this->options = $directory->options();
        $this->ownerIsSelf = $this->customerId === null
            && $access->hasScope('offline.customers.create', 'own')
            && ! $access->hasScope('offline.customers.create', 'group')
            && ! $access->hasScope('offline.customers.create', 'organization_read');
        $this->canChooseOwner = $this->customerId === null
            && ! $this->ownerIsSelf
            && ($access->isSuperAdmin()
                || $access->hasScope('offline.customers.create', 'group')
                || $access->hasScope('offline.customers.create', 'organization_read'));
        if ($this->canChooseOwner) {
            $this->options['users'] = $directory->ownerCandidates();
        }
        $directory->assertAgentCustomerAccess();

        return view('livewire.customers.customer-form')
            ->title(__('customers.title.form'));
    }
}
