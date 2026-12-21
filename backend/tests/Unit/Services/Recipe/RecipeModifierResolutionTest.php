<?php

use App\Exceptions\ModifierRuleException;
use App\Exceptions\UnitConversionNotAllowedException;
use App\Models\ModifierOption;
use App\Models\ModifierRecipeRule;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\Unit;
use App\Models\UnitConversion;
use App\Models\VariantRecipe;
use App\Services\Recipe\RecipeResolverService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
    $this->resolver = app(RecipeResolverService::class);

    $this->gram = Unit::factory()->create(['code' => 'G', 'dimension' => 'mass']);
    $this->kilogram = Unit::factory()->create(['code' => 'KG', 'dimension' => 'mass']);
    $this->milliliter = Unit::factory()->create(['code' => 'ML', 'dimension' => 'volume']);
    $this->liter = Unit::factory()->create(['code' => 'L', 'dimension' => 'volume']);

    $this->material = function (
        Unit $baseUnit,
        string $yield = '100',
        ?string $wac = '10',
        ?string $name = null,
    ): RawMaterial {
        $material = RawMaterial::factory()->create([
            'name' => $name ?? fake()->unique()->words(3, true),
            'base_unit_id' => $baseUnit->id,
            'yield_percent' => $yield,
        ]);

        if ($wac !== null) {
            OutletIngredient::factory()->create([
                'outlet_id' => $this->outlet->id,
                'raw_material_id' => $material->id,
                'wac_unit_cost' => $wac,
                'needs_cost_baseline' => false,
            ]);
        }

        return $material;
    };

    $this->variant = function (string $stockMode = 'recipe'): ProductVariant {
        return ProductVariant::factory()->create([
            'product_id' => Product::factory()->create(['stock_mode' => $stockMode])->id,
        ]);
    };

    $this->recipeLine = function (
        ProductVariant $variant,
        RawMaterial $material,
        Unit $unit,
        string $netQty,
    ): VariantRecipe {
        return VariantRecipe::factory()->create([
            'product_variant_id' => $variant->id,
            'raw_material_id' => $material->id,
            'unit_id' => $unit->id,
            'net_qty' => $netQty,
        ]);
    };

    $this->option = function (string $name): ModifierOption {
        return ModifierOption::factory()->create(['name' => $name]);
    };

    $this->rule = function (ModifierOption $option, array $attributes): ModifierRecipeRule {
        return ModifierRecipeRule::factory()->create([
            'modifier_option_id' => $option->id,
            ...$attributes,
        ]);
    };

    $this->component = function ($resolved, RawMaterial $material) {
        foreach ($resolved->components as $component) {
            if ($component->rawMaterialId === $material->id) {
                return $component;
            }
        }

        return null;
    };
});

