<?php

namespace App\Modules\Customer\Application\Services;

use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Data\AccessContext;
use App\Modules\Customer\Infrastructure\Models\Customer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

final readonly class CustomerAccessScope
{
    public function __construct(private AccessContextResolver $access) {}

    /** @param Builder<Customer> $query */
    public function apply(Builder|QueryBuilder $query, string $operation = 'view', ?AccessContext $context = null): void
    {
        $context ??= $this->access->current();
        $query->where(function (Builder|QueryBuilder $sources) use ($context, $operation): void {
            $sources->whereRaw('1 = 0');
            foreach (['direct' => 'direct', 'agent' => 'offline'] as $source => $prefix) {
                $key = $prefix.'.'.(str_starts_with($operation, 'followups.') ? $operation : 'customers.'.$operation);
                if (! $context->allows($key)) {
                    continue;
                }
                $sources->orWhere(function (Builder|QueryBuilder $branch) use ($context, $source, $key): void {
                    $branch->where('customers.source_type', $source);
                    if ($context->isSuperAdmin() || $context->hasScope($key, 'organization_read')) {
                        return;
                    }
                    $branch->where(function (Builder|QueryBuilder $scope) use ($context, $key): void {
                        $scope->whereRaw('1 = 0');
                        if ($context->hasScope($key, 'own') && $context->userId !== null) {
                            $scope->orWhere('customers.owner_id', $context->userId);
                        }
                        if ($context->hasScope($key, 'group')) {
                            $scope->orWhereIn('customers.source_agent_id', $context->agentIds);
                        }
                    });
                });
            }
        });
        if ($operation !== 'view') {
            $this->apply($query, 'view', $context);
        }
    }

    public function authorize(Customer $customer, string $permission, ?AccessContext $context = null): void
    {
        $context ??= $this->access->current();
        $prefix = AccessContext::businessPrefix((string) $customer->source_type);
        $owner = $customer->owner_id === null ? null : (int) $customer->owner_id;
        $agent = $customer->source_agent_id === null ? null : (int) $customer->source_agent_id;
        $context->authorizeResource($prefix.'.customers.view', $owner, $agent);
        $context->authorizeResource($prefix.'.'.$permission, $owner, $agent);
    }
}
