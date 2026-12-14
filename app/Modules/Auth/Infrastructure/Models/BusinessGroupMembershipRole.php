<?php

namespace App\Modules\Auth\Infrastructure\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $effective_from
 * @property Carbon|null $effective_until
 */
class BusinessGroupMembershipRole extends Model
{
    protected $guarded = [];

    protected static function booted(): void
    {
        static::addGlobalScope('not_cancelled', static fn (Builder $query) => $query->whereNull($query->qualifyColumn('cancelled_at')));
    }

    protected function casts(): array
    {
        return ['effective_from' => 'date', 'effective_until' => 'date', 'cancelled_at' => 'immutable_datetime'];
    }
}
