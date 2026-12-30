<?php

namespace App\Modules\Order\Application\Services;

use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Contracts\PermissionChecker;
use App\Modules\Auth\Application\Data\AccessContext;
use App\Modules\Config\Application\Contracts\InstitutionReferenceReader;
use App\Modules\Customer\Application\Contracts\CustomerOrderReferenceReader;

final readonly class InstitutionReturnAccess
{
    public function __construct(
        private InstitutionReferenceReader $institutions,
        private CustomerOrderReferenceReader $customers,
    ) {}

    /** @return array<int, array{id: int, code: string, name: string}> */
    public function activeInstitutions(): array
    {
        app(PermissionChecker::class)->authorize('institutions.returns.view');

        return $this->institutions->activeInstitutions();
    }

    /** @return array<int, array{id: int, code: string, name: string, source_agent_id: int, owner_id: int|null}> */
    public function searchCustomers(string $search): array
    {
        app(PermissionChecker::class)->authorize('institutions.returns.view');

        return $this->customers->searchCustomersForOrder($search);
    }

    /** @return array{id: int, code: string, name: string, source_agent_id: int, owner_id: int|null} */
    public function customer(int $customerId): array
    {
        app(PermissionChecker::class)->authorize('institutions.returns.view');

        return $this->customers->customerForOrder($customerId);
    }

    public function allows(string $permission): bool
    {
        return app(AccessContextResolver::class)->current()->allows($permission);
    }

    /** @param list<string> $permissions */
    public function allowsAny(array $permissions): bool
    {
        return app(AccessContextResolver::class)->current()->allowsAny($permissions);
    }

    public function authorizeCustomerDownload(int $customerId, ?string $permission = null): void
    {
        $customer = $this->customers->customerForOrder($customerId);
        $context = app(AccessContextResolver::class)->current();
        $prefix = AccessContext::businessPrefix((string) $customer['source_type']);
        $context->authorizeResource($prefix.'.customers.sensitive.download', $customer['owner_id'], $customer['source_agent_id']);
        $context->authorizeResource($permission ?? 'institutions.returns.download', $customer['owner_id'], $customer['source_agent_id']);
    }
}
