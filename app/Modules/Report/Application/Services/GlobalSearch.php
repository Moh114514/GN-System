<?php

namespace App\Modules\Report\Application\Services;

use App\Modules\Agent\Application\Contracts\ReportAgentReader;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Customer\Application\Contracts\ReportCustomerReader;

final readonly class GlobalSearch
{
    public function __construct(
        private ReportCustomerReader $customers,
        private ReportAgentReader $agents,
        private ReportSearch $orders,
        private AccessContextResolver $access,
    ) {}

    /**
     * @return array{
     *   customers: array{
     *     total: int,
     *     items: array<int, array{id: int, code: string, name: string, status: string}>
     *   },
     *   orders: array{
     *     total: int,
     *     items: array<int, array<string, int|string|null>>
     *   },
     *   agents: array{
     *     total: int,
     *     items: array<int, array{id: int, code: string, name: string, status: string}>
     *   }|null
     * }
     */
    public function search(string $query, bool $includeAgents, int $limit = 10): array
    {
        app(AccessContextResolver::class)->current()->authorize('search.global.use');
        $query = trim($query);
        if ($query === '') {
            return [
                'customers' => ['total' => 0, 'items' => []],
                'orders' => ['total' => 0, 'items' => []],
                'agents' => $includeAgents ? ['total' => 0, 'items' => []] : null,
            ];
        }

        $context = $this->access->current();
        $orders = $context->allowsAny(['direct.orders.view', 'offline.orders.view']) ? $this->orders->globalSearch($query, $limit) : ['total' => 0, 'items' => []];

        return [
            'customers' => $context->allowsAny(['direct.customers.view', 'offline.customers.view']) ? $this->customers->globalSearch($query, $limit) : ['total' => 0, 'items' => []],
            'orders' => $orders,
            'agents' => $includeAgents && $context->allows('offline.agents.view')
                ? $this->agents->globalSearch($query, $limit)
                : ($includeAgents ? ['total' => 0, 'items' => []] : null),
        ];
    }
}
