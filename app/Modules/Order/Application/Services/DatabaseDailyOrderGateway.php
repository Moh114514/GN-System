<?php

namespace App\Modules\Order\Application\Services;

use App\Infrastructure\Reporting\ReportDataVersion;
use App\Infrastructure\Time\BusinessClock;
use App\Modules\Agent\Application\Contracts\AgentBusinessAttributionReader;
use App\Modules\Agent\Application\Contracts\AgentReferenceReader;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Data\AccessContext;
use App\Modules\Customer\Application\Contracts\CustomerOrderReferenceReader;
use App\Modules\Order\Application\Contracts\DailyOrderGateway;
use App\Modules\Order\Application\Data\DailyOrderData;
use App\Modules\Order\Application\Data\OrderSummaryData;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Reminder\Application\Contracts\TreatmentReminderGateway;
use App\Modules\Reminder\Application\Data\CompletedTreatmentData;
use App\Modules\Settlement\Application\Contracts\DailyCommissionGateway;
use App\Modules\Settlement\Application\Contracts\DirectOrderCommissionGateway;
use App\Modules\Settlement\Application\Data\CompletedOrderCommissionData;
use App\Modules\Settlement\Application\Data\DirectOrderCommissionData;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

final readonly class DatabaseDailyOrderGateway implements DailyOrderGateway
{
    public function __construct(
        private AgentReferenceReader $agents,
        private DailyCommissionGateway $commissions,
        private DirectOrderCommissionGateway $directCommissions,
        private TreatmentReminderGateway $reminders,
        private AuditRecorder $audit,
        private AccessContextResolver $access,
        private CustomerOrderReferenceReader $customers,
        private AgentBusinessAttributionReader $attributions,
        private BusinessClock $clock,
    ) {}

    public function create(DailyOrderData $data): int
    {
        $customer = $this->customers->customerForOrder($data->customerId);
        $this->access->current()->authorizeResource(AccessContext::businessPrefix((string) $customer['source_type']).'.orders.create', $customer['owner_id'], $customer['source_agent_id']);
        $sourceType = (string) $customer['source_type'];
        if ($sourceType === 'direct') {
            if ($data->status === 'completed' && ($customer['owner_id'] ?? null) === null) {
                throw new DomainException(__('orders.errors.direct_customer_owner_required'));
            }
            if ($data->agentId !== null) {
                throw new DomainException(__('orders.errors.agent_not_allowed_for_direct_customer'));
            }
        } else {
            if ($customer['source_agent_id'] === null || (int) $customer['source_agent_id'] !== $data->agentId) {
                throw new DomainException(__('orders.errors.agent_required'));
            }
            $this->assertAgent($data->agentId, $data->status === 'completed' ? $data->completedOn : null);
        }

        $orderId = DB::transaction(function () use ($data, $customer, $sourceType): int {
            if (! in_array($data->status, ['pending', 'completed'], true)) {
                throw new DomainException(__('orders.errors.invalid_status'));
            }
            $occurredOn = $data->completedOn?->startOfDay();
            OrderPeriodLock::lockForAgentDate(
                $sourceType === 'agent' ? $data->agentId : null,
                $data->status === 'completed' ? $occurredOn : null,
            );
            $completedAt = $data->status === 'completed' && $occurredOn !== null
                ? $this->clock->now()
                : null;
            $order = Order::query()->create([
                'customer_id' => $data->customerId,
                'institution_id' => $data->institutionId,
                'source_type' => $sourceType,
                'agent_id' => $data->agentId,
                'project_name' => trim($data->projectName),
                'amount_krw' => $data->amountKrw,
                'completed_on' => $data->status === 'completed' ? $occurredOn : null,
                'occurred_on' => $data->status === 'completed' ? $occurredOn : null,
                'completed_at' => $completedAt,
                'completion_precision' => $completedAt === null ? 'date' : 'datetime',
                'treatment_project_snapshot' => trim($data->projectName),
                'treatment_project_id' => $data->treatmentProjectId,
                'translator_language_id' => $data->translatorLanguageId,
                'translator_language_snapshot' => $data->translatorLanguageName,
                'translator_name' => $data->translatorName,
                'owner_id' => $sourceType === 'direct' ? $customer['owner_id'] : $data->ownerId,
                'status' => $data->status,
                'notes' => $data->notes,
                'business_attribution_snapshot' => $data->status === 'completed' && $data->completedOn !== null
                    ? [
                        'source' => 'daily_order',
                        'agent' => $sourceType === 'agent' && $data->agentId !== null ? $this->agents->agentById($data->agentId) : null,
                        'business_group' => $sourceType === 'agent' && $data->agentId !== null && $occurredOn !== null ? $this->attributions->forAgentOnDate($data->agentId, $occurredOn) : null,
                        'direct_channel' => $sourceType === 'direct' ? [
                            'id' => $customer['direct_channel_id'] ?? null,
                            'name' => $customer['direct_channel_name'] ?? null,
                        ] : null,
                        'occurred_on' => $occurredOn?->toDateString(),
                    ]
                    : null,
            ]);

            if ($data->status === 'completed') {
                if ($data->completedOn === null) {
                    throw new DomainException(__('orders.errors.completed_date_required'));
                }
                $occurredOn = $data->completedOn->startOfDay();
                $this->recordCommission($order, $occurredOn, $completedAt ?? $this->clock->now(), $data->ownerId, $data->ipAddress);
                $this->scheduleReminders($order, $occurredOn, $data->ownerId);
            }

            $this->audit->record(
                description: __('orders.audit.created'),
                properties: ['after' => $order->only(['customer_id', 'institution_id', 'agent_id', 'project_name', 'amount_krw', 'status', 'occurred_on', 'completed_on', 'completed_at', 'completion_precision'])],
                causerId: $data->ownerId,
                subject: $order,
                logName: 'order',
                event: 'created',
                ipAddress: $data->ipAddress,
            );

            return (int) $order->id;
        });
        ReportDataVersion::bumpAfterCommit();

        return $orderId;
    }

    public function complete(int $orderId, CarbonImmutable $completedOn, int $actorId, ?string $ipAddress): int
    {
        $occurredOn = $completedOn->startOfDay();
        $completedAt = $this->clock->now();

        $result = DB::transaction(function () use ($orderId, $occurredOn, $completedAt, $actorId, $ipAddress): int {
            $preview = Order::query()->find($orderId);
            if ($preview !== null) {
                OrderPeriodLock::lockForAgentDate(
                    $preview->agent_id === null ? null : (int) $preview->agent_id,
                    $occurredOn,
                );
            }
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);
            OrderPeriodLock::ensureOrderLocked($order, OrderPeriodLock::scopesForAgentDate(
                $order->agent_id === null ? null : (int) $order->agent_id,
                $occurredOn,
            ));
            app(OrderAccessScope::class)->authorize($order, 'update');
            $this->assertOrderVisible($order);
            if ($order->status === 'completed') {
                return (int) $order->id;
            }
            if ($order->source_type === 'direct') {
                $customer = $this->customers->customerForOrder((int) $order->customer_id);
                if (($customer['owner_id'] ?? null) === null) {
                    throw new DomainException(__('orders.errors.direct_customer_owner_required'));
                }
                $order->owner_id = (int) $customer['owner_id'];
            }
            if ((string) $order->source_type === 'agent') {
                $this->assertAgent($order->agent_id === null ? null : (int) $order->agent_id, $occurredOn);
            }
            $before = $order->only(['status', 'occurred_on', 'completed_on', 'completed_at', 'completion_precision']);
            $order->update([
                'status' => 'completed',
                'completed_on' => $occurredOn,
                'occurred_on' => $occurredOn,
                'completed_at' => $completedAt,
                'completion_precision' => 'datetime',
                'treatment_project_snapshot' => $order->treatment_project_snapshot ?: $order->project_name,
                'business_attribution_snapshot' => [
                    ...((array) $order->business_attribution_snapshot),
                    'source' => 'daily_order',
                    'agent' => $order->source_type === 'agent' ? $this->agents->agentById((int) $order->agent_id) : null,
                    'business_group' => $order->source_type === 'agent' ? $this->attributions->forAgentOnDate((int) $order->agent_id, $occurredOn) : null,
                    'occurred_on' => $occurredOn->toDateString(),
                ],
            ]);
            $this->recordCommission($order, $occurredOn, $completedAt, $actorId, $ipAddress);
            $this->scheduleReminders($order, $occurredOn, $actorId);
            $this->audit->record(
                description: __('orders.audit.completed'),
                properties: ['before' => $before, 'after' => $order->only(['status', 'completed_on', 'completed_at', 'completion_precision'])],
                causerId: $actorId,
                subject: $order,
                logName: 'order',
                event: 'completed',
                ipAddress: $ipAddress,
            );

            return (int) $order->id;
        });
        ReportDataVersion::bumpAfterCommit();

        return $result;
    }

    public function forCustomer(int $customerId): array
    {
        $this->customers->customerForOrder($customerId);

        return $this->summaries(Order::query()->where('customer_id', $customerId)->latest('id')->get());
    }

    public function forAgent(int $agentId): array
    {
        abort_unless($this->access->current()->canViewAgent($agentId), 404);

        return $this->summaries(Order::query()->where('agent_id', $agentId)->latest('id')->limit(100)->get());
    }

    private function assertAgent(?int $agentId, ?CarbonImmutable $occurredOn = null): void
    {
        if ($agentId === null || $agentId < 1) {
            throw new DomainException(__('orders.errors.agent_required'));
        }
        $eligibility = $this->agents->orderEligibility($agentId);
        if ($occurredOn === null) {
            if ($eligibility['cooperation_status'] !== 'active') {
                throw new DomainException(__('orders.errors.agent_inactive_save'));
            }

            return;
        }
        $occurredOn = $occurredOn->startOfDay();
        if ($occurredOn->gt($this->clock->now()->startOfDay())) {
            throw new DomainException(__('orders.errors.business_date_in_future'));
        }
        $startedOn = $eligibility['cooperation_started_on'] === null ? null : CarbonImmutable::parse($eligibility['cooperation_started_on'])->startOfDay();
        $endedOn = $eligibility['cooperation_ended_on'] === null ? null : CarbonImmutable::parse($eligibility['cooperation_ended_on'])->startOfDay();
        if (($startedOn !== null && $occurredOn->lt($startedOn)) || ($endedOn !== null && $occurredOn->gt($endedOn))) {
            throw new DomainException(__('agents.validation.ineligible_for_order_month'));
        }
        if (! $occurredOn->lt($this->clock->now()->startOfDay()) && $eligibility['cooperation_status'] !== 'active') {
            throw new DomainException(__('orders.errors.agent_inactive_save'));
        }
    }

    private function assertOrderVisible(Order $order): void
    {
        $context = $this->access->current();
        $customerOwnerId = $order->source_type === 'direct'
            ? $this->customers->customerForOrder((int) $order->customer_id)['owner_id']
            : $order->owner_id;
        abort_unless($context->canViewOrder(
            sourceType: (string) $order->source_type,
            agentId: $order->agent_id === null ? null : (int) $order->agent_id,
            customerOwnerId: $customerOwnerId === null ? null : (int) $customerOwnerId,
        ), 404);
    }

    private function recordCommission(Order $order, CarbonImmutable $occurredOn, CarbonImmutable $completedAt, int $actorId, ?string $ipAddress): void
    {
        if ((string) $order->source_type === 'direct') {
            $this->directCommissions->recordForCompletedOrder(new DirectOrderCommissionData(
                orderId: (int) $order->id,
                ownerId: (int) $order->owner_id,
                orderAmountKrw: (int) $order->amount_krw,
                completedAt: $completedAt,
                directChannel: data_get($order->business_attribution_snapshot, 'direct_channel'),
                actorId: $actorId,
                ipAddress: $ipAddress,
            ));

            return;
        }

        $this->commissions->recordForCompletedOrder(new CompletedOrderCommissionData(
            orderId: (int) $order->id,
            agentId: (int) $order->agent_id,
            institutionId: (int) $order->institution_id,
            orderAmountKrw: (int) $order->amount_krw,
            completedOn: $occurredOn,
            actorId: $actorId,
            ipAddress: $ipAddress,
        ));
    }

    private function scheduleReminders(Order $order, CarbonImmutable $completedOn, int $actorId): void
    {
        $this->reminders->schedule(new CompletedTreatmentData(
            orderId: (int) $order->id,
            customerId: (int) $order->customer_id,
            projectName: (string) $order->project_name,
            completedOn: $completedOn,
            ownerId: $order->owner_id === null ? null : (int) $order->owner_id,
            actorId: $actorId,
            sourceType: (string) $order->source_type,
            visitId: $order->appointment_id === null ? null : (int) $order->appointment_id,
        ));
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @return array<int, OrderSummaryData>
     */
    private function summaries(Collection $orders): array
    {
        $commissions = DB::table('order_commissions')
            ->whereIn('order_id', $orders->modelKeys())
            ->get()
            ->keyBy('order_id');

        $directCommissions = DB::table('direct_order_commissions')
            ->whereIn('order_id', $orders->modelKeys())
            ->where('status', 'active')
            ->get()
            ->keyBy('order_id');

        $context = $this->access->current();

        return $orders->map(function (Order $order) use ($commissions, $directCommissions, $context): OrderSummaryData {
            $commission = $commissions->get($order->id);
            $directCommission = $directCommissions->get($order->id);
            $canViewDirectCommission = $context->canAccess(
                'direct.commissions.view',
                $directCommission?->owner_id === null ? null : (int) $directCommission->owner_id,
            );
            $showDirectCommission = $order->source_type !== 'direct' || $canViewDirectCommission;

            return new OrderSummaryData(
                id: (int) $order->id,
                customerId: (int) $order->customer_id,
                sourceType: (string) $order->source_type,
                institutionId: (int) $order->institution_id,
                agentId: $order->agent_id === null ? null : (int) $order->agent_id,
                projectName: (string) $order->project_name,
                amountKrw: (int) $order->amount_krw,
                status: (string) $order->status,
                occurredOn: $order->occurred_on?->format('Y-m-d'),
                completedOn: $order->completed_on?->format('Y-m-d'),
                completionPrecision: (string) $order->completion_precision,
                commissionAmountKrw: $order->source_type === 'direct' && ! $showDirectCommission
                    ? null
                    : ($order->source_type === 'direct'
                    ? ($directCommission === null ? null : (int) $directCommission->commission_amount_krw)
                    : ($commission === null ? null : (int) $commission->amount_krw)),
                commissionRateBps: $order->source_type === 'direct' && ! $showDirectCommission
                    ? null
                    : ($order->source_type === 'direct'
                    ? ($directCommission === null ? null : (int) $directCommission->rate_bps)
                    : ($commission === null ? null : (int) $commission->rate_bps)),
            );
        })->all();
    }
}