describe('modifier resolution order', function () {

    it('returns the base composition when no modifier options are selected', function () {
        $material = ($this->material)($this->gram, '100', '10');
        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $material, $this->gram, '100');

        $resolved = $this->resolver->resolveWithModifiers($variant, []);

        expect($resolved->components)->toHaveCount(1)
            ->and($resolved->components[0]->rawMaterialId)->toBe($material->id)
            ->and($resolved->components[0]->netQtyBase)->toBe('100.0000')
            ->and($resolved->components[0]->grossQtyBase)->toBe('100.0000');
    });

    it('removes a base material and skips REMOVE rules whose target is absent', function () {
        $keep = ($this->material)($this->gram, '100', '10');
        $remove = ($this->material)($this->gram, '100', '10');
        $missing = ($this->material)($this->gram, '100', '10');
        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $keep, $this->gram, '100');
        ($this->recipeLine)($variant, $remove, $this->gram, '100');

        $option = ($this->option)('Tanpa Bahan');
        ($this->rule)($option, ['action' => 'REMOVE', 'target_raw_material_id' => $remove->id]);
        ($this->rule)($option, ['action' => 'REMOVE', 'target_raw_material_id' => $missing->id]);

        $resolved = $this->resolver->resolveWithModifiers($variant, [$option]);

        expect($resolved->components)->toHaveCount(1)
            ->and($resolved->components[0]->rawMaterialId)->toBe($keep->id)
            ->and(($this->component)($resolved, $remove))->toBeNull();
    });

    it('lets REMOVE win over SCALE on the same target', function () {
        $removed = ($this->material)($this->gram, '100', '10');
        $keep = ($this->material)($this->gram, '100', '10');
        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $removed, $this->gram, '100');
        ($this->recipeLine)($variant, $keep, $this->gram, '20');

        $removeOption = ($this->option)('Tanpa Susu');
        ($this->rule)($removeOption, ['action' => 'REMOVE', 'target_raw_material_id' => $removed->id]);

        $scaleOption = ($this->option)('Setengah Susu');
        ($this->rule)($scaleOption, [
            'action' => 'SCALE',
            'target_raw_material_id' => $removed->id,
            'qty' => '0.5000',
        ]);

        $resolved = $this->resolver->resolveWithModifiers($variant, [$removeOption, $scaleOption]);

        expect($resolved->components)->toHaveCount(1)
            ->and($resolved->components[0]->rawMaterialId)->toBe($keep->id)
            ->and(($this->component)($resolved, $removed))->toBeNull();
    });

    it('REMOVE only drops the base material and not the same material introduced by REPLACE', function () {
        $base = ($this->material)($this->gram, '100', '10');
        $removedBase = ($this->material)($this->gram, '100', '10');
        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $base, $this->gram, '100');
        ($this->recipeLine)($variant, $removedBase, $this->gram, '50');

        $removeOption = ($this->option)('Tanpa Bahan B');
        ($this->rule)($removeOption, [
            'action' => 'REMOVE',
            'target_raw_material_id' => $removedBase->id,
        ]);

        $replaceOption = ($this->option)('Ganti A ke B');
        ($this->rule)($replaceOption, [
            'action' => 'REPLACE',
            'target_raw_material_id' => $base->id,
            'replacement_raw_material_id' => $removedBase->id,
        ]);

        $resolved = $this->resolver->resolveWithModifiers($variant, [$removeOption, $replaceOption]);

        expect($resolved->components)->toHaveCount(1)
            ->and($resolved->components[0]->rawMaterialId)->toBe($removedBase->id)
            ->and($resolved->components[0]->netQtyBase)->toBe('100.0000');
    });

    it('multiplies chained SCALE rules on the same target', function () {
        $material = ($this->material)($this->gram, '100', '10');
        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $material, $this->gram, '200');

        $half = ($this->option)('Setengah');
        ($this->rule)($half, [
            'action' => 'SCALE',
            'target_raw_material_id' => $material->id,
            'qty' => '0.5000',
        ]);

        $quarter = ($this->option)('Seperempat');
        ($this->rule)($quarter, [
            'action' => 'SCALE',
            'target_raw_material_id' => $material->id,
            'qty' => '0.2500',
        ]);

        $resolved = $this->resolver->resolveWithModifiers($variant, [$half, $quarter]);
        $component = ($this->component)($resolved, $material);

        expect($component->netQtyBase)->toBe('25.0000')
            ->and($component->grossQtyBase)->toBe('25.0000');
    });

    it('treats SCALE on a material that only appears through REPLACE as a no-op', function () {
        $base = ($this->material)($this->gram, '100', '10');
        $replacement = ($this->material)($this->gram, '100', '10');
        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $base, $this->gram, '100');

        $replaceOption = ($this->option)('Ganti');
        ($this->rule)($replaceOption, [
            'action' => 'REPLACE',
            'target_raw_material_id' => $base->id,
            'replacement_raw_material_id' => $replacement->id,
        ]);

        $scaleOption = ($this->option)('Kurangi Pengganti');
        ($this->rule)($scaleOption, [
            'action' => 'SCALE',
            'target_raw_material_id' => $replacement->id,
            'qty' => '0.5000',
        ]);

        $resolved = $this->resolver->resolveWithModifiers($variant, [$replaceOption, $scaleOption]);
        $component = ($this->component)($resolved, $replacement);

        expect($component)->not->toBeNull()
            ->and($component->netQtyBase)->toBe('100.0000');
    });

    it('applies REPLACE qty NULL after SCALE and inherits the scaled quantity', function () {
        $freshMilk = ($this->material)($this->milliliter, '100', '10');
        $oatMilk = ($this->material)($this->milliliter, '100', '20');
        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $freshMilk, $this->milliliter, '180');

        $oatOption = ($this->option)('Oat Milk');
        ($this->rule)($oatOption, [
            'action' => 'REPLACE',
            'target_raw_material_id' => $freshMilk->id,
            'replacement_raw_material_id' => $oatMilk->id,
        ]);

        $lessMilkOption = ($this->option)('Less Milk');
        ($this->rule)($lessMilkOption, [
            'action' => 'SCALE',
            'target_raw_material_id' => $freshMilk->id,
            'qty' => '0.5000',
        ]);

        $resolved = $this->resolver->resolveWithModifiers($variant, [$oatOption, $lessMilkOption]);

        expect($resolved->components)->toHaveCount(1)
            ->and($resolved->components[0]->rawMaterialId)->toBe($oatMilk->id)
            ->and($resolved->components[0]->netQtyBase)->toBe('90.0000')
            ->and($resolved->components[0]->grossQtyBase)->toBe('90.0000');
    });

    it('inherits the target line quantity for REPLACE qty NULL at different recipe sizes', function (string $netQty) {
        $freshMilk = ($this->material)($this->milliliter, '100', '10');
        $oatMilk = ($this->material)($this->milliliter, '100', '20');
        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $freshMilk, $this->milliliter, $netQty);

        $option = ($this->option)('Oat Milk');
        ($this->rule)($option, [
            'action' => 'REPLACE',
            'target_raw_material_id' => $freshMilk->id,
            'replacement_raw_material_id' => $oatMilk->id,
        ]);

        $resolved = $this->resolver->resolveWithModifiers($variant, [$option]);

        expect($resolved->components)->toHaveCount(1)
            ->and($resolved->components[0]->netQtyBase)->toBe($netQty.'.0000');
    })->with(['180', '240']);

    it('uses the replacement yield percent and outlet cost for REPLACE', function () {
        $freshMilk = ($this->material)($this->milliliter, '100', '10');
        $oatMilk = ($this->material)($this->milliliter, '75', '20');
        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $freshMilk, $this->milliliter, '180');

        $option = ($this->option)('Oat Milk');
        ($this->rule)($option, [
            'action' => 'REPLACE',
            'target_raw_material_id' => $freshMilk->id,
            'replacement_raw_material_id' => $oatMilk->id,
        ]);

        $component = $this->resolver->resolveWithModifiers($variant, [$option])->components[0];

        expect($component->rawMaterialId)->toBe($oatMilk->id)
            ->and($component->netQtyBase)->toBe('180.0000')
            ->and($component->grossQtyBase)->toBe('240.0000')
            ->and($component->yieldPercentSnapshot)->toBe('75')
            ->and($component->wacUnitCost)->toBe('20')
            ->and($component->lineHpp)->toBe('4800.00')
            ->and($component->costAvailable)->toBeTrue();
    });

    it('lets an explicit REPLACE quantity override SCALE and converts its unit', function () {
        $freshMilk = ($this->material)($this->milliliter, '100', '10');
        $oatMilk = ($this->material)($this->milliliter, '100', '20');
        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $freshMilk, $this->milliliter, '180');

        UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $this->liter->id,
            'to_unit_id' => $this->milliliter->id,
            'multiplier' => '1000',
        ]);

        $replaceOption = ($this->option)('Oat Milk');
        ($this->rule)($replaceOption, [
            'action' => 'REPLACE',
            'target_raw_material_id' => $freshMilk->id,
            'replacement_raw_material_id' => $oatMilk->id,
            'qty' => '0.2000',
            'unit_id' => $this->liter->id,
        ]);

        $scaleOption = ($this->option)('Less Milk');
        ($this->rule)($scaleOption, [
            'action' => 'SCALE',
            'target_raw_material_id' => $freshMilk->id,
            'qty' => '0.5000',
        ]);

        $resolved = $this->resolver->resolveWithModifiers($variant, [$replaceOption, $scaleOption]);

        expect($resolved->components)->toHaveCount(1)
            ->and($resolved->components[0]->rawMaterialId)->toBe($oatMilk->id)
            ->and($resolved->components[0]->netQtyBase)->toBe('200.0000');
    });

    it('skips REPLACE rules whose target is absent', function () {
        $keep = ($this->material)($this->gram, '100', '10');
        $missing = ($this->material)($this->gram, '100', '10');
        $replacement = ($this->material)($this->gram, '100', '10');
        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $keep, $this->gram, '100');

        $option = ($this->option)('Ganti Bahan Hilang');
        ($this->rule)($option, [
            'action' => 'REPLACE',
            'target_raw_material_id' => $missing->id,
            'replacement_raw_material_id' => $replacement->id,
        ]);

        $resolved = $this->resolver->resolveWithModifiers($variant, [$option]);

        expect($resolved->components)->toHaveCount(1)
            ->and($resolved->components[0]->rawMaterialId)->toBe($keep->id);
    });
});

