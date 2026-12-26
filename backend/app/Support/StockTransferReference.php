<?php

declare(strict_types=1);

namespace App\Support;

final class StockTransferReference
{
    public static function forTransfer(int $transferId): string
    {
        return "stock_transfer:{$transferId}";
    }

    public static function outIdempotencyKey(int $transferId, int $itemId): string
    {
        return "stock_transfer:{$transferId}:out:{$itemId}";
    }

    public static function inIdempotencyKey(int $transferId, int $itemId): string
    {
        return "stock_transfer:{$transferId}:in:{$itemId}";
    }

    public static function returnIdempotencyKey(int $transferId, int $itemId): string
    {
        return "stock_transfer:{$transferId}:ret:{$itemId}";
    }
}
