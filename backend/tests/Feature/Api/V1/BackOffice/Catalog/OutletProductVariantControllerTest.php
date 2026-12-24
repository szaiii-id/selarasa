<?php

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\OutletProductVariant;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\UserOutlet;
use App\Support\OutletContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->productsUrl = '/api/v1/backoffice/catalog/products';

    $this->admin = User::factory()->create(['role' => Role::Admin->value]);
    $this->manager = User::factory()->create(['role' => Role::Manager->value]);
    $this->inventory = User::factory()->create(['role' => Role::Inventory->value]);
    $this->cashier = User::factory()->create(['role' => Role::Cashier->value]);

    $this->category = ProductCategory::factory()->create();
    $this->product = Product::factory()->create([
        'category_id' => $this->category->id,
        'is_active' => true,
    ]);
    $this->variant = ProductVariant::factory()->create([
        'product_id' => $this->product->id,
        'default_price' => '30000.00',
        'is_active' => true,
    ]);

    // The migration seeds OUTLET-01; the resolver is the only way to reach it.
    $this->outlet = app(OutletContext::class)->outlet();

    foreach ([$this->manager, $this->inventory, $this->cashier] as $u) {
        UserOutlet::factory()->create(['user_id' => $u->id, 'outlet_id' => $this->outlet->id, 'is_primary' => true]);
    }

    $this->settingsUrl = "/api/v1/backoffice/catalog/variants/{$this->variant->id}/outlet-settings";
});

// ==========================================
// OUTLET SEEDING
// ==========================================

describe('outlet seeding', function () {
    it('seeds the outlet price from default_price when a variant is created', function () {
        Sanctum::actingAs($this->admin);

        $created = $this->postJson("{$this->productsUrl}/{$this->product->id}/variants", [
            'name' => 'Large',
            'sku' => 'NASI-LARGE',
            'default_price' => '45000.00',
        ])
            ->assertCreated()
            ->json('data');

        $this->assertDatabaseHas('outlet_product_variants', [
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $created['id'],
            'price' => '45000.00',
            'is_available' => true,
            'unavailable_reason' => null,
        ]);
    });

    it('seeds the default variant price when a product is created', function () {
        Sanctum::actingAs($this->admin);

        $created = $this->postJson($this->productsUrl, [
            'category_id' => $this->category->id,
            'name' => 'Nasi Goreng',
            'sku' => 'NASI-01',
            'stock_mode' => 'recipe',
            'default_price' => '28000.00',
        ])
            ->assertCreated()
            ->json('data');

        $this->assertDatabaseHas('outlet_product_variants', [
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $created['variants'][0]['id'],
            'price' => '28000.00',
        ]);
    });

    it('seeds for the resolver outlet instead of the first outlet', function () {
        $second = Outlet::factory()->create(['code' => 'OUTLET-02']);

        config()->set('outlet.default_code', 'OUTLET-02');
        app()->forgetScopedInstances();

        Sanctum::actingAs($this->admin);

        $created = $this->postJson("{$this->productsUrl}/{$this->product->id}/variants", [
            'name' => 'Large',
            'sku' => 'NASI-LARGE',
            'default_price' => '45000.00',
        ])
            ->assertCreated()
            ->json('data');

        $this->assertDatabaseHas('outlet_product_variants', [
            'outlet_id' => $second->id,
            'product_variant_id' => $created['id'],
            'price' => '45000.00',
        ]);

        expect(OutletProductVariant::query()
            ->where('product_variant_id', $created['id'])
            ->count())->toBe(1);
    });

    it('keeps the outlet price when default_price changes afterwards', function () {
        Sanctum::actingAs($this->admin);

        OutletProductVariant::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $this->variant->id,
            'price' => '30000.00',
        ]);

        $this->putJson("{$this->productsUrl}/{$this->product->id}/variants/{$this->variant->id}", [
            'default_price' => '99000.00',
        ])
            ->assertOk()
            ->assertJsonPath('data.default_price', '99000.00');

        expect($this->variant->fresh()->default_price)->toBe('99000.00')
            ->and(OutletProductVariant::query()
                ->where('outlet_id', $this->outlet->id)
                ->where('product_variant_id', $this->variant->id)
                ->value('price'))->toBe('30000.00');
    });
});

// ==========================================
// SCHEMA
// ==========================================

