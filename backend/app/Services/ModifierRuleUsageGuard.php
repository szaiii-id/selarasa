<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\Repositories\RawMaterialRepositoryInterface;
use App\Contracts\Repositories\UnitConversionRepositoryInterface;
use App\Contracts\Repositories\UnitRepositoryInterface;
use App\Exceptions\ModifierRuleInUseException;
use App\Exceptions\UnitConversionNotAllowedException;
use App\Models\ModifierGroup;
use App\Models\Product;
use App\Models\RawMaterial;
use App\Models\Unit;
use App\Models\UnitConversion;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cross-module protection for active modifier recipe rules.
 *
 * Raw material, unit and stock-mode writes ask this guard after the recipe
 * guard has locked its subject (or the product), so a concurrent rule write
 * either is already visible to the re-read or waits on the same row lock.
 *
 * The payload lists affected products (when the group is attached), groups
 * and options: a rule can block a material even when no product uses it yet.
 */
final class ModifierRuleUsageGuard
{
    public function __construct(
        private readonly UnitConversionService $conversionService,
        private readonly RawMaterialRepositoryInterface $materialRepository,
        private readonly UnitRepositoryInterface $unitRepository,
        private readonly UnitConversionRepositoryInterface $conversionRepository,
    ) {}

    public function assertRawMaterialUnused(RawMaterial $material, string $action): void
    {
        $usage = $this->normalise($this->materialRows((int) $material->id));

        if ($this->hasUsage($usage)) {
            throw ModifierRuleInUseException::rawMaterialInUse(
                $action,
                $usage['products'],
                $usage['groups'],
                $usage['options'],
            );
        }
    }

    public function assertRawMaterialBaseUnitCanChange(RawMaterial $material): void
    {
        $usage = $this->normalise($this->materialRows((int) $material->id));

        if ($this->hasUsage($usage)) {
            throw ModifierRuleInUseException::baseUnitChange(
                $usage['products'],
                $usage['groups'],
                $usage['options'],
            );
        }
    }

    public function assertUnitUnused(Unit $unit, string $action): void
    {
        $usage = $this->normalise($this->unitRows((int) $unit->id));

        if ($this->hasUsage($usage)) {
            throw ModifierRuleInUseException::unitInUse(
                $action,
                $usage['products'],
                $usage['groups'],
                $usage['options'],
            );
        }
    }

    /**
     * Switching to `none` is invalid while an attached group still has rules:
     * there is no stock to deduct.
     */
    public function assertStockModeCanChange(Product $product, string $newMode): void
    {
        if ($newMode === (string) $product->stock_mode || $newMode !== 'none') {
            return;
        }

        $usage = $this->normalise($this->productRows((int) $product->id));

        if ($this->hasUsage($usage)) {
            throw ModifierRuleInUseException::stockModeChange(
                $usage['products'],
                $usage['groups'],
                $usage['options'],
            );
        }
    }

    /**
     * A conversion edge needed to turn a rule's quantity into its target's
     * base unit (or a REPLACE qty NULL target unit into the replacement base
     * unit) cannot be removed.
     */
    public function assertConversionCanBeRemoved(UnitConversion $conversion): void
    {
        if (! $conversion->is_active) {
            return;
        }

        $usage = $this->conversionUsage($conversion);

        if ($this->hasUsage($usage)) {
            throw ModifierRuleInUseException::conversionInUse(
                $usage['products'],
                $usage['groups'],
                $usage['options'],
            );
        }
    }

