<?php

use App\Enums\Role;
use App\Models\InventorySetting;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\StockMovement;
use App\Models\StockMovementRequest;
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
        'username' => 'admin_anomaly',
    ]);
    $this->manager = User::factory()->create([
        'role' => Role::Manager->value,
        'is_active' => true,
        'username' => 'manager_anomaly',
    ]);
    $this->inventory = User::factory()->create([
        'role' => Role::Inventory->value,
        'is_active' => true,
        'username' => 'inventory_anomaly',
    ]);
    $this->cashier = User::factory()->create([
        'role' => Role::Cashier->value,
        'is_active' => true,
        'username' => 'cashier_anomaly',
    ]);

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
});

/**
 * A purchase whose unit cost is far above the current WAC (+100%).
 *
 * @return array<string, mixed>
 */
function anomalousPurchase(RawMaterial $material, array $overrides = []): array
{
    return array_merge([
        'raw_material_id' => $material->id,
        'movement_type' => 'PURCHASE_IN',
        'input_qty' => '10',
        'cost_input_mode' => 'total',
        'gross_total_cost' => '300000',
        'reason' => 'Pembelian harga melonjak',
    ], $overrides);
}

describe('anomaly routing for purchases', function () {

    it('stores a pending request instead of a movement for the inventory role', function () {
        Sanctum::actingAs($this->inventory);

        $this->postJson('/api/v1/backoffice/inventory/movements', anomalousPurchase($this->material))
            ->assertStatus(Response::HTTP_ACCEPTED)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.movement_type', 'PURCHASE_IN')
            ->assertJsonPath('data.requested_by.id', $this->inventory->id)
            ->assertJsonPath('data.variance_percent', '100.00')
            ->assertJsonPath('data.unit_cost_snapshot', '30000.0000')
            ->assertJsonPath('data.wac_before', '15000.0000')
            ->assertJsonPath('data.resulting_movement_id', null);

        expect(StockMovement::query()->count())->toBe(0)
            ->and(StockMovementRequest::query()->count())->toBe(1)
            ->and($this->balance->fresh()->stock_qty)->toBe('10.0000')
            ->and($this->balance->fresh()->wac_unit_cost)->toBe('15000.0000')
            ->and($this->balance->fresh()->inventory_value)->toBe('150000.0000')
            ->and($this->material->fresh()->current_stock)->toBe('10.0000');

        $request = StockMovementRequest::query()->sole();

        expect($request->payload['input_qty'])->toBe('10')
            ->and($request->payload['reason'])->toBe('Pembelian harga melonjak')
            ->and($request->request_fingerprint)->toHaveLength(64);
    });

    it('records a purchase within the threshold immediately', function () {
        Sanctum::actingAs($this->inventory);

        $this->postJson('/api/v1/backoffice/inventory/movements', anomalousPurchase($this->material, [
            'gross_total_cost' => '160000',
        ]))
            ->assertStatus(Response::HTTP_CREATED)
            ->assertJsonPath('data.movement_type', 'PURCHASE_IN');

        expect(StockMovementRequest::query()->count())->toBe(0);
    });

    it('treats exactly the threshold as not anomalous', function () {
        $this->balance->update(['wac_unit_cost' => '10000', 'inventory_value' => '100000']);
        Sanctum::actingAs($this->inventory);

        // 10.000 -> 13.000 is exactly +30%.
        $this->postJson('/api/v1/backoffice/inventory/movements', anomalousPurchase($this->material, [
            'gross_total_cost' => '130000',
        ]))
            ->assertStatus(Response::HTTP_CREATED);

        expect(StockMovementRequest::query()->count())->toBe(0);
    });

    it('uses the configurable threshold from inventory settings', function () {
        InventorySetting::query()->where('outlet_id', $this->outlet->id)
            ->update(['cost_variance_threshold_percent' => '10.00']);

        Sanctum::actingAs($this->inventory);

        // 15.000 -> 18.000 is +20%, above 10%.
        $this->postJson('/api/v1/backoffice/inventory/movements', anomalousPurchase($this->material, [
            'gross_total_cost' => '180000',
        ]))->assertStatus(Response::HTTP_ACCEPTED);
    });

    it('falls back to the last purchase cost when WAC is zero', function () {
        $this->balance->update(['wac_unit_cost' => '0', 'inventory_value' => '0']);

        StockMovement::factory()->create([
            'raw_material_id' => $this->material->id,
            'outlet_id' => $this->outlet->id,
            'movement_type' => 'PURCHASE_IN',
            'qty_delta' => '10',
            'unit_cost_snapshot' => '10000',
        ]);

        Sanctum::actingAs($this->inventory);

        $this->postJson('/api/v1/backoffice/inventory/movements', anomalousPurchase($this->material))
            ->assertStatus(Response::HTTP_ACCEPTED);
    });

    it('does not flag a purchase when WAC is zero and there is no purchase history', function () {
        $this->balance->update(['wac_unit_cost' => '0', 'inventory_value' => '0']);
        Sanctum::actingAs($this->inventory);

        $this->postJson('/api/v1/backoffice/inventory/movements', anomalousPurchase($this->material))
            ->assertStatus(Response::HTTP_CREATED);
    });

    it('only flags PURCHASE_IN, never other movement types', function () {
        Sanctum::actingAs($this->inventory);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->material->id,
            'movement_type' => 'IN',
            'input_qty' => '10',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '300000',
            'reason' => 'Legacy masuk mahal',
        ])->assertStatus(Response::HTTP_CREATED);
    });

    it('stores extreme variances without overflowing', function () {
        $this->balance->update(['wac_unit_cost' => '0.01', 'inventory_value' => '0.1']);
        Sanctum::actingAs($this->inventory);

        // 10 units for 20.000 -> 2.000/unit against a WAC of 0.01 = +19.999.900%.
        $this->postJson('/api/v1/backoffice/inventory/movements', anomalousPurchase($this->material, [
            'gross_total_cost' => '20000',
        ]))
            ->assertStatus(Response::HTTP_ACCEPTED)
            ->assertJsonPath('data.variance_percent', '19999900.00');
    });
});