describe('schema', function () {
    it('requires an explicit price', function () {
        expect(fn () => DB::table('outlet_product_variants')->insert([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $this->variant->id,
            'price' => null,
            'is_available' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]))->toThrow(QueryException::class);
    });

    it('rejects a negative price', function () {
        expect(fn () => DB::table('outlet_product_variants')->insert([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $this->variant->id,
            'price' => '-1.00',
            'is_available' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]))->toThrow(QueryException::class);
    });

    it('keeps one row per outlet and variant', function () {
        OutletProductVariant::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $this->variant->id,
        ]);

        expect(fn () => OutletProductVariant::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $this->variant->id,
        ]))->toThrow(QueryException::class);
    });
});

// ==========================================
// OUTLET ISOLATION
// ==========================================

describe('outlet isolation', function () {
    it('keeps prices separate per outlet and only exposes the current one', function () {
        $second = Outlet::factory()->create(['code' => 'OUTLET-02']);

        OutletProductVariant::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $this->variant->id,
            'price' => '30000.00',
            'is_available' => true,
        ]);
        OutletProductVariant::factory()->create([
            'outlet_id' => $second->id,
            'product_variant_id' => $this->variant->id,
            'price' => '99000.00',
            'is_available' => false,
            'unavailable_reason' => 'Sold out elsewhere',
        ]);

        Sanctum::actingAs($this->admin);

        $this->getJson("{$this->productsUrl}/{$this->product->id}/variants")
            ->assertOk()
            ->assertJsonCount(1, 'data.0.outlet_settings')
            ->assertJsonPath('data.0.outlet_settings.0.price', '30000.00')
            ->assertJsonPath('data.0.outlet_settings.0.is_available', true);

        config()->set('outlet.default_code', 'OUTLET-02');
        app()->forgetScopedInstances();

        $this->getJson("{$this->productsUrl}/{$this->product->id}/variants")
            ->assertOk()
            ->assertJsonCount(1, 'data.0.outlet_settings')
            ->assertJsonPath('data.0.outlet_settings.0.price', '99000.00')
            ->assertJsonPath('data.0.outlet_settings.0.is_available', false)
            ->assertJsonPath('data.0.outlet_settings.0.unavailable_reason', 'Sold out elsewhere');

        expect(OutletProductVariant::query()
            ->where('outlet_id', $this->outlet->id)
            ->where('product_variant_id', $this->variant->id)
            ->value('price'))->toBe('30000.00');
    });

    it('never falls back to default_price when the outlet row is missing', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson("{$this->productsUrl}/{$this->product->id}/variants")
            ->assertOk()
            ->assertJsonCount(0, 'data.0.outlet_settings')
            ->assertJsonPath('data.0.effectively_available', false);
    });

    it('only updates the current outlet row', function () {
        $second = Outlet::factory()->create(['code' => 'OUTLET-02']);

        OutletProductVariant::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $this->variant->id,
            'price' => '30000.00',
        ]);
        OutletProductVariant::factory()->create([
            'outlet_id' => $second->id,
            'product_variant_id' => $this->variant->id,
            'price' => '99000.00',
        ]);

        Sanctum::actingAs($this->admin);

        $this->putJson($this->settingsUrl, ['price' => '35000.00'])
            ->assertOk()
            ->assertJsonPath('data.price', '35000.00');

        expect(OutletProductVariant::query()
            ->where('outlet_id', $second->id)
            ->where('product_variant_id', $this->variant->id)
            ->value('price'))->toBe('99000.00');
    });
});

// ==========================================
// EFFECTIVELY AVAILABLE
// ==========================================

describe('effectively available', function () {
    beforeEach(function () {
        OutletProductVariant::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $this->variant->id,
            'is_available' => true,
        ]);
    });

    it('is true when product, variant and outlet row are all available', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson("{$this->productsUrl}/{$this->product->id}/variants")
            ->assertOk()
            ->assertJsonPath('data.0.effectively_available', true);
    });

    it('exposes both product and variant flags on the product detail', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson("{$this->productsUrl}/{$this->product->id}")
            ->assertOk()
            ->assertJsonPath('data.effectively_available', true)
            ->assertJsonPath('data.variants.0.effectively_available', true);

        $this->product->update(['is_active' => false]);

        $this->getJson("{$this->productsUrl}/{$this->product->id}")
            ->assertOk()
            ->assertJsonPath('data.effectively_available', false)
            ->assertJsonPath('data.variants.0.effectively_available', false);
    });

    it('drops when the product is inactive even if the outlet row is available', function () {
        Sanctum::actingAs($this->admin);
        $this->product->update(['is_active' => false]);

        $this->getJson("{$this->productsUrl}/{$this->product->id}/variants")
            ->assertOk()
            ->assertJsonPath('data.0.effectively_available', false)
            ->assertJsonPath('data.0.outlet_settings.0.is_available', true);
    });

    it('drops when the variant is inactive even if the outlet row is available', function () {
        Sanctum::actingAs($this->admin);
        $this->variant->update(['is_active' => false]);

        $this->getJson("{$this->productsUrl}/{$this->product->id}/variants")
            ->assertOk()
            ->assertJsonPath('data.0.effectively_available', false)
            ->assertJsonPath('data.0.outlet_settings.0.is_available', true);
    });

    it('drops when the outlet row is unavailable', function () {
        Sanctum::actingAs($this->admin);
        $this->variant->outletSettings()->update(['is_available' => false]);

        $this->getJson("{$this->productsUrl}/{$this->product->id}/variants")
            ->assertOk()
            ->assertJsonPath('data.0.effectively_available', false);
    });
});

