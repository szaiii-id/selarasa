<?php

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create([
        'role' => Role::Admin->value,
        'is_active' => true,
        'username' => 'admin_reversal_audit',
    ]);

    $this->material = RawMaterial::factory()->create([
        'category_id' => RawMaterialCategory::factory()->create()->id,
    ]);

    OutletIngredient::factory()->create([
        'outlet_id' => Outlet::query()->where('code', Outlet::DEFAULT_CODE)->value('id'),
        'raw_material_id' => $this->material->id,
        'stock_qty' => '10',
        'wac_unit_cost' => '15000',
        'inventory_value' => '150000',
    ]);

    Sanctum::actingAs($this->admin);
});

describe('movement audit fields', function () {

    it('cross-links a movement with its reversal', function () {
        $purchase = $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'PURCHASE_IN',
            'input_qty' => '5',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '75000',
            'reason' => 'Pembelian',
        ])->assertStatus(Response::HTTP_CREATED)->json('data');

        $reversal = $this->withHeader('Idempotency-Key', 'audit-reversal')
            ->postJson("/api/v1/backoffice/inventory/movements/{$purchase['id']}/reverse", [
                'reason' => 'Batal beli',
            ])
            ->assertStatus(Response::HTTP_CREATED)
            ->json('data');

        $rows = collect(
            $this->getJson('/api/v1/backoffice/inventory/movements')->assertStatus(Response::HTTP_OK)->json('data')
        )->keyBy('id');

        expect($rows[$purchase['id']]['is_reversal'])->toBeFalse()
            ->and($rows[$purchase['id']]['reversed_by_movement_id'])->toBe($reversal['id'])
            ->and($rows[$reversal['id']]['is_reversal'])->toBeTrue()
            ->and($rows[$reversal['id']]['reference_movement_id'])->toBe($purchase['id'])
            ->and($rows[$reversal['id']]['reversed_by_movement_id'])->toBeNull();
    });
});
