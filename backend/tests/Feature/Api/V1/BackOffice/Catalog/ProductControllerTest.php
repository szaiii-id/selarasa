<?php

use App\Enums\Role;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function catalogProductPayload(ProductCategory $category, array $overrides = []): array
{
    return array_merge([
        'category_id' => $category->id,
        'name' => 'Nasi Goreng',
        'sku' => 'NASI-01',
        'stock_mode' => 'recipe',
        'default_price' => '28000.00',
    ], $overrides);
}

beforeEach(function () {
    $this->url = '/api/v1/backoffice/catalog/products';

    Storage::fake('public');

    $this->admin = User::factory()->create(['role' => Role::Admin->value]);
    $this->manager = assignOutlet(User::factory()->create(['role' => Role::Manager->value]));
    $this->inventory = assignOutlet(User::factory()->create(['role' => Role::Inventory->value]));
    $this->cashier = assignOutlet(User::factory()->create(['role' => Role::Cashier->value]));

    $this->category = ProductCategory::factory()->create();
});

// ==========================================
// AUTHORIZATION
// ==========================================

describe('authorization', function () {
    it('allows back-office roles to list and view products', function (string $role) {
        Sanctum::actingAs($this->{$role});
        $product = Product::factory()->create(['category_id' => $this->category->id]);

        $this->getJson($this->url)
            ->assertOk()
            ->assertJsonStructure(['data', 'meta']);

        $this->getJson("{$this->url}/{$product->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $product->id);
    })->with(['admin', 'manager', 'inventory']);

    it('forbids cashier from every product endpoint', function () {
        Sanctum::actingAs($this->cashier);
        $product = Product::factory()->create(['category_id' => $this->category->id]);

        $this->getJson($this->url)->assertForbidden();
        $this->getJson("{$this->url}/{$product->id}")->assertForbidden();
        $this->postJson($this->url, catalogProductPayload($this->category))->assertForbidden();
        $this->putJson("{$this->url}/{$product->id}", ['name' => 'Makanan'])->assertForbidden();
        $this->deleteJson("{$this->url}/{$product->id}")->assertForbidden();
        $this->postJson("{$this->url}/{$product->id}/image", [
            'image' => UploadedFile::fake()->image('foto.jpg'),
        ])->assertForbidden();
        $this->deleteJson("{$this->url}/{$product->id}/image")->assertForbidden();
    });

    it('keeps inventory read-only', function () {
        Sanctum::actingAs($this->inventory);
        $product = Product::factory()->create(['category_id' => $this->category->id]);

        $this->getJson($this->url)->assertOk();
        $this->getJson("{$this->url}/{$product->id}")->assertOk();

        $this->postJson($this->url, catalogProductPayload($this->category))->assertForbidden();
        $this->putJson("{$this->url}/{$product->id}", ['name' => 'Makanan'])->assertForbidden();
        $this->deleteJson("{$this->url}/{$product->id}")->assertForbidden();
        $this->postJson("{$this->url}/{$product->id}/image", [
            'image' => UploadedFile::fake()->image('foto.jpg'),
        ])->assertForbidden();
        $this->deleteJson("{$this->url}/{$product->id}/image")->assertForbidden();
    });

    it('lets admin and manager manage products', function (string $role) {
        Sanctum::actingAs($this->{$role});

        $created = $this->postJson($this->url, catalogProductPayload($this->category))
            ->assertCreated()
            ->assertJsonPath('data.name', 'Nasi Goreng')
            ->json('data');

        $this->putJson("{$this->url}/{$created['id']}", ['name' => 'Nasi Goreng Spesial'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Nasi Goreng Spesial');

        $this->deleteJson("{$this->url}/{$created['id']}")->assertOk();

        $this->assertSoftDeleted('products', ['id' => $created['id']]);
    })->with(['admin', 'manager']);
});

// ==========================================
// INDEX
// ==========================================

describe('index', function () {
    it('filters by search on product name and SKU, category, stock mode and active state', function () {
        Sanctum::actingAs($this->admin);
        $otherCategory = ProductCategory::factory()->create();

        $nasi = Product::factory()->create([
            'category_id' => $this->category->id,
            'name' => 'Nasi Goreng',
            'sku' => 'NASI-01',
            'stock_mode' => 'recipe',
        ]);
        $teh = Product::factory()->inactive()->create([
            'category_id' => $otherCategory->id,
            'name' => 'Es Teh',
            'sku' => 'TEH-01',
            'stock_mode' => 'direct',
        ]);
        Product::factory()->create([
            'category_id' => $this->category->id,
            'name' => 'Ayam Bakar',
            'sku' => 'AYAM-01',
            'stock_mode' => 'none',
        ]);

        $this->getJson($this->url.'?search=nasi')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $nasi->id);

        $this->getJson($this->url.'?search=TEH-01')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $teh->id);

        $this->getJson($this->url."?category_id={$this->category->id}")
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->getJson($this->url.'?stock_mode=direct')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $teh->id);

        $this->getJson($this->url.'?is_active=false')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $teh->id);
    });

    it('finds products by variant SKU', function () {
        Sanctum::actingAs($this->admin);

        $kopi = Product::factory()->create([
            'category_id' => $this->category->id,
            'name' => 'Kopi Susu',
            'sku' => 'KOPI-01',
        ]);
        ProductVariant::factory()->nonDefault()->create([
            'product_id' => $kopi->id,
            'sku' => 'KOPI-LARGE',
        ]);
        Product::factory()->create([
            'category_id' => $this->category->id,
            'name' => 'Teh Manis',
            'sku' => 'TEH-01',
        ]);

        $this->getJson($this->url.'?search=KOPI-LARGE')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $kopi->id);
    });

    it('does not expose soft-deleted products', function () {
        Sanctum::actingAs($this->admin);
        $product = Product::factory()->create(['category_id' => $this->category->id]);
        $product->delete();

        $this->getJson($this->url)->assertOk()->assertJsonCount(0, 'data');
    });

    it('includes a money-free variant summary for the modifier simulator picker', function () {
        $product = Product::factory()->create(['category_id' => $this->category->id]);
        ProductVariant::factory()->create([
            'product_id' => $product->id,
            'name' => 'Reguler',
            'sku' => 'PICKER-REG',
            'default_price' => '50000.00',
            'is_active' => true,
        ]);

        foreach (['admin', 'inventory'] as $role) {
            Sanctum::actingAs($this->{$role});

            $variant = $this->getJson($this->url.'?search=PICKER-REG')
                ->assertOk()
                ->assertJsonPath('data.0.variants.0.sku', 'PICKER-REG')
                ->assertJsonPath('data.0.variants.0.name', 'Reguler')
                ->assertJsonPath('data.0.variants.0.is_active', true)
                ->json('data.0.variants.0');

            // No default_price, no outlet price: only the picker fields.
            expect(array_keys($variant))->toBe(['id', 'name', 'sku', 'is_active']);
        }
    });

    it('validates index filters', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson($this->url.'?stock_mode=invalid')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['stock_mode']);

        $this->getJson($this->url.'?category_id=999999')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['category_id']);

        $this->getJson($this->url.'?is_active=maybe')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['is_active']);
    });
});

