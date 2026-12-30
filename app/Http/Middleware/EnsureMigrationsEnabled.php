<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Migration management (ADR-031) ships off by default. The routes are always
 * registered; while QUERYPROXY_MIGRATIONS_ENABLED is false they answer 404, as
 * if the feature did not exist (same pattern as SCIM).
 */
class EnsureMigrationsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('queryproxy.migrations.enabled'), 404);

        return $next($request);
    }
}
