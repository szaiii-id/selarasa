<?php

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\UnitConversion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create([
        'role' => Role::Admin->value,
        'is_active' => true,
        'username' => 'admin_costing',
    ]);
    $this->cashier = User::factory()->create([
        'role' => Role::Cashier->value,
        'is_active' => true,
        'username' => 'cashier_costing',
    ]);
    assignOutlet($this->cashier);

    $this->category = RawMaterialCategory::factory()->create();

    $this->kg = Unit::firstOrCreate(['code' => 'KG'], ['name' => 'Kilogram', 'dimension' => 'mass']);
    $this->gram = Unit::firstOrCreate(['code' => 'G'], ['name' => 'Gram', 'dimension' => 'mass']);
    $this->pcs = Unit::firstOrCreate(['code' => 'PCS'], ['name' => 'Pieces', 'dimension' => 'count']);

    UnitConversion::create([
        'from_unit_id' => $this->kg->id,
        'to_unit_id' => $this->gram->id,
        'multiplier' => '1000',
        'is_active' => true,
    ]);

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
});

describe('movement preview', function () {

    it('previews a purchase with conversion, balance, WAC and valuation', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements/preview', [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_unit_id' => $this->gram->id,
            'input_qty' => '500',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '7500',
            'reason' => 'Preview pembelian',
        ])
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('data.conversion_factor', '0.001')
            ->assertJsonPath('data.qty_delta', '0.5000')
            ->assertJsonPath('data.stock_before', '10.0000')
            ->assertJsonPath('data.stock_after', '10.5000')
            ->assertJsonPath('data.unit_cost', '15000.0000')
            ->assertJsonPath('data.wac_before', '15000.0000')
            ->assertJsonPath('data.wac_after', '15000.0000')
            ->assertJsonPath('data.value_before', '150000.0000')
            ->assertJsonPath('data.value_after', '157500.0000')
            ->assertJsonPath('data.requires_approval', false)
            ->assertJsonPath('data.variance_percent', '0.00');
    });

    it('does not write anything', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements/preview', [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_qty' => '1',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '15000',
            'reason' => 'Preview only',
        ])->assertStatus(Response::HTTP_OK);

        expect(StockMovement::query()->count())->toBe(0)
            ->and($this->balance->fresh()->stock_qty)->toBe('10.0000')
            ->and($this->material->fresh()->current_stock)->toBe('10.0000');
    });

    it('hides the valuation and WAC trail from the inventory role', function () {
        $inventory = User::factory()->create([
            'role' => Role::Inventory->value,
            'is_active' => true,
            'username' => 'inventory_costing',
        ]);
        assignOutlet($inventory);

        Sanctum::actingAs($inventory);

        $response = $this->postJson('/api/v1/backoffice/inventory/movements/preview', [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_unit_id' => $this->gram->id,
            'input_qty' => '500',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '7500',
            'reason' => 'Preview inventory',
        ])
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('data.stock_before', '10.0000')
            ->assertJsonPath('data.stock_after', '10.5000')
            ->assertJsonPath('data.requires_approval', false)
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
            ->assertJsonMissingPath('data.value_after');

        $preview = $response->json('data');

        expect($preview)->not->toHaveKey('wac_before')
            ->and($preview)->not->toHaveKey('wac_after')
            ->and($preview)->not->toHaveKey('unit_cost')
            ->and($preview)->not->toHaveKey('gross_total_cost')
            ->and($preview)->not->toHaveKey('discount_amount')
            ->and($preview)->not->toHaveKey('allocated_extra_cost')
            ->and($preview)->not->toHaveKey('net_total_cost')
            ->and($preview)->not->toHaveKey('cost_source')
            ->and($preview)->not->toHaveKey('value_before')
            ->and($preview)->not->toHaveKey('value_delta')
            ->and($preview)->not->toHaveKey('value_after');
    });

    it('flags a price far above the current WAC as requiring approval', function () {
        Sanctum::actingAs($this->admin);

        // 0.5 KG for 15.000 = 30.000/KG against a WAC of 15.000 = +100%.
        $this->postJson('/api/v1/backoffice/inventory/movements/preview', [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_unit_id' => $this->gram->id,
            'input_qty' => '500',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '15000',
            'reason' => 'Harga melonjak',
        ])
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('data.requires_approval', true)
            ->assertJsonPath('data.variance_percent', '100.00');
    });

    it('flags a price far below the current WAC as requiring approval', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements/preview', [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_qty' => '1',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '10000',
            'reason' => 'Harga turun drastis',
        ])
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('data.requires_approval', true)
            ->assertJsonPath('data.variance_percent', '-33.33');
    });

    it('has no variance when there is no WAC baseline', function () {
        Sanctum::actingAs($this->admin);

        $this->balance->update([
            'stock_qty' => '0',
            'wac_unit_cost' => '0',
            'inventory_value' => '0',
            'needs_cost_baseline' => true,
        ]);

        $this->postJson('/api/v1/backoffice/inventory/movements/preview', [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_qty' => '1',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '10000',
            'reason' => 'Belum ada baseline',
        ])
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('data.requires_approval', false)
            ->assertJsonPath('data.variance_percent', null);
    });

    it('previews outgoing movements at the current WAC', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements/preview', [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'OUT',
            'quantity' => '4',
            'reason' => 'Pemakaian',
        ])
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('data.qty_delta', '-4.0000')
            ->assertJsonPath('data.stock_after', '6.0000')
            ->assertJsonPath('data.unit_cost', '15000.0000')
            ->assertJsonPath('data.wac_after', '15000.0000')
            ->assertJsonPath('data.value_after', '90000.0000')
            ->assertJsonPath('data.requires_approval', false)
            ->assertJsonPath('data.variance_percent', null);
    });

    it('rejects a unit that has no conversion path to the base unit', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements/preview', [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_unit_id' => $this->pcs->id,
            'input_qty' => '1',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '1000',
            'reason' => 'Satuan salah',
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);
    });

    it('forbids cashiers from previewing', function () {
        Sanctum::actingAs($this->cashier);

        $this->postJson('/api/v1/backoffice/inventory/movements/preview', [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_qty' => '1',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '15000',
            'reason' => 'Tidak boleh',
        ])->assertStatus(Response::HTTP_FORBIDDEN);
    });
});

