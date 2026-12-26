<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Single source of truth for stock opname movement references and
 * idempotency keys.
 *
 * `stock_movements` has only a `reference_id` column, so the opname
 * reference is encoded there (mirroring OrderStockReference). Posting an
 * opname writes MANUAL_ADJUST rows so the existing Opname & Penyesuaian
 * report picks them up without a new movement type.
 */
final class StockOpnameReference
{
    public static function forOpname(int $opnameId): string
    {
        return "stock_opname:{$opnameId}";
    }

    public static function idempotencyKey(int $opnameId, int $itemId): string
    {
        return "stock_opname:{$opnameId}:item:{$itemId}";
    }
}
