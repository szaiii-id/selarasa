<?php

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\StockMovement;
use App\Models\StockMovementRequest;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create([
        'role' => Role::Admin->value,
        'is_active' => true,
        'username' => 'admin_reversal',
    ]);
    $this->manager = User::factory()->create([
        'role' => Role::Manager->value,
        'is_active' => true,
        'username' => 'manager_reversal',
    ]);
    assignOutlet($this->manager);
    $this->inventory = User::factory()->create([
        'role' => Role::Inventory->value,
        'is_active' => true,
        'username' => 'inventory_reversal',
    ]);
    assignOutlet($this->inventory);
    $this->cashier = User::factory()->create([
        'role' => Role::Cashier->value,
        'is_active' => true,
        'username' => 'cashier_reversal',
    ]);
    assignOutlet($this->cashier);

    $this->category = RawMaterialCategory::factory()->create();
    $this->kg = Unit::firstOrCreate(['code' => 'KG'], ['name' => 'Kilogram', 'dimension' => 'mass']);

    $this->material = RawMaterial::factory()->create([
        'category_id' => $this->category->id,
        'unit' => 'kg',
        'base_unit_id' => $this->kg->id,
        'current_stock' => '10',
        'minimum_stock' => '5',
    ]);

    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();

    $this->balance = OutletIngredient::factory()->create([
        'outlet_id' => $this->outlet->id,
        'raw_material_id' => $this->material->id,
        'stock_qty' => '10',
        'minimum_stock' => '5',
        'wac_unit_cost' => '15000',
        'inventory_value' => '150000',
        'needs_cost_baseline' => false,
    ]);

    Sanctum::actingAs($this->admin);
});

/**
 * Record a movement through the API and return its response payload.
 *
 * @param  array<string, mixed>  $payload
 * @return array<string, mixed>
 */
function recordReversalMovement($test, array $payload): array
{
    return postMovement($test, $payload)
        ->assertStatus(Response::HTTP_CREATED)
        ->json('data');
}

