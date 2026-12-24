<?php

use App\Enums\Role;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function catalogVariantPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Large',
        'sku' => 'NASI-LARGE',
        'default_price' => '30000.00',
    ], $overrides);
}

beforeEach(function () {
    $this->productsUrl = '/api/v1/backoffice/catalog/products';

    $this->admin = User::factory()->create(['role' => Role::Admin->value]);
    $this->manager = assignOutlet(User::factory()->create(['role' => Role::Manager->value]));
    $this->inventory = assignOutlet(User::factory()->create(['role' => Role::Inventory->value]));
    $this->cashier = assignOutlet(User::factory()->create(['role' => Role::Cashier->value]));

    $this->product = Product::factory()->create();
    $this->defaultVariant = ProductVariant::factory()->create([
        'product_id' => $this->product->id,
        'name' => 'Default',
        'sku' => 'NASI-DEFAULT',
        'is_default' => true,
    ]);

    $this->variantsUrl = "{$this->productsUrl}/{$this->product->id}/variants";
});

// ==========================================
// AUTHORIZATION
// ==========================================

describe('authorization', function () {
    it('allows back-office roles to list variants', function (string $role) {
        Sanctum::actingAs($this->{$role});

        $this->getJson($this->variantsUrl)
            ->assertOk()
            ->assertJsonCount(1, 'data');
    })->with(['admin', 'manager', 'inventory']);

    it('forbids cashier from every variant endpoint', function () {
        Sanctum::actingAs($this->cashier);
        $variant = ProductVariant::factory()->nonDefault()->create(['product_id' => $this->product->id]);

        $this->getJson($this->variantsUrl)->assertForbidden();
        $this->postJson($this->variantsUrl, catalogVariantPayload())->assertForbidden();
        $this->putJson("{$this->variantsUrl}/{$variant->id}", ['name' => 'Jumbo'])->assertForbidden();
        $this->deleteJson("{$this->variantsUrl}/{$variant->id}")->assertForbidden();
    });

    it('keeps inventory read-only', function () {
        Sanctum::actingAs($this->inventory);
        $variant = ProductVariant::factory()->nonDefault()->create(['product_id' => $this->product->id]);

        $this->getJson($this->variantsUrl)->assertOk();

        $this->postJson($this->variantsUrl, catalogVariantPayload())->assertForbidden();
        $this->putJson("{$this->variantsUrl}/{$variant->id}", ['name' => 'Jumbo'])->assertForbidden();
        $this->deleteJson("{$this->variantsUrl}/{$variant->id}")->assertForbidden();
    });

    it('lets admin and manager manage variants', function (string $role) {
        Sanctum::actingAs($this->{$role});

        $created = $this->postJson($this->variantsUrl, catalogVariantPayload())
            ->assertCreated()
            ->json('data');

        $this->putJson("{$this->variantsUrl}/{$created['id']}", ['name' => 'Extra Large'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Extra Large');

        $this->deleteJson("{$this->variantsUrl}/{$created['id']}")->assertOk();

        $this->assertSoftDeleted('product_variants', ['id' => $created['id']]);
    })->with(['admin', 'manager']);
});

// ==========================================
// INDEX
// ==========================================

describe('index', function () {
    it('lists live variants of the product in display order', function () {
        Sanctum::actingAs($this->admin);

        $large = ProductVariant::factory()->nonDefault()->create([
            'product_id' => $this->product->id,
            'name' => 'Large',
            'sort_order' => 2,
        ]);
        $regular = ProductVariant::factory()->nonDefault()->create([
            'product_id' => $this->product->id,
            'name' => 'Regular',
            'sort_order' => 1,
        ]);
        ProductVariant::factory()->nonDefault()->create(['product_id' => $this->product->id])->delete();
        ProductVariant::factory()->create();

        $response = $this->getJson($this->variantsUrl)
            ->assertOk()
            ->assertJsonCount(3, 'data');

        expect(collect($response->json('data'))->pluck('id')->all())
            ->toBe([$this->defaultVariant->id, $regular->id, $large->id]);
    });

    it('returns 404 for missing, soft-deleted or non-numeric products', function () {
        Sanctum::actingAs($this->admin);

        $deleted = Product::factory()->create();
        $deleted->delete();

        $this->getJson("{$this->productsUrl}/999999/variants")->assertNotFound();
        $this->getJson("{$this->productsUrl}/{$deleted->id}/variants")->assertNotFound();
        $this->getJson("{$this->productsUrl}/abc/variants")->assertNotFound();
    });
});

// ==========================================
// STORE
// ==========================================

describe('store', function () {
    it('creates a variant with a trimmed name and uppercase SKU', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson($this->variantsUrl, catalogVariantPayload([
            'name' => '  Large  ',
            'sku' => '  nasi-large  ',
        ]))
            ->assertCreated()
            ->assertJsonPath('data.name', 'Large')
            ->assertJsonPath('data.sku', 'NASI-LARGE')
            ->assertJsonPath('data.default_price', '30000.00')
            ->assertJsonPath('data.is_default', false)
            ->assertJsonPath('data.is_active', true);

        $this->assertDatabaseHas('product_variants', [
            'product_id' => $this->product->id,
            'sku' => 'NASI-LARGE',
            'is_default' => false,
        ]);
    });

    it('rejects a duplicate SKU including soft-deleted variants', function () {
        Sanctum::actingAs($this->admin);
        ProductVariant::factory()->nonDefault()->create(['sku' => 'NASI-LARGE'])->delete();

        $this->postJson($this->variantsUrl, catalogVariantPayload(['sku' => 'nasi-large']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sku']);
    });

    it('rejects money values with more than two decimals or invalid formats', function (string $price) {
        Sanctum::actingAs($this->admin);

        $this->postJson($this->variantsUrl, catalogVariantPayload(['default_price' => $price]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['default_price']);
    })->with(['10.999', '-5', 'abc', '1,50', '28000.', '12345678901234567.00']);

    it('accepts money values with up to two decimals', function (string $price) {
        Sanctum::actingAs($this->admin);

        $this->postJson($this->variantsUrl, catalogVariantPayload(['default_price' => $price]))
            ->assertCreated();
    })->with(['0', '28000', '28000.5', '28000.50']);

    it('rejects a second default variant with 409', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson($this->variantsUrl, catalogVariantPayload(['is_default' => true]))
            ->assertStatus(409)
            ->assertJsonStructure(['message']);
    });

    it('makes the first variant of a product its default', function () {
        Sanctum::actingAs($this->admin);
        $bare = Product::factory()->create();

        $this->postJson("{$this->productsUrl}/{$bare->id}/variants", catalogVariantPayload(['is_default' => false]))
            ->assertCreated()
            ->assertJsonPath('data.is_default', true);
    });

    it('rejects creating an inactive first variant as the default', function () {
        Sanctum::actingAs($this->admin);
        $bare = Product::factory()->create();

        $this->postJson("{$this->productsUrl}/{$bare->id}/variants", catalogVariantPayload([
            'is_active' => false,
        ]))
            ->assertStatus(409)
            ->assertJsonStructure(['message']);

        expect($bare->variants()->count())->toBe(0);
    });

    it('returns 404 when the product does not exist', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson("{$this->productsUrl}/999999/variants", catalogVariantPayload())->assertNotFound();
    });
});

// ==========================================
// UPDATE
// ==========================================

describe('update', function () {
    it('updates variant fields', function () {
        Sanctum::actingAs($this->admin);
        $variant = ProductVariant::factory()->nonDefault()->create(['product_id' => $this->product->id]);

        $this->putJson("{$this->variantsUrl}/{$variant->id}", [
            'name' => 'Jumbo',
            'sku' => ' nasi-jumbo ',
            'default_price' => '45000.5',
            'sort_order' => 4,
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Jumbo')
            ->assertJsonPath('data.sku', 'NASI-JUMBO')
            ->assertJsonPath('data.default_price', '45000.50')
            ->assertJsonPath('data.sort_order', 4);
    });

    it('moves the default flag to the target variant', function () {
        Sanctum::actingAs($this->admin);
        $target = ProductVariant::factory()->nonDefault()->create(['product_id' => $this->product->id]);

        $this->putJson("{$this->variantsUrl}/{$target->id}", ['is_default' => true])
            ->assertOk()
            ->assertJsonPath('data.is_default', true);

        expect($this->defaultVariant->fresh()->is_default)->toBeFalse()
            ->and(ProductVariant::query()
                ->where('product_id', $this->product->id)
                ->where('is_default', true)
                ->pluck('id')
                ->all())->toBe([$target->id]);
    });

    it('rejects clearing the default flag without a replacement', function () {
        Sanctum::actingAs($this->admin);

        $this->putJson("{$this->variantsUrl}/{$this->defaultVariant->id}", ['is_default' => false])
            ->assertStatus(409)
            ->assertJsonStructure(['message']);
    });

    it('rejects deactivating the default variant', function () {
        Sanctum::actingAs($this->admin);

        $this->putJson("{$this->variantsUrl}/{$this->defaultVariant->id}", ['is_active' => false])
            ->assertStatus(409);
    });

    it('rejects deactivating the last active variant of an active product', function () {
        Sanctum::actingAs($this->admin);
        $this->defaultVariant->update(['is_active' => false]);
        $onlyActive = ProductVariant::factory()->nonDefault()->create([
            'product_id' => $this->product->id,
            'is_active' => true,
        ]);

        $this->putJson("{$this->variantsUrl}/{$onlyActive->id}", ['is_active' => false])
            ->assertStatus(409);
    });

    it('allows deactivating a variant while another active variant remains', function () {
        Sanctum::actingAs($this->admin);
        $variant = ProductVariant::factory()->nonDefault()->create(['product_id' => $this->product->id]);

        $this->putJson("{$this->variantsUrl}/{$variant->id}", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);
    });

    it('rejects promoting an inactive variant to default', function () {
        Sanctum::actingAs($this->admin);
        $inactive = ProductVariant::factory()->nonDefault()->create([
            'product_id' => $this->product->id,
            'is_active' => false,
        ]);

        $this->putJson("{$this->variantsUrl}/{$inactive->id}", ['is_default' => true])
            ->assertStatus(409)
            ->assertJsonStructure(['message']);

        expect($inactive->fresh()->is_default)->toBeFalse()
            ->and($this->defaultVariant->fresh()->is_default)->toBeTrue();
    });

    it('promotes an inactive variant when the same request activates it', function () {
        Sanctum::actingAs($this->admin);
        $inactive = ProductVariant::factory()->nonDefault()->create([
            'product_id' => $this->product->id,
            'is_active' => false,
        ]);

        $this->putJson("{$this->variantsUrl}/{$inactive->id}", [
            'is_default' => true,
            'is_active' => true,
        ])
            ->assertOk()
            ->assertJsonPath('data.is_default', true)
            ->assertJsonPath('data.is_active', true);
    });

    it('rejects a duplicate SKU including soft-deleted variants and ignores its own SKU', function () {
        Sanctum::actingAs($this->admin);
        ProductVariant::factory()->nonDefault()->create(['sku' => 'OLD-SKU'])->delete();
        $variant = ProductVariant::factory()->nonDefault()->create(['product_id' => $this->product->id]);

        $this->putJson("{$this->variantsUrl}/{$variant->id}", ['sku' => 'old-sku'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sku']);

        $this->putJson("{$this->variantsUrl}/{$variant->id}", ['sku' => $variant->sku])
            ->assertOk();
    });

    it('rejects money values with more than two decimals', function () {
        Sanctum::actingAs($this->admin);
        $variant = ProductVariant::factory()->nonDefault()->create(['product_id' => $this->product->id]);

        $this->putJson("{$this->variantsUrl}/{$variant->id}", ['default_price' => '10.999'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['default_price']);
    });

    it('returns 404 for a variant of another product', function () {
        Sanctum::actingAs($this->admin);
        $foreign = ProductVariant::factory()->create();

        $this->putJson("{$this->variantsUrl}/{$foreign->id}", ['name' => 'Jumbo'])->assertNotFound();
    });

    it('returns 409 instead of 500 when a concurrent default insert wins the race', function () {
        Sanctum::actingAs($this->admin);
        $target = ProductVariant::factory()->nonDefault()->create(['product_id' => $this->product->id]);
        $injected = false;

        // Simulates a concurrent request that commits a default row between
        // the service's read and write: the partial unique index must surface
        // as a tidy 409, never a 500.
        ProductVariant::updating(function (ProductVariant $variant) use (&$injected): void {
            if ($injected || ! $variant->is_default) {
                return;
            }

            $injected = true;

            DB::table('product_variants')->insert([
                'product_id' => $variant->product_id,
                'sku' => 'RACE-'.Str::upper(Str::random(10)),
                'name' => 'Race',
                'default_price' => '1.00',
                'is_default' => true,
                'is_active' => true,
                'sort_order' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        try {
            $this->putJson("{$this->variantsUrl}/{$target->id}", ['is_default' => true])
                ->assertStatus(409)
                ->assertJsonStructure(['message']);
        } finally {
            ProductVariant::flushEventListeners();
        }

        expect(ProductVariant::query()
            ->where('product_id', $this->product->id)
            ->where('is_default', true)
            ->pluck('id')
            ->all())->toBe([$this->defaultVariant->id]);
    });
});

// ==========================================
// DELETE
// ==========================================

describe('delete', function () {
    it('soft deletes a non-default variant', function () {
        Sanctum::actingAs($this->admin);
        $variant = ProductVariant::factory()->nonDefault()->create(['product_id' => $this->product->id]);

        $this->deleteJson("{$this->variantsUrl}/{$variant->id}")->assertOk();

        $this->assertSoftDeleted('product_variants', ['id' => $variant->id]);
    });

    it('rejects deleting the default variant', function () {
        Sanctum::actingAs($this->admin);
        ProductVariant::factory()->nonDefault()->create(['product_id' => $this->product->id]);

        $this->deleteJson("{$this->variantsUrl}/{$this->defaultVariant->id}")
            ->assertStatus(409);
    });

    it('rejects deleting the last variant of an active product', function () {
        Sanctum::actingAs($this->admin);

        $this->deleteJson("{$this->variantsUrl}/{$this->defaultVariant->id}")
            ->assertStatus(409);
    });

    it('rejects deleting the last active variant when an inactive default exists', function () {
        Sanctum::actingAs($this->admin);
        $this->defaultVariant->update(['is_active' => false]);
        $onlyActive = ProductVariant::factory()->nonDefault()->create([
            'product_id' => $this->product->id,
            'is_active' => true,
        ]);

        $this->deleteJson("{$this->variantsUrl}/{$onlyActive->id}")
            ->assertStatus(409)
            ->assertJsonStructure(['message']);

        $this->assertNotSoftDeleted('product_variants', ['id' => $onlyActive->id]);
    });

    it('returns 404 for a variant of another product', function () {
        Sanctum::actingAs($this->admin);
        $foreign = ProductVariant::factory()->create();

        $this->deleteJson("{$this->variantsUrl}/{$foreign->id}")->assertNotFound();
    });
});
