<?php

namespace App\Modules\Settlement\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $actor_id
 * @property string $request_id
 * @property int $case_id
 * @property string $action
 * @property string $payload_hash
 * @property string $preview_token
 * @property int $expected_revision
 * @property int $result_revision
 * @property string $result_status
 * @property int|null $result_event_id
 * @property int|null $result_adjustment_id
 * @property string|null $result_adjustment_key
 * @property array<string, mixed> $result_snapshot
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class SettlementLateRequest extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'expected_revision' => 'integer',
            'result_revision' => 'integer',
            'result_snapshot' => 'array',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<SettlementLateCase, $this> */
    public function lateCase(): BelongsTo
    {
        return $this->belongsTo(SettlementLateCase::class, 'case_id');
    }

    /** @return BelongsTo<SettlementLateCaseEvent, $this> */
    public function resultEvent(): BelongsTo
    {
        return $this->belongsTo(SettlementLateCaseEvent::class, 'result_event_id');
    }
}
