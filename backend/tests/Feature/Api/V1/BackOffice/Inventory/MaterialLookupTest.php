<?php

use App\Enums\Role;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create([
        'role' => Role::Admin->value,
        'is_active' => true,
        'username' => 'admin_material_lookup',
    ]);
    $this->inventory = User::factory()->create([
        'role' => Role::Inventory->value,
        'is_active' => true,
        'username' => 'inventory_material_lookup',
    ]);
    assignOutlet($this->inventory);

    $this->category = RawMaterialCategory::factory()->create();
});

describe('material lookup extensions', function () {

    it('finds a material beyond the first page and sorts names deterministically', function () {
        Sanctum::actingAs($this->admin);

        $oldest = RawMaterial::factory()->create([
            'category_id' => $this->category->id,
            'sku' => 'RM-OLD-LEGACY',
            'name' => 'Warisan Lama',
        ]);

        $firstLookupOneId = null;

        for ($i = 1; $i <= 106; $i++) {
            $material = RawMaterial::factory()->create([
                'category_id' => $this->category->id,
                'sku' => sprintf('RM-LOOKUP-%03d', $i),
                'name' => sprintf('Lookup Item %03d', $i),
            ]);

            if ($i === 1) {
                $firstLookupOneId = $material->id;
            }
        }

        // Duplicate name exercises the id ASC tie-breaker.
        $duplicate = RawMaterial::factory()->create([
            'category_id' => $this->category->id,
            'sku' => 'RM-LOOKUP-DUP',
            'name' => 'Lookup Item 001',
        ]);

        // Search reaches the oldest material even though >105 rows exist.
        $this->getJson('/api/v1/backoffice/inventory/materials?search=RM-OLD-LEGACY')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $oldest->id);

        $this->getJson('/api/v1/backoffice/inventory/materials?search=Warisan')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $oldest->id);

        $firstPage = $this->getJson('/api/v1/backoffice/inventory/materials?sort=name_asc&per_page=100')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonCount(100, 'data')
            ->assertJsonPath('meta.total', 108)
            ->assertJsonPath('meta.last_page', 2);

        $names = array_column($firstPage->json('data'), 'name');
        $sortedNames = $names;
        sort($sortedNames);
        expect($names)->toBe($sortedNames);

        $duplicates = collect($firstPage->json('data'))
            ->where('name', 'Lookup Item 001')
            ->pluck('id')
            ->values()
            ->all();
        expect($duplicates)->toBe([$firstLookupOneId, $duplicate->id]);

        $secondPage = $this->getJson('/api/v1/backoffice/inventory/materials?sort=name_asc&per_page=100&page=2')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonCount(8, 'data');

        expect(collect($secondPage->json('data'))->last()['name'])->toBe('Warisan Lama');
    });

    it('escapes LIKE wildcards in search terms', function () {
        Sanctum::actingAs($this->admin);

        $percent = RawMaterial::factory()->create([
            'category_id' => $this->category->id,
            'sku' => 'RM-WILD-PCT',
            'name' => 'Gula 50% Murni',
        ]);
        RawMaterial::factory()->create([
            'category_id' => $this->category->id,
            'sku' => 'RM-WILD-PLAIN',
            'name' => 'Gula 50 Persen',
        ]);

        $underscore = RawMaterial::factory()->create([
            'category_id' => $this->category->id,
            'sku' => 'RM-WILD-UND',
            'name' => 'Bahan ITEM_1',
        ]);
        RawMaterial::factory()->create([
            'category_id' => $this->category->id,
            'sku' => 'RM-WILD-X',
            'name' => 'Bahan ITEMX1',
        ]);

        $backslash = RawMaterial::factory()->create([
            'category_id' => $this->category->id,
            'sku' => 'RM-WILD-BS',
            'name' => 'Diskon 10\\20 Spesial',
        ]);

        $bang = RawMaterial::factory()->create([
            'category_id' => $this->category->id,
            'sku' => 'RM-WILD-BANG',
            'name' => 'Promo! Diskon',
        ]);

        $this->getJson('/api/v1/backoffice/inventory/materials?search='.urlencode('50%'))
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $percent->id);

        $this->getJson('/api/v1/backoffice/inventory/materials?search='.urlencode('ITEM_1'))
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $underscore->id);

        $this->getJson('/api/v1/backoffice/inventory/materials?search='.urlencode('%'))
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $percent->id);

        $this->getJson('/api/v1/backoffice/inventory/materials?search='.urlencode('10\\20'))
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $backslash->id);

        $this->getJson('/api/v1/backoffice/inventory/materials?search='.urlencode('Promo!'))
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $bang->id);
    });

    it('resolves inactive and soft-deleted materials by ids with compact base_unit', function () {
        Sanctum::actingAs($this->admin);

        $unit = Unit::factory()->create([
            'code' => 'KG',
            'name' => 'Kilogram',
            'dimension' => 'mass',
        ]);

        $active = RawMaterial::factory()->create([
            'category_id' => $this->category->id,
            'base_unit_id' => $unit->id,
            'sku' => 'RM-IDS-ACTIVE',
            'name' => 'Aktif',
            'is_active' => true,
        ]);
        $inactive = RawMaterial::factory()->create([
            'category_id' => $this->category->id,
            'base_unit_id' => $unit->id,
            'sku' => 'RM-IDS-INACTIVE',
            'name' => 'Nonaktif',
            'is_active' => false,
        ]);
        $deleted = RawMaterial::factory()->create([
            'category_id' => $this->category->id,
            'base_unit_id' => $unit->id,
            'sku' => 'RM-IDS-DELETED',
            'name' => 'Terhapus',
            'is_active' => true,
        ]);
        $deleted->delete();

        $url = '/api/v1/backoffice/inventory/materials'
            ."?ids[]={$active->id}&ids[]={$inactive->id}&ids[]={$deleted->id}";

        $response = $this->getJson($url)
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonCount(3, 'data');

        $rows = collect($response->json('data'))->keyBy('id');

        expect($rows->keys()->sort()->values()->all())
            ->toBe(collect([$active->id, $inactive->id, $deleted->id])->sort()->values()->all())
            ->and($rows[$active->id]['base_unit'])->toBe(['id' => $unit->id, 'code' => 'KG', 'name' => 'Kilogram'])
            ->and($rows[$active->id]['is_deleted'])->toBeFalse()
            ->and($rows[$inactive->id]['is_active'])->toBeFalse()
            ->and($rows[$inactive->id]['is_deleted'])->toBeFalse()
            ->and($rows[$inactive->id]['base_unit'])->toBe(['id' => $unit->id, 'code' => 'KG', 'name' => 'Kilogram'])
            ->and($rows[$deleted->id]['is_deleted'])->toBeTrue()
            ->and($rows[$deleted->id]['base_unit'])->toBe(['id' => $unit->id, 'code' => 'KG', 'name' => 'Kilogram']);

        // Without ids[] the default list still excludes soft-deleted rows.
        $default = $this->getJson('/api/v1/backoffice/inventory/materials?per_page=100')
            ->assertStatus(Response::HTTP_OK);

        $defaultIds = collect($default->json('data'))->pluck('id')->all();
        expect($defaultIds)->toContain($active->id)
            ->and($defaultIds)->toContain($inactive->id)
            ->and($defaultIds)->not->toContain($deleted->id);
    });

    it('keeps default pagination at 15 and excludes soft-deleted materials', function () {
        Sanctum::actingAs($this->admin);

        $deleted = RawMaterial::factory()->create([
            'category_id' => $this->category->id,
            'sku' => 'RM-PAGE-DELETED',
            'name' => 'Material Terhapus',
        ]);
        $deleted->delete();

        for ($i = 1; $i <= 20; $i++) {
            RawMaterial::factory()->create([
                'category_id' => $this->category->id,
                'sku' => sprintf('RM-PAGE-%03d', $i),
                'name' => sprintf('Material Halaman %03d', $i),
            ]);
        }

        $pageOne = $this->getJson('/api/v1/backoffice/inventory/materials')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonCount(15, 'data')
            ->assertJsonPath('meta.per_page', 15)
            ->assertJsonPath('meta.total', 20);

        expect(collect($pageOne->json('data'))->pluck('id')->all())->not->toContain($deleted->id);

        $pageTwo = $this->getJson('/api/v1/backoffice/inventory/materials?page=2')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonCount(5, 'data');

        expect(collect($pageTwo->json('data'))->pluck('id')->all())->not->toContain($deleted->id);
    });

    it('strips valuation fields for inventory even when resolving by ids', function () {
        Sanctum::actingAs($this->inventory);

        $unit = Unit::factory()->create([
            'code' => 'KG',
            'name' => 'Kilogram',
            'dimension' => 'mass',
        ]);
        $material = RawMaterial::factory()->create([
            'category_id' => $this->category->id,
            'base_unit_id' => $unit->id,
            'sku' => 'RM-IDS-COST',
            'name' => 'Bahan Rahasia Biaya',
        ]);

        seedOutletBalance($material, '10', '2')->update([
            'wac_unit_cost' => '12500',
            'inventory_value' => '125000',
            'needs_cost_baseline' => false,
        ]);

        $this->getJson("/api/v1/backoffice/inventory/materials?ids[]={$material->id}")
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('data.0.base_unit.id', $unit->id)
            ->assertJsonMissingPath('data.0.wac_unit_cost')
            ->assertJsonMissingPath('data.0.inventory_value');

        $this->getJson('/api/v1/backoffice/inventory/materials')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('data.0.base_unit.id', $unit->id)
            ->assertJsonMissingPath('data.0.wac_unit_cost')
            ->assertJsonMissingPath('data.0.inventory_value');
    });

    it('validates ids and sort parameters', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/backoffice/inventory/materials?sort=oldest')
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['sort']);

        $this->getJson('/api/v1/backoffice/inventory/materials?ids=1')
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['ids']);

        $this->getJson('/api/v1/backoffice/inventory/materials?ids[]=abc')
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['ids.0']);

        $this->getJson('/api/v1/backoffice/inventory/materials?'.http_build_query([
            'ids' => range(1, 101),
        ]))
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['ids']);
    });
});
