<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\Repositories\ModifierGroupRepositoryInterface;
use App\Contracts\Repositories\ProductModifierGroupRepositoryInterface;
use App\Exceptions\UnitConversionNotAllowedException;
use App\Models\ModifierGroup;
use App\Models\ModifierRecipeRule;
use App\Models\Product;
use App\Models\ProductModifierGroup;
use App\Models\RawMaterial;
use App\Models\Unit;
use App\Models\VariantRecipe;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Product <-> modifier group attachments.
 *
 * Attaching is a replace-all write. Groups are locked (ascending id) before
 * the product, following the global writer order, and every override is
 * validated against the group's selection type and active option count.
 */
final class ProductModifierGroupService
{
    public const MAX_GROUPS_PER_PRODUCT = 20;

    public function __construct(
        private readonly ModifierGroupRepositoryInterface $groupRepository,
        private readonly ProductModifierGroupRepositoryInterface $attachmentRepository,
        private readonly UnitConversionService $conversionService,
    ) {}

    /**
     * @return Collection<int, ProductModifierGroup>
     */
    public function listForProduct(int $productId): Collection
    {
        $this->attachmentRepository->findProduct($productId)
            ?? throw new ModelNotFoundException("Product with ID {$productId} not found.");

        return $this->attachmentRepository->attachmentsForProduct($productId);
    }

    /**
     * @param  list<array<string, mixed>>  $groups
     * @return Collection<int, ProductModifierGroup>
     */
    public function sync(int $productId, array $groups): Collection
    {
        return DB::transaction(function () use ($productId, $groups): Collection {
            $groupIds = array_values(array_unique(array_map(
                static fn (array $group): int => (int) $group['modifier_group_id'],
                $groups,
            )));

            // Global order: modifier_groups before products.
            $lockedGroups = $this->groupRepository->lockMany($groupIds)->keyBy('id');
            $product = $this->attachmentRepository->lockProduct($productId)
                ?? throw new ModelNotFoundException("Product with ID {$productId} not found.");

            $ruleGroupIds = $this->groupRepository->idsWithRecipeRules($groupIds);
            $activeCounts = $this->groupRepository->activeOptionCounts($groupIds);

            $errors = [];
            $rows = [];

            if (count($groups) > self::MAX_GROUPS_PER_PRODUCT) {
                $errors['groups'] = 'A product can have at most 20 modifier groups.';
            }

            foreach ($groups as $index => $item) {
                $group = $lockedGroups->get((int) $item['modifier_group_id']);

                if (! $group instanceof ModifierGroup) {
                    $errors["groups.{$index}.modifier_group_id"] = 'The modifier group does not exist.';

                    continue;
                }

                if (! $group->is_active) {
                    $errors["groups.{$index}.modifier_group_id"] = 'The modifier group is inactive.';
                }

                $minOverride = $item['min_select_override'] ?? null;
                $maxOverride = $item['max_select_override'] ?? null;

                $minOverride = $minOverride !== null ? (int) $minOverride : null;
                $maxOverride = $maxOverride !== null ? (int) $maxOverride : null;

                $effectiveMin = $minOverride ?? (int) $group->min_select;
                $effectiveMax = $maxOverride ?? (int) $group->max_select;
                $activeOptions = $activeCounts[$group->id] ?? 0;

                if ($minOverride !== null && $maxOverride !== null && $maxOverride < $minOverride) {
                    $errors["groups.{$index}.max_select_override"] = 'The maximum override must be greater than or equal to the minimum override.';
                }

                if ($effectiveMin > $effectiveMax) {
                    $errors["groups.{$index}.min_select_override"] = 'The effective minimum exceeds the effective maximum.';
                }

                if ($group->selection_type === 'single' && $effectiveMax > 1) {
                    $errors["groups.{$index}.max_select_override"] = 'A single-select group allows at most one option.';
                }

                if ($effectiveMin > $activeOptions) {
                    $errors["groups.{$index}.min_select_override"] = 'The effective minimum exceeds the number of active options in the group.';
                }

                if ($product->stock_mode === 'none' && in_array((int) $group->id, $ruleGroupIds, true)) {
                    $errors["groups.{$index}.modifier_group_id"] = 'A group with recipe rules cannot be attached to a product that does not track stock.';
                }

                $inheritanceError = $this->replaceInheritanceError($group, $product);

                if ($inheritanceError !== null) {
                    $errors["groups.{$index}.modifier_group_id"] = $inheritanceError;
                }

                $rows[] = [
                    'product_id' => $productId,
                    'modifier_group_id' => (int) $group->id,
                    'min_select_override' => $minOverride,
                    'max_select_override' => $maxOverride,
                    'sort_order' => (int) ($item['sort_order'] ?? $index),
                ];
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $this->attachmentRepository->replaceForProduct($productId, $rows);

            return $this->attachmentRepository->attachmentsForProduct($productId);
        });
    }

    /**
     * A REPLACE qty NULL rule inherits the recipe line's unit, so every line of
     * the target material in this product must convert to the replacement's
     * base unit before the group may be attached.
     */
    private function replaceInheritanceError(ModifierGroup $group, Product $product): ?string
    {
        $optionIds = $group->options()->pluck('id');

        if ($optionIds->isEmpty()) {
            return null;
        }

        $rules = ModifierRecipeRule::query()
            ->whereIn('modifier_option_id', $optionIds)
            ->where('action', 'REPLACE')
            ->whereNull('qty')
            ->with(['replacementRawMaterial.baseUnit'])
            ->get();

        if ($rules->isEmpty()) {
            return null;
        }

        $targetIds = $rules
            ->pluck('target_raw_material_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $lines = VariantRecipe::query()
            ->whereIn('raw_material_id', $targetIds)
            ->whereHas('productVariant', fn ($query) => $query->where('product_id', $product->id))
            ->with('unit')
            ->get();

        foreach ($rules as $rule) {
            $replacement = $rule->replacementRawMaterial;
            $replacementBaseUnit = $replacement instanceof RawMaterial ? $replacement->baseUnit : null;

            if (! $replacement instanceof RawMaterial || ! $replacementBaseUnit instanceof Unit) {
                continue;
            }

            foreach ($lines->where('raw_material_id', $rule->target_raw_material_id) as $line) {
                try {
                    $this->conversionService->factor($line->unit, $replacementBaseUnit, (int) $replacement->id);
                } catch (UnitConversionNotAllowedException) {
                    return "The replacement material \"{$replacement->name}\" cannot be converted from the recipe unit of the target material.";
                }
            }
        }

        return null;
    }
}
