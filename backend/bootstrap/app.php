<?php

use App\Exceptions\DomainException;
use App\Http\Middleware\CheckRole;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\RequestId;
use App\Http\Middleware\ResolveOutletContext;
use App\Http\Middleware\ResolvePosOutlet;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            /**
             * Register load testing routes (without throttle restrictions)
             * exclusively when the application is not in Production.
             */
            if (! app()->isProduction()) {
                Route::middleware('api')
                    ->prefix('api-test')
                    ->group(base_path('routes/api_testing.php'));
            }
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        /**
         * Enable Sanctum's stateful middleware stack for first-party SPA authentication.
         */
        $middleware->statefulApi();

        // Public payment-link page is token-authorized and intentionally has no
        // staff session/CSRF bootstrap. Exclude its API paths from Sanctum's
        // stateful CSRF check even when the browser sends the POS Origin.
        $middleware->validateCsrfTokens(except: [
            'api/v1/public/pay/*',
            'api-test/v1/public/pay/*',
            'api/v1/public/self-order/*',
            'api-test/v1/public/self-order/*',
        ]);

        /**
         * RequestId is prepended so it is the outermost global middleware:
         * the id is in the log context before any other middleware can log,
         * and SecurityHeaders (appended, innermost) already turns throwables
         * into responses, so the id also lands on exception responses.
         */
        $middleware->prepend(RequestId::class);

        $middleware->append(SecurityHeaders::class);

        /**
         * Register application middleware aliases for route assignment.
         */
        $middleware->alias([
            'active' => EnsureUserIsActive::class,
            'role' => CheckRole::class,
            'pos.shift' => ResolvePosOutlet::class,
            'outlet.context' => ResolveOutletContext::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        /**
         * Force consistent JSON responses for API routes when exceptions occur.
         * Includes api-test/* so load-testing routes behave identically to production API.
         */
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->is('api-test/*'),
        );

        /**
         * Render domain exceptions as a stable JSON envelope on API routes.
         */
        $exceptions->render(function (DomainException $e, Request $request) {
            if (! $request->is('api/*') && ! $request->is('api-test/*')) {
                return null;
            }

            return response()->json(['message' => $e->getMessage()], $e->statusCode());
        });

        /**
         * Laravel converts AuthorizationException into AccessDeniedHttpException
         * BEFORE render callbacks run. Domain exceptions that extend
         * AuthorizationException (ShiftNotOwnedException, LastAdminException)
         * therefore arrive here wrapped, with the original exception as
         * "previous". Unwrap it so the API keeps the same JSON envelope.
         */
        $exceptions->render(function (AccessDeniedHttpException $e, Request $request) {
            $previous = $e->getPrevious();

            if (! $previous instanceof DomainException) {
                return null;
            }

            if (! $request->is('api/*') && ! $request->is('api-test/*')) {
                return null;
            }

            return response()->json(['message' => $previous->getMessage()], $previous->statusCode());
        });
    })->create();
