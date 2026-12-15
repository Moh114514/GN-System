<?php

namespace App\Modules\Order\Application\Services;

use App\Infrastructure\Time\BusinessClock;
use App\Modules\Agent\Application\Contracts\AgentBusinessAttributionReader;
use App\Modules\Agent\Application\Contracts\AgentReferenceReader;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Config\Application\Contracts\InstitutionReferenceReader;
use App\Modules\Customer\Application\Contracts\CustomerOrderReferenceReader;
use App\Modules\Order\Application\Contracts\OrderLifecycleGateway;
use App\Modules\Order\Application\Data\OrderUpdateData;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Order\Infrastructure\Models\OrderItem;
use App\Modules\Reminder\Application\Contracts\TreatmentReminderGateway;
use App\Modules\Reminder\Application\Data\CompletedTreatmentData;
use App\Modules\Settlement\Application\Contracts\BdCommissionCorrectionGateway;
use App\Modules\Settlement\Application\Contracts\DailyCommissionGateway;
use App\Modules\Settlement\Application\Contracts\DirectOrderCommissionGateway;
use App\Modules\Settlement\Application\Contracts\OrderFinancialReader;
use App\Modules\Settlement\Application\Contracts\PaidOrderCorrectionGateway;
use App\Modules\Settlement\Application\Data\BdCommissionOrderData;
use App\Modules\Settlement\Application\Data\CompletedOrderCommissionCorrectionData;
use App\Modules\Settlement\Application\Data\DirectOrderCommissionData;
use App\Modules\Settlement\Application\Data\PaidOrderCorrectionData;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final readonly class DatabaseOrderLifecycleGateway implements OrderLifecycleGateway
{
    public function __construct(
        private AgentReferenceReader $agents,
        private InstitutionReferenceReader $institutions,
        private DailyCommissionGateway $commissions,
        private DirectOrderCommissionGateway $directCommissions,
        private TreatmentReminderGateway $reminders,
        private AuditRecorder $audit,
        private AccessContextResolver $access,
        private CustomerOrderReferenceReader $customers,
        private AgentBusinessAttributionReader $attributions,
        private BdCommissionCorrectionGateway $bdCommissions,
        private OrderFinancialReader $financials,
        private PaidOrderCorrectionGateway $paidCorrections,
        private BusinessClock $clock,
    ) {}

    public function updatePending(OrderUpdateData $data, int $actorId, ?string $ipAddress): int
    {
        return DB::transaction(function () use ($data, $actorId, $ipAddress): int {
            $order = Order::query()->lockForUpdate()->findOrFail($data->orderId);
            $this->assertVisible($order);
            $context = $this->access->current();
            app(OrderAccessScope::class)->authorize($order, $order->status === 'completed' ? 'correct' : 'update', $context);
            $financial = $this->financials->forOrder((int) $order->id, (int) $order->customer_id, (int) $order->amount_krw);
            $settlement = $financial['settlement'] ?? null;
            $paidSettlement = is_array($settlement)
                && in_array((string) ($settlement['status'] ?? ''), ['settled', 'paid', 'reconciled'], true);
            $paidAgentCorrection = $paidSettlement && (string) $order->source_type === 'agent';
            if (is_array($settlement) && ! $paidSettlement) {
                throw new DomainException(__('settlements.errors.order_in_settlement'));
            }
            if ($paidAgentCorrection) {
                app(OrderAccessScope::class)->authorize($order, 'settlements.paid_orders.correct', $context);
            }
            if (! in_array($order->status, ['pending', 'completed'], true) || $order->trashed() || $order->record_status !== 'active') {
                throw new DomainException(__('orders.errors.only_editable_order'));
            }
            if ($data->expectedUpdatedAt === null || $order->updated_at === null
                || CarbonImmutable::parse($data->expectedUpdatedAt)->format('Y-m-d H:i:s.u')
                    !== CarbonImmutable::parse($order->updated_at)->format('Y-m-d H:i:s.u')) {
                throw new DomainException(__('orders.errors.optimistic_lock'));
            }
            if (trim((string) $data->reason) === '') {
                throw new DomainException(__('orders.errors.order_edit_reason_required'));
            }
            if ((int) $order->institution_id !== $data->institutionId || $order->agent_id !== $data->agentId) {
                throw new DomainException(__('orders.errors.immutable_order_reference'));
            }
            $isDirect = (string) $order->source_type === 'direct';
            $this->assertEditableReferences($data, $isDirect);

            $occurredOn = $data->occurredOn ?? ($order->occurred_on === null ? null : CarbonImmutable::parse($order->occurred_on));
            $previousOccurredOn = $order->occurred_on === null ? null : CarbonImmutable::parse($order->occurred_on);
            $occurredOnChanged = $previousOccurredOn?->toDateString() !== $occurredOn?->toDateString();
            if ($order->status === 'completed' && $occurredOn === null) {
                throw new DomainException(__('orders.errors.occurred_on_required'));
            }
            if ($occurredOn !== null && $occurredOn->startOfDay()->gt($this->clock->now()->startOfDay())) {
                throw new DomainException(__('orders.errors.business_date_in_future'));
            }
            $items = $this->normalizeItems($data);
            $totalAmount = array_sum(array_column($items, 'amount_krw'));
            if ($totalAmount !== $data->amountKrw) {
                throw new DomainException(__('orders.errors.order_items_amount_mismatch'));
            }
            $financialFieldsChanged = $totalAmount !== (int) $order->amount_krw || $occurredOnChanged;

            if ($order->status === 'completed' && $paidAgentCorrection && $financialFieldsChanged) {
                $commission = $financial['commission'] ?? null;
                if (! is_array($commission) || ! isset($settlement['id'])) {
                    throw new DomainException(__('settlements.errors.paid_order_correction_context_missing'));
                }
                if (($commission['snapshot_valid'] ?? false) !== true) {
                    throw new DomainException(__('settlements.errors.commission_snapshot_invalid'));
                }
                $rate = $occurredOnChanged
                    ? $this->commissions->previewForOrder((int) $data->agentId, $data->institutionId, $occurredOn)
                    : [
                        'rate_bps' => (int) $commission['rate_bps'],
                        'rule_source' => (string) $commission['rule_source'],
                        'rule_id' => $commission['rule_id'] === null ? null : (int) $commission['rule_id'],
                        'effective_month' => $commission['effective_month'] === null ? null : (string) $commission['effective_month'],
                    ];
                $newCommissionAmount = BigDecimal::of($totalAmount)
                    ->multipliedBy((int) $rate['rate_bps'])
                    ->dividedBy(10000, 0, RoundingMode::HalfUp)
                    ->toInt();
                $this->paidCorrections->record(new PaidOrderCorrectionData(
                    orderId: (int) $order->id,
                    sourceType: (string) $order->source_type,
                    customerOwnerId: $this->customers->customerForOrder((int) $order->customer_id)['owner_id'],
                    agentId: (int) $order->agent_id,
                    orderCommissionId: (int) $commission['id'],
                    originalSettlementId: (int) $settlement['id'],
                    oldAmountKrw: (int) $order->amount_krw,
                    oldCommissionKrw: (int) $commission['amount_krw'],
                    oldRateBps: (int) $commission['rate_bps'],
                    oldOccurredOn: CarbonImmutable::parse($order->occurred_on),
                    newAmountKrw: $totalAmount,
                    newCommissionKrw: $newCommissionAmount,
                    newRateBps: (int) $rate['rate_bps'],
                    newOccurredOn: $occurredOn,
                    reason: trim((string) $data->reason),
                    actorId: $actorId,
                    correctionKey: hash('sha256', 'paid-order-correction:'.$order->id.':'.$data->expectedUpdatedAt),
                    newRuleSource: (string) $rate['rule_source'],
                    newRuleId: $rate['rule_id'] === null ? null : (int) $rate['rule_id'],
                    newEffectiveMonth: $rate['effective_month'] === null ? null : (string) $rate['effective_month'],
                    oldRuleSource: (string) $commission['rule_source'],
                    oldRuleId: $commission['rule_id'] === null ? null : (int) $commission['rule_id'],
                    oldEffectiveMonth: $commission['effective_month'] === null ? null : (string) $commission['effective_month'],
                ));
            }

            if ($order->status === 'completed' && $financialFieldsChanged && ! $paidAgentCorrection) {
                if ($isDirect) {
                    $this->directCommissions->voidForOrder((int) $order->id, $actorId, (string) $data->reason);
                } else {
                    $this->commissions->correctForCompletedOrder(new CompletedOrderCommissionCorrectionData(
                        orderId: (int) $order->id,
                        agentId: (int) $order->agent_id,
                        institutionId: (int) $order->institution_id,
                        currentOrderAmountKrw: (int) $order->amount_krw,
                        newOrderAmountKrw: $totalAmount,
                        occurredOn: $occurredOn,
                        occurredOnChanged: $occurredOnChanged,
                        reason: trim((string) $data->reason),
                        actorId: $actorId,
                        ipAddress: $ipAddress,
                    ));
                }
            }
            $beforeBdCommission = $order->status === 'completed' && ! $isDirect && $financialFieldsChanged ? $this->bdCommissionData($order) : null;

            $beforeItems = $order->items()->orderBy('id')->get()->toArray();
            $before = $order->only([
                'customer_id', 'institution_id', 'agent_id', 'source_return_file_id', 'occurred_on',
                'amount_krw', 'treatment_project_id', 'treatment_project_snapshot',
                'translator_name', 'translator_language_id', 'translator_language_snapshot', 'notes',
                'business_attribution_snapshot',
            ]);
            $projectName = (string) ($items[0]['project_name'] ?? trim($data->projectName));
            $projectSnapshot = $projectName;
            if ($data->treatmentProjectId !== null && (int) $order->treatment_project_id === $data->treatmentProjectId) {
                $projectName = (string) $order->project_name;
                $projectSnapshot = (string) ($order->treatment_project_snapshot ?: $order->project_name);
            }
            $languageSnapshot = $data->translatorLanguageId === null
                ? null
                : $data->translatorLanguageName;
            if ($data->translatorLanguageId !== null && (int) $order->translator_language_id === $data->translatorLanguageId) {
                $languageSnapshot = $order->translator_language_snapshot;
            }
            $order->update([
                'project_name' => $projectName,
                'amount_krw' => $data->amountKrw,
                'settlement_excluded' => $order->settlement_excluded || ($paidAgentCorrection && $financialFieldsChanged),
                'treatment_project_snapshot' => $projectSnapshot,
                'treatment_project_id' => $data->treatmentProjectId,
                'translator_language_id' => $data->translatorLanguageId,
                'translator_language_snapshot' => $languageSnapshot,
                'translator_name' => $data->translatorName,
                'notes' => $data->notes,
                'occurred_on' => $occurredOn,
                'completed_on' => $order->status === 'completed' ? $occurredOn : $order->completed_on,
                // completed_at is the first formal registration timestamp. A business-date
                // correction must not rewrite when the order was actually registered.
                'completed_at' => $order->completed_at,
                'updated_at' => $this->nextUpdatedAt($order->updated_at),
                'business_attribution_snapshot' => ! $occurredOnChanged || $occurredOn === null || $isDirect
                    ? $order->business_attribution_snapshot
                    : [
                        ...((array) $order->business_attribution_snapshot),
                        'agent' => $this->agents->agentById($data->agentId),
                        'business_group' => $this->attributions->forAgentOnDate($data->agentId, $occurredOn),
                        'occurred_on' => $occurredOn->toDateString(),
                    ],
            ]);
            $order->items()->delete();
            foreach ($items as $index => $item) {
                OrderItem::query()->create([
                    'order_id' => $order->id,
                    'treatment_project_id' => $item['treatment_project_id'] ?? ($index === 0 ? $data->treatmentProjectId : null),
                    'project_snapshot' => $item['project_name'],
                    'specification' => $item['specification'],
                    'quantity' => $item['quantity'],
                    'unit_price_krw' => $item['unit_price_krw'],
                    'amount_krw' => $item['amount_krw'],
                    'notes' => $item['notes'],
                ]);
            }

            if ($order->status === 'completed' && $occurredOnChanged && $isDirect) {
                // Follow-up reminders are anchored on the consumption date; a
                // corrected business date must move them away from the registration date.
                $this->reminders->schedule(new CompletedTreatmentData(
                    orderId: (int) $order->id,
                    customerId: (int) $order->customer_id,
                    projectName: $projectName,
                    completedOn: $occurredOn,
                    ownerId: $order->owner_id === null ? null : (int) $order->owner_id,
                    actorId: $actorId,
                    sourceType: 'direct',
                    visitId: $order->appointment_id === null ? null : (int) $order->appointment_id,
                ));
            }

            if ($order->status === 'completed') {
                if ($isDirect && $financialFieldsChanged) {
                    $this->directCommissions->recordForCompletedOrder(new DirectOrderCommissionData(
                        orderId: (int) $order->id,
                        ownerId: (int) $order->owner_id,
                        orderAmountKrw: (int) $order->amount_krw,
                        completedAt: $order->completed_at ?? $occurredOn->startOfDay(),
                        directChannel: data_get($order->business_attribution_snapshot, 'direct_channel'),
                        actorId: $actorId,
                        ipAddress: $ipAddress,
                    ));
                }
                if ($beforeBdCommission !== null) {
                    $this->bdCommissions->onOrderCorrected(
                        $beforeBdCommission,
                        $this->bdCommissionData($order),
                        $actorId,
                        $ipAddress,
                    );
                }
            }

            $after = [
                ...$order->only(array_keys($before)),
                'items' => $items,
            ];
            $this->audit->record(
                description: __('orders.audit.updated'),
                properties: ['before' => [...$before, 'items' => $beforeItems], 'after' => $after, 'reason' => trim((string) $data->reason)],
                causerId: $actorId,
                subject: $order,
                logName: 'order',
                event: 'updated',
                ipAddress: $ipAddress,
                messageKey: 'orders.audit.updated',
            );

            return (int) $order->id;
        });
    }

    public function cancel(int $orderId, int $actorId, string $reason, ?string $ipAddress): int
    {
        return DB::transaction(function () use ($orderId, $actorId, $reason, $ipAddress): int {
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);
            $this->assertVisible($order);
            app(OrderAccessScope::class)->authorize($order, 'cancel');
            if ($order->status !== 'pending') {
                throw new DomainException(__('orders.errors.only_pending_cancel'));
            }
            $order->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'cancelled_by' => $actorId,
                'cancellation_reason' => trim($reason),
            ]);
            $this->audit->record(
                description: __('orders.audit.cancelled'),
                properties: ['reason' => trim($reason)],
                causerId: $actorId,
                subject: $order,
                logName: 'order',
                event: 'cancelled',
                ipAddress: $ipAddress,
                messageKey: 'orders.audit.cancelled',
            );

            return (int) $order->id;
        });
    }

    public function reopen(int $orderId, int $actorId, string $reason, ?string $ipAddress): int
    {
        return DB::transaction(function () use ($orderId, $actorId, $reason, $ipAddress): int {
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);
            $this->assertVisible($order);
            app(OrderAccessScope::class)->authorize($order, 'reopen');
            if ($order->status !== 'cancelled' || $order->trashed()) {
                throw new DomainException(__('orders.errors.only_cancelled_reopen'));
            }
            $order->update([
                'status' => 'pending',
                'cancelled_at' => null,
                'cancelled_by' => null,
                'cancellation_reason' => null,
            ]);
            $this->audit->record(
                description: __('orders.audit.reopened'),
                properties: ['reason' => trim($reason)],
                causerId: $actorId,
                subject: $order,
                logName: 'order',
                event: 'reopened',
                ipAddress: $ipAddress,
                messageKey: 'orders.audit.reopened',
            );

            return (int) $order->id;
        });
    }

    public function rollbackCompleted(int $orderId, int $actorId, string $reason, ?string $ipAddress): int
    {
        return DB::transaction(function () use ($orderId, $actorId, $reason, $ipAddress): int {
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);
            $this->assertVisible($order);
            app(OrderAccessScope::class)->authorize($order, 'rollback_completed');
            if ($order->status !== 'completed') {
                throw new DomainException(__('orders.errors.only_completed_rollback'));
            }

            $before = $order->only(['status', 'completed_on', 'completed_at', 'completion_precision']);
            $beforeBdCommission = (string) $order->source_type === 'agent' ? $this->bdCommissionData($order) : null;
            if ((string) $order->source_type === 'direct') {
                $this->directCommissions->voidForOrder($orderId, $actorId, $reason);
            } else {
                $this->commissions->rollbackForOrder($orderId);
            }
            $this->reminders->cancelForOrder($orderId, $actorId, $reason);
            $order->update([
                'status' => 'pending',
                'completed_on' => null,
                'occurred_on' => null,
                'completed_at' => null,
                'completion_precision' => 'date',
            ]);
            if ($beforeBdCommission !== null) {
                $this->bdCommissions->onOrderCorrected($beforeBdCommission, null, $actorId, $ipAddress);
            }
            $this->audit->record(
                description: __('orders.audit.rolled_back'),
                properties: [
                    'before' => $before,
                    'after' => $order->only(['status', 'completed_on', 'completed_at', 'completion_precision']),
                    'reason' => trim($reason),
                ],
                causerId: $actorId,
                subject: $order,
                logName: 'order',
                event: 'completion_rolled_back',
                ipAddress: $ipAddress,
                messageKey: 'orders.audit.rolled_back',
            );

            return (int) $order->id;
        });
    }

    public function softDelete(int $orderId, int $actorId, string $reason, ?string $ipAddress): int
    {
        return DB::transaction(function () use ($orderId, $actorId, $reason, $ipAddress): int {
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);
            $this->assertVisible($order);
            app(OrderAccessScope::class)->authorize($order, 'delete');
            if ($order->status !== 'cancelled') {
                throw new DomainException(__('orders.errors.only_cancelled_delete'));
            }
            $order->update(['deleted_by' => $actorId, 'deletion_reason' => trim($reason)]);
            $order->delete();
            $this->audit->record(
                description: __('orders.audit.soft_deleted'),
                properties: ['reason' => trim($reason)],
                causerId: $actorId,
                subject: $order,
                logName: 'order',
                event: 'deleted',
                ipAddress: $ipAddress,
                messageKey: 'orders.audit.soft_deleted',
            );

            return (int) $order->id;
        });
    }

    public function restore(int $orderId, int $actorId, ?string $ipAddress): int
    {
        return DB::transaction(function () use ($orderId, $actorId, $ipAddress): int {
            $order = Order::withTrashed()->lockForUpdate()->findOrFail($orderId);
            $this->assertVisible($order);
            app(OrderAccessScope::class)->authorize($order, 'restore');
            if ($order->status !== 'cancelled' || ! $order->trashed()) {
                throw new DomainException(__('orders.errors.only_cancelled_restore'));
            }
            $order->restore();
            $order->update(['deleted_by' => null, 'deletion_reason' => null]);
            $this->audit->record(
                description: __('orders.audit.restored'),
                properties: [],
                causerId: $actorId,
                subject: $order,
                logName: 'order',
                event: 'restored',
                ipAddress: $ipAddress,
                messageKey: 'orders.audit.restored',
            );

            return (int) $order->id;
        });
    }

    private function assertEditableReferences(OrderUpdateData $data, bool $isDirect): void
    {
        if ($this->institutions->institutionsByIds([$data->institutionId]) === []) {
            throw new DomainException(__('orders.errors.institution_unavailable'));
        }
        if ($isDirect) {
            if ($data->agentId !== null) {
                throw new DomainException(__('orders.errors.agent_not_allowed_for_direct_customer'));
            }

            return;
        }
        if ($data->agentId === null || $data->agentId < 1) {
            throw new DomainException(__('orders.errors.agent_required'));
        }
        $agent = $this->agents->agentById($data->agentId);
        if ($agent['cooperation_status'] !== 'active') {
            throw new DomainException(__('orders.errors.agent_inactive_save'));
        }
    }

    /** @return array<int, array{project_name: string, treatment_project_id: int|null, specification: string|null, quantity: string, unit_price_krw: int, amount_krw: int, notes: string|null}> */
    private function normalizeItems(OrderUpdateData $data): array
    {
        $items = $data->items;
        if ($items === []) {
            $items = [[
                'project_name' => $data->projectName,
                'specification' => null,
                'quantity' => '1',
                'unit_price_krw' => $data->amountKrw,
                'amount_krw' => $data->amountKrw,
                'notes' => $data->notes,
            ]];
        }

        return array_values(array_map(function (array $item): array {
            $projectName = trim((string) ($item['project_name'] ?? $item['projectName'] ?? ''));
            $quantity = (string) ($item['quantity'] ?? '1');
            $unitPrice = (int) ($item['unit_price_krw'] ?? $item['unitPriceKrw'] ?? 0);
            $amount = (int) ($item['amount_krw'] ?? $item['amountKrw'] ?? 0);
            if ($projectName === '' || $unitPrice < 0 || $amount < 0 || ! is_numeric($quantity) || (float) $quantity <= 0) {
                throw new DomainException(__('orders.errors.order_items_invalid'));
            }
            try {
                $expectedAmount = BigDecimal::of($quantity)
                    ->multipliedBy($unitPrice)
                    ->toScale(0, RoundingMode::HalfUp)
                    ->toInt();
            } catch (\Throwable $exception) {
                throw new DomainException(__('orders.errors.order_items_invalid'), previous: $exception);
            }
            if ($expectedAmount !== $amount) {
                throw new DomainException(__('orders.errors.order_item_amount_mismatch'));
            }

            $treatmentProjectId = isset($item['treatment_project_id']) && $item['treatment_project_id'] !== ''
                ? (int) $item['treatment_project_id']
                : null;

            return [
                'project_name' => $projectName,
                'treatment_project_id' => $treatmentProjectId,
                'specification' => isset($item['specification']) ? trim((string) $item['specification']) : null,
                'quantity' => $quantity,
                'unit_price_krw' => $unitPrice,
                'amount_krw' => $amount,
                'notes' => isset($item['notes']) ? trim((string) $item['notes']) : null,
            ];
        }, $items));
    }

    private function assertVisible(Order $order): void
    {
        try {
            app(OrderAccessScope::class)->authorize($order, 'view', $this->access->current());
        } catch (AuthorizationException) {
            abort(404);
        }
    }

    private function nextUpdatedAt(?\DateTimeInterface $lastUpdatedAt): CarbonImmutable
    {
        $now = CarbonImmutable::now()->startOfSecond();
        if ($lastUpdatedAt === null) {
            return $now;
        }

        $last = CarbonImmutable::parse($lastUpdatedAt)->startOfSecond();

        return $now->gt($last) ? $now : $last->addSecond();
    }

    private function bdCommissionData(Order $order): BdCommissionOrderData
    {
        return new BdCommissionOrderData(
            orderId: (int) $order->id,
            amountKrw: (int) $order->amount_krw,
            occurredOn: CarbonImmutable::parse($order->occurred_on ?? $order->completed_on),
            attributionSnapshot: is_array($order->business_attribution_snapshot)
                ? $order->business_attribution_snapshot
                : null,
        );
    }
}
