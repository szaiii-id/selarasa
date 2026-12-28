<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Anti-cache, anti-indexing and no-referrer headers for the public payment
 * link surface, including error responses rendered by the exception handler.
 */
final class PublicPaySecurityHeaders
{
    public static function matches(Request $request): bool
    {
        return $request->is(
            'api/v1/public/pay',
            'api/v1/public/pay/*',
            'api-test/v1/public/pay',
            'api-test/v1/public/pay/*',
            'api/v1/public/self-order',
            'api/v1/public/self-order/*',
            'api-test/v1/public/self-order',
            'api-test/v1/public/self-order/*',
        );
    }

    public static function apply(Response $response): void
    {
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, private');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');
    }

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $response = $next($request);
        } catch (Throwable $e) {
            app(ExceptionHandler::class)->report($e);
            $response = app(ExceptionHandler::class)->render($request, $e);
        }

        self::apply($response);

        return $response;
    }
}