    /**
     * @return array{
     *     products: list<array{product_id: int, product_name: string, stock_mode: string}>,
     *     groups: list<array{modifier_group_id: int, modifier_group_name: string}>,
     *     options: list<array{modifier_option_id: int, modifier_option_name: string, modifier_group_id: int}>
     * }
     */
    private function conversionUsage(UnitConversion $conversion): array
    {
        $rules = DB::table('modifier_recipe_rules as r')
            ->join('modifier_options as mo', 'mo.id', '=', 'r.modifier_option_id')
            ->join('modifier_groups as mg', 'mg.id', '=', 'mo.modifier_group_id')
            ->join('raw_materials as target', 'target.id', '=', 'r.target_raw_material_id')
            ->leftJoin('raw_materials as replacement', 'replacement.id', '=', 'r.replacement_raw_material_id')
            ->whereNull('mo.deleted_at')
            ->whereNull('mg.deleted_at')
            ->orderBy('mg.id')
            ->orderBy('mo.id')
            ->orderBy('r.id')
            ->get([
                'r.id as rule_id',
                'r.action',
                'r.unit_id',
                'r.qty',
                'r.target_raw_material_id',
                'r.replacement_raw_material_id',
                'target.base_unit_id as target_base_unit_id',
                'replacement.base_unit_id as replacement_base_unit_id',
                'mg.id as modifier_group_id',
                'mg.name as modifier_group_name',
                'mo.id as modifier_option_id',
                'mo.name as modifier_option_name',
            ]);

        if ($rules->isEmpty()) {
            return ['products' => [], 'groups' => [], 'options' => []];
        }

        $groupIds = [];
        $targetIds = [];

        foreach ($rules as $rule) {
            $groupIds[(int) $rule->modifier_group_id] = true;

            if ($rule->action === 'REPLACE' && $rule->qty === null) {
                $targetIds[(int) $rule->target_raw_material_id] = true;
            }
        }

        // REPLACE qty NULL inherits the recipe line's unit, so the guarded
        // pair is (variant_recipes.unit_id, replacement.base_unit_id) for
        // variants of products the group is attached to.
        $variantUnits = [];

        if ($targetIds !== []) {
            $lines = DB::table('variant_recipes')
                ->join('product_variants', 'product_variants.id', '=', 'variant_recipes.product_variant_id')
                ->join('products', 'products.id', '=', 'product_variants.product_id')
                ->join('product_modifier_groups', 'product_modifier_groups.product_id', '=', 'products.id')
                ->whereIn('product_modifier_groups.modifier_group_id', array_keys($groupIds))
                ->whereIn('variant_recipes.raw_material_id', array_keys($targetIds))
                ->whereNull('product_variants.deleted_at')
                ->whereNull('products.deleted_at')
                ->get([
                    'product_modifier_groups.modifier_group_id',
                    'variant_recipes.raw_material_id',
                    'variant_recipes.unit_id',
                ]);

            foreach ($lines as $line) {
                $key = $line->modifier_group_id.'|'.$line->raw_material_id;
                $variantUnits[$key][(int) $line->unit_id] = true;
            }
        }

        /** @var array<int, list<array{0: int, 1: int, 2: int}>> $pairs */
        $pairs = [];

        foreach ($rules as $index => $rule) {
            $optionPairs = [];

            if ($rule->action === 'ADD' && $rule->unit_id !== null) {
                $optionPairs[] = [(int) $rule->unit_id, (int) $rule->target_base_unit_id, (int) $rule->target_raw_material_id];
            }

            if ($rule->action === 'REPLACE' && $rule->replacement_raw_material_id !== null) {
                if ($rule->qty !== null && $rule->unit_id !== null) {
                    $optionPairs[] = [(int) $rule->unit_id, (int) $rule->replacement_base_unit_id, (int) $rule->replacement_raw_material_id];
                } elseif ($rule->qty === null) {
                    $key = $rule->modifier_group_id.'|'.$rule->target_raw_material_id;

                    foreach (array_keys($variantUnits[$key] ?? []) as $variantUnitId) {
                        $optionPairs[] = [(int) $variantUnitId, (int) $rule->replacement_base_unit_id, (int) $rule->replacement_raw_material_id];
                    }
                }
            }

            if ($optionPairs !== []) {
                $pairs[$index] = $optionPairs;
            }
        }

        $unitIds = [];

        foreach ($pairs as $optionPairs) {
            foreach ($optionPairs as $pair) {
                $unitIds[$pair[0]] = true;
                $unitIds[$pair[1]] = true;
            }
        }

        $units = Unit::query()->whereIn('id', array_keys($unitIds))->get()->keyBy('id');

        /** @var array<int, object> $affected */
        $affected = [];

        foreach ($pairs as $index => $optionPairs) {
            foreach ($optionPairs as [$fromId, $toId, $ingredientId]) {
                $from = $units->get($fromId);
                $to = $units->get($toId);

                if (! $from instanceof Unit || ! $to instanceof Unit) {
                    continue;
                }

                if (! $this->conversionService->hasPathWithout($from, $to, $ingredientId, (int) $conversion->id)) {
                    $affected[$index] = $rules[$index];

                    break;
                }
            }
        }

        if ($affected === []) {
            return ['products' => [], 'groups' => [], 'options' => []];
        }

        $groups = [];
        $options = [];

        foreach ($affected as $rule) {
            $groups[(int) $rule->modifier_group_id] = [
                'modifier_group_id' => (int) $rule->modifier_group_id,
                'modifier_group_name' => (string) $rule->modifier_group_name,
            ];
            $options[(int) $rule->modifier_option_id] = [
                'modifier_option_id' => (int) $rule->modifier_option_id,
                'modifier_option_name' => (string) $rule->modifier_option_name,
                'modifier_group_id' => (int) $rule->modifier_group_id,
            ];
        }

        ksort($groups, SORT_NUMERIC);
        ksort($options, SORT_NUMERIC);

        $products = [];

        $attachments = DB::table('product_modifier_groups')
            ->join('products', 'products.id', '=', 'product_modifier_groups.product_id')
            ->whereIn('product_modifier_groups.modifier_group_id', array_keys($groups))
            ->whereNull('products.deleted_at')
            ->orderBy('products.id')
            ->get([
                'products.id as product_id',
                'products.name as product_name',
                'products.stock_mode',
            ]);

        foreach ($attachments as $attachment) {
            $products[(int) $attachment->product_id] = [
                'product_id' => (int) $attachment->product_id,
                'product_name' => (string) $attachment->product_name,
                'stock_mode' => (string) $attachment->stock_mode,
            ];
        }

        return [
            'products' => array_values($products),
            'groups' => array_values($groups),
            'options' => array_values($options),
        ];
    }

