<?php

namespace App\Modules\Report\Application\Services;

use App\Models\User;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Report\Infrastructure\Models\SavedQuery;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

final readonly class SavedQueryManager
{
    public function __construct(private ReportSearch $search, private AccessContextResolver $access) {}

    /** @return Collection<int, SavedQuery> */
    public function visibleTo(User $user): Collection
    {
        $this->access->forUser($user)->authorize('reports.query');

        return SavedQuery::query()
            ->where(fn ($query) => $query
                ->where('scope', 'team')
                ->orWhere('created_by', $user->id))
            ->orderBy('scope')
            ->orderBy('name')
            ->get();
    }

    /** @param array<string, int|string|null> $criteria */
    public function save(User $user, string $name, string $scope, array $criteria): SavedQuery
    {
        $this->access->forUser($user)->authorize('reports.saved_queries.create');
        if ($scope === 'team') {
            $this->access->forUser($user)->authorize('reports.saved_queries.shared.manage');
        }

        return SavedQuery::query()->create([
            'created_by' => $user->id,
            'name' => trim($name),
            'scope' => $scope === 'team' ? 'team' : 'personal',
            'criteria' => [...$this->search->queryData($criteria)->toArray(), '_access' => $this->access->current()->toSnapshot()],
            'sort_field' => $criteria['sort_field'] ?? 'completed_at',
            'sort_direction' => ($criteria['sort_direction'] ?? null) === 'asc' ? 'asc' : 'desc',
        ]);
    }

    /** @param array<string, int|string|null> $criteria */
    public function update(User $user, int $id, string $name, string $scope, array $criteria): void
    {
        $this->access->forUser($user)->authorize('reports.saved_queries.update');
        $saved = SavedQuery::query()->findOrFail($id);
        $this->authorizeMaintenance($user, $saved);
        if ($scope === 'team' || $saved->scope === 'team') {
            $this->access->forUser($user)->authorize('reports.saved_queries.shared.manage');
        }
        $saved->update([
            'name' => trim($name),
            'scope' => $scope === 'team' ? 'team' : 'personal',
            'criteria' => [...$this->search->queryData($criteria)->toArray(), '_access' => $this->access->current()->toSnapshot()],
            'sort_field' => $criteria['sort_field'] ?? 'completed_at',
            'sort_direction' => ($criteria['sort_direction'] ?? null) === 'asc' ? 'asc' : 'desc',
        ]);
    }

    public function delete(User $user, int $id): void
    {
        $this->access->forUser($user)->authorize('reports.saved_queries.delete');
        DB::transaction(function () use ($user, $id): void {
            $saved = SavedQuery::query()->lockForUpdate()->findOrFail($id);
            $this->authorizeMaintenance($user, $saved);
            $saved->delete();
        });
    }

    private function authorizeMaintenance(User $user, SavedQuery $saved): void
    {
        if ($saved->scope === 'team') {
            $this->access->forUser($user)->authorize('reports.saved_queries.shared.manage');
        }
        abort_unless(
            (int) $saved->created_by === (int) $user->id
            || ($saved->scope === 'team' && $this->access->forUser($user)->allows('reports.saved_queries.shared.manage')),
            403,
        );
    }
}
