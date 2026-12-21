<?php

declare(strict_types=1);

namespace App\Services\Recipe;

use App\Contracts\Repositories\UnitConversionRepositoryInterface;
use App\DTOs\Recipe\ResolvedRecipe;
use App\DTOs\Recipe\ResolvedRecipeComponent;
use App\Exceptions\ModifierRuleException;
use App\Models\ModifierOption;
use App\Models\ModifierRecipeRule;
use App\Models\OutletIngredient;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\Unit;
use App\Models\UnitConversion;
use App\Models\VariantRecipe;
use App\Services\UnitConversionService;
use App\Support\BcMath;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;

/**
 * Resolves a variant's BOM into base-unit quantities and per-line HPP, with
 * optional modifier options applied in the locked PRD-SR-MOD-001 order:
 *
 *   base recipe -> REMOVE -> SCALE -> REPLACE -> ADD -> aggregate by
 *   raw_material_id ascending.
 *
 * REMOVE only drops base-recipe materials; SCALE only scales entries present
 * after REMOVE; REPLACE reads a snapshot of the post-SCALE composition so
 * rules never chain in option order; ADD runs last and is independent of
 * REPLACE so it accumulates onto whatever material it names.
 *
 * Pure read model: no writes and no static state, so it is safe to resolve
 * under Octane. Every relation is eager loaded before the lines are walked
 * (no query per line), and the components come out ordered by
 * raw_material_id for deterministic downstream locking.
 */
final class RecipeResolverService
{
    public function __construct(
        private readonly UnitConversionService $unitConversionService,
        private readonly UnitConversionRepositoryInterface $conversionRepository,
    ) {}

    public function resolve(ProductVariant $variant): ResolvedRecipe
    {
        $this->loadForResolution($variant);

        return $this->resolveLines($variant, $variant->recipes);
    }

    /**
     * Resolve the variant recipe with the selected modifier options applied.
     *
     * Options are reloaded in ascending id order with their rules and
     * materials so the outcome and any conflict message are deterministic
     * regardless of the selection order. Conversion edges for the base
     * materials and every rule material are primed in one batch, because
     * rule conversions may need ingredient-specific rules for materials that
     * do not occur in the base recipe.
     *
     * @param  iterable<int, ModifierOption>  $options
     */
    public function resolveWithModifiers(ProductVariant $variant, iterable $options): ResolvedRecipe
    {
        $this->loadForResolution($variant);
        $modifierOptions = $this->loadModifierOptions($options);

        if ($modifierOptions->isEmpty()) {
            return $this->resolveLines($variant, $variant->recipes);
        }

        $this->primeModifierConversions($variant, $modifierOptions);

        $entries = $this->baseEntries($variant->recipes);
        $entries = $this->applyModifierRules($entries, $modifierOptions);

        return $this->buildResolvedRecipe($variant, $entries, true);
    }

    /**
     * Eager load every relation resolveLines() reads.
     *
     * Callers that need the loaded lines before resolving (for example to
     * prime the conversion graph from their material ids) call this first,
     * then resolveLines(), so nothing is loaded twice.
     */
    public function loadForResolution(ProductVariant $variant): void
    {
        // Force a fresh eager load: the outlet-scoped relations must reflect
        // the current OutletContext, never a relation cached under another one.
        $variant->load([
            'product',
            'recipes.unit',
            'recipes.rawMaterial.baseUnit',
            'recipes.rawMaterial.currentOutletIngredient',
        ]);
    }

    /**
     * Preload the conversion graph for a batch of recipes. After this call
     * resolveLines() resolves every factor from memory instead of querying
     * per unit pair; the same edges are used for every ingredient scope.
     *
     * @param  Collection<int, UnitConversion>  $edges
     */
    public function primeActiveEdges(Collection $edges): void
    {
        $this->unitConversionService->primeActiveEdges($edges);
    }

