<?php

namespace App\Modules\Auth\Http\Middleware;

use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class EnsurePermission
{
    public function __construct(private AccessContextResolver $access) {}

    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        if ($request->routeIs('dashboard') && ! $this->access->current()->allows('dashboard.view')) {
            return redirect()->route('access.index');
        }
        abort_unless($this->access->current()->allowsAny($permissions), 403);

        return $next($request);
    }
}