// ==========================================
// OUTLET SETTINGS ENDPOINT
// ==========================================

describe('outlet-settings endpoint', function () {
    it('updates price, availability and reason for the current outlet', function () {
        Sanctum::actingAs($this->admin);

        OutletProductVariant::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $this->variant->id,
            'price' => '30000.00',
        ]);

        $this->putJson($this->settingsUrl, [
            'price' => '35000.00',
            'is_available' => false,
            'unavailable_reason' => 'Bahan habis',
        ])
            ->assertOk()
            ->assertJsonPath('data.price', '35000.00')
            ->assertJsonPath('data.is_available', false)
            ->assertJsonPath('data.unavailable_reason', 'Bahan habis');

        $this->assertDatabaseHas('outlet_product_variants', [
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $this->variant->id,
            'price' => '35000.00',
            'is_available' => false,
            'unavailable_reason' => 'Bahan habis',
        ]);
    });

    it('clears unavailable_reason when the item becomes available', function () {
        Sanctum::actingAs($this->admin);

        OutletProductVariant::factory()->unavailable('Bahan habis')->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $this->variant->id,
        ]);

        $this->putJson($this->settingsUrl, [
            'price' => '30000.00',
            'is_available' => true,
            'unavailable_reason' => 'Bahan habis',
        ])
            ->assertOk()
            ->assertJsonPath('data.is_available', true)
            ->assertJsonPath('data.unavailable_reason', null);

        $this->assertDatabaseHas('outlet_product_variants', [
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $this->variant->id,
            'is_available' => true,
            'unavailable_reason' => null,
        ]);
    });

    it('returns 409 instead of 500 when a concurrent first assignment wins the race', function () {
        Sanctum::actingAs($this->admin);
        $injected = false;

        // Simulates a concurrent request that commits the missing row between
        // the service's lock-and-read and its insert: the unique index must
        // surface as a tidy 409, never a 500.
        OutletProductVariant::creating(function (OutletProductVariant $setting) use (&$injected): void {
            if ($injected) {
                return;
            }

            $injected = true;

            DB::table('outlet_product_variants')->insert([
                'outlet_id' => $setting->outlet_id,
                'product_variant_id' => $setting->product_variant_id,
                'price' => '30000.00',
                'is_available' => true,
                'unavailable_reason' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        try {
            $this->putJson($this->settingsUrl, ['price' => '35000.00'])
                ->assertStatus(409)
                ->assertJsonStructure(['message']);
        } finally {
            OutletProductVariant::flushEventListeners();
        }

        expect(OutletProductVariant::query()
            ->where('outlet_id', $this->outlet->id)
            ->where('product_variant_id', $this->variant->id)
            ->exists())->toBeFalse();
    });

    it('rejects money values with more than two decimals or invalid formats', function (string $price) {
        Sanctum::actingAs($this->admin);

        $this->putJson($this->settingsUrl, ['price' => $price])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['price']);
    })->with(['10.999', '-5', 'abc', '1,50', '28000.', '12345678901234567.00']);

    it('accepts money values with up to two decimals', function (string $price, string $expected) {
        Sanctum::actingAs($this->admin);

        $this->putJson($this->settingsUrl, ['price' => $price])
            ->assertOk()
            ->assertJsonPath('data.price', $expected);
    })->with([
        ['0', '0.00'],
        ['28000', '28000.00'],
        ['28000.5', '28000.50'],
        ['28000.50', '28000.50'],
    ]);

    it('returns 404 for missing, soft-deleted or non-numeric variants', function () {
        Sanctum::actingAs($this->admin);

        $deleted = ProductVariant::factory()->nonDefault()->create(['product_id' => $this->product->id]);
        $deleted->delete();

        $this->putJson('/api/v1/backoffice/catalog/variants/999999/outlet-settings', ['price' => '1.00'])
            ->assertNotFound();
        $this->putJson("/api/v1/backoffice/catalog/variants/{$deleted->id}/outlet-settings", ['price' => '1.00'])
            ->assertNotFound();
        $this->putJson('/api/v1/backoffice/catalog/variants/abc/outlet-settings', ['price' => '1.00'])
            ->assertNotFound();
    });
});

// ==========================================
// AUTHORIZATION
// ==========================================

describe('authorization', function () {
    it('lets admin and manager update outlet settings', function (string $role) {
        Sanctum::actingAs($this->{$role});

        $this->putJson($this->settingsUrl, ['price' => '31000.00'])
            ->assertOk()
            ->assertJsonPath('data.price', '31000.00');
    })->with(['admin', 'manager']);

    it('forbids inventory and cashier', function (string $role) {
        Sanctum::actingAs($this->{$role});

        $this->putJson($this->settingsUrl, ['price' => '31000.00'])->assertForbidden();
    })->with(['inventory', 'cashier']);
});

// ==========================================
// PRODUCT IS_AVAILABLE FILTER
// ==========================================

describe('product is_available filter', function () {
    it('filters products by effective availability at the current outlet', function () {
        Sanctum::actingAs($this->admin);

        $available = Product::factory()->create(['category_id' => $this->category->id]);
        $availableVariant = ProductVariant::factory()->create(['product_id' => $available->id]);
        OutletProductVariant::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $availableVariant->id,
            'is_available' => true,
        ]);

        $unavailable = Product::factory()->create(['category_id' => $this->category->id]);
        $unavailableVariant = ProductVariant::factory()->create(['product_id' => $unavailable->id]);
        OutletProductVariant::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $unavailableVariant->id,
            'is_available' => false,
        ]);

        $unassigned = Product::factory()->create(['category_id' => $this->category->id]);
        ProductVariant::factory()->create(['product_id' => $unassigned->id]);

        $inactiveProduct = Product::factory()->inactive()->create(['category_id' => $this->category->id]);
        $inactiveProductVariant = ProductVariant::factory()->create(['product_id' => $inactiveProduct->id]);
        OutletProductVariant::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $inactiveProductVariant->id,
            'is_available' => true,
        ]);

        $inactiveVariant = Product::factory()->create(['category_id' => $this->category->id]);
        $inactiveVariantRow = ProductVariant::factory()->create([
            'product_id' => $inactiveVariant->id,
            'is_active' => false,
        ]);
        OutletProductVariant::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $inactiveVariantRow->id,
            'is_available' => true,
        ]);

        // Another outlet's availability must never leak into this filter.
        $second = Outlet::factory()->create(['code' => 'OUTLET-02']);
        OutletProductVariant::factory()->create([
            'outlet_id' => $second->id,
            'product_variant_id' => $unavailableVariant->id,
            'is_available' => true,
        ]);

        $availableIds = collect($this->getJson($this->productsUrl.'?is_available=true')
            ->assertOk()
            ->json('data'))->pluck('id')->all();

        expect($availableIds)->toBe([$available->id]);

        $unavailableIds = collect($this->getJson($this->productsUrl.'?is_available=false')
            ->assertOk()
            ->json('data'))->pluck('id')->sort()->values()->all();

        $expected = collect([
            $this->product->id,
            $unavailable->id,
            $unassigned->id,
            $inactiveProduct->id,
            $inactiveVariant->id,
        ])->sort()->values()->all();

        expect($unavailableIds)->toBe($expected);

        $this->getJson($this->productsUrl.'?is_available=maybe')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['is_available']);
    });

    it('keeps the query count constant when a product has more variants', function () {
        Sanctum::actingAs($this->admin);

        // Resolve the outlet once so its lookup does not skew the comparison.
        app(OutletContext::class)->id();

        ProductVariant::factory()->create([
            'product_id' => $this->product->id,
            'is_default' => false,
        ]);

        DB::enableQueryLog();

        $this->getJson("{$this->productsUrl}/{$this->product->id}")->assertOk();
        $withFewVariants = count(DB::getQueryLog());

        DB::flushQueryLog();

        ProductVariant::factory()->count(4)->create([
            'product_id' => $this->product->id,
            'is_default' => false,
        ]);

        DB::flushQueryLog();

        $this->getJson("{$this->productsUrl}/{$this->product->id}")->assertOk();
        $withManyVariants = count(DB::getQueryLog());

        expect($withManyVariants)->toBe($withFewVariants);
    });
});
