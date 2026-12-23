<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Cash received is lower than the server-computed grand total.
 */
final class InsufficientPaymentException extends UnprocessableEntityHttpException implements DomainException
{
    public const CODE = 'insufficient_payment';

    public static function forCash(string $cashReceived, string $grandTotal): self
    {
        return new self(
            "Cash received ({$cashReceived}) is less than the grand total ({$grandTotal})."
        );
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'code' => self::CODE,
            'message' => $this->getMessage(),
            'errors' => [
                'payment.cash_received' => [$this->getMessage()],
            ],
        ], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function statusCode(): int
    {
        return Response::HTTP_UNPROCESSABLE_ENTITY;
    }
}
