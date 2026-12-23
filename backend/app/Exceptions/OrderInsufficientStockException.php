<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A SALE_OUT could not be fulfilled because raw material stock is short.
 *
 * The payload deliberately contains only material name and SKU: balances,
 * quantities and WAC are never exposed to POS clients.
 */
final class OrderInsufficientStockException extends ConflictHttpException implements DomainException
{
    public const CODE = 'insufficient_stock';

    /**
     * @param  list<array{raw_material_name: string, sku: string}>  $errors
     */
    private function __construct(private readonly array $errors)
    {
        parent::__construct('Stok bahan tidak mencukupi untuk transaksi ini.');
    }

    /**
     * @param  list<array{raw_material_name: string, sku: string}>  $errors
     */
    public static function fromMaterials(array $errors): self
    {
        return new self($errors);
    }

    /**
     * @return list<array{raw_material_name: string, sku: string}>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'code' => self::CODE,
            'message' => $this->getMessage(),
            'errors' => $this->errors,
        ], Response::HTTP_CONFLICT);
    }

    public function statusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }
}
