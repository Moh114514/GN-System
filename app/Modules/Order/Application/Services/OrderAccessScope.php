<?php

namespace App\Modules\Order\Application\Services;

use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Data\AccessContext;
use App\Modules\Customer\Application\Contracts\CustomerOrderReferenceReader;
use App\Modules\Customer\Application\Contracts\ReportCustomerReader;
use App\Modules\Order\Infrastructure\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

final readonly class OrderAccessScope
{
    public function __construct(private AccessContextResolver $access, private CustomerOrderReferenceReader $customers) {}

    /** @param Builder<Order> $query */
    public function apply(Builder|QueryBuilder $query, string $operation = 'view', ?AccessContext $context = null): void
    {
        $context ??= $this->access->current();
        if ($operation === 'view') {
            $query->whereIn('orders.customer_id', app(ReportCustomerReader::class)->visibleCustomerIds());
        }
        $query->where(function (Builder|QueryBuilder $sources) use ($context, $operation): void {
            $sources->whereRaw('1 = 0');
            foreach (['direct' => 'direct', 'agent' => 'offline'] as $source => $prefix) {
                $key = $prefix.'.orders.'.$operation;
                if (! $context->allows($key)) {
                    continue;
                }
                $sources->orWhere(function (Builder|QueryBuilder $branch) use ($context, $source, $key): void {
                    $branch->where('source_type', $source);
                    if ($context->isSuperAdmin() || $context->hasScope($key, 'organization_read')) {
                        return;
                    }
                    $branch->where(function (Builder|QueryBuilder $scope) use ($context, $source, $key): void {
                        $scope->whereRaw('1 = 0');
                        if ($context->hasScope($key, 'own') && $context->userId !== null) {
                            $scope->orWhereIn('customer_id', $this->customers->customerIdsForOwner($context->userId, $source));
                        }
                        if ($context->hasScope($key, 'group')) {
                            $scope->orWhereIn('agent_id', $context->agentIds);
                        }
                    });
                });
            }
        });
        if ($operation !== 'view') {
            $this->apply($query, 'view', $context);
        }
    }

    public function authorize(Order $order, string $operation, ?AccessContext $context = null): void
    {
        $context ??= $this->access->current();
        $customer = $this->customers->customerForOrder((int) $order->customer_id);
        $key = str_starts_with($operation, 'settlements.') ? $operation : AccessContext::businessPrefix((string) $order->source_type).'.orders.'.$operation;
        $owner = $customer['owner_id'] === null ? null : (int) $customer['owner_id'];
        $agent = $order->agent_id === null ? null : (int) $order->agent_id;
        $context->authorizeResource(AccessContext::businessPrefix((string) $order->source_type).'.orders.view', $owner, $agent);
        $context->authorizeResource($key, $owner, $agent);
    }
}
