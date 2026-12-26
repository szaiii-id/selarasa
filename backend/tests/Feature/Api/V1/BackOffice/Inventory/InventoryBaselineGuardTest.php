<?php

declare(strict_types=1);

use App\DTOs\StockMovementData;
use App\Enums\Role;
use App\Exceptions\InventoryBaselineConflictException;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use App\Services\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
    $this->admin = User::factory()->create(['role' => Role::Admin->value, 'is_active' => true, 'username' => 'base_admin']);
    $this->category = RawMaterialCategory::factory()->create();
    $this->unit = Unit::firstOrCreate(['code' => 'G'], ['name' => 'Gram', 'dimension' => 'mass']);
    $this->material = RawMaterial::factory()->create([
        'category_id' => $this->category->id,
        'sku' => 'RM-BASE-001',
        'name' => 'Bahan Baseline',
        'base_unit_id' => $this->unit->id,
        'is_active' => true,
    ]);
    $this->balance = OutletIngredient::factory()->create([
        'outlet_id' => $this->outlet->id,
        'raw_material_id' => $this->material->id,
        'stock_qty' => '10',
        'minimum_stock' => '0',
        'wac_unit_cost' => '0',
        'inventory_value' => '0',
        'needs_cost_baseline' => true,
    ]);
});

describe('inventory inbound cost-baseline guard', function () {

    it('rejects costed inbound into non-empty legacy unvalued stock and rolls back', function () {
        try {
            app(InventoryService::class)->processStockMovement(
                new StockMovementData(
                    rawMaterialId: $this->material->id,
                    movementType: 'PURCHASE_IN',
                    quantity: null,
                    grossTotalCost: '4000',
                    inputQty: '4',
                    reason: 'Pembelian ke stok legacy',
                ),
                $this->admin,
                'baseline-guard-1',
                $this->outlet,
            );
            $this->fail('Expected baseline conflict');
        } catch (InventoryBaselineConflictException $exception) {
            expect($exception->errorCode)->toBe(InventoryBaselineConflictException::CODE_TARGET_NEEDS_COST_BASELINE);
        }

        expect(StockMovement::query()->count())->toBe(0)
            ->and($this->balance->fresh()->stock_qty)->toBe('10.0000')
            ->and($this->balance->fresh()->inventory_value)->toBe('0.0000')
            ->and($this->balance->fresh()->needs_cost_baseline)->toBeTrue();
    });

    it('allows costed inbound into an empty baseline balance and clears the flag', function () {
        $this->balance->update(['stock_qty' => '0', 'wac_unit_cost' => '0', 'inventory_value' => '0', 'needs_cost_baseline' => true]);

        app(InventoryService::class)->processStockMovement(
            new StockMovementData(
                rawMaterialId: $this->material->id,
                movementType: 'PURCHASE_IN',
                quantity: null,
                grossTotalCost: '4000',
                inputQty: '4',
                reason: 'Pembelian baseline awal',
            ),
            $this->admin,
            'baseline-guard-2',
            $this->outlet,
        );

        expect($this->balance->fresh()->stock_qty)->toBe('4.0000')
            ->and($this->balance->fresh()->inventory_value)->toBe('4000.0000')
            ->and($this->balance->fresh()->wac_unit_cost)->toBe('1000.0000')
            ->and($this->balance->fresh()->needs_cost_baseline)->toBeFalse();
    });

    it('rejects unvalued IN into non-empty valued stock and rolls back', function () {
        $this->balance->update(['stock_qty' => '10', 'wac_unit_cost' => '1000', 'inventory_value' => '10000', 'needs_cost_baseline' => false]);

        try {
            app(InventoryService::class)->processStockMovement(
                new StockMovementData(
                    rawMaterialId: $this->material->id,
                    movementType: 'IN',
                    quantity: 2.0,
                    reason: 'Barang tanpa nilai',
                ),
                $this->admin,
                'baseline-guard-3',
                $this->outlet,
            );
            $this->fail('Expected unvalued conflict');
        } catch (InventoryBaselineConflictException $exception) {
            expect($exception->errorCode)->toBe(InventoryBaselineConflictException::CODE_UNVALUED_INTO_VALUED_STOCK);
        }

        expect(StockMovement::query()->count())->toBe(0)
            ->and($this->balance->fresh()->stock_qty)->toBe('10.0000')
            ->and($this->balance->fresh()->inventory_value)->toBe('10000.0000')
            ->and($this->balance->fresh()->needs_cost_baseline)->toBeFalse();
    });

    it('allows unvalued IN into an empty balance and marks it as needing a baseline', function () {
        $this->balance->update(['stock_qty' => '0', 'wac_unit_cost' => '0', 'inventory_value' => '0', 'needs_cost_baseline' => false]);

        app(InventoryService::class)->processStockMovement(
            new StockMovementData(
                rawMaterialId: $this->material->id,
                movementType: 'IN',
                quantity: 2.0,
                reason: 'Saldo awal tanpa nilai',
            ),
            $this->admin,
            'baseline-guard-4',
            $this->outlet,
        );

        expect($this->balance->fresh()->stock_qty)->toBe('2.0000')
            ->and($this->balance->fresh()->inventory_value)->toBe('0.0000')
            ->and($this->balance->fresh()->needs_cost_baseline)->toBeTrue();
    });

    it('exposes 409 with code and details through the API', function () {
        Sanctum::actingAs($this->admin);

        $this->withHeader('Idempotency-Key', '11111111-1111-4111-8111-111111111111')
            ->postJson('/api/v1/backoffice/inventory/movements', [
                'raw_material_id' => $this->material->id,
                'movement_type' => 'PURCHASE_IN',
                'input_qty' => '4',
                'cost_input_mode' => 'total',
                'gross_total_cost' => '4000',
                'reason' => 'Pembelian via API',
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', InventoryBaselineConflictException::CODE_TARGET_NEEDS_COST_BASELINE)
            ->assertJsonPath('details.0.raw_material_id', $this->material->id)
            ->assertJsonPath('details.0.sku', 'RM-BASE-001')
            ->assertJsonPath('details.0.outlet_id', $this->outlet->id)
            ->assertJsonPath('details.0.stock_qty', '10.0000');
    });
});
