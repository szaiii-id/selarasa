<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Generic rejection for wrong supervisor credentials: it never reveals
 * whether the username exists, the role, or which part failed.
 */
final class InvalidSupervisorCredentialsException extends AccessDeniedHttpException implements DomainException
{
    public const CODE = 'invalid_supervisor_credentials';

    public static function make(): self
    {
        return new self('Invalid supervisor credentials.');
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'code' => self::CODE,
            'message' => $this->getMessage(),
        ], Response::HTTP_FORBIDDEN);
    }

    public function statusCode(): int
    {
        return Response::HTTP_FORBIDDEN;
    }
}