describe('modifier aggregation and conflicts', function () {

    it('aggregates REPLACE rules on different targets into the same replacement', function () {
        $freshMilk = ($this->material)($this->milliliter, '100', '10', 'Fresh Milk');
        $cream = ($this->material)($this->milliliter, '100', '15', 'Cream');
        $oatMilk = ($this->material)($this->milliliter, '100', '20', 'Oat Milk');
        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $freshMilk, $this->milliliter, '180');
        ($this->recipeLine)($variant, $cream, $this->milliliter, '30');

        $oatOption = ($this->option)('Oat Milk');
        ($this->rule)($oatOption, [
            'action' => 'REPLACE',
            'target_raw_material_id' => $freshMilk->id,
            'replacement_raw_material_id' => $oatMilk->id,
        ]);

        $oatCreamOption = ($this->option)('Oat Cream');
        ($this->rule)($oatCreamOption, [
            'action' => 'REPLACE',
            'target_raw_material_id' => $cream->id,
            'replacement_raw_material_id' => $oatMilk->id,
        ]);

        // Selection order must not affect the result.
        $resolved = $this->resolver->resolveWithModifiers($variant, [$oatCreamOption, $oatOption]);

        expect($resolved->components)->toHaveCount(1)
            ->and($resolved->components[0]->rawMaterialId)->toBe($oatMilk->id)
            ->and($resolved->components[0]->netQtyBase)->toBe('210.0000')
            ->and($resolved->components[0]->grossQtyBase)->toBe('210.0000')
            ->and($resolved->components[0]->lineHpp)->toBe('4200.00');
    });

    it('accumulates ADD onto an existing material after converting to its base unit', function () {
        $caffeine = ($this->material)($this->gram, '100', '100');
        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $caffeine, $this->gram, '18');

        UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $this->kilogram->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => '1000',
        ]);

        $option = ($this->option)('Extra Shot');
        ($this->rule)($option, [
            'action' => 'ADD',
            'target_raw_material_id' => $caffeine->id,
            'qty' => '0.0180',
            'unit_id' => $this->kilogram->id,
        ]);

        $resolved = $this->resolver->resolveWithModifiers($variant, [$option]);
        $component = ($this->component)($resolved, $caffeine);

        expect($resolved->components)->toHaveCount(1)
            ->and($component->netQtyBase)->toBe('36.0000')
            ->and($component->grossQtyBase)->toBe('36.0000')
            ->and($component->lineHpp)->toBe('3600.00');
    });

    it('keeps ADD independent from REPLACE and REMOVE', function () {
        $a = ($this->material)($this->gram, '100', '10');
        $b = ($this->material)($this->gram, '100', '10');
        $c = ($this->material)($this->gram, '100', '10');
        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $a, $this->gram, '100');
        ($this->recipeLine)($variant, $b, $this->gram, '50');

        $replaceOption = ($this->option)('Ganti A ke C');
        ($this->rule)($replaceOption, [
            'action' => 'REPLACE',
            'target_raw_material_id' => $a->id,
            'replacement_raw_material_id' => $c->id,
        ]);

        $removeOption = ($this->option)('Tanpa B');
        ($this->rule)($removeOption, [
            'action' => 'REMOVE',
            'target_raw_material_id' => $b->id,
        ]);

        $addOption = ($this->option)('Extra');
        ($this->rule)($addOption, [
            'action' => 'ADD',
            'target_raw_material_id' => $a->id,
            'qty' => '10.0000',
            'unit_id' => $this->gram->id,
        ]);
        ($this->rule)($addOption, [
            'action' => 'ADD',
            'target_raw_material_id' => $b->id,
            'qty' => '20.0000',
            'unit_id' => $this->gram->id,
        ]);

        $resolved = $this->resolver->resolveWithModifiers(
            $variant,
            [$replaceOption, $removeOption, $addOption]
        );

        $ids = array_map(static fn ($component): int => $component->rawMaterialId, $resolved->components);

        expect($ids)->toBe([$a->id, $b->id, $c->id])
            ->and(($this->component)($resolved, $a)->netQtyBase)->toBe('10.0000')
            ->and(($this->component)($resolved, $b)->netQtyBase)->toBe('20.0000')
            ->and(($this->component)($resolved, $c)->netQtyBase)->toBe('100.0000');
    });

    it('rejects two REPLACE rules on the same target from different options', function () {
        $freshMilk = ($this->material)($this->milliliter, '100', '10');
        $oatMilk = ($this->material)($this->milliliter, '100', '20');
        $soyMilk = ($this->material)($this->milliliter, '100', '25');
        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $freshMilk, $this->milliliter, '180');

        $oatOption = ($this->option)('Oat Milk');
        ($this->rule)($oatOption, [
            'action' => 'REPLACE',
            'target_raw_material_id' => $freshMilk->id,
            'replacement_raw_material_id' => $oatMilk->id,
        ]);

        $soyOption = ($this->option)('Soy Milk');
        ($this->rule)($soyOption, [
            'action' => 'REPLACE',
            'target_raw_material_id' => $freshMilk->id,
            'replacement_raw_material_id' => $soyMilk->id,
        ]);

        try {
            $this->resolver->resolveWithModifiers($variant, [$soyOption, $oatOption]);
            $this->fail('Expected a duplicate REPLACE conflict.');
        } catch (ModifierRuleException $exception) {
            expect($exception->statusCode())->toBe(422)
                ->and($exception->getMessage())->toContain('Oat Milk')
                ->and($exception->getMessage())->toContain('Soy Milk')
                ->and($exception->getMessage())->toContain((string) $freshMilk->id);
        }
    });

    it('rejects a modifier result that rounds to zero at storage precision', function () {
        $material = ($this->material)($this->gram, '100', '10');
        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $material, $this->gram, '0.001');

        $option = ($this->option)('Micro Scale');
        ($this->rule)($option, [
            'action' => 'SCALE',
            'target_raw_material_id' => $material->id,
            'qty' => '0.0001',
        ]);

        try {
            $this->resolver->resolveWithModifiers($variant, [$option]);
            $this->fail('Expected a zero quantity conflict.');
        } catch (ModifierRuleException $exception) {
            expect($exception->statusCode())->toBe(422)
                ->and($exception->getMessage())->toContain((string) $material->id)
                ->and($exception->getMessage())->toContain('0.0000');
        }
    });

    it('rejects REPLACE qty NULL when the target unit cannot convert to the replacement base unit', function () {
        $freshMilk = ($this->material)($this->milliliter, '100', '10');
        $solidOat = ($this->material)($this->gram, '100', '20');
        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $freshMilk, $this->milliliter, '180');

        $option = ($this->option)('Solid Oat');
        ($this->rule)($option, [
            'action' => 'REPLACE',
            'target_raw_material_id' => $freshMilk->id,
            'replacement_raw_material_id' => $solidOat->id,
        ]);

        try {
            $this->resolver->resolveWithModifiers($variant, [$option]);
            $this->fail('Expected an incompatible dimension exception.');
        } catch (UnitConversionNotAllowedException $exception) {
            expect($exception->statusCode())->toBe(422)
                ->and($exception->getMessage())->toContain('ML')
                ->and($exception->getMessage())->toContain('G');
        }
    });

    it('allows REPLACE qty NULL across dimensions when the replacement has a conversion', function () {
        $freshMilk = ($this->material)($this->milliliter, '100', '10');
        $solidOat = ($this->material)($this->gram, '100', '20');
        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $freshMilk, $this->milliliter, '180');

        UnitConversion::factory()->forIngredient($solidOat)->create([
            'from_unit_id' => $this->milliliter->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => '1.2',
        ]);

        $option = ($this->option)('Solid Oat');
        ($this->rule)($option, [
            'action' => 'REPLACE',
            'target_raw_material_id' => $freshMilk->id,
            'replacement_raw_material_id' => $solidOat->id,
        ]);

        $resolved = $this->resolver->resolveWithModifiers($variant, [$option]);

        expect($resolved->components)->toHaveCount(1)
            ->and($resolved->components[0]->rawMaterialId)->toBe($solidOat->id)
            ->and($resolved->components[0]->baseUnitId)->toBe($this->gram->id)
            ->and($resolved->components[0]->netQtyBase)->toBe('216.0000')
            ->and($resolved->components[0]->grossQtyBase)->toBe('216.0000');
    });

    it('returns an empty composition when modifiers remove every material', function () {
        $material = ($this->material)($this->gram, '100', '10');
        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $material, $this->gram, '100');

        $option = ($this->option)('Kosongkan');
        ($this->rule)($option, [
            'action' => 'REMOVE',
            'target_raw_material_id' => $material->id,
        ]);

        $resolved = $this->resolver->resolveWithModifiers($variant, [$option]);

        expect($resolved->components)->toBe([]);
    });
});
