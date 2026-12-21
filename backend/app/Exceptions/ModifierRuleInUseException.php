<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Thrown when a master-data change would break an active modifier recipe
 * rule. The 409 carries the affected products, groups and options so the
 * client can show exactly what is in the way, even when the group is not
 * attached to any product yet.
 */
class ModifierRuleInUseException extends ConflictHttpException implements DomainException
{
    /** @var list<array{product_id: int, product_name: string, stock_mode: string}> */
    private readonly array $affectedProducts;

    /** @var list<array{modifier_group_id: int, modifier_group_name: string}> */
    private readonly array $affectedGroups;

    /** @var list<array{modifier_option_id: int, modifier_option_name: string, modifier_group_id: int}> */
    private readonly array $affectedOptions;

    /**
     * @param  array<int, array{product_id: int, product_name: string, stock_mode: string}>  $products
     * @param  array<int, array{modifier_group_id: int, modifier_group_name: string}>  $groups
     * @param  array<int, array{modifier_option_id: int, modifier_option_name: string, modifier_group_id: int}>  $options
     */
    private function __construct(string $message, array $products, array $groups, array $options)
    {
        parent::__construct($message);

        $uniqueProducts = [];

        foreach ($products as $product) {
            $uniqueProducts[$product['product_id']] = $product;
        }

        ksort($uniqueProducts, SORT_NUMERIC);

        $uniqueGroups = [];

        foreach ($groups as $group) {
            $uniqueGroups[$group['modifier_group_id']] = $group;
        }

        ksort($uniqueGroups, SORT_NUMERIC);

        $uniqueOptions = [];

        foreach ($options as $option) {
            $uniqueOptions[$option['modifier_option_id']] = $option;
        }

        ksort($uniqueOptions, SORT_NUMERIC);

        $this->affectedProducts = array_values($uniqueProducts);
        $this->affectedGroups = array_values($uniqueGroups);
        $this->affectedOptions = array_values($uniqueOptions);
    }

    /**
     * @param  array<int, array{product_id: int, product_name: string, stock_mode: string}>  $products
     * @param  array<int, array{modifier_group_id: int, modifier_group_name: string}>  $groups
     * @param  array<int, array{modifier_option_id: int, modifier_option_name: string, modifier_group_id: int}>  $options
     */
    public static function rawMaterialInUse(string $action, array $products, array $groups, array $options): self
    {
        return new self(
            "Bahan baku masih digunakan oleh rule modifier aktif dan tidak dapat {$action}.",
            $products,
            $groups,
            $options
        );
    }

    /**
     * @param  array<int, array{product_id: int, product_name: string, stock_mode: string}>  $products
     * @param  array<int, array{modifier_group_id: int, modifier_group_name: string}>  $groups
     * @param  array<int, array{modifier_option_id: int, modifier_option_name: string, modifier_group_id: int}>  $options
     */
    public static function baseUnitChange(array $products, array $groups, array $options): self
    {
        return new self(
            'Bahan baku masih digunakan oleh rule modifier aktif dan satuan dasarnya tidak dapat diubah.',
            $products,
            $groups,
            $options
        );
    }

    /**
     * @param  array<int, array{product_id: int, product_name: string, stock_mode: string}>  $products
     * @param  array<int, array{modifier_group_id: int, modifier_group_name: string}>  $groups
     * @param  array<int, array{modifier_option_id: int, modifier_option_name: string, modifier_group_id: int}>  $options
     */
    public static function unitInUse(string $action, array $products, array $groups, array $options): self
    {
        return new self(
            "Satuan masih digunakan oleh rule modifier aktif dan tidak dapat {$action}.",
            $products,
            $groups,
            $options
        );
    }

    /**
     * @param  array<int, array{product_id: int, product_name: string, stock_mode: string}>  $products
     * @param  array<int, array{modifier_group_id: int, modifier_group_name: string}>  $groups
     * @param  array<int, array{modifier_option_id: int, modifier_option_name: string, modifier_group_id: int}>  $options
     */
    public static function conversionInUse(array $products, array $groups, array $options): self
    {
        return new self(
            'Konversi satuan masih dibutuhkan oleh rule modifier aktif dan tidak dapat dihapus atau dinonaktifkan.',
            $products,
            $groups,
            $options
        );
    }

    /**
     * @param  array<int, array{product_id: int, product_name: string, stock_mode: string}>  $products
     * @param  array<int, array{modifier_group_id: int, modifier_group_name: string}>  $groups
     * @param  array<int, array{modifier_option_id: int, modifier_option_name: string, modifier_group_id: int}>  $options
     */
    public static function stockModeChange(array $products, array $groups, array $options): self
    {
        return new self(
            'Mode stok tidak dapat diubah menjadi none karena grup modifier yang terpasang memiliki rule resep.',
            $products,
            $groups,
            $options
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

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'errors' => [
                'affected_products' => $this->affectedProducts,
                'affected_modifier_groups' => $this->affectedGroups,
                'affected_modifier_options' => $this->affectedOptions,
            ],
        ], $this->statusCode());
    }
}
