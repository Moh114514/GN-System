<?php

namespace App\Modules\Auth\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureAgentReadAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->hasPermission('offline.agents.view'), 403);

        return $next($request);
    }
}
