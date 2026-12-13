<?php

namespace App\Modules\Customer\Application\Services;

use App\Infrastructure\Time\BusinessClock;
use App\Modules\Agent\Application\Contracts\AgentAccessScopeReader;
use App\Modules\Agent\Application\Contracts\AgentBusinessAttributionReader;
use App\Modules\Agent\Application\Contracts\AgentReferenceReader;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Contracts\BusinessGroupMembershipReader;
use App\Modules\Auth\Application\Contracts\BusinessGroupReferenceReader;
use App\Modules\Auth\Application\Contracts\InternalUserReferenceReader;
use App\Modules\Auth\Application\Contracts\ReportUserReader;
use App\Modules\Auth\Application\Data\AccessContext;
use App\Modules\Config\Application\Contracts\InstitutionReferenceReader;
use App\Modules\Customer\Domain\BlindIndex;
use App\Modules\Customer\Domain\CustomerLabelLocalizer;
use App\Modules\Customer\Domain\SensitiveValueMasker;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Customer\Infrastructure\Models\CustomerContact;
use App\Modules\Customer\Infrastructure\Models\CustomerLifecycleStage;
use App\Modules\Customer\Infrastructure\Models\CustomerOwnerHistory;
use App\Modules\Customer\Infrastructure\Models\CustomerStatus;
use App\Modules\Customer\Infrastructure\Models\CustomerStatusHistory;
use App\Modules\Customer\Infrastructure\Models\CustomerStatusTransition;
use App\Modules\Customer\Infrastructure\Models\DirectCustomerChannel;
use App\Modules\Order\Application\Contracts\CustomerOrderGateway;
use App\Modules\Reminder\Application\Contracts\CustomerFollowupGateway;
use App\Support\DateRange;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