    /**
     * Resolve an explicit set of lines, e.g. an unsaved preview payload.
     *
     * The variant must have its `product` relation loaded, and every line its
     * `unit` and `rawMaterial` relations (with `baseUnit` and the outlet-scoped
     * `currentOutletIngredient`) so the walk stays batch-loaded, exactly like
     * resolve().
     *
     * @param  iterable<int, VariantRecipe>  $lines
     */
    public function resolveLines(ProductVariant $variant, iterable $lines): ResolvedRecipe
    {
        $entries = $this->baseEntries($lines);

        return $this->buildResolvedRecipe($variant, $entries);
    }

    /**
     * @param  iterable<int, VariantRecipe>  $lines
     * @return array<int, array{material: RawMaterial, base_unit: Unit, net_qty_base: string, source_unit: Unit|null, source_net_qty: string|null}>
     */
    private function baseEntries(iterable $lines): array
    {
        $entries = [];

        foreach ($lines as $line) {
            $material = $line->rawMaterial;

            if (! $material instanceof RawMaterial) {
                throw new InvalidArgumentException(
                    "Recipe line {$line->id} points to a raw material that no longer exists."
                );
            }

            $baseUnit = $material->baseUnit;

            if (! $baseUnit instanceof Unit) {
                throw new InvalidArgumentException(
                    "Raw material {$material->id} has no base unit; its recipe quantities cannot be resolved."
                );
            }

            $netQty = BcMath::normalize((string) $line->net_qty);
            $factor = $this->unitConversionService->factor($line->unit, $baseUnit, $material->id);
            $netQtyBase = bcmul($factor, $netQty, BcMath::SCALE);

            $entries[(int) $material->id] = [
                'material' => $material,
                'base_unit' => $baseUnit,
                'net_qty_base' => $netQtyBase,
                'source_unit' => $line->unit,
                'source_net_qty' => $netQty,
            ];
        }

        return $entries;
    }

    /**
     * @param  iterable<int, ModifierOption>  $options
     * @return Collection<int, ModifierOption>
     */
    private function loadModifierOptions(iterable $options): Collection
    {
        $ids = [];

        foreach ($options as $option) {
            $ids[] = (int) $option->id;
        }

        $ids = array_values(array_unique($ids));

        if ($ids === []) {
            return new Collection;
        }

        sort($ids, SORT_NUMERIC);

        $loaded = ModifierOption::query()
            ->whereIn('id', $ids)
            ->with([
                'rules',
                'rules.unit',
                'rules.targetRawMaterial.baseUnit',
                'rules.targetRawMaterial.currentOutletIngredient',
                'rules.replacementRawMaterial.baseUnit',
                'rules.replacementRawMaterial.currentOutletIngredient',
            ])
            ->orderBy('id')
            ->get();

        $loadedIds = $loaded->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
        $missing = array_values(array_diff($ids, $loadedIds));

        if ($missing !== []) {
            throw new InvalidArgumentException(
                'Modifier option(s) '.implode(', ', $missing).' no longer exist or were deleted.'
            );
        }

        return $loaded;
    }

    /**
     * Prime one conversion graph covering the base recipe and every material
     * referenced by the selected rules, so ingredient-specific conversions
     * for modifiers are available even when they are not in the base recipe.
     *
     * @param  Collection<int, ModifierOption>  $options
     */
    private function primeModifierConversions(ProductVariant $variant, Collection $options): void
    {
        $materialIds = [];

        foreach ($variant->recipes as $line) {
            $materialIds[] = (int) $line->raw_material_id;
        }

        foreach ($options as $option) {
            foreach ($option->rules as $rule) {
                $materialIds[] = (int) $rule->target_raw_material_id;

                if ($rule->replacement_raw_material_id !== null) {
                    $materialIds[] = (int) $rule->replacement_raw_material_id;
                }
            }
        }

        $materialIds = array_values(array_unique($materialIds));

        if ($materialIds === []) {
            return;
        }

        $this->unitConversionService->primeActiveEdges(
            $this->conversionRepository->getActiveForIngredients($materialIds)
        );
    }

