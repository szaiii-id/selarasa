<?php

use App\Enums\Role;
use App\Models\OutletProductVariant;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\User;
use App\Support\OutletContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');

    $this->categoriesUrl = '/api/v1/backoffice/catalog/product-categories';
    $this->productsUrl = '/api/v1/backoffice/catalog/products';

    $this->admin = User::factory()->create(['role' => Role::Admin->value]);
    $this->manager = assignOutlet(User::factory()->create(['role' => Role::Manager->value]));
    $this->inventory = assignOutlet(User::factory()->create(['role' => Role::Inventory->value]));
    $this->cashier = assignOutlet(User::factory()->create(['role' => Role::Cashier->value]));

    $this->category = ProductCategory::factory()->create();
    $this->product = Product::factory()->create([
        'category_id' => $this->category->id,
        'is_active' => true,
    ]);
    $this->variant = ProductVariant::factory()->create([
        'product_id' => $this->product->id,
        'default_price' => '25000.00',
        'is_active' => true,
    ]);

    $outlet = app(OutletContext::class)->outlet();
    OutletProductVariant::factory()->create([
        'outlet_id' => $outlet->id,
        'product_variant_id' => $this->variant->id,
        'price' => '30000.00',
        'is_available' => true,
    ]);

    $this->variantsUrl = "{$this->productsUrl}/{$this->product->id}/variants";
    $this->settingsUrl = "/api/v1/backoffice/catalog/variants/{$this->variant->id}/outlet-settings";
});

// ==========================================
// ROLE MATRIX
// ==========================================

