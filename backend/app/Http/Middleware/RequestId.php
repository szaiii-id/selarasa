<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class RequestId
{
    public const HEADER = 'X-Request-Id';

    /**
     * Upper bound for an incoming identifier so it cannot bloat log lines.
     */
    private const MAX_LENGTH = 64;

    /**
     * Allow only characters that cannot break a log line or a header value.
     */
    private const ALLOWED_PATTERN = '/^[A-Za-z0-9._-]+$/';

    public function handle(Request $request, Closure $next): Response
    {
        $requestId = $this->resolveRequestId($request);

        Context::add('request_id', $requestId);

        try {
            $response = $next($request);
        } catch (Throwable $e) {
            app(ExceptionHandler::class)->report($e);

            $response = app(ExceptionHandler::class)->render($request, $e);
        }

        $response->headers->set(self::HEADER, $requestId);

        return $response;
    }

    private function resolveRequestId(Request $request): string
    {
        $incoming = trim((string) $request->headers->get(self::HEADER));

        if (
            $incoming !== ''
            && strlen($incoming) <= self::MAX_LENGTH
            && preg_match(self::ALLOWED_PATTERN, $incoming) === 1
        ) {
            return $incoming;
        }

        return (string) Str::uuid();
    }
}