    /**
     * @param  array<int, array{material: RawMaterial, base_unit: Unit, net_qty_base: string, source_unit: Unit|null, source_net_qty: string|null}>  $entries
     * @param  Collection<int, ModifierOption>  $options
     * @return array<int, array{material: RawMaterial, base_unit: Unit, net_qty_base: string, source_unit: Unit|null, source_net_qty: string|null}>
     */
    private function applyModifierRules(array $entries, Collection $options): array
    {
        /** @var list<array{option: ModifierOption, rule: ModifierRecipeRule}> $removeRules */
        $removeRules = [];
        /** @var list<array{option: ModifierOption, rule: ModifierRecipeRule}> $scaleRules */
        $scaleRules = [];
        /** @var list<array{option: ModifierOption, rule: ModifierRecipeRule}> $replaceRules */
        $replaceRules = [];
        /** @var list<array{option: ModifierOption, rule: ModifierRecipeRule}> $addRules */
        $addRules = [];

        foreach ($options as $option) {
            foreach ($option->rules as $rule) {
                $entry = ['option' => $option, 'rule' => $rule];

                match ($rule->action) {
                    'REMOVE' => $removeRules[] = $entry,
                    'SCALE' => $scaleRules[] = $entry,
                    'REPLACE' => $replaceRules[] = $entry,
                    'ADD' => $addRules[] = $entry,
                    default => throw new InvalidArgumentException(
                        "Modifier rule {$rule->id} has an unknown action '{$rule->action}'."
                    ),
                };
            }
        }

        $removeRules = $this->sortRules($removeRules);
        $scaleRules = $this->sortRules($scaleRules);
        $replaceRules = $this->sortRules($replaceRules);
        $addRules = $this->sortRules($addRules);

        // 1. REMOVE: drops base-recipe entries only.
        foreach ($removeRules as $entry) {
            unset($entries[(int) $entry['rule']->target_raw_material_id]);
        }

        // 2. SCALE: multiplies entries still present after REMOVE.
        foreach ($scaleRules as $entry) {
            $targetId = (int) $entry['rule']->target_raw_material_id;

            if (! isset($entries[$targetId])) {
                continue;
            }

            if ($entry['rule']->qty === null) {
                throw new InvalidArgumentException(
                    "Modifier rule {$entry['rule']->id} must define a scale factor."
                );
            }

            $factor = BcMath::normalize((string) $entry['rule']->qty);
            $entries[$targetId]['net_qty_base'] = bcmul(
                $entries[$targetId]['net_qty_base'],
                $factor,
                BcMath::SCALE
            );

            if ($entries[$targetId]['source_net_qty'] !== null) {
                $entries[$targetId]['source_net_qty'] = bcmul(
                    $entries[$targetId]['source_net_qty'],
                    $factor,
                    BcMath::SCALE
                );
            }
        }

        // 3. REPLACE: detect duplicate targets first, then read a snapshot of
        //    the post-SCALE composition so replacements never chain by order.
        $this->assertNoDuplicateReplaceTargets($replaceRules);

        $snapshot = $entries;
        $replacedTargetIds = [];
        /** @var list<array{rule: ModifierRecipeRule, target: array{material: RawMaterial, base_unit: Unit, net_qty_base: string, source_unit: Unit|null, source_net_qty: string|null}}> $replacements */
        $replacements = [];

        foreach ($replaceRules as $entry) {
            $rule = $entry['rule'];
            $targetId = (int) $rule->target_raw_material_id;

            if (! isset($snapshot[$targetId])) {
                continue;
            }

            $replacedTargetIds[$targetId] = true;
            $replacements[] = ['rule' => $rule, 'target' => $snapshot[$targetId]];
        }

        foreach (array_keys($replacedTargetIds) as $targetId) {
            unset($entries[$targetId]);
        }

        foreach ($replacements as $replacementEntry) {
            $rule = $replacementEntry['rule'];
            $target = $replacementEntry['target'];
            $replacement = $rule->replacementRawMaterial;

            if (! $replacement instanceof RawMaterial) {
                throw new InvalidArgumentException(
                    "Modifier rule {$rule->id} points to a replacement raw material that no longer exists."
                );
            }

            $replacementBaseUnit = $replacement->baseUnit;

            if (! $replacementBaseUnit instanceof Unit) {
                throw new InvalidArgumentException(
                    "Raw material {$replacement->id} has no base unit; its modifier quantities cannot be resolved."
                );
            }

            if ($rule->qty !== null) {
                $unit = $rule->unit;

                if (! $unit instanceof Unit) {
                    throw new InvalidArgumentException(
                        "Modifier rule {$rule->id} has a quantity without a unit."
                    );
                }

                $factor = $this->unitConversionService->factor($unit, $replacementBaseUnit, (int) $replacement->id);
                $netQtyBase = bcmul($factor, BcMath::normalize((string) $rule->qty), BcMath::SCALE);
            } else {
                $sourceUnit = $target['source_unit'];
                $sourceNetQty = $target['source_net_qty'];

                if (! $sourceUnit instanceof Unit || $sourceNetQty === null) {
                    throw new InvalidArgumentException(
                        "Modifier rule {$rule->id} inherits a quantity from a recipe line without a source unit."
                    );
                }

                $factor = $this->unitConversionService->factor($sourceUnit, $replacementBaseUnit, (int) $replacement->id);
                $netQtyBase = bcmul($factor, $sourceNetQty, BcMath::SCALE);
            }

            $this->addBaseQuantity($entries, $replacement, $replacementBaseUnit, $netQtyBase);
        }

        // 4. ADD: independent of REPLACE; accumulates onto existing materials.
        foreach ($addRules as $entry) {
            $rule = $entry['rule'];
            $material = $rule->targetRawMaterial;

            if (! $material instanceof RawMaterial) {
                throw new InvalidArgumentException(
                    "Modifier rule {$rule->id} points to a raw material that no longer exists."
                );
            }

            $baseUnit = $material->baseUnit;

            if (! $baseUnit instanceof Unit) {
                throw new InvalidArgumentException(
                    "Raw material {$material->id} has no base unit; its modifier quantities cannot be resolved."
                );
            }

            $unit = $rule->unit;

            if (! $unit instanceof Unit || $rule->qty === null) {
                throw new InvalidArgumentException(
                    "Modifier rule {$rule->id} must define both a quantity and a unit."
                );
            }

            $factor = $this->unitConversionService->factor($unit, $baseUnit, (int) $material->id);
            $netQtyBase = bcmul($factor, BcMath::normalize((string) $rule->qty), BcMath::SCALE);

            $this->addBaseQuantity($entries, $material, $baseUnit, $netQtyBase);
        }

        return $entries;
    }

