<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The shift version changed since the client loaded it.
 */
final class ShiftVersionConflictException extends ConflictHttpException implements DomainException
{
    public const CODE = 'version_conflict';

    public static function make(int $expected, int $actual): self
    {
        return new self("The shift version is {$actual}, but the request expected {$expected}. Reload and try again.");
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'code' => self::CODE,
            'message' => $this->getMessage(),
        ], Response::HTTP_CONFLICT);
    }

    public function statusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }
}
