<?php

use App\Enums\Role;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->url = '/api/v1/backoffice/catalog/product-categories';

    $this->admin = User::factory()->create(['role' => Role::Admin->value]);
    $this->manager = assignOutlet(User::factory()->create(['role' => Role::Manager->value]));
    $this->inventory = assignOutlet(User::factory()->create(['role' => Role::Inventory->value]));
    $this->cashier = assignOutlet(User::factory()->create(['role' => Role::Cashier->value]));
});

// ==========================================
// AUTHORIZATION
// ==========================================

describe('authorization', function () {
    it('allows back-office roles to list and view categories', function (string $role) {
        Sanctum::actingAs($this->{$role});
        $category = ProductCategory::factory()->create();

        $this->getJson($this->url)
            ->assertOk()
            ->assertJsonStructure(['data', 'meta']);

        $this->getJson("{$this->url}/{$category->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $category->id);
    })->with(['admin', 'manager', 'inventory']);

    it('forbids cashier from every category endpoint', function () {
        Sanctum::actingAs($this->cashier);
        $category = ProductCategory::factory()->create();

        $this->getJson($this->url)->assertForbidden();
        $this->getJson("{$this->url}/{$category->id}")->assertForbidden();
        $this->postJson($this->url, ['name' => 'Makanan'])->assertForbidden();
        $this->putJson("{$this->url}/{$category->id}", ['name' => 'Makanan'])->assertForbidden();
        $this->deleteJson("{$this->url}/{$category->id}")->assertForbidden();
    });

    it('keeps inventory read-only', function () {
        Sanctum::actingAs($this->inventory);
        $category = ProductCategory::factory()->create();

        $this->getJson($this->url)->assertOk();
        $this->getJson("{$this->url}/{$category->id}")->assertOk();

        $this->postJson($this->url, ['name' => 'Makanan'])->assertForbidden();
        $this->putJson("{$this->url}/{$category->id}", ['name' => 'Makanan'])->assertForbidden();
        $this->deleteJson("{$this->url}/{$category->id}")->assertForbidden();
    });

    it('lets admin and manager manage categories', function (string $role) {
        Sanctum::actingAs($this->{$role});

        $created = $this->postJson($this->url, ['name' => 'Makanan', 'sort_order' => 2])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Makanan')
            ->json('data');

        $this->putJson("{$this->url}/{$created['id']}", ['name' => 'Makanan Berat'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Makanan Berat');

        $this->deleteJson("{$this->url}/{$created['id']}")->assertOk();

        $this->assertSoftDeleted('product_categories', ['id' => $created['id']]);
    })->with(['admin', 'manager']);
});

// ==========================================
// INDEX
// ==========================================

describe('index', function () {
    it('returns every category without pagination when all=true', function () {
        Sanctum::actingAs($this->admin);
        ProductCategory::factory()->count(20)->create();

        $response = $this->getJson("{$this->url}?all=true")->assertOk();

        expect($response->json('data'))->toHaveCount(20)
            ->and($response->json('meta'))->toBeNull();

        $this->getJson($this->url)
            ->assertOk()
            ->assertJsonCount(15, 'data')
            ->assertJsonPath('meta.total', 20);
    });

    it('filters by search, parent and active state', function () {
        Sanctum::actingAs($this->admin);
        $root = ProductCategory::factory()->create(['name' => 'Makanan']);
        $child = ProductCategory::factory()->create(['name' => 'Makanan Ringan', 'parent_id' => $root->id]);
        ProductCategory::factory()->inactive()->create(['name' => 'Minuman']);

        $this->getJson("{$this->url}?search=Ringan")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $child->id);

        $this->getJson("{$this->url}?parent_id={$root->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $child->id);

        $this->getJson("{$this->url}?is_active=false")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Minuman');
    });

    it('validates index filters', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson($this->url.'?all=maybe')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['all']);

        $this->getJson($this->url.'?parent_id=999999')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['parent_id']);
    });
});

// ==========================================
// SHOW
// ==========================================

describe('show', function () {
    it('returns 404 for missing, soft-deleted or non-numeric ids', function () {
        Sanctum::actingAs($this->admin);
        $category = ProductCategory::factory()->create();
        $category->delete();

        $this->getJson("{$this->url}/{$category->id}")->assertNotFound();
        $this->getJson("{$this->url}/999999")->assertNotFound();
        $this->getJson("{$this->url}/abc")->assertNotFound();
    });
});

// ==========================================
// SLUG
// ==========================================