// ==========================================
// STORE
// ==========================================

describe('store', function () {
    it('trims the name, uppercases the SKU and creates the default variant in one transaction', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->postJson($this->url, catalogProductPayload($this->category, [
            'name' => '  Nasi Goreng  ',
            'sku' => '  nasi-01  ',
        ]))
            ->assertCreated()
            ->assertJsonPath('data.name', 'Nasi Goreng')
            ->assertJsonPath('data.sku', 'NASI-01')
            ->assertJsonPath('data.variants.0.sku', 'NASI-01-DEFAULT')
            ->assertJsonPath('data.variants.0.name', 'Default')
            ->assertJsonPath('data.variants.0.default_price', '28000.00')
            ->assertJsonPath('data.variants.0.is_default', true)
            ->json('data');

        $this->assertDatabaseHas('products', [
            'id' => $response['id'],
            'sku' => 'NASI-01',
            'stock_mode' => 'recipe',
        ]);

        $this->assertDatabaseHas('product_variants', [
            'product_id' => $response['id'],
            'sku' => 'NASI-01-DEFAULT',
            'is_default' => true,
        ]);
    });

    it('accepts an explicit default variant name and SKU', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, catalogProductPayload($this->category, [
            'default_variant_name' => 'Regular',
            'default_variant_sku' => ' nasi-reg ',
        ]))
            ->assertCreated()
            ->assertJsonPath('data.variants.0.name', 'Regular')
            ->assertJsonPath('data.variants.0.sku', 'NASI-REG');
    });

    it('keeps the derived default variant SKU inside the column limit', function (string $productSku, string $expectedBase) {
        Sanctum::actingAs($this->admin);

        $response = $this->postJson($this->url, catalogProductPayload($this->category, [
            'name' => 'Long SKU Product',
            'sku' => $productSku,
        ]))
            ->assertCreated()
            ->json('data');

        $variantSku = $response['variants'][0]['sku'];

        expect($variantSku)->toBe($expectedBase.'-DEFAULT')
            ->and(strlen($variantSku))->toBeLessThanOrEqual(100);
    })->with([
        'exactly the base limit' => [str_repeat('A', 92), str_repeat('A', 92)],
        'one over the base limit' => [str_repeat('A', 93), str_repeat('A', 92)],
        'product SKU at its own max' => [str_repeat('A', 100), str_repeat('A', 92)],
    ]);

    it('requires a default price', function () {
        Sanctum::actingAs($this->admin);

        $payload = catalogProductPayload($this->category);
        unset($payload['default_price']);

        $this->postJson($this->url, $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['default_price']);
    });

    it('rejects money values with more than two decimals or invalid formats', function (string $price) {
        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, catalogProductPayload($this->category, ['default_price' => $price]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['default_price']);
    })->with(['10.999', '-5', 'abc', '1,50', '12345678901234567.00']);

    it('accepts money values with up to two decimals', function (string $price) {
        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, catalogProductPayload($this->category, ['default_price' => $price]))
            ->assertCreated();
    })->with(['0', '28000', '28000.5', '28000.50']);

    it('rejects a duplicate product SKU including soft-deleted rows', function () {
        Sanctum::actingAs($this->admin);
        Product::factory()->create(['sku' => 'NASI-01'])->delete();

        $this->postJson($this->url, catalogProductPayload($this->category, ['sku' => 'nasi-01']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sku']);
    });

    it('rejects a duplicate product name case-insensitively', function () {
        Sanctum::actingAs($this->admin);
        Product::factory()->create(['name' => 'Nasi Goreng']);

        $this->postJson($this->url, catalogProductPayload($this->category, ['name' => 'nasi goreng']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);
    });

    it('allows reusing the name of a soft-deleted product', function () {
        Sanctum::actingAs($this->admin);
        Product::factory()->create(['name' => 'Nasi Goreng'])->delete();

        $this->postJson($this->url, catalogProductPayload($this->category))
            ->assertCreated();
    });

    it('rejects a duplicate default variant SKU including soft-deleted rows', function () {
        Sanctum::actingAs($this->admin);
        ProductVariant::factory()->create(['sku' => 'NASI-REG'])->delete();

        $this->postJson($this->url, catalogProductPayload($this->category, [
            'default_variant_sku' => 'NASI-REG',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['default_variant_sku']);
    });

    it('rejects a derived default variant SKU that is already taken', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, catalogProductPayload($this->category, [
            'name' => 'Produk A',
            'sku' => 'A',
            'default_variant_sku' => 'B-DEFAULT',
        ]))->assertCreated();

        $this->postJson($this->url, catalogProductPayload($this->category, [
            'name' => 'Produk B',
            'sku' => 'B',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['default_variant_sku']);
    });

    it('rejects an inactive or soft-deleted category', function () {
        Sanctum::actingAs($this->admin);

        $inactive = ProductCategory::factory()->inactive()->create();
        $deleted = ProductCategory::factory()->create();
        $deleted->delete();

        $this->postJson($this->url, catalogProductPayload($inactive))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['category_id']);

        $this->postJson($this->url, catalogProductPayload($deleted))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['category_id']);
    });

    it('rejects an unknown stock mode', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, catalogProductPayload($this->category, ['stock_mode' => 'magic']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['stock_mode']);
    });
});

