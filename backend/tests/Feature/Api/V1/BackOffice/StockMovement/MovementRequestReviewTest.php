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
        'username' => 'admin_review',
    ]);
    $this->manager = User::factory()->create([
        'role' => Role::Manager->value,
        'is_active' => true,
        'username' => 'manager_review',
    ]);
    assignOutlet($this->manager);
    $this->inventory = User::factory()->create([
        'role' => Role::Inventory->value,
        'is_active' => true,
        'username' => 'inventory_review',
    ]);
    assignOutlet($this->inventory);
    $this->cashier = User::factory()->create([
        'role' => Role::Cashier->value,
        'is_active' => true,
        'username' => 'cashier_review',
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
});

/**
 * Submit an anomalous purchase as inventory and return the pending request.
 */
function submitPendingPurchase($test): StockMovementRequest
{
    Sanctum::actingAs($test->inventory);

    postMovement($test, [
        'raw_material_id' => $test->material->id,
        'movement_type' => 'PURCHASE_IN',
        'input_qty' => '10',
        'cost_input_mode' => 'total',
        'gross_total_cost' => '300000',
        'reason' => 'Pembelian harga melonjak',
    ])->assertStatus(Response::HTTP_ACCEPTED);

    return StockMovementRequest::query()->sole();
}

describe('listing movement requests', function () {

    it('lists requests with their review context', function () {
        $request = submitPendingPurchase($this);
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/backoffice/inventory/movement-requests')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('data.0.id', $request->id)
            ->assertJsonPath('data.0.status', 'pending')
            ->assertJsonPath('data.0.requested_by.id', $this->inventory->id)
            ->assertJsonPath('data.0.raw_material.id', $this->material->id)
            ->assertJsonPath('data.0.variance_percent', '100.00');
    });

    it('filters by status', function () {
        submitPendingPurchase($this);
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/v1/backoffice/inventory/movement-requests/'.StockMovementRequest::query()->sole()->id.'/reject', [
            'review_note' => 'Harga tidak wajar',
        ])->assertStatus(Response::HTTP_OK);

        $this->getJson('/api/v1/backoffice/inventory/movement-requests?status=pending')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonCount(0, 'data');

        $this->getJson('/api/v1/backoffice/inventory/movement-requests?status=rejected')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonCount(1, 'data');
    });

    it('rejects an unknown status filter', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/backoffice/inventory/movement-requests?status=cancelled')
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);
    });

    it('lets inventory see the queue but forbids cashiers', function () {
        Sanctum::actingAs($this->inventory);
        $this->getJson('/api/v1/backoffice/inventory/movement-requests')->assertStatus(Response::HTTP_OK);

        Sanctum::actingAs($this->cashier);
        $this->getJson('/api/v1/backoffice/inventory/movement-requests')->assertStatus(Response::HTTP_FORBIDDEN);
    });
});

