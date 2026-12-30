<?php

namespace App\Modules\Audit\Application\Services;

use App\Modules\Auth\Application\Contracts\AccessContextResolver;

final readonly class AuditPermissionAccess
{
    public function __construct(private AccessContextResolver $access) {}

    public function allows(string $permission): bool
    {
        return $this->access->current()->allows($permission);
    }

    /** @param list<string> $permissions */
    public function allowsAny(array $permissions): bool
    {
        return $this->access->current()->allowsAny($permissions);
    }
}
