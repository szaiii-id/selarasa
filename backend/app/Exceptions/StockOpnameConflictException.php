<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Business conflicts of the stock opname lifecycle (PRD-SR-REP-002 v1.1).
 */
final class StockOpnameConflictException extends ConflictHttpException implements DomainException
{
    public const CODE_INVALID_STATUS = 'invalid_status';

    public const CODE_VERSION_CONFLICT = 'version_conflict';

    public const CODE_MATERIAL_OVERLAP = 'opname_material_overlap';

    public const CODE_NEGATIVE_STOCK = 'opname_would_cause_negative_stock';

    /**
     * @param  list<array<string, mixed>>  $details
     */
    private function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    public static function invalidStatus(string $current, string $action): self
    {
        return new self(
            self::CODE_INVALID_STATUS,
            "Stock opname is in status '{$current}' and cannot {$action}."
        );
    }

    public static function versionConflict(int $expected, int $actual): self
    {
        return new self(
            self::CODE_VERSION_CONFLICT,
            "The stock opname version is {$actual}, but the request expected {$expected}. Reload and try again."
        );
    }

    /**
     * @param  list<array{raw_material_id: int, sku: string, opname_number: string, stock_opname_id: int}>  $conflicts
     */
    public static function materialOverlap(array $conflicts): self
    {
        $labels = array_map(
            static fn (array $row): string => "{$row['sku']} (locked by {$row['opname_number']})",
            $conflicts
        );

        return new self(
            self::CODE_MATERIAL_OVERLAP,
            'Material is already locked by another active stock opname: '.implode(', ', $labels).'.',
            $conflicts,
        );
    }

    /**
     * @param  list<array{raw_material_id: int, sku: string, current_qty: string, variance_qty: string, concurrent_movements_qty: string}>  $items
     */
    public static function wouldCauseNegativeStock(array $items): self
    {
        $labels = array_map(
            static fn (array $row): string => "{$row['sku']} (current {$row['current_qty']}, variance {$row['variance_qty']})",
            $items
        );

        return new self(
            self::CODE_NEGATIVE_STOCK,
            'Stock opname cannot be posted because the resulting stock would be negative: '.implode(', ', $labels).'.',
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
