<?php

namespace App\Modules\Settlement\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $quarterly_commission_id
 * @property int|null $bd_user_id
 * @property int|null $business_group_id
 * @property int $amount_krw
 * @property string $currency
 * @property string $source
 * @property int|null $source_order_id
 * @property int|null $source_quarterly_commission_id
 * @property string $reason
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read BdQuarterlyCommission|null $quarterlyCommission
 */
class BdCommissionAdjustment extends Model
{
    protected $guarded = [];

    /** @return BelongsTo<BdQuarterlyCommission, $this> */
    public function quarterlyCommission(): BelongsTo
    {
        return $this->belongsTo(BdQuarterlyCommission::class, 'quarterly_commission_id');
    }
}
