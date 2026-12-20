<?php

use App\Enums\Role;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\Unit;
use App\Models\UnitConversion;
use App\Models\User;
use App\Models\VariantRecipe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create([
        'role' => Role::Admin->value,
        'is_active' => true,
        'username' => 'admin_recipe_guard',
    ]);

    $this->gram = Unit::factory()->create(['code' => 'G', 'dimension' => 'mass']);
    $this->kilogram = Unit::factory()->create(['code' => 'KG', 'dimension' => 'mass']);
    $this->karton = Unit::factory()->create(['code' => 'KARTON', 'dimension' => 'packaging']);

    $this->category = RawMaterialCategory::factory()->create();

    $this->material = RawMaterial::factory()->create([
        'category_id' => $this->category->id,
        'unit' => 'kg',
        'base_unit_id' => $this->gram->id,
    ]);

    $this->product = Product::factory()->create(['stock_mode' => 'recipe']);
    $this->variant = ProductVariant::factory()->create(['product_id' => $this->product->id]);

    $this->line = fn (?Unit $unit = null, ?RawMaterial $material = null): VariantRecipe => VariantRecipe::factory()->create([
        'product_variant_id' => $this->variant->id,
        'raw_material_id' => ($material ?? $this->material)->id,
        'unit_id' => ($unit ?? $this->gram)->id,
    ]);

    Sanctum::actingAs($this->admin);

    Cache::flush();
});

// ==========================================
// RAW MATERIAL
// ==========================================

describe('raw material writes', function () {

    it('rejects deactivating a material used by a live recipe', function () {
        ($this->line)();

        $this->putJson("/api/v1/backoffice/inventory/materials/{$this->material->id}", [
            'category_id' => $this->category->id,
            'sku' => $this->material->sku,
            'name' => $this->material->name,
            'unit' => 'kg',
            'minimum_stock' => 10,
            'base_unit_id' => $this->gram->id,
            'is_active' => false,
        ])
            ->assertStatus(Response::HTTP_CONFLICT)
            ->assertHeader('X-Request-Id')
            ->assertJsonPath('message', 'Bahan baku masih digunakan oleh resep menu aktif dan tidak dapat dinonaktifkan.')
            ->assertJsonPath('errors.affected_variants.0.product_id', $this->product->id)
            ->assertJsonPath('errors.affected_variants.0.product_name', $this->product->name)
            ->assertJsonPath('errors.affected_variants.0.variant_id', $this->variant->id)
            ->assertJsonPath('errors.affected_variants.0.variant_sku', $this->variant->sku)
            ->assertJsonPath('errors.affected_variants.0.variant_name', $this->variant->name)
            ->assertJsonCount(1, 'errors.affected_variants');

        $this->assertDatabaseHas('raw_materials', ['id' => $this->material->id, 'is_active' => true]);
    });

    it('rejects changing the base unit of a material used by a live recipe', function () {
        ($this->line)($this->kilogram);

        $this->putJson("/api/v1/backoffice/inventory/materials/{$this->material->id}", [
            'category_id' => $this->category->id,
            'sku' => $this->material->sku,
            'name' => $this->material->name,
            'unit' => 'kg',
            'minimum_stock' => 10,
            'base_unit_id' => $this->kilogram->id,
        ])
            ->assertStatus(Response::HTTP_CONFLICT)
            ->assertJsonPath('errors.affected_variants.0.variant_id', $this->variant->id);

        $this->assertDatabaseHas('raw_materials', ['id' => $this->material->id, 'base_unit_id' => $this->gram->id]);
    });

    it('allows deactivation once the recipe variant is soft-deleted', function () {
        ($this->line)();
        $this->variant->delete();

        $this->putJson("/api/v1/backoffice/inventory/materials/{$this->material->id}", [
            'category_id' => $this->category->id,
            'sku' => $this->material->sku,
            'name' => $this->material->name,
            'unit' => 'kg',
            'minimum_stock' => 10,
            'base_unit_id' => $this->gram->id,
            'is_active' => false,
        ])->assertOk();

        $this->assertDatabaseHas('raw_materials', ['id' => $this->material->id, 'is_active' => false]);
    });
});

// ==========================================
// UNIT & CONVERSION
// ==========================================

