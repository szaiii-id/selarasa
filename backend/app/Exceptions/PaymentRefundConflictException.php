<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class PaymentRefundConflictException extends ConflictHttpException implements DomainException
{
    private function __construct(private readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    public static function exceedsAmount(): self
    {
        return new self('refund_exceeds_amount', 'The cumulative refund amount exceeds the captured amount.');
    }

    public static function itemExceedsQuantity(): self
    {
        return new self('refund_item_exceeds_quantity', 'The cumulative refunded item quantity exceeds the ordered quantity.');
    }

    public static function invalidState(): self
    {
        return new self('invalid_refund_state', 'The refund is not in a state that allows this action.');
    }

    public function code(): string
    {
        return $this->errorCode;
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
        ], Response::HTTP_CONFLICT);
    }

    public function statusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }
}
