<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AgentCreatorMiddleware
{
    /**
     * Ensure only active AGENT_CREATOR users can access the Add Agent dashboard.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = auth()->user();

        if (! $user || strtoupper((string) $user->role) !== 'AGENT_CREATOR') {
            abort(403, 'Unauthorized. Agent Creator access required.');
        }

        if (! $user->is_active) {
            abort(403, 'Your account is not active.');
        }

        return $next($request);
    }
}
