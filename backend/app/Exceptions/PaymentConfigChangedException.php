<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The outlet payment configuration changed while the checkout drawer was
 * open; the POS must refresh its quote.
 */
final class PaymentConfigChangedException extends ConflictHttpException implements DomainException
{
    public const CODE = 'payment_config_changed';

    public static function make(string $expected, string $actual): self
    {
        return new self("The payment configuration changed (rounding: {$expected} -> {$actual}). Refresh the quote and try again.");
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
