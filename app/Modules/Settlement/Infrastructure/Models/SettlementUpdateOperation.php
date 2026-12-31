<?php

namespace App\Modules\Settlement\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property Carbon $period_start
 * @property Carbon $period_end
 * @property string|null $settlement_run_id
 * @property string $action
 * @property int|null $actor_id
 * @property string $request_id
 * @property string $request_hash
 * @property string $reason
 * @property string $status
 * @property int $total_items
 * @property int $succeeded_items
 * @property int $unchanged_items
 * @property int $stale_items
 * @property int $failed_items
 * @property int $manual_items
 * @property Carbon|null $queued_at
 * @property Carbon|null $started_at
 * @property Carbon|null $completed_at
 */
class SettlementUpdateOperation extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'queued_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /** @return HasMany<SettlementUpdateItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(SettlementUpdateItem::class, 'operation_id')->orderBy('agent_id')->orderBy('id');
    }
}
