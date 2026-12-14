<?php

namespace App\Modules\Auth\Infrastructure\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $business_group_id
 * @property int $user_id
 * @property string|null $member_role
 * @property Carbon $effective_from
 * @property Carbon|null $effective_until
 * @property int|null $assigned_by
 * @property string $reason
 */
class BusinessGroupMembership extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'effective_until' => 'date',
            'cancelled_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope('not_cancelled', static fn (Builder $query) => $query->whereNull($query->qualifyColumn('cancelled_at')));
        // Convert a legacy creation payload once; all readers use positions.
        static::created(function (self $membership): void {
            if ($membership->member_role !== null) {
                $membership->positions()->create([
                    'business_group_id' => $membership->business_group_id, 'role_key' => $membership->member_role,
                    'effective_from' => $membership->effective_from, 'effective_until' => $membership->effective_until,
                    'assigned_by' => $membership->assigned_by, 'reason' => $membership->reason,
                ]);
            }
        });
    }

    /** @return HasMany<BusinessGroupMembershipRole, $this> */
    public function positions(): HasMany
    {
        return $this->hasMany(BusinessGroupMembershipRole::class, 'membership_id');
    }

    /** @return BelongsTo<BusinessGroup, $this> */
    public function businessGroup(): BelongsTo
    {
        return $this->belongsTo(BusinessGroup::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }
}
