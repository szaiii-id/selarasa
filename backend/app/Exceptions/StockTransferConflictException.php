<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class StockTransferConflictException extends ConflictHttpException implements DomainException
{
    public const CODE_INVALID_STATUS = 'invalid_status';

    public const CODE_VERSION_CONFLICT = 'version_conflict';

    public const CODE_OUTLET_CONTEXT = 'outlet_context_mismatch';

    public const CODE_INSUFFICIENT_STOCK = 'transfer_insufficient_stock';

    public const CODE_TARGET_NEEDS_COST_BASELINE = 'transfer_target_needs_cost_baseline';

    public const CODE_UNVALUED_INTO_VALUED_STOCK = 'transfer_unvalued_into_valued_stock';

    private function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    public static function invalidStatus(string $current, string $action): self
    {
        return new self(self::CODE_INVALID_STATUS, "Stock transfer is in status '{$current}' and cannot {$action}.");
    }

    public static function versionConflict(int $expected, int $actual): self
    {
        return new self(
            self::CODE_VERSION_CONFLICT,
            "The stock transfer version is {$actual}, but the request expected {$expected}. Reload and try again."
        );
    }

    public static function outletContextMismatch(string $expectedRole, int $outletId): self
    {
        return new self(
            self::CODE_OUTLET_CONTEXT,
            "The active outlet ({$outletId}) does not match the transfer {$expectedRole} outlet."
        );
    }

    /**
     * @param  list<array{raw_material_id: int, sku: string, current_qty: string, requested_qty: string}>  $items
     */
    public static function insufficientStock(array $items): self
    {
        $labels = array_map(
            static fn (array $row): string => "{$row['sku']} (current {$row['current_qty']}, requested {$row['requested_qty']})",
            $items
        );

        return new self(
            self::CODE_INSUFFICIENT_STOCK,
            'Transfer dispatch failed: insufficient stock at source outlet: '.implode(', ', $labels).'.',
            $items,
        );
    }

    /**
     * @param  list<array{outlet_id: int, raw_material_id: int, sku: string, stock_qty: string}>  $items
     */
    public static function targetNeedsCostBaseline(array $items): self
    {
        $labels = array_map(
            static fn (array $row): string => "{$row['sku']} at outlet #{$row['outlet_id']} (stock {$row['stock_qty']})",
            $items
        );

        return new self(
            self::CODE_TARGET_NEEDS_COST_BASELINE,
            'Stock transfer inbound rejected: the receiving outlet still has stock without a cost baseline: '.implode(', ', $labels).'. Complete the cost baseline for these materials first, then retry.',
            $items,
        );
    }

    /**
     * @param  list<array{outlet_id: int, raw_material_id: int, sku: string, stock_qty: string}>  $items
     */
    public static function unvaluedIntoValuedStock(array $items): self
    {
        $labels = array_map(
            static fn (array $row): string => "{$row['sku']} at outlet #{$row['outlet_id']} (stock {$row['stock_qty']})",
            $items
        );

        return new self(
            self::CODE_UNVALUED_INTO_VALUED_STOCK,
            'Stock transfer inbound rejected: unvalued stock cannot be mixed into a valued balance at: '.implode(', ', $labels).'. Resolve the stock valuation or use valued stock first.',
            $items,
        );
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
            'details' => $this->details,
            'errors' => $this->details,
        ], Response::HTTP_CONFLICT);
    }

    public function statusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }
}