    /**
     * @param  list<array{option: ModifierOption, rule: ModifierRecipeRule}>  $rules
     * @return list<array{option: ModifierOption, rule: ModifierRecipeRule}>
     */
    private function sortRules(array $rules): array
    {
        usort(
            $rules,
            static fn (array $a, array $b): int => [
                (int) $a['option']->id,
                (int) $a['rule']->id,
            ] <=> [
                (int) $b['option']->id,
                (int) $b['rule']->id,
            ]
        );

        return $rules;
    }

    /**
     * @param  list<array{option: ModifierOption, rule: ModifierRecipeRule}>  $replaceRules
     */
    private function assertNoDuplicateReplaceTargets(array $replaceRules): void
    {
        /** @var array<int, array<int, ModifierOption>> $optionsByTarget */
        $optionsByTarget = [];

        foreach ($replaceRules as $entry) {
            $targetId = (int) $entry['rule']->target_raw_material_id;
            $option = $entry['option'];
            $optionsByTarget[$targetId][(int) $option->id] = $option;
        }

        ksort($optionsByTarget, SORT_NUMERIC);

        foreach ($optionsByTarget as $targetId => $optionsForTarget) {
            if (count($optionsForTarget) < 2) {
                continue;
            }

            ksort($optionsForTarget, SORT_NUMERIC);

            $labels = array_map(
                static fn (ModifierOption $option): array => [
                    'id' => (int) $option->id,
                    'name' => (string) $option->name,
                ],
                array_values($optionsForTarget)
            );

            throw ModifierRuleException::duplicateReplace((int) $targetId, $labels);
        }
    }