describe('slug', function () {
    it('generates a unique slug from the name', function () {
        Sanctum::actingAs($this->admin);

        $first = $this->postJson($this->url, ['name' => 'Makanan Utama'])
            ->assertCreated()
            ->assertJsonPath('data.slug', 'makanan-utama')
            ->json('data');

        $this->postJson($this->url, ['name' => 'Makanan Utama'])
            ->assertCreated()
            ->assertJsonPath('data.slug', 'makanan-utama-2');

        ProductCategory::query()->findOrFail($first['id'])->delete();

        $this->postJson($this->url, ['name' => 'Makanan Utama'])
            ->assertCreated()
            ->assertJsonPath('data.slug', 'makanan-utama-3');
    });

    it('trims the name before generating the slug', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, ['name' => '  Minuman  '])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Minuman')
            ->assertJsonPath('data.slug', 'minuman');
    });
});

// ==========================================
// HIERARCHY
// ==========================================

describe('hierarchy', function () {
    it('rejects a third level', function () {
        Sanctum::actingAs($this->admin);
        $root = ProductCategory::factory()->create();
        $child = ProductCategory::factory()->create(['parent_id' => $root->id]);

        $this->postJson($this->url, ['name' => 'Level 3', 'parent_id' => $child->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['parent_id']);
    });

    it('rejects a category as its own parent', function () {
        Sanctum::actingAs($this->admin);
        $category = ProductCategory::factory()->create();

        $this->putJson("{$this->url}/{$category->id}", [
            'name' => $category->name,
            'parent_id' => $category->id,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['parent_id']);
    });

    it('rejects putting a parent under its own descendant', function () {
        Sanctum::actingAs($this->admin);
        $root = ProductCategory::factory()->create();
        $child = ProductCategory::factory()->create(['parent_id' => $root->id]);

        $this->putJson("{$this->url}/{$root->id}", [
            'name' => $root->name,
            'parent_id' => $child->id,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['parent_id']);
    });

    it('rejects moving a category that has children under another parent', function () {
        Sanctum::actingAs($this->admin);
        $root = ProductCategory::factory()->create();
        ProductCategory::factory()->create(['parent_id' => $root->id]);
        $otherRoot = ProductCategory::factory()->create();

        $this->putJson("{$this->url}/{$root->id}", [
            'name' => $root->name,
            'parent_id' => $otherRoot->id,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['parent_id']);
    });

    it('rejects a soft-deleted parent', function () {
        Sanctum::actingAs($this->admin);
        $parent = ProductCategory::factory()->create();
        $parent->delete();

        $this->postJson($this->url, ['name' => 'Minuman', 'parent_id' => $parent->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['parent_id']);
    });

    it('allows moving a childless category under a root and back', function () {
        Sanctum::actingAs($this->admin);
        $root = ProductCategory::factory()->create();
        $category = ProductCategory::factory()->create();

        $this->putJson("{$this->url}/{$category->id}", [
            'name' => $category->name,
            'parent_id' => $root->id,
        ])
            ->assertOk()
            ->assertJsonPath('data.parent_id', $root->id);

        $this->putJson("{$this->url}/{$category->id}", [
            'name' => $category->name,
            'parent_id' => null,
        ])
            ->assertOk()
            ->assertJsonPath('data.parent_id', null);
    });
});

// ==========================================
// DELETE
// ==========================================

describe('delete', function () {
    it('returns 409 when the category still has subcategories', function () {
        Sanctum::actingAs($this->admin);
        $parent = ProductCategory::factory()->create();
        ProductCategory::factory()->create(['parent_id' => $parent->id]);

        $this->deleteJson("{$this->url}/{$parent->id}")
            ->assertStatus(Response::HTTP_CONFLICT);

        $this->assertNotSoftDeleted('product_categories', ['id' => $parent->id]);
    });

    it('returns 409 when products still use the category', function () {
        Sanctum::actingAs($this->admin);
        $category = ProductCategory::factory()->create();
        Product::factory()->create(['category_id' => $category->id]);

        $this->deleteJson("{$this->url}/{$category->id}")
            ->assertStatus(Response::HTTP_CONFLICT)
            ->assertJsonStructure(['message']);

        $this->assertNotSoftDeleted('product_categories', ['id' => $category->id]);
    });

    it('returns 404 when the category does not exist', function () {
        Sanctum::actingAs($this->admin);

        $this->deleteJson("{$this->url}/999999")->assertNotFound();
    });
});

// ==========================================
// VALIDATION
// ==========================================

describe('validation', function () {
    it('requires a valid name', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);

        $this->postJson($this->url, ['name' => str_repeat('a', 101)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);
    });

    it('returns 404 when updating a missing category', function () {
        Sanctum::actingAs($this->admin);

        $this->putJson("{$this->url}/999999", ['name' => 'Makanan'])->assertNotFound();
    });
});
