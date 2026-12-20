<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Thrown when a master-data change would break the recipe of a live product
 * variant. The 409 carries every affected variant so the client can show
 * exactly which menus are in the way.
 *
 * The payload is normalised here, not by each caller: unique by variant id,
 * ordered by product id then variant id, so the response is deterministic.
 */
class RecipeInUseException extends ConflictHttpException implements DomainException
{
    /**
     * @var list<array{product_id: int, product_name: string, variant_id: int, variant_sku: string, variant_name: string}>
     */
    private readonly array $affectedVariants;

    /**
     * @param  array<int, array{product_id: int, product_name: string, variant_id: int, variant_sku: string, variant_name: string}>  $affectedVariants
     */
    private function __construct(string $message, array $affectedVariants)
    {
        parent::__construct($message);

        $unique = [];

        foreach ($affectedVariants as $variant) {
            $unique[$variant['variant_id']] = $variant;
        }

        usort(
            $unique,
            static fn (array $a, array $b): int => [$a['product_id'], $a['variant_id']] <=> [$b['product_id'], $b['variant_id']]
        );

        $this->affectedVariants = $unique;
    }

    /**
     * @param  array<int, array{product_id: int, product_name: string, variant_id: int, variant_sku: string, variant_name: string}>  $affectedVariants
     */
    public static function rawMaterialInUse(array $affectedVariants, string $action): self
    {
        return new self(
            "Bahan baku masih digunakan oleh resep menu aktif dan tidak dapat {$action}.",
            $affectedVariants
        );
    }

    /**
     * @param  array<int, array{product_id: int, product_name: string, variant_id: int, variant_sku: string, variant_name: string}>  $affectedVariants
     */
    public static function baseUnitChange(array $affectedVariants): self
    {
        return new self(
            'Bahan baku masih digunakan oleh resep menu aktif dan satuan dasarnya tidak dapat diubah.',
            $affectedVariants
        );
    }

    /**
     * @param  array<int, array{product_id: int, product_name: string, variant_id: int, variant_sku: string, variant_name: string}>  $affectedVariants
     */
    public static function unitInUse(array $affectedVariants, string $action): self
    {
        return new self(
            "Satuan masih digunakan oleh resep menu aktif dan tidak dapat {$action}.",
            $affectedVariants
        );
    }

    /**
     * @param  array<int, array{product_id: int, product_name: string, variant_id: int, variant_sku: string, variant_name: string}>  $affectedVariants
     */
    public static function conversionInUse(array $affectedVariants): self
    {
        return new self(
            'Konversi satuan masih dibutuhkan oleh resep menu aktif dan tidak dapat dihapus atau dinonaktifkan.',
            $affectedVariants
        );
    }

    /**
     * @param  array<int, array{product_id: int, product_name: string, variant_id: int, variant_sku: string, variant_name: string}>  $affectedVariants
     */
    public static function stockModeChange(array $affectedVariants, string $newMode): self
    {
        $message = $newMode === 'none'
            ? 'Mode stok tidak dapat diubah menjadi none karena masih ada resep menu aktif.'
            : 'Mode stok tidak dapat diubah menjadi direct karena ada varian dengan lebih dari satu bahan resep.';

        return new self($message, $affectedVariants);
    }

    /**
     * Variants that still use the recipe the write would break.
     *
     * @return list<array{product_id: int, product_name: string, variant_id: int, variant_sku: string, variant_name: string}>
     */
    public function affectedVariants(): array
    {
        return $this->affectedVariants;
    }

    public function statusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }

    /**
     * The API envelope for this conflict: message plus the affected variants.
     */
    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'errors' => [
                'affected_variants' => $this->affectedVariants,
            ],
        ], $this->statusCode());
    }
}
