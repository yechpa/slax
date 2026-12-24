<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/** The people API is for a person's session only: never an agent, never a bearer access token. */
class EnsurePerson
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_if(
            $user !== null && ($user->isAgent() || $user->currentAccessToken() instanceof PersonalAccessToken),
            403,
        );

        return $next($request);
    }
}