    /**
     * Lock every master row the new rule set depends on and re-check it after
     * the locks are held.
     *
     * The caller already holds the group, option and product locks. Following
     * the global order, this takes raw_materials (FOR SHARE, id ASC), then
     * units, then the conversion edges on each required path.
     *
     * @param  list<array<string, mixed>>  $rules
     */
    public function lockRuleReferences(ModifierGroup $group, array $rules): void
    {
        if ($rules === []) {
            return;
        }

        $materialIds = [];

        foreach ($rules as $rule) {
            $materialIds[(int) $rule['target_raw_material_id']] = true;

            if (($rule['replacement_raw_material_id'] ?? null) !== null) {
                $materialIds[(int) $rule['replacement_raw_material_id']] = true;
            }
        }

        $materials = $this->materialRepository
            ->lockShared(array_keys($materialIds))
            ->keyBy('id');

        $errors = [];

        foreach ($rules as $index => $rule) {
            foreach (['target_raw_material_id', 'replacement_raw_material_id'] as $field) {
                $id = $rule[$field] ?? null;

                if ($id === null) {
                    continue;
                }

                $material = $materials->get((int) $id);

                if (! $material instanceof RawMaterial || $material->trashed() || ! $material->is_active) {
                    $errors["rules.{$index}.{$field}"] = 'The raw material must exist, be active and not deleted.';
                }
            }
        }

        $variantUnits = $this->variantUnitIds($group, array_keys($materialIds));

        $unitIds = [];

        foreach ($rules as $rule) {
            if (($rule['unit_id'] ?? null) !== null) {
                $unitIds[(int) $rule['unit_id']] = true;
            }
        }

        foreach ($materials as $material) {
            if ($material->base_unit_id !== null) {
                $unitIds[(int) $material->base_unit_id] = true;
            }
        }

        foreach ($variantUnits as $unitIdsForMaterial) {
            foreach ($unitIdsForMaterial as $unitId) {
                $unitIds[$unitId] = true;
            }
        }

        $units = $this->unitRepository->lockShared(array_keys($unitIds))->keyBy('id');

        foreach ($rules as $index => $rule) {
            $unitId = $rule['unit_id'] ?? null;

            if ($unitId === null) {
                continue;
            }

            $unit = $units->get((int) $unitId);

            if (! $unit instanceof Unit || ! $unit->is_active) {
                $errors["rules.{$index}.unit_id"] = 'The unit must exist and be active.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $this->conversionService->flushCache();
        $this->conversionService->primeActiveEdges(
            $this->conversionRepository->getActiveForIngredients(array_keys($materialIds))
        );

        $paths = [];

        foreach ($rules as $index => $rule) {
            foreach ($this->requiredPairs($rule, $materials, $variantUnits) as [$fromId, $toId, $ingredientId]) {
                $from = $units->get($fromId);
                $to = $units->get($toId);

                if (! $from instanceof Unit || ! $to instanceof Unit) {
                    $errors["rules.{$index}.qty"] = 'The rule quantity cannot be converted to the material base unit.';

                    continue;
                }

                try {
                    $path = $this->conversionService->pathConversionIds($from, $to, $ingredientId);
                } catch (UnitConversionNotAllowedException) {
                    $errors["rules.{$index}.qty"] = 'The rule quantity cannot be converted to the material base unit.';

                    continue;
                }

                $paths = [...$paths, ...$path];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        if ($paths === []) {
            return;
        }

        $locked = $this->conversionRepository->lockShared($paths);

        if ($locked->count() !== count(array_values(array_unique($paths)))) {
            throw ValidationException::withMessages([
                'rules' => 'The unit conversions changed concurrently. Reload and try again.',
            ]);
        }
    }

    /**
     * Recipe-line units a REPLACE qty NULL rule would inherit, per target
     * material, for the products the group is attached to.
     *
     * @param  list<int>  $materialIds
     * @return array<int, list<int>>
     */
    private function variantUnitIds(ModifierGroup $group, array $materialIds): array
    {
        if ($materialIds === []) {
            return [];
        }

        $lines = DB::table('variant_recipes')
            ->join('product_variants', 'product_variants.id', '=', 'variant_recipes.product_variant_id')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->join('product_modifier_groups', 'product_modifier_groups.product_id', '=', 'products.id')
            ->where('product_modifier_groups.modifier_group_id', $group->id)
            ->whereIn('variant_recipes.raw_material_id', $materialIds)
            ->whereNull('product_variants.deleted_at')
            ->whereNull('products.deleted_at')
            ->get([
                'variant_recipes.raw_material_id',
                'variant_recipes.unit_id',
            ]);

        $units = [];

        foreach ($lines as $line) {
            $units[(int) $line->raw_material_id][(int) $line->unit_id] = true;
        }

        return array_map(
            static fn (array $ids): array => array_keys($ids),
            $units,
        );
    }

    /**
     * @param  array<string, mixed>  $rule
     * @param  Collection<int, RawMaterial>  $materials
     * @param  array<int, list<int>>  $variantUnits
     * @return list<array{0: int, 1: int, 2: int}>
     */
    private function requiredPairs(array $rule, Collection $materials, array $variantUnits): array
    {
        $action = (string) $rule['action'];
        $pairs = [];

        if ($action === 'ADD' && ($rule['unit_id'] ?? null) !== null) {
            $target = $materials->get((int) $rule['target_raw_material_id']);

            if ($target instanceof RawMaterial && $target->base_unit_id !== null) {
                $pairs[] = [(int) $rule['unit_id'], (int) $target->base_unit_id, (int) $target->id];
            }
        }

        if ($action === 'REPLACE' && ($rule['replacement_raw_material_id'] ?? null) !== null) {
            $replacement = $materials->get((int) $rule['replacement_raw_material_id']);

            if ($replacement instanceof RawMaterial && $replacement->base_unit_id !== null) {
                if (($rule['qty'] ?? null) !== null && ($rule['unit_id'] ?? null) !== null) {
                    $pairs[] = [(int) $rule['unit_id'], (int) $replacement->base_unit_id, (int) $replacement->id];
                } elseif (($rule['qty'] ?? null) === null) {
                    foreach ($variantUnits[(int) $rule['target_raw_material_id']] ?? [] as $variantUnitId) {
                        $pairs[] = [$variantUnitId, (int) $replacement->base_unit_id, (int) $replacement->id];
                    }
                }
            }
        }

        return $pairs;
    }

    /**
     * @return Collection<int, \stdClass>
     */
    private function materialRows(int $materialId): Collection
    {
        return DB::table('modifier_recipe_rules as r')
            ->join('modifier_options as mo', 'mo.id', '=', 'r.modifier_option_id')
            ->join('modifier_groups as mg', 'mg.id', '=', 'mo.modifier_group_id')
            ->leftJoin('product_modifier_groups as pmg', 'pmg.modifier_group_id', '=', 'mg.id')
            ->leftJoin('products as p', 'p.id', '=', 'pmg.product_id')
            ->whereNull('mo.deleted_at')
            ->whereNull('mg.deleted_at')
            ->whereNull('p.deleted_at')
            ->where(function ($query) use ($materialId): void {
                $query->where('r.target_raw_material_id', $materialId)
                    ->orWhere('r.replacement_raw_material_id', $materialId);
            })
            ->get([
                'mg.id as modifier_group_id',
                'mg.name as modifier_group_name',
                'mo.id as modifier_option_id',
                'mo.name as modifier_option_name',
                'p.id as product_id',
                'p.name as product_name',
                'p.stock_mode',
            ]);
    }

    /**
     * @return Collection<int, \stdClass>
     */
    private function unitRows(int $unitId): Collection
    {
        return DB::table('modifier_recipe_rules as r')
            ->join('modifier_options as mo', 'mo.id', '=', 'r.modifier_option_id')
            ->join('modifier_groups as mg', 'mg.id', '=', 'mo.modifier_group_id')
            ->leftJoin('raw_materials as target', 'target.id', '=', 'r.target_raw_material_id')
            ->leftJoin('raw_materials as replacement', 'replacement.id', '=', 'r.replacement_raw_material_id')
            ->leftJoin('product_modifier_groups as pmg', 'pmg.modifier_group_id', '=', 'mg.id')
            ->leftJoin('products as p', 'p.id', '=', 'pmg.product_id')
            ->whereNull('mo.deleted_at')
            ->whereNull('mg.deleted_at')
            ->whereNull('p.deleted_at')
            ->where(function ($query) use ($unitId): void {
                $query->where('r.unit_id', $unitId)
                    ->orWhere('target.base_unit_id', $unitId)
                    ->orWhere('replacement.base_unit_id', $unitId);
            })
            ->get([
                'mg.id as modifier_group_id',
                'mg.name as modifier_group_name',
                'mo.id as modifier_option_id',
                'mo.name as modifier_option_name',
                'p.id as product_id',
                'p.name as product_name',
                'p.stock_mode',
            ]);
    }

    /**
     * @return Collection<int, \stdClass>
     */
    private function productRows(int $productId): Collection
    {
        return DB::table('product_modifier_groups as pmg')
            ->join('modifier_groups as mg', 'mg.id', '=', 'pmg.modifier_group_id')
            ->join('modifier_options as mo', 'mo.modifier_group_id', '=', 'mg.id')
            ->join('modifier_recipe_rules as r', 'r.modifier_option_id', '=', 'mo.id')
            ->join('products as p', 'p.id', '=', 'pmg.product_id')
            ->where('pmg.product_id', $productId)
            ->whereNull('mg.deleted_at')
            ->whereNull('mo.deleted_at')
            ->whereNull('p.deleted_at')
            ->get([
                'mg.id as modifier_group_id',
                'mg.name as modifier_group_name',
                'mo.id as modifier_option_id',
                'mo.name as modifier_option_name',
                'p.id as product_id',
                'p.name as product_name',
                'p.stock_mode',
            ]);
    }

    /**
     * @param  Collection<int, \stdClass>  $rows
     * @return array{
     *     products: list<array{product_id: int, product_name: string, stock_mode: string}>,
     *     groups: list<array{modifier_group_id: int, modifier_group_name: string}>,
     *     options: list<array{modifier_option_id: int, modifier_option_name: string, modifier_group_id: int}>
     * }
     */
    private function normalise(Collection $rows): array
    {
        $products = [];
        $groups = [];
        $options = [];

        foreach ($rows as $row) {
            $row = (array) $row;

            $groupId = (int) $row['modifier_group_id'];
            $optionId = (int) $row['modifier_option_id'];

            $groups[$groupId] = [
                'modifier_group_id' => $groupId,
                'modifier_group_name' => (string) $row['modifier_group_name'],
            ];

            $options[$optionId] = [
                'modifier_option_id' => $optionId,
                'modifier_option_name' => (string) $row['modifier_option_name'],
                'modifier_group_id' => $groupId,
            ];

            if ($row['product_id'] !== null) {
                $productId = (int) $row['product_id'];

                $products[$productId] = [
                    'product_id' => $productId,
                    'product_name' => (string) $row['product_name'],
                    'stock_mode' => (string) $row['stock_mode'],
                ];
            }
        }

        ksort($products, SORT_NUMERIC);
        ksort($groups, SORT_NUMERIC);
        ksort($options, SORT_NUMERIC);

        return [
            'products' => array_values($products),
            'groups' => array_values($groups),
            'options' => array_values($options),
        ];
    }

    /**
     * @param  array{products: list<array<string, mixed>>, groups: list<array<string, mixed>>, options: list<array<string, mixed>>}  $usage
     */
    private function hasUsage(array $usage): bool
    {
        return $usage['products'] !== [] || $usage['groups'] !== [] || $usage['options'] !== [];
    }
}
