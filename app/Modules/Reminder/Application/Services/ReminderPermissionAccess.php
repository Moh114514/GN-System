<?php

namespace App\Modules\Reminder\Application\Services;

use App\Modules\Auth\Application\Contracts\AccessContextResolver;

final readonly class ReminderPermissionAccess
{
    public function __construct(private AccessContextResolver $access) {}

    public function allows(string $permission): bool
    {
        return $this->access->current()->allows($permission);
    }
}