describe('movement costing', function () {

    it('records a purchase with WAC snapshots and dual-writes the stock', function () {
        Sanctum::actingAs($this->admin);

        postMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_qty' => '10',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '150000',
            'reason' => 'Pembelian beras',
        ])
            ->assertStatus(Response::HTTP_CREATED)
            ->assertJsonPath('data.movement_type', 'PURCHASE_IN')
            ->assertJsonPath('data.qty_delta', '10.0000')
            ->assertJsonPath('data.net_total_cost', '150000.00')
            ->assertJsonPath('data.unit_cost_snapshot', '15000.0000')
            ->assertJsonPath('data.wac_before', '15000.0000')
            ->assertJsonPath('data.wac_after', '15000.0000')
            ->assertJsonPath('data.value_before', '150000.0000')
            ->assertJsonPath('data.value_delta', '150000.0000')
            ->assertJsonPath('data.value_after', '300000.0000');

        $this->assertDatabaseHas('outlet_ingredients', [
            'id' => $this->balance->id,
            'stock_qty' => '20',
            'wac_unit_cost' => '15000',
            'inventory_value' => '300000',
        ]);

        $this->assertDatabaseHas('raw_materials', [
            'id' => $this->material->id,
            'current_stock' => '20',
        ]);
    });

    it('uses WAC for outgoing movements and keeps it unchanged', function () {
        Sanctum::actingAs($this->admin);

        postMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'OUT',
            'quantity' => '4',
            'reason' => 'Pemakaian',
        ])
            ->assertStatus(Response::HTTP_CREATED)
            ->assertJsonPath('data.movement_type', 'OUT')
            ->assertJsonPath('data.qty_delta', '-4.0000')
            ->assertJsonPath('data.wac_after', '15000.0000')
            ->assertJsonPath('data.value_after', '90000.0000');

        $this->assertDatabaseHas('outlet_ingredients', [
            'id' => $this->balance->id,
            'stock_qty' => '6',
            'wac_unit_cost' => '15000',
            'inventory_value' => '90000',
        ]);
    });

    it('forces the value to zero when stock drains to zero', function () {
        Sanctum::actingAs($this->admin);

        $this->balance->update(['inventory_value' => '100000.0001', 'wac_unit_cost' => '10000']);

        postMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'MANUAL_OUT',
            'input_qty' => '10',
            'reason' => 'Stok habis',
        ])
            ->assertStatus(Response::HTTP_CREATED)
            ->assertJsonPath('data.value_after', '0.0000');

        $this->assertDatabaseHas('outlet_ingredients', [
            'id' => $this->balance->id,
            'stock_qty' => '0',
            'inventory_value' => '0',
        ]);
    });

    it('applies discount and allocated extra cost to the net cost', function () {
        Sanctum::actingAs($this->admin);

        $this->balance->update(['stock_qty' => '0', 'wac_unit_cost' => '0', 'inventory_value' => '0']);
        $this->material->update(['current_stock' => '0']);

        postMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_qty' => '10',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '100000',
            'discount_amount' => '5000',
            'allocated_extra_cost' => '2000',
            'reason' => 'Pembelian dengan diskon dan ongkir',
        ])
            ->assertStatus(Response::HTTP_CREATED)
            ->assertJsonPath('data.net_total_cost', '97000.00')
            ->assertJsonPath('data.unit_cost_snapshot', '9700.0000')
            ->assertJsonPath('data.wac_after', '9700.0000');

        $this->assertDatabaseHas('outlet_ingredients', [
            'id' => $this->balance->id,
            'inventory_value' => '97000',
            'wac_unit_cost' => '9700',
        ]);
    });

    it('computes the gross from a unit price in per-unit mode', function () {
        Sanctum::actingAs($this->admin);

        postMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_qty' => '10',
            'cost_input_mode' => 'per_unit',
            'unit_cost' => '12000',
            'reason' => 'Harga per satuan',
        ])
            ->assertStatus(Response::HTTP_CREATED)
            ->assertJsonPath('data.gross_total_cost', '120000.00')
            ->assertJsonPath('data.net_total_cost', '120000.00');
    });

    it('rejects a purchase with zero net cost', function () {
        Sanctum::actingAs($this->admin);

        postMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_qty' => '10',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '0',
            'reason' => 'Gratis?',
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);
    });

    it('rejects a negative net cost', function () {
        Sanctum::actingAs($this->admin);

        postMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_qty' => '10',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '1000',
            'discount_amount' => '2000',
            'reason' => 'Diskon terlalu besar',
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);
    });

    it('rejects cost fields on outgoing movements', function () {
        Sanctum::actingAs($this->admin);

        postMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'OUT',
            'quantity' => '1',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '100',
            'reason' => 'Biaya tidak relevan',
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);
    });

    it('rejects a quantity that rounds to zero', function () {
        Sanctum::actingAs($this->admin);

        postMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_qty' => '0.00004',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '1',
            'reason' => 'Terlalu kecil',
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);
    });

    it('rejects an outgoing movement beyond the balance and leaves it unchanged', function () {
        Sanctum::actingAs($this->admin);

        postMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'OUT',
            'quantity' => '11',
            'reason' => 'Melebihi stok',
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->assertDatabaseHas('outlet_ingredients', [
            'id' => $this->balance->id,
            'stock_qty' => '10',
        ]);

        $this->assertDatabaseHas('raw_materials', [
            'id' => $this->material->id,
            'current_stock' => '10',
        ]);
    });

    it('converts the input unit through the unit graph', function () {
        Sanctum::actingAs($this->admin);

        postMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_unit_id' => $this->gram->id,
            'input_qty' => '500',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '7500',
            'reason' => 'Pembelian 500 gram',
        ])
            ->assertStatus(Response::HTTP_CREATED)
            ->assertJsonPath('data.input_unit_id', $this->gram->id)
            ->assertJsonPath('data.input_qty', '500.0000')
            ->assertJsonPath('data.qty_delta', '0.5000')
            ->assertJsonPath('data.wac_after', '15000.0000');
    });

    it('keeps the legacy contract while filling the costing columns', function () {
        $this->balance->update([
            'wac_unit_cost' => '0',
            'inventory_value' => '0',
            'needs_cost_baseline' => true,
        ]);
        Sanctum::actingAs($this->admin);

        postMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'IN',
            'quantity' => '5',
            'reason' => 'Legacy masuk',
        ])
            ->assertStatus(Response::HTTP_CREATED)
            ->assertJsonPath('data.movement_type', 'IN')
            ->assertJsonPath('data.quantity', 5)
            ->assertJsonPath('data.balance_after', 15)
            ->assertJsonPath('data.qty_delta', '5.0000')
            ->assertJsonPath('data.cost_source', 'legacy_unvalued');

        $this->assertDatabaseHas('stock_movements', [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'IN',
            'outlet_id' => $this->outlet->id,
            'qty_delta' => '5',
            'cost_source' => 'legacy_unvalued',
        ]);
    });

    it('keeps WAC on a positive adjustment and values the delta at WAC', function () {
        Sanctum::actingAs($this->admin);

        postMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'ADJUSTMENT',
            'quantity' => '2',
            'reason' => 'Koreksi opname',
        ])
            ->assertStatus(Response::HTTP_CREATED)
            ->assertJsonPath('data.wac_after', '15000.0000')
            ->assertJsonPath('data.value_after', '180000.0000');

        $this->assertDatabaseHas('outlet_ingredients', [
            'id' => $this->balance->id,
            'stock_qty' => '12',
            'inventory_value' => '180000',
        ]);
    });

    it('rejects zero-cost bonus inbound into valued stock to protect WAC', function () {
        Sanctum::actingAs($this->admin);

        postMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'BONUS_IN',
            'input_qty' => '5',
            'reason' => 'Bonus supplier',
        ])
            ->assertStatus(Response::HTTP_CONFLICT)
            ->assertJsonPath('code', 'inventory_unvalued_into_valued_stock');

        expect(StockMovement::query()->count())->toBe(0)
            ->and($this->balance->fresh()->stock_qty)->toBe('10.0000')
            ->and($this->balance->fresh()->wac_unit_cost)->toBe('15000.0000')
            ->and($this->balance->fresh()->inventory_value)->toBe('150000.0000');
    });

    it('keeps current_stock equal to the outlet balance for every material', function () {
        Sanctum::actingAs($this->admin);

        $second = RawMaterial::factory()->create([
            'category_id' => $this->category->id,
            'unit' => 'kg',
            'base_unit_id' => $this->kg->id,
            'current_stock' => '3',
        ]);

        seedOutletBalance($second, '3', '0');

        postMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_qty' => '10',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '150000',
            'reason' => 'Pembelian',
        ])->assertStatus(Response::HTTP_CREATED);

        postMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'OUT',
            'quantity' => '4',
            'reason' => 'Pemakaian',
        ])->assertStatus(Response::HTTP_CREATED);

        postMovement($this, [
            'raw_material_id' => $second->id,
            'movement_type' => 'OUT',
            'quantity' => '1',
            'reason' => 'Pemakaian kedua',
        ])->assertStatus(Response::HTTP_CREATED);

        RawMaterial::query()->each(function (RawMaterial $material) {
            $outletBalance = (string) OutletIngredient::query()
                ->where('raw_material_id', $material->id)
                ->sum('stock_qty');

            expect(bccomp($outletBalance, (string) $material->current_stock, 4))->toBe(0);
        });
    });
});