describe('role matrix', function () {
    it('lets back-office roles read every catalog list', function (string $role) {
        Sanctum::actingAs($this->{$role});

        $this->getJson($this->categoriesUrl)->assertOk();
        $this->getJson($this->productsUrl)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("{$this->productsUrl}/{$this->product->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $this->product->id);
        $this->getJson($this->variantsUrl)->assertOk()->assertJsonCount(1, 'data');
    })->with(['admin', 'manager', 'inventory']);

    it('forbids cashier from every catalog endpoint', function () {
        Sanctum::actingAs($this->cashier);

        $requests = [
            ['get', $this->categoriesUrl, []],
            ['post', $this->categoriesUrl, []],
            ['put', "{$this->categoriesUrl}/{$this->category->id}", []],
            ['delete', "{$this->categoriesUrl}/{$this->category->id}", []],
            ['get', $this->productsUrl, []],
            ['post', $this->productsUrl, []],
            ['get', "{$this->productsUrl}/{$this->product->id}", []],
            ['put', "{$this->productsUrl}/{$this->product->id}", []],
            ['delete', "{$this->productsUrl}/{$this->product->id}", []],
            ['post', "{$this->productsUrl}/{$this->product->id}/image", []],
            ['delete', "{$this->productsUrl}/{$this->product->id}/image", []],
            ['get', $this->variantsUrl, []],
            ['post', $this->variantsUrl, []],
            ['put', "{$this->variantsUrl}/{$this->variant->id}", []],
            ['delete', "{$this->variantsUrl}/{$this->variant->id}", []],
            ['put', $this->settingsUrl, []],
        ];

        foreach ($requests as [$method, $url, $payload]) {
            $this->json($method, $url, $payload)->assertForbidden();
        }
    });

    it('keeps inventory read-only on every catalog write endpoint', function () {
        Sanctum::actingAs($this->inventory);

        // Reads are allowed (also covered above); every write must be denied.
        $this->getJson($this->categoriesUrl)->assertOk();
        $this->getJson($this->productsUrl)->assertOk();
        $this->getJson("{$this->productsUrl}/{$this->product->id}")->assertOk();
        $this->getJson($this->variantsUrl)->assertOk();

        $this->postJson($this->categoriesUrl, ['name' => 'Minuman'])->assertForbidden();
        $this->putJson("{$this->categoriesUrl}/{$this->category->id}", ['name' => 'Minuman'])->assertForbidden();
        $this->deleteJson("{$this->categoriesUrl}/{$this->category->id}")->assertForbidden();

        $createProduct = [
            'category_id' => $this->category->id,
            'name' => 'Es Teh',
            'sku' => 'TEH-01',
            'stock_mode' => 'none',
            'default_price' => '5000.00',
        ];

        $this->postJson($this->productsUrl, $createProduct)->assertForbidden();
        $this->putJson("{$this->productsUrl}/{$this->product->id}", ['name' => 'Es Teh'])->assertForbidden();
        $this->deleteJson("{$this->productsUrl}/{$this->product->id}")->assertForbidden();
        $this->postJson("{$this->productsUrl}/{$this->product->id}/image", [
            'image' => UploadedFile::fake()->image('foto.jpg'),
        ])->assertForbidden();
        $this->deleteJson("{$this->productsUrl}/{$this->product->id}/image")->assertForbidden();

        $this->postJson($this->variantsUrl, [
            'name' => 'Large',
            'sku' => 'NASI-LARGE',
            'default_price' => '10000.00',
        ])->assertForbidden();
        $this->putJson("{$this->variantsUrl}/{$this->variant->id}", ['name' => 'Large'])->assertForbidden();
        $this->deleteJson("{$this->variantsUrl}/{$this->variant->id}")->assertForbidden();

        $this->putJson($this->settingsUrl, ['price' => '31000.00'])->assertForbidden();
    });

    it('lets admin and manager write outlet settings', function (string $role) {
        Sanctum::actingAs($this->{$role});

        $this->putJson($this->settingsUrl, [
            'price' => '31000.00',
            'is_available' => false,
            'unavailable_reason' => 'Bahan habis',
        ])
            ->assertOk()
            ->assertJsonPath('data.price', '31000.00')
            ->assertJsonPath('data.is_available', false);
    })->with(['admin', 'manager']);
});

// ==========================================
// INVENTORY PRICE SANITIZATION
// ==========================================

describe('inventory price sanitization', function () {
    it('hides price fields from the inventory product list', function () {
        Sanctum::actingAs($this->inventory);

        $this->getJson($this->productsUrl)
            ->assertOk()
            ->assertJsonMissingPath('data.0.default_price')
            ->assertJsonMissingPath('data.0.price')
            ->assertJsonPath('data.0.effectively_available', true);
    });

    it('hides price fields from the inventory variant list', function () {
        Sanctum::actingAs($this->inventory);

        $this->getJson($this->variantsUrl)
            ->assertOk()
            ->assertJsonMissingPath('data.0.default_price')
            ->assertJsonMissingPath('data.0.outlet_settings.0.price')
            ->assertJsonPath('data.0.sku', $this->variant->sku)
            ->assertJsonPath('data.0.outlet_settings.0.is_available', true);
    });

    it('hides price fields from the inventory product detail', function () {
        Sanctum::actingAs($this->inventory);

        $this->getJson("{$this->productsUrl}/{$this->product->id}")
            ->assertOk()
            ->assertJsonMissingPath('data.default_price')
            ->assertJsonMissingPath('data.variants.0.default_price')
            ->assertJsonMissingPath('data.variants.0.outlet_settings.0.price')
            ->assertJsonPath('data.variants.0.outlet_settings.0.is_available', true);
    });

    it('shows template and outlet prices to admin and manager', function (string $role) {
        Sanctum::actingAs($this->{$role});

        $this->getJson($this->variantsUrl)
            ->assertOk()
            ->assertJsonPath('data.0.default_price', '25000.00')
            ->assertJsonPath('data.0.outlet_settings.0.price', '30000.00');

        $this->getJson("{$this->productsUrl}/{$this->product->id}")
            ->assertOk()
            ->assertJsonPath('data.variants.0.default_price', '25000.00')
            ->assertJsonPath('data.variants.0.outlet_settings.0.price', '30000.00');
    })->with(['admin', 'manager']);

    it('reports a missing outlet row as unassigned instead of a fallback price', function (string $role) {
        OutletProductVariant::query()
            ->where('product_variant_id', $this->variant->id)
            ->delete();

        Sanctum::actingAs($this->{$role});

        $response = $this->getJson($this->variantsUrl)
            ->assertOk()
            ->assertJsonPath('data.0.outlet_settings', [])
            ->assertJsonPath('data.0.effectively_available', false);

        $response->assertJsonMissingPath('data.0.outlet_settings.0.price');

        if ($role === Role::Inventory->value) {
            $response->assertJsonMissingPath('data.0.default_price');
        } else {
            // The template price stays visible to admin/manager, but is never
            // rendered as an outlet price.
            $response->assertJsonPath('data.0.default_price', '25000.00');
        }
    })->with(['admin', 'inventory']);
});