    /**
     * @param  array<int, array{material: RawMaterial, base_unit: Unit, net_qty_base: string, source_unit: Unit|null, source_net_qty: string|null}>  $entries
     */
    private function addBaseQuantity(array &$entries, RawMaterial $material, Unit $baseUnit, string $netQtyBase): void
    {
        $materialId = (int) $material->id;

        if (isset($entries[$materialId])) {
            $entries[$materialId]['net_qty_base'] = bcadd(
                $entries[$materialId]['net_qty_base'],
                $netQtyBase,
                BcMath::SCALE
            );
            $entries[$materialId]['source_unit'] = null;
            $entries[$materialId]['source_net_qty'] = null;

            return;
        }

        $entries[$materialId] = [
            'material' => $material,
            'base_unit' => $baseUnit,
            'net_qty_base' => $netQtyBase,
            'source_unit' => null,
            'source_net_qty' => null,
        ];
    }

    /**
     * @param  array<int, array{material: RawMaterial, base_unit: Unit, net_qty_base: string, source_unit: Unit|null, source_net_qty: string|null}>  $entries
     */
    private function buildResolvedRecipe(
        ProductVariant $variant,
        array $entries,
        bool $rejectZeroQuantities = false,
    ): ResolvedRecipe {
        ksort($entries, SORT_NUMERIC);

        /** @var list<ResolvedRecipeComponent> $components */
        $components = [];

        foreach ($entries as $rawMaterialId => $entry) {
            $material = $entry['material'];
            $baseUnit = $entry['base_unit'];
            $netQtyBase = $entry['net_qty_base'];

            $yieldPercent = BcMath::normalize((string) $material->yield_percent);
            $grossQtyBase = bcdiv(
                $netQtyBase,
                bcdiv($yieldPercent, '100', BcMath::SCALE),
                BcMath::SCALE
            );

            if ($rejectZeroQuantities
                && (BcMath::isZero(BcMath::round($netQtyBase)) || BcMath::isZero(BcMath::round($grossQtyBase)))
            ) {
                throw ModifierRuleException::zeroQuantity((int) $rawMaterialId);
            }

            $balance = $material->getRelation('currentOutletIngredient');
            $balance = $balance instanceof OutletIngredient ? $balance : null;

            $wacUnitCost = $balance !== null
                ? BcMath::normalize((string) $balance->wac_unit_cost)
                : null;

            $costAvailable = $balance !== null
                && ! (bool) $balance->needs_cost_baseline
                && bccomp((string) $balance->wac_unit_cost, '0', BcMath::SCALE) > 0;

            $components[] = new ResolvedRecipeComponent(
                rawMaterialId: (int) $material->id,
                baseUnitId: (int) $baseUnit->id,
                netQtyBase: BcMath::round($netQtyBase),
                grossQtyBase: BcMath::round($grossQtyBase),
                yieldPercentSnapshot: $yieldPercent,
                wacUnitCost: $wacUnitCost,
                lineHpp: $costAvailable
                    ? BcMath::round(bcmul($grossQtyBase, (string) $wacUnitCost, BcMath::SCALE), BcMath::MONEY_SCALE)
                    : null,
                costAvailable: $costAvailable,
            );
        }

        return new ResolvedRecipe(
            productVariantId: (int) $variant->id,
            stockMode: (string) $variant->product->stock_mode,
            recipeVersion: (int) $variant->recipe_version,
            components: $components,
        );
    }
}
