<?php

namespace App\Modules\Agent\Infrastructure\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $agent_id
 * @property int $business_group_id
 * @property Carbon $effective_from
 * @property Carbon|null $effective_until
 * @property int|null $assigned_by
 * @property string $reason
 */
class AgentBusinessGroupAssignment extends Model
{
    protected $guarded = [];

    protected static function booted(): void
    {
        static::addGlobalScope('not_cancelled', static fn (Builder $query) => $query->whereNull($query->qualifyColumn('cancelled_at')));
    }

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'effective_until' => 'date',
            'cancelled_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Agent, $this> */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    /** @return BelongsTo<User, $this> */
    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }
}
