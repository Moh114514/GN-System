<?php

namespace App\Modules\Order\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Append-only order lifecycle operation ledger, snapshot store and restore trail.
 *
 * @property int $id
 * @property int $order_id
 * @property string $operation_id
 * @property string $action
 * @property string $payload_hash
 * @property string $before_status
 * @property string $before_record_status
 * @property Carbon|null $before_deleted_at
 * @property string $before_version
 * @property string $after_version
 * @property array<string, mixed>|null $snapshot
 * @property string $provenance
 * @property int|null $restored_from_snapshot_id
 * @property int|null $actor_id
 * @property string|null $reason_code
 * @property string|null $reason
 * @property string|null $ip_address
 * @property Carbon $created_at
 */
class OrderLifecycleSnapshot extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'snapshot' => 'array',
            'before_deleted_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