describe('anomaly acknowledgement for admin and manager', function () {

    it('rejects an unacknowledged anomaly', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements', anomalousPurchase($this->material))
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonPath('message', fn ($message) => is_string($message) && str_contains($message, 'anomaly_acknowledged'));

        expect(StockMovement::query()->count())->toBe(0)
            ->and(StockMovementRequest::query()->count())->toBe(0)
            ->and($this->balance->fresh()->stock_qty)->toBe('10.0000');
    });

    it('requires a reason of at least 10 characters when acknowledging', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements', anomalousPurchase($this->material, [
            'anomaly_acknowledged' => true,
            'reason' => 'Sembilan9',
        ]))->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);

        expect(StockMovement::query()->count())->toBe(0);
    });

    it('records the purchase for an acknowledging admin and marks who approved it', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements', anomalousPurchase($this->material, [
            'anomaly_acknowledged' => true,
            'reason' => 'Harga supplier naik karena musim',
        ]))
            ->assertStatus(Response::HTTP_CREATED)
            ->assertJsonPath('data.approved_by', $this->admin->id)
            ->assertJsonPath('data.wac_after', '22500.0000');

        expect(StockMovementRequest::query()->count())->toBe(0)
            ->and($this->balance->fresh()->stock_qty)->toBe('20.0000');
    });

    it('records the purchase for an acknowledging manager', function () {
        Sanctum::actingAs($this->manager);

        $this->postJson('/api/v1/backoffice/inventory/movements', anomalousPurchase($this->material, [
            'anomaly_acknowledged' => true,
            'reason' => 'Harga supplier naik karena musim',
        ]))
            ->assertStatus(Response::HTTP_CREATED)
            ->assertJsonPath('data.approved_by', $this->manager->id);
    });

    it('ignores the acknowledgement flag when there is no anomaly', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements', anomalousPurchase($this->material, [
            'gross_total_cost' => '160000',
            'anomaly_acknowledged' => true,
            'reason' => 'Harga wajar',
        ]))
            ->assertStatus(Response::HTTP_CREATED)
            ->assertJsonPath('data.approved_by', null);
    });

    it('forbids cashiers from submitting movements', function () {
        Sanctum::actingAs($this->cashier);

        $this->postJson('/api/v1/backoffice/inventory/movements', anomalousPurchase($this->material))
            ->assertStatus(Response::HTTP_FORBIDDEN);
    });
});

describe('idempotency of pending requests', function () {

    it('replays the pending request for the same key and payload', function () {
        Sanctum::actingAs($this->inventory);

        $first = $this->postJson('/api/v1/backoffice/inventory/movements', anomalousPurchase($this->material), [
            'Idempotency-Key' => 'pending-key-1',
        ])->assertStatus(Response::HTTP_ACCEPTED);

        $second = $this->postJson('/api/v1/backoffice/inventory/movements', anomalousPurchase($this->material), [
            'Idempotency-Key' => 'pending-key-1',
        ])
            ->assertStatus(Response::HTTP_ACCEPTED)
            ->assertHeader('Idempotent-Replay', 'true');

        expect($second->json('data.id'))->toBe($first->json('data.id'))
            ->and(StockMovementRequest::query()->count())->toBe(1);
    });

    it('conflicts when the same key is reused with a different payload', function () {
        Sanctum::actingAs($this->inventory);

        $this->postJson('/api/v1/backoffice/inventory/movements', anomalousPurchase($this->material), [
            'Idempotency-Key' => 'pending-key-2',
        ])->assertStatus(Response::HTTP_ACCEPTED);

        $this->postJson('/api/v1/backoffice/inventory/movements', anomalousPurchase($this->material, [
            'gross_total_cost' => '310000',
        ]), [
            'Idempotency-Key' => 'pending-key-2',
        ])->assertStatus(Response::HTTP_CONFLICT);
    });

    it('does not replay a pending request for a key already used by a movement', function () {
        Sanctum::actingAs($this->inventory);

        $this->postJson('/api/v1/backoffice/inventory/movements', anomalousPurchase($this->material, [
            'gross_total_cost' => '160000',
        ]), [
            'Idempotency-Key' => 'shared-key',
        ])->assertStatus(Response::HTTP_CREATED);

        // The same key with a payload that would now be anomalous does not
        // silently create a second pending request.
        $this->postJson('/api/v1/backoffice/inventory/movements', anomalousPurchase($this->material), [
            'Idempotency-Key' => 'shared-key',
        ])->assertStatus(Response::HTTP_CONFLICT);
    });
});
