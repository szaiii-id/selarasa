<?php

declare(strict_types=1);

namespace App\Services\Recipe;

use App\Contracts\Repositories\ModifierSimulationRepositoryInterface;
use App\Contracts\Repositories\VariantRecipeRepositoryInterface;
use App\DTOs\Recipe\ModifierSimulationComponentResult;
use App\DTOs\Recipe\ModifierSimulationResult;
use App\DTOs\Recipe\ResolvedRecipeComponent;
use App\DTOs\Recipe\SelectedModifierOptionResult;
use App\DTOs\Recipe\UnavailableModifierOptionResult;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\OutletModifierOption;
use App\Models\OutletProductVariant;
use App\Models\ProductModifierGroup;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\Unit;
use App\Support\BcMath;
use App\Support\OutletContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Validation\ValidationException;

/**
 * Simulates one variant with modifier options selected: validates the
 * selection against the product's attached groups, resolves the final
 * composition through the Slice 2 engine and costs it at the active outlet.
 *
 * The final selling price is the outlet variant price plus every selected
 * option's explicit outlet delta. A missing outlet row never falls back to
 * the option template: the price becomes null and the margin reports
 * pricing_missing, while the composition is still costed.
 */
final class ModifierSimulationService
{
    public function __construct(
        private readonly VariantRecipeRepositoryInterface $variantRepository,
        private readonly ModifierSimulationRepositoryInterface $repository,
        private readonly RecipeResolverService $resolver,
        private readonly RecipeCostService $costService,
        private readonly OutletContext $outletContext,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function simulate(array $input): ModifierSimulationResult
    {
        $variant = $this->variantRepository->findVariant((int) $input['variant_id']);

        if (! $variant instanceof ProductVariant) {
            throw ValidationException::withMessages([
                'variant_id' => 'The selected variant does not exist.',
            ]);
        }

        $optionIds = $this->optionIds($input);

        $options = $this->repository->loadOptions($optionIds);
        $attachments = $this->repository->attachmentsForProduct((int) $variant->product_id)
            ->keyBy('modifier_group_id');

        $this->assertSelectionIsValid($options, $optionIds, $attachments);

        $resolved = $this->resolver->resolveWithModifiers($variant, $options);

        $outletId = $this->outletContext->id();
        $outletVariant = $this->repository->findOutletVariant($outletId, (int) $variant->id);
        $setting = $this->repository->findOutletCatalogSetting($outletId);

        [$basePrice, $priceDeltaTotal, $outletPrice] = $this->price($outletVariant, $options);

        $summary = $this->costService->summariseWithPrice(
            $resolved,
            $outletPrice,
            $setting?->target_food_cost_percent,
            // A recipe that exists but resolves to an empty composition is
            // complete at 0.00, not missing_recipe.
            $variant->recipes->isNotEmpty(),
        );

        return new ModifierSimulationResult(
            productId: (int) $variant->product->id,
            productName: (string) $variant->product->name,
            variantId: (int) $variant->id,
            variantSku: (string) $variant->sku,
            variantName: (string) $variant->name,
            stockMode: (string) $variant->product->stock_mode,
            recipeVersion: (int) $variant->recipe_version,
            outletCode: $this->outletContext->outlet()->code,
            selectedOptions: $this->selectedOptions($options),
            unavailableOptions: $this->unavailableOptions($options),
            components: $this->components($resolved->components),
            basePrice: $basePrice,
            priceDeltaTotal: $priceDeltaTotal,
            summary: $summary,
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<int>
     */
    private function optionIds(array $input): array
    {
        $raw = $input['selected_option_ids'] ?? [];

        if (! is_array($raw)) {
            return [];
        }

        $ids = array_values(array_unique(array_map(
            static fn (mixed $id): int => (int) $id,
            $raw,
        )));

        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    /**
     * Reject options that cannot take part in a simulation: inactive option
     * or group, group not attached to the product, and selections that break
     * the product's effective min/max or a single-selection group.
     *
     * Only groups represented in the selection are range-checked: a
     * simulation may intentionally cover a partial selection, and required
     * groups are enforced when the selection actually opts into them.
     *
     * @param  Collection<int, ModifierOption>  $options
     * @param  list<int>  $optionIds
     * @param  SupportCollection<int, ProductModifierGroup>  $attachments
     */
    private function assertSelectionIsValid(Collection $options, array $optionIds, SupportCollection $attachments): void
    {
        $messages = [];

        if ($options->count() !== count($optionIds)) {
            $messages[] = 'One or more selected modifier options no longer exist.';
        }

        /** @var array<int, list<ModifierOption>> $byGroup */
        $byGroup = [];

        foreach ($options as $option) {
            $group = $option->modifierGroup;

            if (! $group instanceof ModifierGroup) {
                $messages[] = "Modifier option \"{$option->name}\" belongs to a group that no longer exists.";

                continue;
            }

            if (! $option->is_active || ! $group->is_active) {
                $messages[] = "Modifier option \"{$option->name}\" or its group is inactive.";

                continue;
            }

            if (! $attachments->has($group->id)) {
                $messages[] = "Modifier group \"{$group->name}\" is not attached to this product.";

                continue;
            }

            $byGroup[$group->id][] = $option;
        }

        foreach ($byGroup as $groupId => $groupOptions) {
            $group = $groupOptions[0]->modifierGroup;
            $attachment = $attachments->get($groupId);

            if (! $group instanceof ModifierGroup || ! $attachment instanceof ProductModifierGroup) {
                continue;
            }

            $minimum = $attachment->min_select_override ?? $group->min_select;
            $maximum = $attachment->max_select_override ?? $group->max_select;
            $count = count($groupOptions);

            if ($group->selection_type === 'single' && $count > 1) {
                $messages[] = "Modifier group \"{$group->name}\" is single-select; only one option may be chosen.";
            }

            if ($count < $minimum) {
                $messages[] = "Modifier group \"{$group->name}\" requires at least {$minimum} option(s); {$count} selected.";
            }

            if ($count > $maximum) {
                $messages[] = "Modifier group \"{$group->name}\" allows at most {$maximum} option(s); {$count} selected.";
            }
        }

        if ($messages !== []) {
            throw ValidationException::withMessages([
                'selected_option_ids' => $messages,
            ]);
        }
    }

    /**
     * @param  Collection<int, ModifierOption>  $options
     * @return array{0: ?string, 1: ?string, 2: ?string} [base price, delta total, final price]
     */
    private function price(?OutletProductVariant $outletVariant, Collection $options): array
    {
        $basePrice = $outletVariant !== null
            ? BcMath::round((string) $outletVariant->price, BcMath::MONEY_SCALE)
            : null;

        $deltaSum = '0';
        $deltaComplete = true;

        foreach ($options as $option) {
            $outletSetting = $option->outletSettings->first();

            if (! $outletSetting instanceof OutletModifierOption) {
                $deltaComplete = false;

                continue;
            }

            $deltaSum = bcadd(
                $deltaSum,
                BcMath::normalize((string) $outletSetting->price_delta),
                BcMath::SCALE,
            );
        }

        $priceDeltaTotal = $deltaComplete
            ? BcMath::round($deltaSum, BcMath::MONEY_SCALE)
            : null;

        $outletPrice = $basePrice !== null && $priceDeltaTotal !== null
            ? BcMath::round(bcadd($basePrice, $priceDeltaTotal, BcMath::SCALE), BcMath::MONEY_SCALE)
            : null;

        return [$basePrice, $priceDeltaTotal, $outletPrice];
    }

    /**
     * @param  Collection<int, ModifierOption>  $options
     * @return list<SelectedModifierOptionResult>
     */
    private function selectedOptions(Collection $options): array
    {
        $selected = [];

        foreach ($options as $option) {
            $group = $option->modifierGroup;
            $outletSetting = $option->outletSettings->first();

            $selected[] = new SelectedModifierOptionResult(
                id: (int) $option->id,
                name: (string) $option->name,
                modifierGroupId: (int) $option->modifier_group_id,
                modifierGroupName: $group instanceof ModifierGroup ? (string) $group->name : '',
                priceDelta: $outletSetting instanceof OutletModifierOption
                    ? BcMath::round((string) $outletSetting->price_delta, BcMath::MONEY_SCALE)
                    : null,
                isAvailable: $outletSetting instanceof OutletModifierOption
                    ? (bool) $outletSetting->is_available
                    : null,
                unavailableReason: $outletSetting instanceof OutletModifierOption
                    ? $outletSetting->unavailable_reason
                    : null,
            );
        }

        return $selected;
    }

    /**
     * @param  Collection<int, ModifierOption>  $options
     * @return list<UnavailableModifierOptionResult>
     */
    private function unavailableOptions(Collection $options): array
    {
        $unavailable = [];

        foreach ($options as $option) {
            $outletSetting = $option->outletSettings->first();

            if (! $outletSetting instanceof OutletModifierOption || $outletSetting->is_available) {
                continue;
            }

            $unavailable[] = new UnavailableModifierOptionResult(
                id: (int) $option->id,
                name: (string) $option->name,
                reason: $outletSetting->unavailable_reason,
            );
        }

        return $unavailable;
    }

    /**
     * @param  list<ResolvedRecipeComponent>  $resolvedComponents
     * @return list<ModifierSimulationComponentResult>
     */
    private function components(array $resolvedComponents): array
    {
        $materialIds = array_map(
            static fn (ResolvedRecipeComponent $component): int => $component->rawMaterialId,
            $resolvedComponents,
        );

        $materials = $this->repository->loadMaterials(array_values(array_unique($materialIds)));

        $components = [];

        foreach ($resolvedComponents as $component) {
            $material = $materials->get($component->rawMaterialId);
            $baseUnit = $material instanceof RawMaterial ? $material->baseUnit : null;

            $components[] = new ModifierSimulationComponentResult(
                rawMaterialId: $component->rawMaterialId,
                rawMaterialName: $material instanceof RawMaterial ? (string) $material->name : '',
                rawMaterialSku: $material instanceof RawMaterial ? (string) $material->sku : '',
                baseUnitId: $component->baseUnitId,
                baseUnitCode: $baseUnit instanceof Unit ? (string) $baseUnit->code : '',
                netQtyBase: $component->netQtyBase,
                grossQtyBase: $component->grossQtyBase,
                yieldPercent: $component->yieldPercentSnapshot,
                wacUnitCost: $component->wacUnitCost,
                lineHpp: $component->lineHpp,
                costAvailable: $component->costAvailable,
            );
        }

        return $components;
    }
}
