<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The cashier shift is no longer open or no longer belongs to the actor.
 */
final class ShiftNotOpenException extends ConflictHttpException implements DomainException
{
    public const CODE = 'shift_not_open';

    public function __construct()
    {
        parent::__construct('The cashier shift is no longer open or no longer belongs to you.');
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
