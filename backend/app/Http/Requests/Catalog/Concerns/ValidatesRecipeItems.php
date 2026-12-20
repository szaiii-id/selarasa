<?php

declare(strict_types=1);

namespace App\Http\Requests\Catalog\Concerns;

use App\Contracts\Repositories\UnitConversionRepositoryInterface;
use App\Exceptions\UnitConversionNotAllowedException;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\Unit;
use App\Services\UnitConversionService;
use App\Support\BcMath;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Shared validation for recipe payloads (preview and save).
 *
 * The exists rules already reject inactive or soft-deleted materials. The
 * after-hook covers what SQL cannot: positive quantities, a convertible unit,
 * a gross quantity that survives the storage scale, and the per-stock-mode
 * line-count rules from FR-02.
 */
trait ValidatesRecipeItems
{
    private const NET_QTY_PATTERN = '/^\d{1,14}(\.\d{1,4})?$/';

    private ?ProductVariant $recipeVariant = null;

    private bool $recipeVariantResolved = false;

    /**
     * @return array<string, mixed>
     */
    protected function recipeItemRules(): array
    {
        return [
            'items' => ['present', 'array', 'max:100'],
            'items.*.raw_material_id' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('raw_materials', 'id')
                    ->whereNull('deleted_at')
                    ->where('is_active', true),
            ],
            'items.*.unit_id' => ['required', 'integer', Rule::exists('units', 'id')],
            'items.*.net_qty' => ['required', 'string', 'regex:'.self::NET_QTY_PATTERN],
            'items.*.sort_order' => ['sometimes', 'integer', 'min:0'],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function recipeItemMessages(): array
    {
        return [
            'items.max' => 'A recipe can have at most 100 lines.',
            'items.*.raw_material_id.exists' => 'The raw material must exist, be active and not deleted.',
            'items.*.raw_material_id.distinct' => 'Each raw material may appear only once per recipe.',
            'items.*.unit_id.exists' => 'The selected unit does not exist.',
            'items.*.net_qty.regex' => 'The net quantity must be a plain decimal with at most 4 decimals (no scientific notation).',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $this->validateRecipeItems($validator);
        });
    }

    private function validateRecipeItems(Validator $validator): void
    {
        $items = $this->input('items');

        if (! is_array($items)) {
            return;
        }

        $materialIds = [];
        $unitIds = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            if (isset($item['raw_material_id']) && is_numeric($item['raw_material_id'])) {
                $materialIds[] = (int) $item['raw_material_id'];
            }

            if (isset($item['unit_id']) && is_numeric($item['unit_id'])) {
                $unitIds[] = (int) $item['unit_id'];
            }
        }

        /** @var Collection<int, RawMaterial> $materials */
        $materials = RawMaterial::query()
            ->with('baseUnit')
            ->whereIn('id', array_values(array_unique($materialIds)))
            ->get()
            ->keyBy('id');

        /** @var Collection<int, Unit> $units */
        $units = Unit::query()
            ->whereIn('id', array_values(array_unique($unitIds)))
            ->get()
            ->keyBy('id');

        $conversions = app(UnitConversionService::class);

        // One edge set for the whole payload: factor() then resolves every
        // line from memory instead of querying per raw material.
        $conversions->primeActiveEdges(
            app(UnitConversionRepositoryInterface::class)
                ->getActiveForIngredients(array_values(array_unique($materialIds)))
        );

        foreach ($items as $index => $item) {
            if (! is_array($item)) {
                continue;
            }

            $netQty = $item['net_qty'] ?? null;

            // Malformed values are reported by the rules; only well-formed
            // decimals reach the bcmath checks below.
            if (! is_string($netQty) || preg_match(self::NET_QTY_PATTERN, $netQty) !== 1) {
                continue;
            }

            if (bccomp($netQty, '0', BcMath::SCALE) <= 0) {
                $validator->errors()->add("items.{$index}.net_qty", 'The net quantity must be greater than zero.');

                continue;
            }

            $material = $materials->get((int) ($item['raw_material_id'] ?? 0));
            $unit = $units->get((int) ($item['unit_id'] ?? 0));

            if (! $material instanceof RawMaterial || ! $unit instanceof Unit) {
                continue;
            }

            $baseUnit = $material->baseUnit;

            if (! $baseUnit instanceof Unit) {
                $validator->errors()->add(
                    "items.{$index}.unit_id",
                    'The raw material has no base unit, so its quantity cannot be converted.'
                );

                continue;
            }

            try {
                $factor = $conversions->factor($unit, $baseUnit, (int) $material->id);
            } catch (UnitConversionNotAllowedException) {
                $validator->errors()->add(
                    "items.{$index}.unit_id",
                    'The unit has no valid conversion path to the raw material base unit.'
                );

                continue;
            }

            $netBase = bcmul($factor, BcMath::normalize($netQty), BcMath::SCALE);
            $yield = BcMath::normalize((string) $material->yield_percent);
            $gross = bcdiv($netBase, bcdiv($yield, '100', BcMath::SCALE), BcMath::SCALE);

            if (bccomp($gross, '0.0001', BcMath::SCALE) < 0) {
                $validator->errors()->add(
                    "items.{$index}.net_qty",
                    'The gross quantity rounds to 0.0000; use a smaller base unit or a larger quantity.'
                );
            }
        }

        $variant = $this->recipeVariant();

        if (! $variant instanceof ProductVariant) {
            return;
        }

        $count = count($items);
        $stockMode = (string) $variant->product->stock_mode;

        if ($stockMode === 'none' && $count > 0) {
            $validator->errors()->add('items', 'A product that does not track stock cannot have recipe lines.');
        }

        if ($stockMode === 'direct' && $count !== 1) {
            $validator->errors()->add('items', 'A direct-stock product must have exactly one recipe line.');
        }

        if ($stockMode === 'recipe' && $count < 1) {
            $validator->errors()->add('items', 'A recipe-stock product must have at least one recipe line.');
        }
    }

    private function recipeVariant(): ?ProductVariant
    {
        if ($this->recipeVariantResolved) {
            return $this->recipeVariant;
        }

        $this->recipeVariantResolved = true;
        $variantId = $this->route('variant');

        $this->recipeVariant = is_numeric($variantId)
            ? ProductVariant::query()->with('product')->whereHas('product')->find((int) $variantId)
            : null;

        return $this->recipeVariant;
    }
}
