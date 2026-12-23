<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The submitted denomination breakdown does not add up to the counted cash.
 */
final class DenominationMismatchException extends HttpException implements DomainException
{
    public const CODE = 'denomination_mismatch';

    public static function make(string $denominationTotal, string $closingBalance): self
    {
        return new self(
            Response::HTTP_UNPROCESSABLE_ENTITY,
            "The denomination breakdown totals {$denominationTotal}, but the closing balance is {$closingBalance}.",
        );
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'code' => self::CODE,
            'message' => $this->getMessage(),
            'errors' => ['denomination_breakdown' => [$this->getMessage()]],
        ], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function statusCode(): int
    {
        return Response::HTTP_UNPROCESSABLE_ENTITY;
    }
}