describe('cost baseline flag', function () {

    it('clears needs_cost_baseline on the first costed inbound into empty stock', function () {
        $this->balance->update([
            'stock_qty' => '0',
            'wac_unit_cost' => '0',
            'inventory_value' => '0',
            'needs_cost_baseline' => true,
        ]);

        Sanctum::actingAs($this->admin);

        postMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_qty' => '10',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '150000',
            'reason' => 'Baseline biaya pertama',
        ])->assertStatus(Response::HTTP_CREATED);

        expect($this->balance->fresh()->needs_cost_baseline)->toBeFalse();
    });

    it('keeps needs_cost_baseline for an uncosted outbound', function () {
        $this->balance->update(['needs_cost_baseline' => true]);

        Sanctum::actingAs($this->admin);

        postMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'OUT',
            'quantity' => '1',
            'reason' => 'Pemakaian tanpa biaya',
        ])->assertStatus(Response::HTTP_CREATED);

        expect($this->balance->fresh()->needs_cost_baseline)->toBeTrue();
    });

    it('keeps needs_cost_baseline for a legacy inbound without cost', function () {
        $this->balance->update(['needs_cost_baseline' => true]);

        Sanctum::actingAs($this->admin);

        postMovement($this, [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'IN',
            'quantity' => '5',
            'reason' => 'Legacy masuk tanpa biaya',
        ])->assertStatus(Response::HTTP_CREATED);

        expect($this->balance->fresh()->needs_cost_baseline)->toBeTrue();
    });
});
