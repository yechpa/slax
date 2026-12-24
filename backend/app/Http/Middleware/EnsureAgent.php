<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/** The agent API is for an agent's worker token only: never a person, never a token without the `agent` ability. */
class EnsureAgent
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        // A real personal access token: a session (whose token is transient) never passes.
        abort_unless(
            $user !== null && $user->isAgent()
            && $user->currentAccessToken() instanceof PersonalAccessToken
            && $user->tokenCan('agent'),
            403,
        );

        return $next($request);
    }
}
