<?php

namespace App\Modules\Auth\Application\Contracts;

use App\Models\User;
use App\Modules\Auth\Application\Data\AccessContext;
use App\Modules\Auth\Application\Data\SystemOperation;
use Closure;

interface AccessContextResolver
{
    public function current(): AccessContext;

    public function forUser(User $user): AccessContext;

    public function forUserId(int $userId): AccessContext;

    public function asSystem(SystemOperation $operation, Closure $callback): mixed;

    /** @param array<string, mixed> $snapshot */
    public function fromSnapshot(array $snapshot): AccessContext;

    public function using(AccessContext $context, Closure $callback): mixed;

    /**
     * Called by authorized membership/agent-assignment use cases after a scope fact changes.
     *
     * @param  list<int>  $businessGroupIds
     * @param  list<int>  $userIds
     */
    public function recordScopeChange(array $businessGroupIds, array $userIds = []): void;
}
