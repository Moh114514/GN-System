<?php

namespace App\Modules\Settlement\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $token
 * @property int $actor_id
 * @property string $action
 * @property Carbon $period_start
 * @property Carbon $period_end
 * @property int $agent_id
 * @property int|null $settlement_id
 * @property string|null $settlement_run_id
 * @property string $before_hash
 * @property string $after_hash
 * @property array<string, mixed> $payload
 * @property Carbon $expires_at
 * @property Carbon|null $consumed_at
 * @property int|null $consumed_by_operation_id
 */
class SettlementUpdatePreview extends Model
{
    protected $primaryKey = 'token';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'payload' => 'array',
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
        ];
    }
}
