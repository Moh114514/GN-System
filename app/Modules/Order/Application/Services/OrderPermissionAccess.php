<?php

namespace App\Modules\Order\Application\Services;

use App\Modules\Auth\Application\Contracts\AccessContextResolver;

final readonly class OrderPermissionAccess
{
    public function __construct(private AccessContextResolver $access) {}

    /** @param list<string> $permissions */
    public function allowsAny(array $permissions): bool
    {
        return $this->access->current()->allowsAny($permissions);
    }
}
