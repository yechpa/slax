<?php

use App\Http\Middleware\EnsureAgent;
use App\Http\Middleware\EnsureNotBanned;
use App\Http\Middleware\EnsurePerson;
use App\Policies\ChannelPolicy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // POST /broadcasting/auth on the SPA session; banned users are refused there too.
    ->withBroadcasting(__DIR__.'/../routes/channels.php', ['middleware' => ['web', 'not-banned']])
    ->withMiddleware(function (Middleware $middleware): void {
        // API routes share the SPA's session cookie (Sanctum "stateful" requests).
        $middleware->statefulApi();
        $middleware->alias(['not-banned' => EnsureNotBanned::class, 'agent' => EnsureAgent::class, 'person' => EnsurePerson::class]);
        // Message bodies keep their edge bidi marks (RLM, LRM, ALM), which TrimStrings would strip;
        // MessageController trims plain whitespace itself.
        $middleware->trimStrings(except: ['body']);
        // There is no login page to send guests to (sign-in is the SPA's Google button).
        $middleware->redirectGuestsTo('/');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The API answers JSON even to plain navigations (file downloads are opened as links).
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
        // Refusals the SPA explains with a stable code rather than a generic "forbidden".
        $exceptions->render(function (AccessDeniedHttpException $e) {
            $refusal = $e->getPrevious();
            if ($refusal instanceof AuthorizationException && $refusal->getCode() === ChannelPolicy::LOCKED) {
                return response()->json(['error' => ChannelPolicy::LOCKED], 403);
            }

            return null;
        });
    })->create();
