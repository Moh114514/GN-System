<?php

namespace App\Modules\Settlement\Application\Services;

use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Settlement\Infrastructure\Models\Settlement;
use Illuminate\Database\Eloquent\Builder;

final readonly class SettlementReadScope
{
    public function __construct(private AccessContextResolver $access) {}

    public function isAdmin(): bool
    {
        return $this->access->current()->isSuperAdmin();
    }

    public function canReadOrganizationWide(): bool
    {
        $context = $this->access->current();

        return $context->isSuperAdmin() || $context->hasScope('settlements.view', 'organization_read');
    }

    /** @return list<int> */
    public function agentIds(): array
    {
        return $this->access->current()->agentIds;
    }

    /** @return Builder<Settlement> */
    public function visibleQuery(): Builder
    {
        $context = $this->access->current();

        if (! $context->allows('settlements.view')) {
            return Settlement::query()->whereRaw('1 = 0');
        }

        return Settlement::query()->when(! $this->canReadOrganizationWide(),
            fn ($query) => $query->whereIn('agent_id', $context->hasScope('settlements.view', 'group') ? $context->agentIds : []));
    }

    public function authorizeOperation(int $settlementId, string $permission, ?int $actorId = null): void
    {
        $context = $actorId === null ? $this->access->current() : $this->access->forUserId($actorId);
        $settlement = Settlement::query()->findOrFail($settlementId);
        $context->authorizeResource('settlements.view', agentId: (int) $settlement->agent_id);
        $context->authorizeResource($permission, agentId: (int) $settlement->agent_id);
    }

    public function assertAdmin(): void
    {
        abort_unless($this->isAdmin(), 403);
    }

    public function authorizeHistoryAccess(): void
    {
        $this->access->current()->authorize('settlements.history.view');
    }

    public function assertVisible(Settlement $settlement): void
    {
        $this->authorizeOperation((int) $settlement->id, 'settlements.detail.view');
    }
}