final readonly class CustomerDirectory
{
    public function __construct(
        private BlindIndex $blindIndex,
        private CustomerLabelLocalizer $labels,
        private SensitiveValueMasker $masker,
        private AgentReferenceReader $agents,
        private AgentBusinessAttributionReader $attributions,
        private AgentAccessScopeReader $agentScope,
        private InternalUserReferenceReader $assignableUsers,
        private ReportUserReader $userNames,
        private InstitutionReferenceReader $institutions,
        private CustomerOrderGateway $orders,
        private CustomerFollowupGateway $followups,
        private AuditRecorder $audit,
        private AccessContextResolver $access,
        private BusinessGroupMembershipReader $memberships,
        private BusinessGroupReferenceReader $groups,
        private BusinessClock $clock,
    ) {}

    /**
     * @param  array{search?: string, source_type?: string|null, status_id?: int|null, agent_id?: int|null, bd_manager_id?: int|null, institution_id?: int|null, owner_id?: int|null, owner_state?: string, transfer_status?: string, business_group_id?: int|null, created_from?: string, created_to?: string, followup_status?: string|null}  $filters
     * @return LengthAwarePaginator<int, array{id: int, code: string, name: string, contact_masked: string, document_masked: string, status: string, source_type: string, source: string, bd_manager_id: int|null, bd_manager: string|null, owner_id: int|null, owner: string|null, created_at: string|null}>
     */
    public function paginate(array $filters, int $perPage): LengthAwarePaginator
    {
        if (($filters['source_type'] ?? null) === 'agent') {
            $this->assertAgentCustomerAccess();
        } elseif (($filters['source_type'] ?? null) === 'direct') {
            $context = $this->access->current();
            $context->authorize('direct.customers.view');
        }
        $query = Customer::query()->with(['primaryContact', 'identityDocument', 'currentStatus', 'directChannel']);
        $this->applyScope($query);
        $context = $this->access->current();
        if (($filters['source_type'] ?? null) !== null) {
            $query->where('source_type', (string) $filters['source_type']);
        }
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $hash = $this->blindIndex->for($search);
            $sensitive = Customer::query()->select('customers.id');
            app(CustomerAccessScope::class)->apply($sensitive, 'sensitive.view');
            $contactCustomerIds = $hash === null
                ? []
                : CustomerContact::query()->where('lookup_hash', $hash)->whereIn('customer_id', $sensitive)->pluck('customer_id')->all();
            $query->where(function ($inner) use ($search, $contactCustomerIds): void {
                $inner->where('name', 'ilike', '%'.$search.'%')
                    ->orWhere('code', 'ilike', '%'.strtoupper($search).'%');
                if ($contactCustomerIds !== []) {
                    $inner->orWhereIn('customers.id', $contactCustomerIds);
                }
            });
        }
        if (($filters['status_id'] ?? null) !== null) {
            $query->where('current_status_id', $filters['status_id']);
        }
        if (($filters['agent_id'] ?? null) !== null) {
            $query->where('source_agent_id', $filters['agent_id']);
        }
        if (($filters['bd_manager_id'] ?? null) !== null) {
            $agentIds = $this->agentIdsForBdManager((int) $filters['bd_manager_id']);
            if ($agentIds === []) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('source_agent_id', $agentIds);
            }
        }
        if (($filters['institution_id'] ?? null) !== null) {
            $query->whereKey($this->orders->customerIdsForInstitution((int) $filters['institution_id']));
        }
        if (($filters['owner_id'] ?? null) !== null) {
            $query->where('owner_id', (int) $filters['owner_id']);
        }
        $businessGroupId = ($filters['business_group_id'] ?? null) === null ? null : (int) $filters['business_group_id'];
        if ($businessGroupId !== null) {
            $this->assertBusinessGroupVisible($businessGroupId, $context);
            $agentIds = $this->agentScope->agentIdsForBusinessGroups([$businessGroupId], $this->clock->now()->toDateString());
            if ($agentIds === []) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('source_agent_id', $agentIds);
            }
        }
        if (($filters['owner_state'] ?? null) === 'unassigned') {
            $query->whereNull('owner_id');
        }
        if (($filters['owner_state'] ?? null) === 'invalid') {
            $validOwnerIds = $this->memberships->activeCustomerServiceUserIds(
                $businessGroupId !== null
                    ? [$businessGroupId]
                    : ($context->isSuperAdmin() || $context->hasScope('offline.customers.view', 'organization_read')
                        ? null
                        : $context->businessGroupIds),
                $this->clock->now()->toDateString(),
            );
            $query->whereNotNull('owner_id');
            if ($validOwnerIds !== []) {
                $query->whereNotIn('owner_id', $validOwnerIds);
            }
        }
        if (($filters['transfer_status'] ?? null) === 'pending') {
            $query->whereExists(function ($transferQuery): void {
                $transferQuery->selectRaw('1')
                    ->from('customer_transfer_requests')
                    ->whereColumn('customer_transfer_requests.customer_id', 'customers.id')
                    ->where('customer_transfer_requests.status', 'pending');
            });
        }
        $createdRange = DateRange::fromDates($filters['created_from'] ?? null, $filters['created_to'] ?? null);
        if ($createdRange->startAt !== null) {
            $query->where('created_at', '>=', $createdRange->startAt);
        }
        if ($createdRange->endExclusive !== null) {
            $query->where('created_at', '<', $createdRange->endExclusive);
        }
        if (($filters['source_type'] ?? null) === 'direct' && ($filters['followup_status'] ?? null) !== null) {
            $context = $this->access->current();
            $context->authorize('direct.followups.view');
            app(CustomerAccessScope::class)->apply($query, 'followups.view');
            $status = (string) $filters['followup_status'];
            $customerIds = $this->followups->customerIdsWithFollowupStatus($status === 'none' ? 'pending' : $status, $this->clock->now());
            if ($status === 'none') {
                if ($customerIds !== []) {
                    $query->whereNotIn('customers.id', $customerIds);
                }
            } else {
                $query->whereIn('customers.id', $customerIds);
            }
        }

        if (($context->hasScope('offline.customers.view', 'own') || $context->hasScope('offline.customers.view', 'group'))
            && ! $context->hasScope('offline.customers.view', 'organization_read')
            && $context->hasScope('offline.customers.update', 'own')
            && ! $context->hasScope('offline.customers.update', 'group')
            && ! $context->hasScope('offline.customers.update', 'organization_read')
            && $context->userId !== null) {
            $query->orderByRaw('CASE WHEN owner_id = ? THEN 0 ELSE 1 END', [$context->userId]);
        }
        $page = $query->orderByDesc('customers.created_at')->orderByDesc('customers.id')->paginate($perPage);
        $agentIds = $page->getCollection()->pluck('source_agent_id')->filter()->map(fn ($id): int => (int) $id)->all();
        $agentLabels = $this->agents->agentsByIds($agentIds);
        $bdLabels = $this->bdLabelsForAgents($agentIds);
        $ownerIds = $page->getCollection()->pluck('owner_id')->filter()->map(fn ($id): int => (int) $id)->all();
        $ownerLabels = $this->userNames->namesByIds($ownerIds);

        $items = $page->getCollection()->map(function (Customer $customer) use ($agentLabels, $bdLabels, $ownerLabels, $context): array {
            $bd = $bdLabels[(int) $customer->source_agent_id] ?? null;
            $prefix = AccessContext::businessPrefix((string) $customer->source_type);
            $canViewSensitive = $context->canAccess(
                $prefix.'.customers.sensitive.view',
                $customer->owner_id === null ? null : (int) $customer->owner_id,
                $customer->source_agent_id === null ? null : (int) $customer->source_agent_id,
            );

            return [
                'id' => $customer->id,
                'code' => $customer->code,
                'name' => $customer->name,
                'contact_masked' => $canViewSensitive
                    ? $this->masker->mask(data_get($customer->primaryContact, 'value_encrypted'))
                    : __('customers.fallback.restricted'),
                'document_masked' => $canViewSensitive
                    ? $this->masker->mask(data_get($customer->identityDocument, 'number_encrypted'), 1, 3)
                    : __('customers.fallback.restricted'),
                'status' => $customer->currentStatus === null
                    ? __('customers.fallback.unset')
                    : $this->labels->status((string) $customer->currentStatus->key, $customer->currentStatus->name),
                'source_type' => (string) $customer->source_type,
                'source' => $customer->source_type === 'direct'
                    ? ($customer->directChannel === null
                        ? __('customers.fallback.unknown_source')
                        : (string) $customer->directChannel->name)
                    : (string) ($agentLabels[(int) $customer->source_agent_id]['name'] ?? __('customers.fallback.unknown_agent')),
                'bd_manager_id' => is_array($bd) ? $bd['user_id'] : null,
                'bd_manager' => is_array($bd) ? $bd['user_name'] : null,
                'owner_id' => $customer->owner_id === null ? null : (int) $customer->owner_id,
                'owner' => $customer->owner_id === null ? null : ($ownerLabels[(int) $customer->owner_id] ?? null),
                'created_at' => $customer->created_at?->format('Y-m-d H:i'),
            ];
        });

        if (($filters['source_type'] ?? null) === 'direct' && $this->access->current()->allows('direct.followups.view')) {
            $summaries = $this->followups->summariesForCustomers(
                $items->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(),
                $this->clock->now(),
            );
            $items = $items->map(fn (array $item): array => array_merge($item, $summaries[$item['id']] ?? [
                'last_followup_on' => null,
                'last_followup_content' => null,
                'next_followup_at' => null,
                'followup_status' => 'none',
            ]));
        }

        // PHPStan treats the inferred array shape as invariant even though it matches the declared shape.
        // @phpstan-ignore return.type
        return new LengthAwarePaginator(
            $items,
            $page->total(),
            $page->perPage(),
            $page->currentPage(),
            ['path' => request()->url(), 'query' => request()->query()],
        );
    }

    private function assertBusinessGroupVisible(int $businessGroupId, AccessContext $context): void
    {
        abort_unless(
            ($context->isSuperAdmin() || $context->hasScope('offline.customers.view', 'organization_read'))
                ? $this->groups->exists($businessGroupId, true)
                : in_array($businessGroupId, $context->businessGroupIds, true),
            404,
        );
    }

    /** @return array<string, mixed> */
    public function options(bool $forCustomerList = false): array
    {
        $this->assertAgentCustomerAccess();
        $agents = array_values($this->agents->activeAgents());
        if ($forCustomerList) {
            $visibleCustomers = Customer::query()->where('source_type', 'agent')->whereNotNull('source_agent_id');
            $this->applyScope($visibleCustomers);
            $visibleAgentIds = array_fill_keys(
                $visibleCustomers->distinct()->pluck('source_agent_id')->map(static fn (mixed $id): int => (int) $id)->all(),
                true,
            );
            $agents = array_values(array_filter($agents, static fn (array $agent): bool => isset($visibleAgentIds[(int) $agent['id']])));
        }

        return [
            'agents' => $agents,
            'bd_managers' => $this->bdManagerOptions($agents),
            'institutions' => array_values($this->institutions->activeInstitutions()),
            'direct_channels' => DirectCustomerChannel::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get(['id', 'code', 'name'])
                ->map(fn (DirectCustomerChannel $channel): array => [
                    'id' => (int) $channel->id,
                    'code' => (string) $channel->code,
                    'name' => (string) $channel->name,
                ])->all(),
            'statuses' => CustomerStatus::query()->where('is_active', true)->orderBy('sort_order')->get(['id', 'key', 'name', 'stage_id', 'sort_order'])
                ->map(fn (CustomerStatus $status): array => [
                    'id' => $status->id,
                    'key' => $status->key,
                    'name' => $this->labels->status((string) $status->key, $status->name),
                    'stage_id' => $status->stage_id,
                    'sort_order' => $status->sort_order,
                ])->all(),
            'stages' => CustomerLifecycleStage::query()->where('is_active', true)->orderBy('sort_order')->get(['id', 'key', 'name', 'sort_order'])
                ->map(fn (CustomerLifecycleStage $stage): array => [
                    'id' => $stage->id,
                    'key' => $stage->key,
                    'name' => $this->labels->stage((string) $stage->key, $stage->name),
                    'sort_order' => $stage->sort_order,
                ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function directCustomerOptions(bool $includeOwnerCandidates = false): array
    {
        $context = $this->access->current();
        $context->authorize('direct.customers.view');
        abort_unless(! $includeOwnerCandidates
            || $context->isSuperAdmin()
            || $context->hasScope('direct.customers.view', 'organization_read'), 403);
        $options = [
            'institutions' => array_values($this->institutions->activeInstitutions()),
            'direct_channels' => DirectCustomerChannel::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get(['id', 'code', 'name'])
                ->map(fn (DirectCustomerChannel $channel): array => [
                    'id' => (int) $channel->id,
                    'code' => (string) $channel->code,
                    'name' => (string) $channel->name,
                ])->all(),
            'statuses' => CustomerStatus::query()->where('is_active', true)->orderBy('sort_order')->get(['id', 'key', 'name', 'stage_id', 'sort_order'])
                ->map(fn (CustomerStatus $status): array => [
                    'id' => $status->id,
                    'key' => $status->key,
                    'name' => $this->labels->status((string) $status->key, $status->name),
                    'stage_id' => $status->stage_id,
                    'sort_order' => $status->sort_order,
                ])->all(),
            'stages' => CustomerLifecycleStage::query()->where('is_active', true)->orderBy('sort_order')->get(['id', 'key', 'name', 'sort_order'])
                ->map(fn (CustomerLifecycleStage $stage): array => [
                    'id' => $stage->id,
                    'key' => $stage->key,
                    'name' => $this->labels->stage((string) $stage->key, $stage->name),
                    'sort_order' => $stage->sort_order,
                ])->all(),
        ];
        if ($includeOwnerCandidates) {
            $options['users'] = $this->directOwnerCandidates();
        }

        return $options;
    }

    public function assertAgentCustomerAccess(): void
    {
        $context = $this->access->current();
        $context->authorize('offline.customers.view');
    }

    /** @return array{today: int, overdue: int, upcoming: int} */
    public function directFollowupStats(?int $ownerId = null): array
    {
        $context = $this->access->current();
        $context->authorize('direct.customers.view');
        if (! $context->allows('direct.followups.view')) {
            return ['today' => 0, 'overdue' => 0, 'upcoming' => 0];
        }
        $query = Customer::query()->where('source_type', 'direct');
        $this->applyScope($query);
        if ($ownerId !== null) {
            $query->where('owner_id', $ownerId);
        }

        $customerIds = $query->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

        return $this->followups->statusCountsForCustomers($customerIds, $this->clock->now());
    }

    /** @return list<array{id: int, name: string}> */
    public function ownerCandidates(): array
    {
        $users = $this->assignableUsers->eligibleUsers();
        $context = $this->access->current();
        $groupIds = $context->isSuperAdmin() || $context->hasScope('offline.customers.create', 'organization_read')
            ? null
            : $context->businessGroupIds;
        $allowedIds = $this->memberships->activeCustomerServiceUserIds($groupIds, $this->clock->now()->toDateString());
        $allowed = array_flip($allowedIds);

        return array_values(array_filter($users, fn (array $user): bool => isset($allowed[(int) $user['id']])));
    }

    /** @return list<array{id: int, name: string}> */
    public function visibleOwnerFilterOptions(): array
    {
        $query = Customer::query()->where('source_type', 'agent')->whereNotNull('owner_id');
        $this->applyScope($query);
        $ownerIds = $query->distinct()->pluck('owner_id')->map(static fn (mixed $id): int => (int) $id)->all();
        $names = $this->userNames->namesByIds($ownerIds);

        return collect($names)
            ->map(fn (string $name, int|string $id): array => ['id' => (int) $id, 'name' => $name])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    /** @param list<int|string> $agentIds
     * @return array<int, array{user_id: int, user_name: string}>
     */
    private function bdLabelsForAgents(array $agentIds): array
    {
        $date = $this->clock->now();
        $labels = [];
        foreach (array_values(array_unique(array_map('intval', $agentIds))) as $agentId) {
            if ($agentId <= 0) {
                continue;
            }
            $attribution = $this->attributions->forAgentOnDate($agentId, $date);
            $bd = is_array($attribution) && is_array($attribution['bd_manager'] ?? null)
                ? $attribution['bd_manager']
                : null;
            if ($bd !== null && isset($bd['user_id'])) {
                $labels[$agentId] = [
                    'user_id' => (int) $bd['user_id'],
                    'user_name' => (string) ($bd['user_name'] ?? ''),
                ];
            }
        }

        return $labels;
    }

    /** @return list<int> */
    private function agentIdsForBdManager(int $bdManagerId): array
    {
        if ($bdManagerId <= 0) {
            return [];
        }

        $query = Customer::query()
            ->where('source_type', 'agent')
            ->whereNotNull('source_agent_id');
        $this->applyScope($query);
        $agentIds = $query->distinct()->pluck('source_agent_id')->map(fn (mixed $id): int => (int) $id)->all();

        return array_values(array_filter($agentIds, function (int $agentId) use ($bdManagerId): bool {
            $labels = $this->bdLabelsForAgents([$agentId]);

            return ($labels[$agentId]['user_id'] ?? null) === $bdManagerId;
        }));
    }

    /** @param list<array{id: int, code: string, name: string, cooperation_status: string}> $agents
     * @return list<array{id: int, name: string}>
     */
    private function bdManagerOptions(array $agents): array
    {
        $context = $this->access->current();
        $agentIds = array_column($agents, 'id');
        if (! $context->isSuperAdmin() && ! $context->hasScope('offline.customers.view', 'organization_read')) {
            $agentIds = array_values(array_intersect($agentIds, $context->agentIds));
        }
        $labels = $this->bdLabelsForAgents($agentIds);
        $options = [];
        foreach ($labels as $label) {
            $id = $label['user_id'];
            $name = $label['user_name'];
            if ($id > 0 && $name !== '') {
                $options[$id] = ['id' => $id, 'name' => $name];
            }
        }

        usort($options, static fn (array $left, array $right): int => strcmp($left['name'], $right['name']));

        return $options;
    }

    public function canReadCompanyCustomers(): bool
    {
        $context = $this->access->current();

        return $context->canAccess('direct.customers.view') || $context->canAccess('offline.customers.view');
    }

    /** @return list<array{id: int, name: string}> */
    public function directOwnerCandidates(): array
    {
        return $this->assignableUsers->eligibleDirectCustomerManagers();
    }

    /** @return array<string, mixed> */
    public function profile(int $customerId, string $operation = 'view'): array
    {
        $customer = Customer::query()->with(['primaryContact', 'identityDocument', 'currentStatus', 'directChannel']);
        $this->applyScope($customer, $operation);
        $customer = $customer->findOrFail($customerId);
        $context = $this->access->current();
        abort_unless($context->canViewCustomer((string) $customer->source_type, $customer->source_agent_id, $customer->owner_id), 404);
        if ($operation !== 'view') {
            abort_unless(
                $context->canAccess(
                    AccessContext::businessPrefix((string) $customer->source_type).'.customers.'.$operation,
                    $customer->owner_id === null ? null : (int) $customer->owner_id,
                    $customer->source_agent_id === null ? null : (int) $customer->source_agent_id,
                ),
                404,
            );
        }
        $canViewSensitive = $context->canAccess(AccessContext::businessPrefix((string) $customer->source_type).'.customers.sensitive.view', $customer->owner_id === null ? null : (int) $customer->owner_id, $customer->source_agent_id === null ? null : (int) $customer->source_agent_id);

        $bd = $customer->source_agent_id === null
            ? null
            : $this->bdLabelsForAgents([(int) $customer->source_agent_id])[(int) $customer->source_agent_id] ?? null;

        return [
            'id' => $customer->id,
            'code' => $customer->code,
            'name' => $customer->name,
            'gender' => $customer->gender,
            'birth_date' => $customer->birth_date?->format('Y-m-d'),
            'source_agent_id' => $customer->source_agent_id,
            'source_type' => (string) $customer->source_type,
            'source_agent_name' => $customer->source_agent_id === null
                ? null
                : ($this->agents->agentsByIds([(int) $customer->source_agent_id])[(int) $customer->source_agent_id]['name'] ?? null),
            'bd_manager_id' => is_array($bd) ? $bd['user_id'] : null,
            'bd_manager_name' => is_array($bd) ? $bd['user_name'] : null,
            'direct_channel_id' => $customer->direct_channel_id === null ? null : (int) $customer->direct_channel_id,
            'direct_channel_name' => $customer->directChannel?->name,
            'current_status_id' => $customer->current_status_id,
            'current_status' => $customer->currentStatus === null
                ? null
                : $this->labels->status((string) $customer->currentStatus->key, $customer->currentStatus->name),
            'contact' => $canViewSensitive ? data_get($customer->primaryContact, 'value_encrypted') : null,
            'identity_document' => $canViewSensitive ? data_get($customer->identityDocument, 'number_encrypted') : null,
            'can_view_sensitive' => $canViewSensitive,
            'project_intention' => $customer->project_intention,
            'notes' => $customer->notes,
            'owner_id' => $customer->owner_id,
            'owner_name' => $customer->owner_id === null
                ? null
                : ($this->userNames->namesByIds([(int) $customer->owner_id])[(int) $customer->owner_id] ?? null),
            'arrived_at' => $customer->arrived_at?->format('Y-m-d H:i'),
            'created_at' => $customer->created_at?->format('Y-m-d H:i'),
        ];
    }

    /** @return array<string, mixed> */
    public function statusFlow(int $customerId): array
    {
        $customer = Customer::query();
        $this->applyScope($customer);
        $customer = $customer->findOrFail($customerId);
        $currentStatusId = $customer->current_status_id === null ? null : (int) $customer->current_status_id;
        $stages = CustomerLifecycleStage::query()
            ->orderBy('sort_order')
            ->orderBy('key')
            ->get(['id', 'key', 'name', 'sort_order', 'is_active']);
        $statuses = CustomerStatus::query()
            ->orderBy('sort_order')
            ->orderBy('key')
            ->get(['id', 'key', 'name', 'stage_id', 'sort_order', 'is_active']);
        $transitions = CustomerStatusTransition::query()
            ->orderBy('from_status_id')
            ->orderBy('to_status_id')
            ->get(['id', 'from_status_id', 'to_status_id', 'is_active']);
        $history = CustomerStatusHistory::query()
            ->where('customer_id', $customerId)
            ->orderBy('changed_at')
            ->orderBy('id')
            ->get(['from_status_id', 'to_status_id']);
        $visitedStatusIds = $history
            ->flatMap(fn (CustomerStatusHistory $history): array => [$history->from_status_id, $history->to_status_id])
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
        $visitedTransitionKeys = $history
            ->filter(fn (CustomerStatusHistory $history): bool => $history->from_status_id !== null)
            ->map(fn (CustomerStatusHistory $history): string => $this->statusTransitionKey((int) $history->from_status_id, (int) $history->to_status_id))
            ->unique()
            ->flip();
        $activeStatusIds = $statuses
            ->filter(fn (CustomerStatus $status): bool => (bool) $status->is_active)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $availableStatusIds = $transitions
            ->filter(fn (CustomerStatusTransition $transition): bool => $currentStatusId !== null
                && $transition->is_active
                && (int) $transition->from_status_id === $currentStatusId
                && in_array((int) $transition->to_status_id, $activeStatusIds, true))
            ->pluck('to_status_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $currentStatusSortOrder = $currentStatusId === null
            ? null
            : $statuses->firstWhere('id', $currentStatusId)?->sort_order;

        $statusData = $statuses->map(function (CustomerStatus $status) use ($currentStatusId, $visitedStatusIds, $availableStatusIds, $currentStatusSortOrder): array {
            $statusId = (int) $status->id;
            $isCurrent = $statusId === $currentStatusId;
            $isVisited = in_array($statusId, $visitedStatusIds, true);
            $isAvailable = in_array($statusId, $availableStatusIds, true);

            return [
                'id' => $statusId,
                'key' => (string) $status->key,
                'name' => $this->labels->status((string) $status->key, $status->name),
                'stage_id' => (int) $status->stage_id,
                'sort_order' => (int) $status->sort_order,
                'is_active' => (bool) $status->is_active,
                'is_visited' => $isVisited,
                'is_current' => $isCurrent,
                'is_available' => $isAvailable,
                'state' => $this->statusFlowState((bool) $status->is_active, $isCurrent, $isAvailable, $currentStatusSortOrder, (int) $status->sort_order),
            ];
        })->values();
        $statusesByStage = $statusData->groupBy('stage_id');
        $statusNames = $statusData->mapWithKeys(fn (array $status): array => [$status['id'] => $status['name']])->all();
        $statusStageIds = $statusData->mapWithKeys(fn (array $status): array => [$status['id'] => $status['stage_id']])->all();
        $stageIds = $stages->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();
        $adjacentStagePairs = [];
        foreach ($stageIds as $index => $fromStageId) {
            if (isset($stageIds[$index + 1])) {
                $adjacentStagePairs[] = [$fromStageId, $stageIds[$index + 1]];
            }
        }

        return [
            'current_status_id' => $currentStatusId,
            'adjacent_stage_pairs' => $adjacentStagePairs,
            'stages' => $stages->map(function (CustomerLifecycleStage $stage) use ($statusesByStage): array {
                $stageStatuses = $statusesByStage->get((int) $stage->id, collect())->values();
                $hasCurrentStatus = $stageStatuses->contains(fn (array $status): bool => (bool) $status['is_current']);

                return [
                    'id' => (int) $stage->id,
                    'key' => (string) $stage->key,
                    'name' => $this->labels->stage((string) $stage->key, $stage->name),
                    'sort_order' => (int) $stage->sort_order,
                    'is_active' => (bool) $stage->is_active,
                    'state' => ! $stage->is_active ? 'inactive' : ($hasCurrentStatus ? 'current' : 'active'),
                    'statuses' => $stageStatuses->all(),
                ];
            })->values()->all(),
            'statuses' => $statusData->all(),
            'transitions' => $transitions->map(function (CustomerStatusTransition $transition) use ($currentStatusId, $activeStatusIds, $visitedTransitionKeys, $statusNames, $statusStageIds): array {
                $fromStatusId = (int) $transition->from_status_id;
                $toStatusId = (int) $transition->to_status_id;

                return [
                    'id' => (int) $transition->id,
                    'from' => $fromStatusId,
                    'to' => $toStatusId,
                    'from_status_id' => $fromStatusId,
                    'to_status_id' => $toStatusId,
                    'from_status_name' => $statusNames[$fromStatusId] ?? __('customers.fallback.unknown_status'),
                    'to_status_name' => $statusNames[$toStatusId] ?? __('customers.fallback.unknown_status'),
                    'from_stage_id' => $statusStageIds[$fromStatusId] ?? null,
                    'to_stage_id' => $statusStageIds[$toStatusId] ?? null,
                    'is_active' => (bool) $transition->is_active,
                    'visited' => $visitedTransitionKeys->has($this->statusTransitionKey($fromStatusId, $toStatusId)),
                    'is_available' => $currentStatusId !== null
                        && (bool) $transition->is_active
                        && $fromStatusId === $currentStatusId
                        && in_array($toStatusId, $activeStatusIds, true),
                ];
            })->values()->all(),
            'available_next_status_ids' => array_values($availableStatusIds),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function timeline(int $customerId, ?string $type = null): array
    {
        $customer = Customer::query();
        $this->applyScope($customer);
        $customer = $customer->findOrFail($customerId);
        $context = $this->access->current();
        $prefix = AccessContext::businessPrefix((string) $customer->source_type);
        $ownerId = $customer->owner_id === null ? null : (int) $customer->owner_id;
        $agentId = $customer->source_agent_id === null ? null : (int) $customer->source_agent_id;
        /** @var array<int, array<string, mixed>> $events */
        $events = [
            ...($context->canAccess($prefix.'.orders.view', $ownerId, $agentId) ? $this->orders->timelineForCustomer($customerId) : []),
            ...($context->canAccess($prefix.'.followups.view', $ownerId, $agentId) ? $this->followups->timelineForCustomer($customerId) : []),
        ];

        $statusIds = CustomerStatusHistory::query()
            ->where('customer_id', $customerId)
            ->get()
            ->flatMap(fn (CustomerStatusHistory $history): array => [$history->from_status_id, $history->to_status_id])
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->all();
        $statuses = CustomerStatus::query()->whereKey($statusIds)->get(['id', 'key', 'name'])
            ->mapWithKeys(fn (CustomerStatus $status): array => [
                $status->id => $this->labels->status((string) $status->key, $status->name),
            ]);
        foreach (CustomerStatusHistory::query()->where('customer_id', $customerId)->get() as $history) {
            $events[] = [
                'type' => 'status',
                'occurred_at' => $history->changed_at->toIso8601String(),
                'title' => __('customers.timeline.status_changed'),
                'content' => ($history->from_status_id === null
                    ? __('customers.timeline.registered')
                    : ($statuses[$history->from_status_id] ?? __('customers.fallback.unknown_status')))
                    .' → '.($statuses[$history->to_status_id] ?? __('customers.fallback.unknown_status'))
                    .'（'.($history->from_status_id === null ? __('customers.timeline.customer_registered') : $history->reason).'）',
                'owner_id' => $history->changed_by,
                'meta' => [],
            ];
        }
        foreach (CustomerOwnerHistory::query()->where('customer_id', $customerId)->orderBy('effective_at')->orderBy('id')->get() as $history) {
            $events[] = [
                'type' => 'owner',
                'occurred_at' => $history->effective_at->toIso8601String(),
                'title' => __('customers.timeline.owner_changed'),
                'content' => __('customers.timeline.owner_changed_detail', ['reason' => $history->reason]),
                'owner_id' => $history->changed_by,
                'meta' => [
                    'from_owner_id' => $history->from_owner_id,
                    'to_owner_id' => $history->to_owner_id,
                    'source' => $history->source,
                ],
            ];
        }
        foreach ($this->audit->trail($customer, 'customer') as $entry) {
            if ($entry->event === 'status_changed') {
                continue;
            }
            $events[] = [
                'type' => $entry->event === 'created' ? 'created' : 'profile',
                'occurred_at' => $entry->occurredAt->toIso8601String(),
                'title' => $entry->description,
                'content' => $entry->event === 'updated' ? __('customers.timeline.profile_updated') : __('customers.timeline.customer_profile_created'),
                'owner_id' => $entry->causerId,
                'meta' => $entry->properties,
            ];
        }
        $hasCreatedEvent = false;
        foreach ($events as $event) {
            if (($event['type'] ?? null) === 'created') {
                $hasCreatedEvent = true;
                break;
            }
        }
        if (! $hasCreatedEvent) {
            $events[] = [
                'type' => 'created',
                'occurred_at' => $customer->created_at?->toIso8601String(),
                'title' => __('customers.timeline.customer_registered'),
                'content' => __('customers.timeline.customer_profile_created'),
                'owner_id' => $customer->owner_id,
                'meta' => [],
            ];
        }

        $institutionIds = [];
        $ownerIds = [];
        foreach ($events as $event) {
            if (isset($event['institution_id'])) {
                $institutionIds[] = (int) $event['institution_id'];
            }
            if (isset($event['owner_id'])) {
                $ownerIds[] = (int) $event['owner_id'];
            }
        }
        $institutionLabels = $this->institutions->institutionsByIds($institutionIds);
        $owners = $this->userNames->namesByIds($ownerIds);

        /** @var array<int, array<string, mixed>> $result */
        $result = [];
        foreach ($events as $event) {
            if ($type !== null && $type !== '' && $event['type'] !== $type) {
                continue;
            }
            $event['institution'] = isset($event['institution_id'])
                ? ($institutionLabels[(int) $event['institution_id']]['name'] ?? null)
                : null;
            $event['owner'] = isset($event['owner_id']) ? ($owners[$event['owner_id']] ?? null) : null;
            $result[] = $event;
        }
        usort(
            $result,
            fn (array $left, array $right): int => CarbonImmutable::parse($right['occurred_at'] ?? '1970-01-01')
                ->timestamp <=> CarbonImmutable::parse($left['occurred_at'] ?? '1970-01-01')->timestamp,
        );

        return $result;
    }

    private function statusFlowState(bool $isActive, bool $isCurrent, bool $isAvailable, ?int $currentSortOrder, int $statusSortOrder): string
    {
        if ($isCurrent) {
            return $isActive ? 'current' : 'current_inactive';
        }

        if (! $isActive) {
            return 'inactive';
        }

        if ($currentSortOrder !== null && $statusSortOrder < $currentSortOrder) {
            return 'completed';
        }

        return $isAvailable ? 'available' : 'unavailable';
    }

    /** @param Builder<Customer> $query */
    private function applyScope(Builder $query, string $operation = 'view'): void
    {
        app(CustomerAccessScope::class)->apply($query, $operation);
    }

    private function statusTransitionKey(int $fromStatusId, int $toStatusId): string
    {
        return $fromStatusId.':'.$toStatusId;
    }
}
