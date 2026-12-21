<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Thrown when a modifier master-data change would break a product's
 * modifier configuration or an active recipe rule. The 409 carries every
 * affected product (non-deleted, active or not) so the client can show
 * exactly which menus are in the way.
 *
 * The payload is normalised here: unique by product id and ordered by
 * product id, so the response is deterministic.
 */
class ModifierInUseException extends ConflictHttpException implements DomainException
{
    /**
     * @var list<array{product_id: int, product_name: string, stock_mode: string}>
     */
    private readonly array $affectedProducts;

    /**
     * @param  array<int, array{product_id: int, product_name: string, stock_mode: string}>  $affectedProducts
     */
    private function __construct(string $message, array $affectedProducts)
    {
        parent::__construct($message);

        $unique = [];

        foreach ($affectedProducts as $product) {
            $unique[$product['product_id']] = $product;
        }

        ksort($unique, SORT_NUMERIC);

        $this->affectedProducts = array_values($unique);
    }

    /**
     * @param  array<int, array{product_id: int, product_name: string, stock_mode: string}>  $affectedProducts
     */
    public static function groupAttached(string $groupName, array $affectedProducts): self
    {
        return new self(
            "Modifier group \"{$groupName}\" is still attached to products. Detach it first.",
            $affectedProducts
        );
    }

    /**
     * @param  array<int, array{product_id: int, product_name: string, stock_mode: string}>  $affectedProducts
     */
    public static function groupUpdateBlocked(string $groupName, array $affectedProducts): self
    {
        return new self(
            "Modifier group \"{$groupName}\" cannot be changed because attached products would become invalid.",
            $affectedProducts
        );
    }

    /**
     * @param  array<int, array{product_id: int, product_name: string, stock_mode: string}>  $affectedProducts
     */
    public static function optionBelowMinimum(string $optionName, array $affectedProducts): self
    {
        return new self(
            "Modifier option \"{$optionName}\" cannot be removed because attached products would fall below their minimum selection.",
            $affectedProducts
        );
    }

    /**
     * @param  array<int, array{product_id: int, product_name: string, stock_mode: string}>  $affectedProducts
     */
    public static function rulesOnNonStockProduct(string $groupName, array $affectedProducts): self
    {
        return new self(
            "Modifier group \"{$groupName}\" cannot have recipe rules while attached to a product that does not track stock.",
            $affectedProducts
        );
    }

    /**
     * @return list<array{product_id: int, product_name: string, stock_mode: string}>
     */
    public function affectedProducts(): array
    {
        return $this->affectedProducts;
    }

    public function statusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }

    /**
     * The API envelope for this conflict: message plus the affected products.
     */
    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'errors' => [
                'affected_products' => $this->affectedProducts,
            ],
        ], $this->statusCode());
    }
}
