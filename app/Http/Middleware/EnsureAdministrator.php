<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdministrator
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user() && $request->isMethod('GET') && ! $request->expectsJson()) {
            return to_route('admin.login');
        }
        abort_unless($request->user(), 401);
        Gate::authorize('access-admin');

        return $next($request);
    }
}
