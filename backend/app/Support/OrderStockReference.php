<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Single source of truth for order stock references and idempotency keys.
 *
 * `stock_movements` has only a `reference_id` column in phase 1, so the order
 * reference is encoded there instead of adding a `reference_type`.
 */
final class OrderStockReference
{
    public static function forOrder(int $orderId): string
    {
        return "order:{$orderId}";
    }

    public static function saleIdempotencyKey(int $orderId, int $rawMaterialId): string
    {
        return "order-{$orderId}-sale-{$rawMaterialId}";
    }

    public static function reversalIdempotencyKey(
        int $orderId,
        int $rawMaterialId,
        ?int $orderItemId = null,
        ?int $saleMovementId = null,
    ): string {
        // Historical aggregated SALE_OUT rows keep the legacy replay key.
        if ($orderItemId === null) {
            return "order-{$orderId}-reversal-{$rawMaterialId}";
        }

        if ($saleMovementId !== null) {
            return "order-{$orderId}-sale-{$saleMovementId}-reversal";
        }

        return "order-{$orderId}-item-{$orderItemId}-reversal-{$rawMaterialId}";
    }
}
