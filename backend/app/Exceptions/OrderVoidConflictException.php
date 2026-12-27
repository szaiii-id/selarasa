<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A void was rejected: the order is already voided or the client's
 * expected_version no longer matches the stored row.
 */
final class OrderVoidConflictException extends ConflictHttpException implements DomainException
{
    public const CODE_ALREADY_VOIDED = 'already_voided';

    public const CODE_VERSION_CONFLICT = 'version_conflict';

    public const CODE_HAS_REFUND_RESTOCK = 'order_has_refund_restock';

    public const CODE_HAS_ACTIVE_OR_SUCCEEDED_REFUND = 'order_has_active_or_succeeded_refund';

    public const CODE_ORDER_NOT_VOIDABLE = 'order_not_voidable';

    public const CODE_HAS_PENDING_REVIEW_OR_DISPUTE = 'order_has_pending_review_or_open_dispute';

    private function __construct(private readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    public static function alreadyVoided(): self
    {
        return new self(self::CODE_ALREADY_VOIDED, 'This order has already been voided.');
    }

    public static function versionConflict(int $expected, int $actual): self
    {
        return new self(
            self::CODE_VERSION_CONFLICT,
            "The order version is {$actual}, but the request expected {$expected}. Reload the order and try again."
        );
    }

    public static function orderNotVoidable(): self
    {
        return new self(self::CODE_ORDER_NOT_VOIDABLE, 'Only completed orders can be voided.');
    }

    public static function hasRefundRestock(): self
    {
        return new self(
            self::CODE_HAS_REFUND_RESTOCK,
            'This order has refund restock activity and cannot be voided.',
        );
    }

    public static function hasActiveOrSucceededRefund(): self
    {
        return new self(
            self::CODE_HAS_ACTIVE_OR_SUCCEEDED_REFUND,
            'This order has an active or succeeded refund and cannot be voided.',
        );
    }

    public static function hasPendingReviewOrOpenDispute(): self
    {
        return new self(
            self::CODE_HAS_PENDING_REVIEW_OR_DISPUTE,
            'This order has a payment under FDS review or an open dispute and cannot be voided.',
        );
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
