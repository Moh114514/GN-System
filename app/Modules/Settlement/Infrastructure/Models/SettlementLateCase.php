<?php

namespace App\Modules\Settlement\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $source_order_id
 * @property int|null $order_commission_id
 * @property int $agent_id
 * @property Carbon $source_period_start
 * @property Carbon $source_period_end
 * @property int|null $source_settlement_id
 * @property string $source_fingerprint
 * @property array<string, mixed> $source_facts
 * @property int $source_consumption_krw
 * @property int $source_commission_krw
 * @property int $confirmed_consumption_krw
 * @property int $confirmed_commission_krw
 * @property string $status
 * @property int $revision
 * @property int $submitted_by
 * @property Carbon $submitted_at
 * @property int|null $reviewed_by
 * @property Carbon|null $reviewed_at
 * @property string|null $review_note
 * @property string|null $return_reason
 * @property string|null $evidence_reference
 * @property Carbon|null $offline_payment_date
 * @property string|null $offline_currency
 * @property string|null $offline_amount
 * @property string|null $offline_exchange_rate
 * @property string|null $offline_payee
 * @property bool $offline_payee_matches_agent
 * @property int|null $offline_confirmed_by
 * @property Carbon|null $offline_confirmed_at
 * @property int|null $target_settlement_id
 * @property string|null $skip_reason
 * @property int|null $target_selected_by
 * @property Carbon|null $target_selected_at
 * @property int|null $posted_by
 * @property Carbon|null $posted_at
 * @property int|null $reversed_by
 * @property Carbon|null $reversed_at
 * @property string|null $reversal_reason
 */
class SettlementLateCase extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'source_period_start' => 'date',
            'source_period_end' => 'date',
            'source_facts' => 'array',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'offline_payment_date' => 'date',
            'offline_payee_matches_agent' => 'boolean',
            'offline_confirmed_at' => 'datetime',
            'target_selected_at' => 'datetime',
            'posted_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Settlement, $this> */
    public function targetSettlement(): BelongsTo
    {
        return $this->belongsTo(Settlement::class, 'target_settlement_id');
    }

    /** @return BelongsTo<Settlement, $this> */
    public function sourceSettlement(): BelongsTo
    {
        return $this->belongsTo(Settlement::class, 'source_settlement_id');
    }

    /** @return HasMany<SettlementLateCaseEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(SettlementLateCaseEvent::class, 'late_case_id')->orderBy('id');
    }
}
