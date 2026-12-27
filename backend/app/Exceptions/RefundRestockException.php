<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Domain failures for selective refund restock (PRD-SR-PAY-002 §5).
 */
final class RefundRestockException extends \RuntimeException implements DomainException
{
    public const CODE_PRODUCT_NOT_RESTOCKABLE = 'product_not_restockable';

    public const CODE_BLOCKED_OFFLINE_DEFERRED = 'restock_blocked_offline_deferred';

    public const CODE_MISSING_SALE_OUT_SNAPSHOT = 'restock_missing_sale_out_snapshot';

    public const CODE_EXCEEDS_REFUNDED = 'restock_exceeds_refunded';

    public const CODE_INVALID_STATE = 'invalid_refund_restock_state';

    public const CODE_REFUND_ITEMS_REQUIRED = 'restock_requires_refund_items_for_partial_refund';

    public function __construct(
        private readonly string $errorCode,
        string $message,
        private readonly int $status,
    ) {
        parent::__construct($message);
    }

    public static function productNotRestockable(int $orderItemId): self
    {
        return new self(
            self::CODE_PRODUCT_NOT_RESTOCKABLE,
            "Product for order item #{$orderItemId} is not enabled for refund restock.",
            Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }

    public static function blockedOfflineDeferred(): self
    {
        return new self(
            self::CODE_BLOCKED_OFFLINE_DEFERRED,
            'Restock is blocked because this offline order has not deducted its stock yet (inventory_deduction_status = deferred).',
            Response::HTTP_CONFLICT,
        );
    }

    public static function missingSaleOutSnapshot(int $orderItemId, int $rawMaterialId): self
    {
        return new self(
            self::CODE_MISSING_SALE_OUT_SNAPSHOT,
            "No historical SALE_OUT snapshot was found for order item #{$orderItemId} and raw material #{$rawMaterialId}.",
            Response::HTTP_CONFLICT,
        );
    }

    public static function exceedsRefunded(string $requested, string $allowed): self
    {
        return new self(
            self::CODE_EXCEEDS_REFUNDED,
            "Restock quantity {$requested} exceeds the refunded quantity available ({$allowed}).",
            Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }

    public static function invalidState(string $status): self
    {
        return new self(
            self::CODE_INVALID_STATE,
            "Refund restock item is not in a state that allows this action (current: {$status}).",
            Response::HTTP_CONFLICT,
        );
    }

    public static function refundItemsRequiredForPartialRefund(): self
    {
        return new self(
            self::CODE_REFUND_ITEMS_REQUIRED,
            'Restock for a partial refund requires explicit refund items covering the order item.',
            Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }

    public function code(): string
    {
        return $this->errorCode;
    }

    public function statusCode(): int
    {
        return $this->status;
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
        ], $this->status);
    }
}
