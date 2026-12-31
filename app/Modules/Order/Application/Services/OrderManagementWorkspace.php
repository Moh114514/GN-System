<?php

namespace App\Modules\Order\Application\Services;

use App\Modules\Agent\Application\Contracts\AgentReferenceReader;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Contracts\InternalUserReferenceReader;
use App\Modules\Auth\Application\Contracts\ReportUserReader;
use App\Modules\Auth\Application\Data\AccessContext;
use App\Modules\Config\Application\Contracts\InstitutionReferenceReader;
use App\Modules\Config\Application\Contracts\OrderDictionaryReader;
use App\Modules\Customer\Application\Contracts\CustomerOrderReferenceReader;
use App\Modules\Order\Application\Contracts\OrderLifecycleGateway;
use App\Modules\Order\Application\Data\OrderActionData;
use App\Modules\Order\Application\Data\OrderStatusChangeData;
use App\Modules\Order\Application\Data\OrderUpdateData;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Reminder\Application\Contracts\OrderReminderReader;
use App\Modules\Settlement\Application\Contracts\DailyCommissionGateway;
use App\Modules\Settlement\Application\Contracts\OrderFinancialReader;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

final readonly class OrderManagementWorkspace
{
    public function __construct(
        private CustomerOrderReferenceReader $customers,
        private AgentReferenceReader $agents,
        private InstitutionReferenceReader $institutions,
        private OrderDictionaryReader $dictionary,
        private OrderLifecycleGateway $lifecycle,
        private AuditRecorder $audit,
        private OrderReminderReader $reminders,
        private OrderFinancialReader $financials,
        private DailyCommissionGateway $commissions,
        private AccessContextResolver $access,
        private InternalUserReferenceReader $users,
        private ReportUserReader $userNames,
        private OrderStatusTransitionService $statusTransitions,
    ) {}

    /** @return array<string, array<int, array<string, mixed>>> */
    public function options(): array
    {
        $context = $this->access->current();
        $ownerUsers = [];
        if ($context->isSuperAdmin() || $context->hasScope('direct.customers.view', 'organization_read')) {
            foreach ($this->users->eligibleDirectCustomerManagers() as $owner) {
                $ownerUsers[(int) $owner['id']] = $owner;
            }
        }
        if ($context->hasScope('direct.customers.view', 'own') && $context->userId !== null) {
            $names = $this->userNames->namesByIds([$context->userId]);
            $ownerUsers[$context->userId] = ['id' => $context->userId, 'name' => $names[$context->userId] ?? __('customers.fallback.unknown_owner')];
        }
        $agents = array_values($this->agents->activeAgents());

        return [
            'owners' => array_values($ownerUsers),
            'agents' => $agents,
            'institutions' => array_values($this->institutions->activeInstitutions()),
            'treatment_projects' => $this->dictionary->activeItems('treatment_project'),
            'translator_languages' => $this->dictionary->activeItems('translator_language'),
        ];
    }

    /** @return array<string, mixed> */
    public function customer(int $customerId): array
    {
        return $this->customers->customerForOrder($customerId);
    }

    /** @return array<int, array<string, mixed>> */
    public function customerCandidates(string $search): array
    {
        return $this->customers->searchCustomersForOrder($search);
    }

    /**
     * @param  array{search?: string, status?: string, institution_id?: int|null, agent_id?: int|null, business_group_id?: int|null, date_field?: string, date_from?: string, date_to?: string, source_type?: string, owner_id?: int|null}  $filters
     * @return LengthAwarePaginator<int, array{
     *     id: int,
     *     customer_id: int,
     *     customer_name: string,
     *     customer_code: string,
     *     institution: string,
     *     source: string,
     *     source_type: string,
     *     project_name: string,
     *     amount_krw: int,
     *     status: string,
     *     occurred_on: string|null,
     *     settlement_date: array{date: string|null, state: 'confirmed'|'expected'|'unverified'}|null,
     *     completed_at: string|null,
     *     created_at: string|null
     * }>
     */
    public function paginate(array $filters, int $perPage, bool $includeDeleted = false): LengthAwarePaginator
    {
        $this->assertCanViewDeleted($includeDeleted);
        $query = $includeDeleted ? Order::onlyTrashed() : Order::query();
        $this->applyScope($query, $includeDeleted ? 'recycle_bin.view' : 'view');
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $customerIds = $this->customers->customerIdsForOrderSearch($search);
            $query->where(function ($inner) use ($search, $customerIds): void {
                $inner->where('project_name', 'ilike', '%'.$search.'%')
                    ->orWhereHas('items', function ($items) use ($search): void {
                        $items->where('project_snapshot', 'ilike', '%'.$search.'%');
                    })
                    ->orWhere('id', ctype_digit($search) ? (int) $search : 0);
                if ($customerIds !== []) {
                    $inner->orWhereIn('customer_id', $customerIds);
                }
            });
        }
        if (($filters['status'] ?? '') !== '') {
            $query->where('status', $filters['status']);
        }
        if (($filters['institution_id'] ?? null) !== null) {
            $query->where('institution_id', $filters['institution_id']);
        }
        if (($filters['agent_id'] ?? null) !== null) {
            $query->where('agent_id', $filters['agent_id']);
        }
        if (($filters['business_group_id'] ?? null) !== null) {
            $query->whereJsonContains('business_attribution_snapshot->business_group->business_group_id', (int) $filters['business_group_id']);
        }
        $dateField = (string) ($filters['date_field'] ?? 'created_at');
        if (! in_array($dateField, ['created_at', 'occurred_on'], true)) {
            throw ValidationException::withMessages(['dateField' => __('orders.errors.invalid_date_field')]);
        }
        $dateFrom = trim((string) ($filters['date_from'] ?? ''));
        $dateTo = trim((string) ($filters['date_to'] ?? ''));
        if ($dateFrom !== '') {
            $dateField === 'occurred_on'
                ? $query->whereDate('occurred_on', '>=', $dateFrom)
                : $query->where($dateField, '>=', $this->dateBoundary($dateFrom, false, 'dateFrom'));
        }
        if ($dateTo !== '') {
            $dateField === 'occurred_on'
                ? $query->whereDate('occurred_on', '<=', $dateTo)
                : $query->where($dateField, '<=', $this->dateBoundary($dateTo, true, 'dateTo'));
        }
        $sourceType = (string) ($filters['source_type'] ?? '');
        if ($sourceType !== '') {
            if (! in_array($sourceType, ['agent', 'direct'], true)) {
                throw ValidationException::withMessages(['sourceTypeFilter' => __('orders.errors.invalid_source_type')]);
            }
            $query->where('source_type', $sourceType);
        }
        if (($filters['owner_id'] ?? null) !== null) {
            $query->where('owner_id', (int) $filters['owner_id']);
        }

        $page = $query->latest('id')->paginate($perPage);
        $orders = $page->getCollection();
        $customerLabels = $this->customers->customersForOrders(
            $orders->pluck('customer_id')->map(fn ($id): int => (int) $id)->all(),
        );
        $agentLabels = $this->agents->agentsByIds(
            $orders->pluck('agent_id')->filter()->map(fn ($id): int => (int) $id)->all(),
        );
        $institutionLabels = $this->institutions->institutionsByIds(
            $orders->pluck('institution_id')->map(fn ($id): int => (int) $id)->all(),
        );

        $settlementDates = $includeDeleted ? [] : $this->financials->settlementDates($orders
            ->filter(static fn (Order $order): bool => $order->status === 'completed')
            ->mapWithKeys(static fn (Order $order): array => [(int) $order->id => [
                'occurred_on' => $order->occurred_on?->toDateString(),
                'source_type' => (string) $order->source_type,
            ]])->all());

        $items = $orders->map(function (Order $order) use ($customerLabels, $agentLabels, $institutionLabels, $settlementDates): array {
            $customer = $customerLabels[(int) $order->customer_id] ?? null;

            return [
                'id' => (int) $order->id,
                'customer_id' => (int) $order->customer_id,
                'customer_name' => (string) ($customer['name'] ?? __('orders.values.unknown_customer')),
                'customer_code' => (string) ($customer['code'] ?? __('orders.values.empty')),
                'institution' => (string) ($institutionLabels[(int) $order->institution_id]['name'] ?? __('orders.values.unknown_institution')),
                'source' => (string) ($order->source_type === 'direct'
                    ? ($customer['direct_channel_name'] ?? __('orders.values.direct_customer'))
                    : ($agentLabels[(int) $order->agent_id]['name'] ?? __('orders.values.unknown_agent'))),
                'source_type' => (string) $order->source_type,
                'project_name' => (string) $order->project_name,
                'amount_krw' => (int) $order->amount_krw,
                'status' => (string) $order->status,
                'occurred_on' => $order->occurred_on?->format('Y-m-d'),
                'settlement_date' => $settlementDates[(int) $order->id] ?? null,
                'completed_at' => $order->completed_at?->format('Y-m-d H:i'),
                'created_at' => $order->created_at?->format('Y-m-d H:i'),
            ];
        });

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

    /** @return array<string, mixed> */
    public function detail(int $orderId, bool $withActions = true): array
    {
        $candidate = Order::withTrashed()->findOrFail($orderId);
        $operation = $candidate->trashed() ? 'recycle_bin.view' : 'view';
        $query = $candidate->trashed() ? Order::withTrashed() : Order::query();
        $this->applyScope($query, $operation);
        $order = $query->findOrFail($orderId);
        $customer = $this->customers->customerForOrder((int) $order->customer_id);
        $institution = $this->institutions->institutionsByIds([(int) $order->institution_id])[(int) $order->institution_id] ?? null;
        $agent = $order->agent_id === null ? null : ($this->agents->agentsByIds([(int) $order->agent_id])[(int) $order->agent_id] ?? null);
        $items = $order->items()->orderBy('id')->get()->map(fn ($item): array => [
            'id' => (int) $item->id,
            'treatment_project_id' => $item->treatment_project_id === null ? null : (int) $item->treatment_project_id,
            'project_name' => (string) $item->project_snapshot,
            'specification' => $item->specification,
            'quantity' => (string) $item->quantity,
            'unit_price_krw' => (int) $item->unit_price_krw,
            'amount_krw' => (int) $item->amount_krw,
            'notes' => $item->notes,
        ])->all();
        if ($items === []) {
            $items = [[
                'id' => null,
                'treatment_project_id' => $order->treatment_project_id === null ? null : (int) $order->treatment_project_id,
                'project_name' => (string) $order->project_name,
                'specification' => null,
                'quantity' => '1',
                'unit_price_krw' => (int) $order->amount_krw,
                'amount_krw' => (int) $order->amount_krw,
                'notes' => $order->notes,
            ]];
        }
        $context = $this->access->current();
        // The financial reader scopes active order IDs. Keep recycle-bin detail reads
        // inside their own authorization path instead of querying that reader.
        $financial = $order->trashed()
            ? []
            : $this->financials->forOrder((int) $order->id, (int) $order->customer_id, (int) $order->amount_krw);
        $settlement = $financial['settlement'] ?? null;
        $settlementDate = $order->trashed() || $order->status !== 'completed' ? null : ($this->financials->settlementDates([
            (int) $order->id => [
                'occurred_on' => $order->occurred_on?->toDateString(),
                'source_type' => (string) $order->source_type,
            ],
        ])[(int) $order->id] ?? null);
        $paidSettlement = is_array($settlement)
            && in_array((string) ($settlement['status'] ?? ''), ['settled', 'paid', 'reconciled'], true);
        $ownerId = $customer['owner_id'];
        $agentId = $order->agent_id === null ? null : (int) $order->agent_id;
        $prefix = AccessContext::businessPrefix((string) $order->source_type);
        $canCancel = $order->status === 'pending' && ! $order->trashed() && $context->canAccess($prefix.'.orders.cancel', $ownerId, $agentId);
        $canReopen = $order->status === 'cancelled' && ! $order->trashed() && $context->canAccess($prefix.'.orders.reopen', $ownerId, $agentId);
        $canRollbackCompleted = $order->status === 'completed' && ! $order->trashed() && $context->canAccess($prefix.'.orders.rollback_completed', $ownerId, $agentId);
        $canDelete = ! $order->trashed() && $context->canAccess($prefix.'.orders.delete', $ownerId, $agentId);
        $canRestore = $order->trashed() && $context->canAccess($prefix.'.orders.restore', $ownerId, $agentId);
        $canDownloadEvidence = $context->canAccess($prefix.'.order_evidence.download', $ownerId, $agentId) && $context->canAccess($prefix.'.customers.sensitive.download', $ownerId, $agentId);
        $canCorrectPaid = $context->canAccess('settlements.paid_orders.correct', $ownerId, $agentId) && $paidSettlement && (string) $order->source_type === 'agent';
        $canEdit = $context->canAccess($prefix.'.orders.'.($order->status === 'completed' ? 'correct' : 'update'), $ownerId, $agentId)
            && in_array((string) $order->status, ['pending', 'completed'], true)
            && $order->deleted_at === null
            && ($settlement === null || $canCorrectPaid);
        $evidenceCount = (int) $order->evidenceFiles()->count();
        $actions = $withActions ? $this->lifecycle->describeActions((int) $order->id) : [];
        $snapshot = $withActions ? $this->lifecycle->previewAction((int) $order->id, 'complete_existing')['snapshot'] : [];
        $canUploadEvidence = $context->canAccess($prefix.'.order_evidence.upload', $ownerId, $agentId);
        $ownerName = null;
        if ($ownerId !== null) {
            $ownerNames = $this->userNames->namesByIds([(int) $ownerId]);
            $ownerName = $ownerNames[(int) $ownerId] ?? null;
        }

        return [
            'id' => (int) $order->id,
            'customer' => $customer,
            'institution' => $institution,
            'agent' => $agent,
            'source_type' => (string) $order->source_type,
            'project_name' => (string) $order->project_name,
            'amount_krw' => (int) $order->amount_krw,
            'status' => (string) $order->status,
            'occurred_on' => $order->occurred_on?->format('Y-m-d'),
            'completed_at' => $order->completed_at?->format('Y-m-d H:i'),
            'completion_precision' => (string) $order->completion_precision,
            'created_at' => $order->created_at?->format('Y-m-d H:i'),
            'updated_at' => $order->updated_at === null ? null : (string) $order->updated_at,
            'version' => $order->updated_at?->format('Y-m-d H:i:s'),
            'cancelled_at' => $order->cancelled_at === null ? null : (string) $order->cancelled_at,
            'cancellation_reason' => $order->cancellation_reason,
            'deleted_at' => $order->deleted_at === null ? null : (string) $order->deleted_at,
            'deletion_reason' => $order->deletion_reason,
            'translator_name' => $order->translator_name,
            'translator_language' => $order->translator_language_snapshot,
            'translator_language_id' => $order->translator_language_id,
            'treatment_project_id' => $order->treatment_project_id,
            'notes' => $order->notes,
            'items' => $items,
            'evidence_count' => $evidenceCount,
            'evidence' => ! $canDownloadEvidence ? [] : $order->evidenceFiles()->orderBy('type')->orderBy('id')->get()->map(fn ($file): array => [
                'id' => (int) $file->id,
                'type' => (string) $file->type,
                'original_name' => (string) $file->original_name,
                'size_bytes' => (int) $file->size_bytes,
            ])->all(),
            'actions' => $actions,
            'snapshot' => $snapshot,
            'can_edit' => $canEdit,
            'can_cancel' => $canCancel,
            'can_reopen' => $canReopen,
            'can_rollback_completed' => $canRollbackCompleted,
            'can_delete' => $canDelete,
            'can_restore' => $canRestore,
            'can_upload_evidence' => $canUploadEvidence,
            'financial' => $financial,
            'settlement_state' => $this->settlementState($order, $financial, $order->trashed()),
            'settlement_date' => $settlementDate,
            'owner_name' => $ownerName,
            'reminders' => $context->canAccess('reminders.view', $ownerId, $agentId) ? $this->reminders->forOrder((int) $order->id) : [],
            'audit' => array_map(fn ($entry): array => [
                'description' => $entry->description,
                'event' => $entry->event,
                'properties' => $entry->properties,
                'causer_id' => $entry->causerId,
                'occurred_at' => $entry->occurredAt->format('Y-m-d H:i'),
            ], $this->audit->trail($order, 'order')),
        ];
    }

    /**
     * Business-facing settlement chip shown next to the order status.
     *
     * @param  array<string, mixed>  $financial
     * @return array{key: string, label_key: string, tone: string, detail: string|null, has_correction: bool}
     */
    private function settlementState(Order $order, array $financial, bool $trashed): array
    {
        if ($trashed) {
            return [
                'key' => 'not_applicable',
                'label_key' => 'orders.detail.settlement_na',
                'tone' => 'zinc',
                'detail' => null,
                'has_correction' => false,
            ];
        }

        $status = (string) $order->status;
        $settlement = is_array($financial['settlement'] ?? null) ? $financial['settlement'] : null;
        $corrections = is_array($financial['corrections'] ?? null) ? $financial['corrections'] : [];
        if ((string) $order->source_type === 'direct') {
            $hasActiveCommission = is_array($financial['commission'] ?? null);
            if ($status === 'completed' && $hasActiveCommission) {
                return [
                    'key' => 'direct_active',
                    'label_key' => 'orders.detail.settlement_direct_active',
                    'tone' => 'amber',
                    'detail' => null,
                    'has_correction' => $corrections !== [],
                ];
            }
            if ($status === 'completed') {
                return [
                    'key' => 'unsettled',
                    'label_key' => 'orders.detail.settlement_unsettled',
                    'tone' => 'zinc',
                    'detail' => null,
                    'has_correction' => $corrections !== [],
                ];
            }

            return [
                'key' => 'not_settled',
                'label_key' => 'orders.detail.settlement_not_settled',
                'tone' => 'zinc',
                'detail' => null,
                'has_correction' => $corrections !== [],
            ];
        }

        if ($settlement !== null) {
            $settlementStatus = (string) ($settlement['status'] ?? 'pending_review');
            $tone = in_array($settlementStatus, ['settled', 'paid', 'reconciled'], true)
                ? 'green'
                : ($settlementStatus === 'rejected' ? 'red' : ($settlementStatus === 'pending_review' ? 'amber' : 'blue'));
            $periodStart = (string) ($settlement['period_start'] ?? '');
            $periodEnd = (string) ($settlement['period_end'] ?? '');
            $period = $periodStart !== '' && $periodEnd !== '' ? $periodStart.' ~ '.$periodEnd : null;

            return [
                'key' => 'settlement_'.$settlementStatus,
                'label_key' => 'settlements.settlement_statuses.'.$settlementStatus,
                'tone' => $tone,
                'detail' => $period,
                'has_correction' => $corrections !== [],
            ];
        }

        if ($status === 'completed') {
            return [
                'key' => 'awaiting_settlement',
                'label_key' => 'orders.detail.settlement_awaiting',
                'tone' => 'amber',
                'detail' => null,
                'has_correction' => $corrections !== [],
            ];
        }

        return [
            'key' => 'unsettled',
            'label_key' => 'orders.detail.settlement_unsettled',
            'tone' => 'zinc',
            'detail' => null,
            'has_correction' => $corrections !== [],
        ];
    }

    public function updatePending(OrderUpdateData $data, int $actorId, ?string $ipAddress): int
    {
        $this->assertVisible($data->orderId);
        $context = $this->access->current();
        $order = Order::query()->with('items')->findOrFail($data->orderId);
        $originalItems = $order->items->values();
        $projectId = $data->treatmentProjectId;
        $project = $projectId === null || (int) $order->treatment_project_id === $projectId
            ? null
            : $this->dictionary->activeItem($projectId, 'treatment_project');
        $language = $data->translatorLanguageId === null
            ? null
            : $this->dictionary->activeItem($data->translatorLanguageId, 'translator_language');
        $items = $data->items;
        foreach ($items as $index => $item) {
            $itemProjectId = (int) ($item['treatment_project_id'] ?? 0);
            $originalProjectId = isset($originalItems[$index]) && $originalItems[$index]->treatment_project_id !== null
                ? (int) $originalItems[$index]->treatment_project_id
                : null;
            if ($itemProjectId > 0 && $itemProjectId !== $originalProjectId) {
                $itemProject = $this->dictionary->activeItem($itemProjectId, 'treatment_project');
                $items[$index]['treatment_project_id'] = (int) $itemProject['id'];
                $items[$index]['project_name'] = (string) $itemProject['name'];
            } elseif ($itemProjectId === 0) {
                $items[$index]['treatment_project_id'] = null;
            }
        }
        if ($project !== null && isset($items[0])) {
            $items[0]['project_name'] = (string) $project['name'];
            $items[0]['treatment_project_id'] = (int) $project['id'];
        }

        return $this->lifecycle->updatePending(new OrderUpdateData(
            orderId: $data->orderId,
            institutionId: $data->institutionId,
            agentId: $data->agentId,
            projectName: $project['name'] ?? $data->projectName,
            amountKrw: $data->amountKrw,
            translatorName: $data->translatorName,
            notes: $data->notes,
            treatmentProjectId: $project['id'] ?? $projectId,
            translatorLanguageId: $language['id'] ?? null,
            translatorLanguageName: $language['name'] ?? null,
            occurredOn: $data->occurredOn,
            items: $items,
            reason: $data->reason,
            expectedUpdatedAt: $data->expectedUpdatedAt,
            requestId: $data->requestId,
            reasonCode: $data->reasonCode,
        ), $actorId, $ipAddress);
    }

    /** @return array{agent_name: string, grade_name: string, rate_bps: int, effective_month: string, rule_source: string} */
    public function previewCommissionCorrection(int $orderId, CarbonImmutable $occurredOn): array
    {
        $query = Order::query();
        $this->applyScope($query);
        $order = $query->findOrFail($orderId);
        if ($order->status !== 'completed' || $order->source_type !== 'agent' || $order->agent_id === null) {
            throw new DomainException(__('settlements.errors.commission_snapshot_invalid'));
        }
        $financial = $this->financials->forOrder((int) $order->id, (int) $order->customer_id, (int) $order->amount_krw);
        if (($financial['commission']['snapshot_valid'] ?? false) !== true) {
            throw new DomainException(__('settlements.errors.commission_snapshot_invalid'));
        }

        return $this->commissions->previewForOrder((int) $order->agent_id, (int) $order->institution_id, $occurredOn);
    }

    public function cancel(int $orderId, int $actorId, string $reason, ?string $ipAddress, ?string $expectedVersion = null, ?string $requestId = null, ?string $reasonCode = null): int
    {
        $this->assertVisible($orderId);

        return $this->lifecycle->cancel($orderId, $actorId, $reason, $ipAddress, $expectedVersion, $requestId, $reasonCode);
    }

    public function reopen(int $orderId, int $actorId, string $reason, ?string $ipAddress, ?string $expectedVersion = null, ?string $requestId = null, ?string $reasonCode = null): int
    {
        $this->assertVisible($orderId, true);

        return $this->lifecycle->reopen($orderId, $actorId, $reason, $ipAddress, $expectedVersion, $requestId, $reasonCode);
    }

    public function rollbackCompleted(int $orderId, int $actorId, string $reason, ?string $ipAddress, ?string $expectedVersion = null, ?string $requestId = null, ?string $reasonCode = null): int
    {
        $this->assertVisible($orderId);

        return $this->lifecycle->rollbackCompleted($orderId, $actorId, $reason, $ipAddress, $expectedVersion, $requestId, $reasonCode);
    }

    public function softDelete(int $orderId, int $actorId, string $reason, ?string $ipAddress, ?string $expectedVersion = null, ?string $requestId = null, ?string $reasonCode = null): int
    {
        // Keep retries of an already-applied soft delete reachable for the
        // gateway replay check even though the order is now in the recycle bin.
        $this->assertVisible($orderId, true);

        return $this->lifecycle->softDelete($orderId, $actorId, $reason, $ipAddress, $expectedVersion, $requestId, $reasonCode);
    }

    public function restore(int $orderId, int $actorId, ?string $ipAddress, ?string $expectedVersion = null, ?string $requestId = null): int
    {
        $this->assertVisible($orderId, true);

        return $this->lifecycle->restore($orderId, $actorId, $ipAddress, $expectedVersion, $requestId);
    }

    /** @return array<string, mixed> */
    public function previewAction(int $orderId, string $action): array
    {
        $candidate = Order::withTrashed()->findOrFail($orderId);
        if ($candidate->trashed()) {
            $this->assertCanViewDeleted(true);
        }
        $operation = $candidate->trashed() ? 'recycle_bin.view' : 'view';
        $query = $candidate->trashed() ? Order::withTrashed() : Order::query();
        $this->applyScope($query, $operation);
        $query->findOrFail($orderId);

        return $this->lifecycle->previewAction($orderId, $action);
    }

    public function completeExisting(OrderActionData $data): int
    {
        $this->assertVisible($data->orderId);

        return $this->lifecycle->completeExisting($data);
    }

    /** @return array<string, mixed> */
    public function statusTransitionPanel(int $orderId, ?string $targetStatus = null, ?string $occurredOn = null): array
    {
        return $this->statusTransitions->panel($orderId, $targetStatus, $occurredOn);
    }

    /** @return list<array<string, mixed>> */
    public function statusAppointmentCandidates(int $orderId, ?string $occurredOn = null): array
    {
        return $this->statusTransitions->candidates($orderId, $occurredOn);
    }

    public function changeStatus(OrderStatusChangeData $data): int
    {
        return $this->statusTransitions->changeStatus($data);
    }

    public function restoreCompletion(OrderActionData $data): int
    {
        $this->assertVisible($data->orderId, true);

        return $this->lifecycle->restoreCompletion($data);
    }

    public function voidCompleted(OrderActionData $data): int
    {
        $this->assertVisible($data->orderId);

        return $this->lifecycle->voidCompleted($data);
    }

    public function deleteWithEffects(OrderActionData $data): int
    {
        // A retry of an already-applied delete must reach the gateway replay
        // check even though the order is now in the recycle bin; a fresh
        // request against a trashed order is still rejected by the gateway.
        $this->assertVisible($data->orderId, true);

        return $this->lifecycle->deleteWithEffects($data);
    }

    /**
     * Unified delete entry: the server resolves soft_delete vs delete_with_effects
     * from the current order state, feature switches and recorded operation.
     */
    public function deleteOrder(OrderActionData $data): int
    {
        $this->assertVisible($data->orderId, true);

        return $this->statusTransitions->delete($data);
    }

    /**
     * Identify whether a request id already produced a recorded lifecycle
     * operation on this order. Presentation uses it only to decide whether a
     * submit belongs to the replay path; the gateway still validates the
     * stored action, payload hash, actor and current permissions.
     */
    public function recordedOperationAction(int $orderId, string $requestId): ?string
    {
        return $this->statusTransitions->recordedOperationAction($orderId, $requestId);
    }

    /**
     * Server-side impact preview for the order edit form. Mirrors the gateway's
     * financial-field rule so the direct payment-gap notice only appears when
     * saving really voids/rebuilds a direct commission.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{financial_fields_changed: bool, direct_commission_affected: bool, owner_changed: bool}
     */
    public function previewOrderUpdate(int $orderId, array $items, ?CarbonImmutable $occurredOn): array
    {
        $query = Order::query();
        $this->applyScope($query);
        $order = $query->findOrFail($orderId);

        $totalAmount = 0;
        foreach ($items as $item) {
            $amount = $item['amount_krw'] ?? null;
            if (! is_numeric($amount) || (int) $amount < 0) {
                return ['financial_fields_changed' => false, 'direct_commission_affected' => false, 'owner_changed' => false];
            }
            $totalAmount += (int) $amount;
        }
        $occurredOnChanged = $order->occurred_on?->toDateString() !== $occurredOn?->toDateString();
        $financialFieldsChanged = $totalAmount !== (int) $order->amount_krw || $occurredOnChanged;
        $affected = $order->status === 'completed' && $order->source_type === 'direct' && $financialFieldsChanged;
        $ownerChanged = false;
        if ($affected) {
            $facts = $this->financials->lifecycleLockFacts((int) $order->id);
            $active = $facts['direct_commission']['active'];
            $activeOwner = isset($active[0]['owner_id']) ? (int) $active[0]['owner_id'] : null;
            $currentOwner = $order->owner_id === null ? null : (int) $order->owner_id;
            $ownerChanged = $activeOwner !== null && $currentOwner !== null && $activeOwner !== $currentOwner;
        }

        return [
            'financial_fields_changed' => $financialFieldsChanged,
            'direct_commission_affected' => $affected,
            'owner_changed' => $ownerChanged,
        ];
    }

    private function assertCanViewDeleted(bool $includeDeleted): void
    {
        if ($includeDeleted && ! $this->access->current()->allowsAny(['direct.orders.recycle_bin.view', 'offline.orders.recycle_bin.view'])) {
            throw new AuthorizationException(__('orders.errors.recycle_bin_admin_only'));
        }
    }

    private function assertVisible(int $orderId, bool $withTrashed = false): void
    {
        $query = $withTrashed ? Order::withTrashed() : Order::query();
        $this->applyScope($query);
        $query->findOrFail($orderId);
    }

    public function canViewInstitutionReturns(): bool
    {
        return $this->access->current()->allows('institutions.returns.view');
    }

    /** @param Builder<Order> $query */
    private function applyScope(Builder $query, string $operation = 'view'): void
    {
        app(OrderAccessScope::class)->apply($query, $operation);
    }

    private function dateBoundary(string $date, bool $endOfDay, string $property): Carbon
    {
        $boundary = Carbon::createFromFormat('!Y-m-d', $date, (string) config('app.timezone'));
        if ($boundary === null || $boundary->format('Y-m-d') !== $date) {
            throw ValidationException::withMessages([$property => __('orders.errors.invalid_date')]);
        }

        return $endOfDay ? $boundary->endOfDay() : $boundary->startOfDay();
    }
}