describe('movement reversal', function () {

    it('reverses a purchase and restores stock, value and WAC (AC-07)', function () {
        $purchase = recordReversalMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_qty' => '10',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '150000',
            'reason' => 'Pembelian salah input',
        ]);

        $response = $this->withHeader('Idempotency-Key', 'reverse-key-1')
            ->postJson("/api/v1/backoffice/inventory/movements/{$purchase['id']}/reverse", [
                'reason' => 'Batal beli',
            ])
            ->assertStatus(Response::HTTP_CREATED)
            ->assertJsonPath('data.movement_type', 'REVERSAL')
            ->assertJsonPath('data.reference_movement_id', $purchase['id'])
            ->assertJsonPath('data.qty_delta', '-10.0000')
            ->assertJsonPath('data.balance_before', 20)
            ->assertJsonPath('data.balance_after', 10)
            ->assertJsonPath('data.wac_after', '15000.0000')
            ->assertJsonPath('data.value_after', '150000.0000')
            ->assertJsonPath('meta.wac_recalculated', false);

        expect($response->json('data.user_id'))->toBe($this->admin->id);

        $this->assertDatabaseHas('outlet_ingredients', [
            'id' => $this->balance->id,
            'stock_qty' => '10',
            'wac_unit_cost' => '15000',
            'inventory_value' => '150000',
        ]);

        $this->assertDatabaseHas('raw_materials', [
            'id' => $this->material->id,
            'current_stock' => '10',
        ]);
    });

    it('reverses an outgoing movement and restores the removed value', function () {
        Sanctum::actingAs($this->manager);

        $out = recordReversalMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'OUT',
            'quantity' => '4',
            'reason' => 'Pemakaian salah',
        ]);

        $this->withHeader('Idempotency-Key', 'reverse-key-out')
            ->postJson("/api/v1/backoffice/inventory/movements/{$out['id']}/reverse", [
                'reason' => 'Koreksi pemakaian',
            ])
            ->assertStatus(Response::HTTP_CREATED)
            ->assertJsonPath('data.qty_delta', '4.0000')
            ->assertJsonPath('data.balance_after', 10)
            ->assertJsonPath('data.wac_after', '15000.0000')
            ->assertJsonPath('data.value_after', '150000.0000');

        $this->assertDatabaseHas('outlet_ingredients', [
            'id' => $this->balance->id,
            'stock_qty' => '10',
            'inventory_value' => '150000',
        ]);
    });

    it('recalculates WAC and flags the metadata when later OUT movements exist', function () {
        $purchase = recordReversalMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_qty' => '10',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '160000',
            'reason' => 'Pembelian kedua',
        ]);

        recordReversalMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'OUT',
            'quantity' => '5',
            'reason' => 'Pemakaian setelah beli',
        ]);

        $this->withHeader('Idempotency-Key', 'reverse-key-warn')
            ->postJson("/api/v1/backoffice/inventory/movements/{$purchase['id']}/reverse", [
                'reason' => 'Batal beli mahal',
            ])
            ->assertStatus(Response::HTTP_CREATED)
            ->assertJsonPath('meta.wac_recalculated', true)
            ->assertJsonPath('data.balance_after', 5)
            ->assertJsonPath('data.wac_after', '14500.0000')
            ->assertJsonPath('data.value_after', '72500.0000');

        $this->assertDatabaseHas('outlet_ingredients', [
            'id' => $this->balance->id,
            'stock_qty' => '5',
            'wac_unit_cost' => '14500',
            'inventory_value' => '72500',
        ]);
    });

    it('rejects a second reversal of the same movement with 409', function () {
        $purchase = recordReversalMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_qty' => '5',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '75000',
            'reason' => 'Pembelian',
        ]);

        $this->withHeader('Idempotency-Key', 'reverse-once')
            ->postJson("/api/v1/backoffice/inventory/movements/{$purchase['id']}/reverse", [
                'reason' => 'Reversal pertama',
            ])
            ->assertStatus(Response::HTTP_CREATED);

        $this->withHeader('Idempotency-Key', 'reverse-twice')
            ->postJson("/api/v1/backoffice/inventory/movements/{$purchase['id']}/reverse", [
                'reason' => 'Reversal kedua',
            ])
            ->assertStatus(Response::HTTP_CONFLICT);

        expect(StockMovement::query()->where('movement_type', 'REVERSAL')->count())->toBe(1);
    });

    it('refuses to reverse a reversal with 422', function () {
        $purchase = recordReversalMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_qty' => '5',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '75000',
            'reason' => 'Pembelian',
        ]);

        $reversal = $this->withHeader('Idempotency-Key', 'reverse-origin')
            ->postJson("/api/v1/backoffice/inventory/movements/{$purchase['id']}/reverse", [
                'reason' => 'Reversal asli',
            ])
            ->assertStatus(Response::HTTP_CREATED)
            ->json('data');

        $this->withHeader('Idempotency-Key', 'reverse-the-reversal')
            ->postJson("/api/v1/backoffice/inventory/movements/{$reversal['id']}/reverse", [
                'reason' => 'Tidak boleh',
            ])
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);

        expect(StockMovement::query()->where('movement_type', 'REVERSAL')->count())->toBe(1);
    });

    it('rejects a reversal that would make stock negative with 422', function () {
        $purchase = recordReversalMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_qty' => '10',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '150000',
            'reason' => 'Pembelian',
        ]);

        recordReversalMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'OUT',
            'quantity' => '15',
            'reason' => 'Pemakaian besar',
        ]);

        $this->withHeader('Idempotency-Key', 'reverse-negative')
            ->postJson("/api/v1/backoffice/inventory/movements/{$purchase['id']}/reverse", [
                'reason' => 'Batal beli',
            ])
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);

        expect(StockMovement::query()->where('movement_type', 'REVERSAL')->count())->toBe(0);

        $this->assertDatabaseHas('outlet_ingredients', [
            'id' => $this->balance->id,
            'stock_qty' => '5',
        ]);
    });

    it('forbids the inventory role and cashiers from reversing', function () {
        $purchase = recordReversalMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_qty' => '5',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '75000',
            'reason' => 'Pembelian',
        ]);

        Sanctum::actingAs($this->inventory);

        $this->withHeader('Idempotency-Key', 'reverse-inventory')
            ->postJson("/api/v1/backoffice/inventory/movements/{$purchase['id']}/reverse", [
                'reason' => 'Coba-coba',
            ])
            ->assertStatus(Response::HTTP_FORBIDDEN);

        Sanctum::actingAs($this->cashier);

        $this->withHeader('Idempotency-Key', 'reverse-cashier')
            ->postJson("/api/v1/backoffice/inventory/movements/{$purchase['id']}/reverse", [
                'reason' => 'Coba-coba',
            ])
            ->assertStatus(Response::HTTP_FORBIDDEN);
    });

    it('requires a reason', function () {
        $purchase = recordReversalMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_qty' => '5',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '75000',
            'reason' => 'Pembelian',
        ]);

        $this->withHeader('Idempotency-Key', 'reverse-no-reason')
            ->postJson("/api/v1/backoffice/inventory/movements/{$purchase['id']}/reverse", [])
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['reason']);
    });

    it('requires an Idempotency-Key header', function () {
        $purchase = recordReversalMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_qty' => '5',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '75000',
            'reason' => 'Pembelian',
        ]);

        $this->postJson("/api/v1/backoffice/inventory/movements/{$purchase['id']}/reverse", [
            'reason' => 'Tanpa key',
        ])
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['idempotency_key']);
    });

    it('replays a reversal for the same key and payload', function () {
        $purchase = recordReversalMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_qty' => '5',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '75000',
            'reason' => 'Pembelian',
        ]);

        $first = $this->withHeader('Idempotency-Key', 'reverse-replay')
            ->postJson("/api/v1/backoffice/inventory/movements/{$purchase['id']}/reverse", [
                'reason' => 'Batal beli',
            ])
            ->assertStatus(Response::HTTP_CREATED);

        $second = $this->withHeader('Idempotency-Key', 'reverse-replay')
            ->postJson("/api/v1/backoffice/inventory/movements/{$purchase['id']}/reverse", [
                'reason' => 'Batal beli',
            ])
            ->assertStatus(Response::HTTP_CREATED)
            ->assertHeader('Idempotent-Replay', 'true');

        expect($second->json('data.id'))->toBe($first->json('data.id'))
            ->and(StockMovement::query()->where('movement_type', 'REVERSAL')->count())->toBe(1)
            ->and($this->balance->fresh()->stock_qty)->toBe('10.0000');
    });

    it('rejects the same key with a different reversal payload', function () {
        $purchase = recordReversalMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_qty' => '5',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '75000',
            'reason' => 'Pembelian',
        ]);

        $this->withHeader('Idempotency-Key', 'reverse-conflict')
            ->postJson("/api/v1/backoffice/inventory/movements/{$purchase['id']}/reverse", [
                'reason' => 'Alasan pertama',
            ])
            ->assertStatus(Response::HTTP_CREATED);

        $this->withHeader('Idempotency-Key', 'reverse-conflict')
            ->postJson("/api/v1/backoffice/inventory/movements/{$purchase['id']}/reverse", [
                'reason' => 'Alasan berbeda',
            ])
            ->assertStatus(Response::HTTP_CONFLICT);
    });

    it('keeps the original movement untouched', function () {
        $purchase = recordReversalMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_qty' => '5',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '75000',
            'reason' => 'Pembelian',
        ]);

        $before = DB::table('stock_movements')->where('id', $purchase['id'])->first();

        $this->withHeader('Idempotency-Key', 'reverse-untouched')
            ->postJson("/api/v1/backoffice/inventory/movements/{$purchase['id']}/reverse", [
                'reason' => 'Batal beli',
            ])
            ->assertStatus(Response::HTTP_CREATED);

        $after = DB::table('stock_movements')->where('id', $purchase['id'])->first();

        expect((array) $after)->toBe((array) $before);
    });

    it('values the reversal of an unvalued legacy movement at the current WAC', function () {
        $legacy = StockMovement::factory()->create([
            'raw_material_id' => $this->material->id,
            'outlet_id' => $this->outlet->id,
            'movement_type' => 'IN',
            'quantity' => '5',
            'qty_delta' => '5',
            'balance_before' => '5',
            'balance_after' => '10',
            'value_delta' => null,
            'wac_before' => null,
            'wac_after' => null,
        ]);

        $this->withHeader('Idempotency-Key', 'reverse-legacy')
            ->postJson("/api/v1/backoffice/inventory/movements/{$legacy->id}/reverse", [
                'reason' => 'Koreksi data lama',
            ])
            ->assertStatus(Response::HTTP_CREATED)
            ->assertJsonPath('data.qty_delta', '-5.0000')
            ->assertJsonPath('data.value_delta', '-75000.0000')
            ->assertJsonPath('data.wac_after', '15000.0000');

        $this->assertDatabaseHas('outlet_ingredients', [
            'id' => $this->balance->id,
            'stock_qty' => '5',
            'wac_unit_cost' => '15000',
            'inventory_value' => '75000',
        ]);
    });

    it('rejects an idempotency key already used by a pending request', function () {
        StockMovementRequest::factory()->create([
            'outlet_id' => $this->outlet->id,
            'raw_material_id' => $this->material->id,
            'idempotency_key' => 'pending-key',
        ]);

        $purchase = recordReversalMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_qty' => '5',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '75000',
            'reason' => 'Pembelian',
        ]);

        $this->withHeader('Idempotency-Key', 'pending-key')
            ->postJson("/api/v1/backoffice/inventory/movements/{$purchase['id']}/reverse", [
                'reason' => 'Batal beli',
            ])
            ->assertStatus(Response::HTTP_CONFLICT);
    });
});
