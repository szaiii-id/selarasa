<?php

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

/**
 * B-2: the inventory role must never receive WAC figures, on any endpoint.
 */
beforeEach(function () {
    $this->admin = User::factory()->create([
        'role' => Role::Admin->value,
        'is_active' => true,
        'username' => 'admin_wac_visibility',
    ]);
    $this->inventory = User::factory()->create([
        'role' => Role::Inventory->value,
        'is_active' => true,
        'username' => 'inventory_wac_visibility',
    ]);
    assignOutlet($this->inventory);

    $this->category = RawMaterialCategory::factory()->create();

    $this->material = RawMaterial::factory()->create([
        'category_id' => $this->category->id,
        'sku' => 'RM-WAC-VIS-001',
        'name' => 'Beras WAC',
        'unit' => 'kg',
        'current_stock' => '10',
        'minimum_stock' => '5',
    ]);

    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();

    OutletIngredient::factory()->create([
        'outlet_id' => $this->outlet->id,
        'raw_material_id' => $this->material->id,
        'stock_qty' => '10',
        'minimum_stock' => '5',
        'wac_unit_cost' => '15000',
        'inventory_value' => '150000',
        'needs_cost_baseline' => false,
    ]);

    $this->movement = StockMovement::factory()->create([
        'raw_material_id' => $this->material->id,
        'user_id' => $this->admin->id,
        'outlet_id' => $this->outlet->id,
        'movement_type' => 'PURCHASE_IN',
        'unit_cost_snapshot' => '15000',
        'wac_before' => '15000',
        'wac_after' => '16000',
        'value_before' => '150000',
        'value_delta' => '10000',
        'value_after' => '160000',
    ]);
});

describe('WAC visibility for the inventory role', function () {

    it('omits the WAC from the material list and detail', function () {
        Sanctum::actingAs($this->inventory);

        $this->getJson('/api/v1/backoffice/inventory/materials')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonMissingPath('data.0.wac_unit_cost')
            ->assertJsonMissingPath('data.0.inventory_value')
            ->assertJsonPath('data.0.current_stock', 10);

        $this->getJson("/api/v1/backoffice/inventory/materials/{$this->material->id}")
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonMissingPath('data.wac_unit_cost')
            ->assertJsonMissingPath('data.inventory_value')
            ->assertJsonPath('data.current_stock', 10);
    });

    it('omits the cost trail from the movement list', function () {
        Sanctum::actingAs($this->inventory);

        $this->getJson('/api/v1/backoffice/inventory/movements')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonMissingPath('data.0.unit_cost_snapshot')
            ->assertJsonMissingPath('data.0.wac_before')
            ->assertJsonMissingPath('data.0.wac_after')
            ->assertJsonMissingPath('data.0.value_before')
            ->assertJsonMissingPath('data.0.value_delta')
            ->assertJsonMissingPath('data.0.value_after');
    });

    it('omits the WAC trail from the preview but keeps variance and approval flags', function () {
        Sanctum::actingAs($this->inventory);

        $response = $this->postJson('/api/v1/backoffice/inventory/movements/preview', [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_qty' => '1',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '30000',
            'reason' => 'Preview WAC visibility',
        ])
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonMissingPath('data.wac_before')
            ->assertJsonMissingPath('data.wac_after')
            ->assertJsonMissingPath('data.unit_cost')
            ->assertJsonMissingPath('data.gross_total_cost')
            ->assertJsonMissingPath('data.discount_amount')
            ->assertJsonMissingPath('data.allocated_extra_cost')
            ->assertJsonMissingPath('data.net_total_cost')
            ->assertJsonMissingPath('data.cost_source')
            ->assertJsonMissingPath('data.value_before')
            ->assertJsonMissingPath('data.value_delta')
            ->assertJsonMissingPath('data.value_after')
            ->assertJsonPath('data.requires_approval', true)
            ->assertJsonPath('data.variance_percent', '100.00');

        $preview = $response->json('data');
        foreach ([
            'wac_before', 'wac_after', 'unit_cost', 'gross_total_cost',
            'discount_amount', 'allocated_extra_cost', 'net_total_cost',
            'cost_source', 'value_before', 'value_delta', 'value_after',
        ] as $field) {
            expect($preview)->not->toHaveKey($field);
        }
        expect($preview)->toHaveKey('stock_before')
            ->and($preview)->toHaveKey('stock_after')
            ->and($preview)->toHaveKey('requires_approval')
            ->and($preview)->toHaveKey('variance_percent');
    });

    it('omits the cost trail from a committed movement', function () {
        Sanctum::actingAs($this->inventory);

        $this->withHeader('Idempotency-Key', 'wac-visibility-commit')
            ->postJson('/api/v1/backoffice/inventory/movements', [
                'raw_material_id' => $this->material->id,
                'movement_type' => 'OUT',
                'quantity' => '1',
                'reason' => 'Pemakaian dapur',
            ])
            ->assertStatus(Response::HTTP_CREATED)
            ->assertJsonMissingPath('data.unit_cost_snapshot')
            ->assertJsonMissingPath('data.wac_before')
            ->assertJsonMissingPath('data.wac_after')
            ->assertJsonMissingPath('data.value_before')
            ->assertJsonMissingPath('data.value_delta')
            ->assertJsonMissingPath('data.value_after');
    });

    it('omits the cost trail from a pending approval response', function () {
        Sanctum::actingAs($this->inventory);

        $this->withHeader('Idempotency-Key', 'wac-visibility-pending')
            ->postJson('/api/v1/backoffice/inventory/movements', [
                'raw_material_id' => $this->material->id,
                'movement_type' => 'PURCHASE_IN',
                'input_qty' => '1',
                'cost_input_mode' => 'total',
                'gross_total_cost' => '30000',
                'reason' => 'Pembelian harga melonjak',
            ])
            ->assertStatus(Response::HTTP_ACCEPTED)
            ->assertJsonMissingPath('data.unit_cost_snapshot')
            ->assertJsonMissingPath('data.wac_before')
            ->assertJsonPath('data.variance_percent', '100.00');
    });

    it('still shows the WAC to admin and manager', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/backoffice/inventory/materials')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('data.0.wac_unit_cost', '15000.0000')
            ->assertJsonPath('data.0.inventory_value', '150000.0000');

        $this->getJson('/api/v1/backoffice/inventory/movements')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('data.0.unit_cost_snapshot', '15000.0000')
            ->assertJsonPath('data.0.wac_before', '15000.0000')
            ->assertJsonPath('data.0.wac_after', '16000.0000');
    });
});
