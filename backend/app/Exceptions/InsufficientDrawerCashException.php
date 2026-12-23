<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A cash-out would make the drawer balance negative. Amounts stay out of the
 * payload so a cashier cannot reconstruct the expected balance.
 */
final class InsufficientDrawerCashException extends ConflictHttpException implements DomainException
{
    public const CODE = 'insufficient_drawer_cash';

    public static function make(): self
    {
        return new self('The cash drawer does not have enough cash for this movement.');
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
