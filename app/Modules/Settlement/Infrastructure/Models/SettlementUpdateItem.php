<?php

namespace App\Modules\Settlement\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $operation_id
 * @property int $agent_id
 * @property string $action
 * @property int|null $target_settlement_id
 * @property string|null $preview_token
 * @property string|null $before_hash
 * @property string|null $after_hash
 * @property array<string, mixed>|null $before_facts
 * @property array<string, mixed>|null $after_facts
 * @property array<string, mixed>|null $diff
 * @property string $status
 * @property string|null $outcome_code
 * @property string|null $error_message_key
 * @property array<string, scalar>|null $error_parameters
 * @property int $attempts
 * @property int|null $created_by
 * @property int|null $executed_by
 * @property int|null $retry_of_item_id
 * @property Carbon|null $started_at
 * @property Carbon|null $processed_at
 */
class SettlementUpdateItem extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'before_facts' => 'array',
            'after_facts' => 'array',
            'diff' => 'array',
            'error_parameters' => 'array',
            'started_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<SettlementUpdateOperation, $this> */
    public function operation(): BelongsTo
    {
        return $this->belongsTo(SettlementUpdateOperation::class, 'operation_id');
    }
}