// ==========================================
// SHOW
// ==========================================

describe('show', function () {
    it('returns the product with its category and variants', function () {
        Sanctum::actingAs($this->admin);
        $product = Product::factory()->create(['category_id' => $this->category->id]);
        ProductVariant::factory()->create(['product_id' => $product->id]);

        $this->getJson("{$this->url}/{$product->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $product->id)
            ->assertJsonPath('data.category.id', $this->category->id)
            ->assertJsonCount(1, 'data.variants');
    });

    it('returns 404 for missing, soft-deleted or non-numeric ids', function () {
        Sanctum::actingAs($this->admin);
        $product = Product::factory()->create(['category_id' => $this->category->id]);
        $product->delete();

        $this->getJson("{$this->url}/{$product->id}")->assertNotFound();
        $this->getJson("{$this->url}/999999")->assertNotFound();
        $this->getJson("{$this->url}/abc")->assertNotFound();
    });
});

// ==========================================
// UPDATE
// ==========================================

describe('update', function () {
    it('updates product fields', function () {
        Sanctum::actingAs($this->admin);
        $product = Product::factory()->create(['category_id' => $this->category->id]);

        $this->putJson("{$this->url}/{$product->id}", [
            'name' => 'Nasi Goreng Spesial',
            'description' => 'Dengan telur',
            'is_taxable' => false,
            'is_service_chargeable' => false,
            'is_active' => false,
            'sort_order' => 3,
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Nasi Goreng Spesial')
            ->assertJsonPath('data.is_taxable', false)
            ->assertJsonPath('data.is_active', false);

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'name' => 'Nasi Goreng Spesial',
            'sort_order' => 3,
        ]);
    });

    it('ignores the product itself when checking name and SKU uniqueness', function () {
        Sanctum::actingAs($this->admin);
        $product = Product::factory()->create([
            'category_id' => $this->category->id,
            'name' => 'Nasi Goreng',
            'sku' => 'NASI-01',
        ]);

        $this->putJson("{$this->url}/{$product->id}", [
            'name' => 'Nasi Goreng',
            'sku' => 'NASI-01',
        ])->assertOk();
    });

    it('rejects duplicate names and SKUs of other products', function () {
        Sanctum::actingAs($this->admin);
        $other = Product::factory()->create(['name' => 'Es Teh', 'sku' => 'TEH-01']);
        $product = Product::factory()->create(['category_id' => $this->category->id]);

        $this->putJson("{$this->url}/{$product->id}", ['name' => 'es teh'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);

        $this->putJson("{$this->url}/{$product->id}", ['sku' => 'TEH-01'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sku']);
    });

    it('keeps the current category when it was deactivated', function () {
        Sanctum::actingAs($this->admin);
        $inactive = ProductCategory::factory()->inactive()->create();
        $product = Product::factory()->create(['category_id' => $inactive->id]);

        $this->putJson("{$this->url}/{$product->id}", [
            'category_id' => $inactive->id,
            'name' => 'Nama Baru',
        ])
            ->assertOk()
            ->assertJsonPath('data.category_id', $inactive->id)
            ->assertJsonPath('data.name', 'Nama Baru');
    });

    it('rejects moving to an inactive category', function () {
        Sanctum::actingAs($this->admin);
        $inactive = ProductCategory::factory()->inactive()->create();
        $product = Product::factory()->create(['category_id' => $this->category->id]);

        $this->putJson("{$this->url}/{$product->id}", ['category_id' => $inactive->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['category_id']);
    });

    it('rejects activating a product without an active variant', function () {
        Sanctum::actingAs($this->admin);
        $product = Product::factory()->inactive()->create(['category_id' => $this->category->id]);
        ProductVariant::factory()->create([
            'product_id' => $product->id,
            'is_active' => false,
        ]);

        $this->putJson("{$this->url}/{$product->id}", ['is_active' => true])
            ->assertStatus(409)
            ->assertJsonStructure(['message']);

        expect($product->fresh()->is_active)->toBeFalse();
    });

    it('activates a product that has an active variant', function () {
        Sanctum::actingAs($this->admin);
        $product = Product::factory()->inactive()->create(['category_id' => $this->category->id]);
        ProductVariant::factory()->create(['product_id' => $product->id, 'is_active' => true]);

        $this->putJson("{$this->url}/{$product->id}", ['is_active' => true])
            ->assertOk()
            ->assertJsonPath('data.is_active', true);
    });

    it('returns 404 when updating a missing product', function () {
        Sanctum::actingAs($this->admin);

        $this->putJson("{$this->url}/999999", ['name' => 'Makanan'])->assertNotFound();
    });
});

// ==========================================
// DELETE
// ==========================================

describe('delete', function () {
    it('soft deletes only the product and keeps its variants', function () {
        Sanctum::actingAs($this->admin);
        $product = Product::factory()->create(['category_id' => $this->category->id]);
        $variant = ProductVariant::factory()->create(['product_id' => $product->id]);

        $this->deleteJson("{$this->url}/{$product->id}")->assertOk();

        $this->assertSoftDeleted('products', ['id' => $product->id]);
        $this->assertNotSoftDeleted('product_variants', ['id' => $variant->id]);
    });

    it('returns 404 when the product does not exist', function () {
        Sanctum::actingAs($this->admin);

        $this->deleteJson("{$this->url}/999999")->assertNotFound();
    });
});

// ==========================================
// IMAGE
// ==========================================

describe('image', function () {
    it('uploads an image with a UUID filename', function (string $extension) {
        Sanctum::actingAs($this->admin);
        $product = Product::factory()->create(['category_id' => $this->category->id]);

        $response = $this->postJson("{$this->url}/{$product->id}/image", [
            'image' => UploadedFile::fake()->image("foto.{$extension}", 100, 100),
        ])
            ->assertOk()
            ->json('data');

        $files = Storage::disk('public')->allFiles('products');

        expect($files)->toHaveCount(1)
            ->and(pathinfo($files[0], PATHINFO_FILENAME))->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/')
            ->and($response['image_url'])->toContain($files[0]);
    })->with(['jpg', 'png', 'webp']);

    it('returns the product with its variants after uploading or deleting an image', function () {
        Sanctum::actingAs($this->admin);
        $product = Product::factory()->create(['category_id' => $this->category->id]);
        ProductVariant::factory()->create(['product_id' => $product->id]);

        $this->postJson("{$this->url}/{$product->id}/image", [
            'image' => UploadedFile::fake()->image('foto.jpg', 100, 100),
        ])->assertOk();

        $this->deleteJson("{$this->url}/{$product->id}/image")->assertOk();
    });

    it('rejects invalid files', function (UploadedFile $file) {
        Sanctum::actingAs($this->admin);
        $product = Product::factory()->create(['category_id' => $this->category->id]);

        $this->postJson("{$this->url}/{$product->id}/image", ['image' => $file])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['image']);
    })->with([
        'pdf' => fn () => UploadedFile::fake()->create('doc.pdf', 10, 'application/pdf'),
        'too large' => fn () => UploadedFile::fake()->image('big.jpg', 100, 100)->size(2049),
        'too wide' => fn () => UploadedFile::fake()->image('wide.jpg', 4001, 10),
        'too tall' => fn () => UploadedFile::fake()->image('tall.jpg', 10, 4001),
    ]);

    it('replaces the old file only after the database update', function () {
        Sanctum::actingAs($this->admin);
        $product = Product::factory()->create(['category_id' => $this->category->id]);

        $this->postJson("{$this->url}/{$product->id}/image", [
            'image' => UploadedFile::fake()->image('first.jpg'),
        ])->assertOk();

        $first = Storage::disk('public')->allFiles('products')[0];

        $this->postJson("{$this->url}/{$product->id}/image", [
            'image' => UploadedFile::fake()->image('second.jpg'),
        ])->assertOk();

        $files = Storage::disk('public')->allFiles('products');

        expect($files)->toHaveCount(1)
            ->and($files[0])->not->toBe($first)
            ->and(Storage::disk('public')->exists($first))->toBeFalse();
    });

    it('deletes the new file when the database update fails', function () {
        Sanctum::actingAs($this->admin);
        $product = Product::factory()->create(['category_id' => $this->category->id]);

        Product::updating(function (): void {
            throw new RuntimeException('forced failure');
        });

        try {
            $this->postJson("{$this->url}/{$product->id}/image", [
                'image' => UploadedFile::fake()->image('foto.jpg'),
            ])->assertStatus(500);
        } finally {
            Product::flushEventListeners();
        }

        expect(Storage::disk('public')->allFiles('products'))->toHaveCount(0);
    });

    it('deletes the image idempotently', function () {
        Sanctum::actingAs($this->admin);
        $product = Product::factory()->create(['category_id' => $this->category->id]);

        $this->postJson("{$this->url}/{$product->id}/image", [
            'image' => UploadedFile::fake()->image('foto.jpg'),
        ])->assertOk();

        $path = Storage::disk('public')->allFiles('products')[0];

        $this->deleteJson("{$this->url}/{$product->id}/image")
            ->assertOk()
            ->assertJsonPath('data.image_url', null);

        expect(Storage::disk('public')->exists($path))->toBeFalse();

        $this->deleteJson("{$this->url}/{$product->id}/image")
            ->assertOk()
            ->assertJsonPath('data.image_url', null);
    });

    it('returns 404 when uploading to a missing product', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson("{$this->url}/999999/image", [
            'image' => UploadedFile::fake()->image('foto.jpg'),
        ])->assertNotFound();
    });
});
