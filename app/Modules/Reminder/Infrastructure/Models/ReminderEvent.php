<?php

namespace App\Modules\Reminder\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $reminder_id
 * @property string $event
 * @property int|null $actor_id
 * @property array<string, mixed> $properties
 * @property Carbon $occurred_at
 */
class ReminderEvent extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['properties' => 'array', 'occurred_at' => 'datetime'];
    }
}
