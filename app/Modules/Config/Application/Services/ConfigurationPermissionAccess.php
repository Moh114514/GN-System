<?php

namespace App\Modules\Config\Application\Services;

use App\Modules\Auth\Application\Contracts\AccessContextResolver;

final readonly class ConfigurationPermissionAccess
{
    public function __construct(private AccessContextResolver $access) {}

    /** @param list<string> $permissions */
    public function allowsAny(array $permissions): bool
    {
        return $this->access->current()->allowsAny($permissions);
    }

    public function allows(string $permission): bool
    {
        return $this->access->current()->allows($permission);
    }

    public function authorize(string $permission): void
    {
        $this->access->current()->authorize($permission);
    }

    public function isSuperAdmin(): bool
    {
        return $this->access->current()->isSuperAdmin();
    }
}
