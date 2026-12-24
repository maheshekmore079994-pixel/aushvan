<?php

use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\Idempotency;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\TrustConfiguredProxies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ValidateSignature;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The React screens are served from the same origin and use the session cookie.
        $middleware->statefulApi();

        // A signed-out visitor opening a link directly is sent to the app, which shows the sign-in screen.
        $middleware->redirectGuestsTo('/');

        $middleware->append(SecurityHeaders::class);
        // Behind Cloudflare or another proxy, TRUSTED_PROXIES names what may set X-Forwarded-For (docs/DEPLOYMENT.md).
        $middleware->replace(TrustProxies::class, TrustConfiguredProxies::class);

        $middleware->alias([
            'idempotent' => Idempotency::class,
            'active' => EnsureUserIsActive::class,
        ]);

        // A signed file link is checked before the file row is looked up, so a bad link never learns whether an id exists.
        $middleware->prependToPriorityList(SubstituteBindings::class, ValidateSignature::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
