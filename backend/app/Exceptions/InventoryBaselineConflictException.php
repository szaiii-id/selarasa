<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Inventory valuation guard: costed and legacy-unvalued stock must never be
 * mixed into one moving-average balance without an explicit cost baseline.
 */
final class InventoryBaselineConflictException extends ConflictHttpException implements DomainException
{
    public const CODE_TARGET_NEEDS_COST_BASELINE = 'inventory_target_needs_cost_baseline';

    public const CODE_UNVALUED_INTO_VALUED_STOCK = 'inventory_unvalued_into_valued_stock';

    /**
     * @param  array{outlet_id: int, raw_material_id: int, sku: string, stock_qty: string}  $detail
     */
    private function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $detail,
    ) {
        parent::__construct($message);
    }

    /**
     * @param  array{outlet_id: int, raw_material_id: int, sku: string, stock_qty: string}  $detail
     */
    public static function targetNeedsCostBaseline(array $detail): self
    {
        return new self(
            self::CODE_TARGET_NEEDS_COST_BASELINE,
            "Inventory inbound rejected: material {$detail['sku']} at outlet #{$detail['outlet_id']} has stock {$detail['stock_qty']} without a cost baseline. Complete the cost baseline first, then retry.",
            $detail,
        );
    }

    /**
     * @param  array{outlet_id: int, raw_material_id: int, sku: string, stock_qty: string}  $detail
     */
    public static function unvaluedIntoValuedStock(array $detail): self
    {
        return new self(
            self::CODE_UNVALUED_INTO_VALUED_STOCK,
            "Inventory inbound rejected: unvalued stock cannot be mixed into material {$detail['sku']} at outlet #{$detail['outlet_id']} with stock {$detail['stock_qty']}. Resolve the stock valuation first.",
            $detail,
        );
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
            'details' => [$this->detail],
            'errors' => [$this->detail],
        ], Response::HTTP_CONFLICT);
    }

    public function statusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }
}