describe('approving a movement request', function () {

    it('records the movement and marks the request approved', function () {
        $request = submitPendingPurchase($this);
        Sanctum::actingAs($this->manager);

        $this->postJson("/api/v1/backoffice/inventory/movement-requests/{$request->id}/approve")
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.reviewed_by.id', $this->manager->id)
            ->assertJsonPath('data.resulting_movement_id', fn ($id) => is_int($id))
            ->assertJsonPath('data.resulting_movement.movement_type', 'PURCHASE_IN')
            ->assertJsonPath('data.resulting_movement.wac_before', '15000.0000')
            ->assertJsonPath('data.resulting_movement.wac_after', '22500.0000')
            ->assertJsonPath('data.resulting_movement.value_after', '450000.0000');

        $request->refresh();

        expect($request->status)->toBe(StockMovementRequest::STATUS_APPROVED)
            ->and($request->reviewed_by)->toBe($this->manager->id)
            ->and($request->reviewed_at)->not->toBeNull()
            ->and($request->resulting_movement_id)->not->toBeNull();

        $movement = StockMovement::query()->sole();

        expect($movement->user_id)->toBe($this->inventory->id)
            ->and($movement->approved_by)->toBe($this->manager->id)
            ->and($movement->qty_delta)->toBe('10.0000');

        $this->assertDatabaseHas('outlet_ingredients', [
            'id' => $this->balance->id,
            'stock_qty' => '20',
            'wac_unit_cost' => '22500',
            'inventory_value' => '450000',
        ]);

        $this->assertDatabaseHas('raw_materials', [
            'id' => $this->material->id,
            'current_stock' => '20',
        ]);
    });

    it('recomputes with the latest balance when WAC changed after submission', function () {
        $request = submitPendingPurchase($this);

        // Another movement changed the cost while the request was waiting.
        $this->balance->update(['wac_unit_cost' => '20000', 'inventory_value' => '200000']);

        Sanctum::actingAs($this->admin);

        $this->postJson("/api/v1/backoffice/inventory/movement-requests/{$request->id}/approve")
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('data.resulting_movement.wac_before', '20000.0000')
            ->assertJsonPath('data.resulting_movement.wac_after', '25000.0000')
            ->assertJsonPath('data.resulting_movement.value_after', '500000.0000');
    });

    it('keeps an optional review note', function () {
        $request = submitPendingPurchase($this);
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/v1/backoffice/inventory/movement-requests/{$request->id}/approve", [
            'review_note' => 'Sudah dicek dengan supplier',
        ])
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('data.review_note', 'Sudah dicek dengan supplier');
    });

    it('rejects a double approve with 409', function () {
        $request = submitPendingPurchase($this);
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/v1/backoffice/inventory/movement-requests/{$request->id}/approve")
            ->assertStatus(Response::HTTP_OK);

        $this->postJson("/api/v1/backoffice/inventory/movement-requests/{$request->id}/approve")
            ->assertStatus(Response::HTTP_CONFLICT);

        expect(StockMovement::query()->count())->toBe(1);
    });

    it('locks the request row before re-checking its status', function () {
        $request = submitPendingPurchase($this);
        Sanctum::actingAs($this->admin);

        DB::enableQueryLog();

        $this->postJson("/api/v1/backoffice/inventory/movement-requests/{$request->id}/approve")
            ->assertStatus(Response::HTTP_OK);

        $queries = collect(DB::getQueryLog())->pluck('query');

        // The second reviewer waits on this lock, then sees status != pending
        // and gets the 409 above instead of a second ledger row.
        expect($queries->contains(
            fn (string $sql): bool => str_contains($sql, 'from "stock_movement_requests"')
                && str_contains(strtolower($sql), 'for update')
        ))->toBeTrue();
    });

    it('rejects approving a request that was already rejected', function () {
        $request = submitPendingPurchase($this);
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/v1/backoffice/inventory/movement-requests/{$request->id}/reject", [
            'review_note' => 'Harga tidak wajar',
        ])->assertStatus(Response::HTTP_OK);

        $this->postJson("/api/v1/backoffice/inventory/movement-requests/{$request->id}/approve")
            ->assertStatus(Response::HTTP_CONFLICT);
    });

    it('forbids inventory from approving', function () {
        $request = submitPendingPurchase($this);
        Sanctum::actingAs($this->inventory);

        $this->postJson("/api/v1/backoffice/inventory/movement-requests/{$request->id}/approve")
            ->assertStatus(Response::HTTP_FORBIDDEN);

        expect(StockMovement::query()->count())->toBe(0);
    });

    it('returns 404 for an unknown request', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movement-requests/999/approve')
            ->assertStatus(Response::HTTP_NOT_FOUND);
    });
});

describe('rejecting a movement request', function () {

    it('marks the request rejected without touching the balance', function () {
        $request = submitPendingPurchase($this);
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/v1/backoffice/inventory/movement-requests/{$request->id}/reject", [
            'review_note' => 'Harga tidak sesuai nota',
        ])
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.review_note', 'Harga tidak sesuai nota')
            ->assertJsonPath('data.reviewed_by.id', $this->admin->id)
            ->assertJsonPath('data.resulting_movement_id', null);

        expect(StockMovement::query()->count())->toBe(0)
            ->and($this->balance->fresh()->stock_qty)->toBe('10.0000')
            ->and($this->balance->fresh()->inventory_value)->toBe('150000.0000');
    });

    it('requires a review note', function () {
        $request = submitPendingPurchase($this);
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/v1/backoffice/inventory/movement-requests/{$request->id}/reject")
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);

        expect($request->fresh()->status)->toBe(StockMovementRequest::STATUS_PENDING);
    });

    it('rejects a double reject with 409', function () {
        $request = submitPendingPurchase($this);
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/v1/backoffice/inventory/movement-requests/{$request->id}/reject", [
            'review_note' => 'Harga tidak wajar',
        ])->assertStatus(Response::HTTP_OK);

        $this->postJson("/api/v1/backoffice/inventory/movement-requests/{$request->id}/reject", [
            'review_note' => 'Harga tidak wajar',
        ])->assertStatus(Response::HTTP_CONFLICT);
    });

    it('forbids inventory from rejecting', function () {
        $request = submitPendingPurchase($this);
        Sanctum::actingAs($this->inventory);

        $this->postJson("/api/v1/backoffice/inventory/movement-requests/{$request->id}/reject", [
            'review_note' => 'Saya sendiri',
        ])->assertStatus(Response::HTTP_FORBIDDEN);
    });
});