describe('unit writes', function () {

    it('rejects deactivating a unit used by a live recipe', function () {
        ($this->line)($this->kilogram);

        $this->putJson("/api/v1/backoffice/inventory/units/{$this->kilogram->id}", [
            'code' => $this->kilogram->code,
            'name' => $this->kilogram->name,
            'dimension' => $this->kilogram->dimension,
            'is_active' => false,
        ])
            ->assertStatus(Response::HTTP_CONFLICT)
            ->assertJsonPath('errors.affected_variants.0.variant_id', $this->variant->id);

        $this->assertDatabaseHas('units', ['id' => $this->kilogram->id, 'is_active' => true]);
    });

    it('rejects deleting a unit used by a live recipe', function () {
        // A unit no material or conversion references, so only the recipe
        // guard can stop the delete.
        ($this->line)($this->karton);

        $this->deleteJson("/api/v1/backoffice/inventory/units/{$this->karton->id}")
            ->assertStatus(Response::HTTP_CONFLICT)
            ->assertJsonPath('errors.affected_variants.0.variant_id', $this->variant->id);

        $this->assertDatabaseHas('units', ['id' => $this->karton->id]);
    });
});

describe('unit conversion writes', function () {

    beforeEach(function () {
        $this->conversion = UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $this->kilogram->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => 1000,
        ]);

        ($this->line)($this->kilogram);
    });

    it('rejects deleting a conversion a live recipe depends on', function () {
        $this->deleteJson("/api/v1/backoffice/inventory/unit-conversions/{$this->conversion->id}")
            ->assertStatus(Response::HTTP_CONFLICT)
            ->assertJsonPath('errors.affected_variants.0.variant_id', $this->variant->id);

        $this->assertDatabaseHas('unit_conversions', ['id' => $this->conversion->id]);
    });

    it('rejects deactivating a conversion a live recipe depends on', function () {
        $this->putJson("/api/v1/backoffice/inventory/unit-conversions/{$this->conversion->id}", [
            'from_unit_id' => $this->kilogram->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => 1000,
            'is_active' => false,
        ])
            ->assertStatus(Response::HTTP_CONFLICT)
            ->assertJsonPath('errors.affected_variants.0.variant_id', $this->variant->id);

        $this->assertDatabaseHas('unit_conversions', ['id' => $this->conversion->id, 'is_active' => true]);
    });

    it('allows deleting a conversion once the recipe variant is soft-deleted', function () {
        $this->variant->delete();

        $this->deleteJson("/api/v1/backoffice/inventory/unit-conversions/{$this->conversion->id}")
            ->assertOk();

        $this->assertDatabaseMissing('unit_conversions', ['id' => $this->conversion->id]);
    });
});

// ==========================================
// PRODUCT STOCK MODE
// ==========================================

describe('product stock mode writes', function () {

    it('rejects switching to none while a live recipe exists and echoes the request id', function () {
        ($this->line)();

        $this->withHeaders(['X-Request-Id' => 'guard-correlation-1'])
            ->putJson("/api/v1/backoffice/catalog/products/{$this->product->id}", ['stock_mode' => 'none'])
            ->assertStatus(Response::HTTP_CONFLICT)
            ->assertHeader('X-Request-Id', 'guard-correlation-1')
            ->assertJsonPath('errors.affected_variants.0.variant_id', $this->variant->id);

        $this->assertDatabaseHas('products', ['id' => $this->product->id, 'stock_mode' => 'recipe']);
    });

    it('rejects switching to direct when a variant has more than one line', function () {
        ($this->line)();
        ($this->line)($this->gram, RawMaterial::factory()->create(['base_unit_id' => $this->gram->id]));

        $this->putJson("/api/v1/backoffice/catalog/products/{$this->product->id}", ['stock_mode' => 'direct'])
            ->assertStatus(Response::HTTP_CONFLICT)
            ->assertJsonPath('errors.affected_variants.0.variant_id', $this->variant->id);
    });

    it('allows direct -> recipe', function () {
        $this->product->update(['stock_mode' => 'direct']);
        ($this->line)();

        $this->putJson("/api/v1/backoffice/catalog/products/{$this->product->id}", ['stock_mode' => 'recipe'])
            ->assertOk()
            ->assertJsonPath('data.stock_mode', 'recipe');
    });
});
