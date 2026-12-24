<?php

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\StockMovement;
use App\Models\StockMovementRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create([
        'role' => Role::Admin->value,
        'is_active' => true,
        'username' => 'admin_inventory_scope',
    ]);
    $this->manager = User::factory()->create([
        'role' => Role::Manager->value,
        'is_active' => true,
        'username' => 'manager_inventory_scope',
    ]);
    $this->inventory = User::factory()->create([
        'role' => Role::Inventory->value,
        'is_active' => true,
        'username' => 'inventory_inventory_scope',
    ]);

    $this->outletA = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
    $this->outletB = Outlet::factory()->create(['code' => 'OUTLET-02']);

    assignOutlet($this->manager, $this->outletA);
    assignOutlet($this->inventory, $this->outletA);

    $category = RawMaterialCategory::factory()->create();
    $this->material = RawMaterial::factory()->create([
        'category_id' => $category->id,
        'sku' => 'RM-SCOPE-001',
        'name' => 'Bahan Isolasi Outlet',
        'unit' => 'kg',
        'current_stock' => '10',
        'minimum_stock' => '2',
    ]);

    $this->movementA = StockMovement::factory()->create([
        'raw_material_id' => $this->material->id,
        'user_id' => $this->admin->id,
        'outlet_id' => $this->outletA->id,
        'movement_type' => 'PURCHASE_IN',
        'quantity' => '10',
        'qty_delta' => '10',
        'balance_before' => '0',
        'balance_after' => '10',
        'cost_input_mode' => 'total',
        'gross_total_cost' => '150000.00',
        'discount_amount' => '5000.00',
        'allocated_extra_cost' => '2000.00',
        'net_total_cost' => '147000.00',
        'unit_cost_snapshot' => '14700.0000',
        'wac_before' => '0',
        'wac_after' => '14700.0000',
        'value_before' => '0',
        'value_delta' => '147000.0000',
        'value_after' => '147000.0000',
        'cost_source' => 'purchase',
        'reason' => 'Pembelian outlet A',
    ]);

    $this->movementB = StockMovement::factory()->create([
        'raw_material_id' => $this->material->id,
        'user_id' => $this->admin->id,
        'outlet_id' => $this->outletB->id,
        'movement_type' => 'PURCHASE_IN',
        'quantity' => '4',
        'qty_delta' => '4',
        'balance_before' => '0',
        'balance_after' => '4',
        'cost_input_mode' => 'total',
        'gross_total_cost' => '80000.00',
        'discount_amount' => '0.00',
        'allocated_extra_cost' => '0.00',
        'net_total_cost' => '80000.00',
        'unit_cost_snapshot' => '20000.0000',
        'wac_before' => '0',
        'wac_after' => '20000.0000',
        'value_before' => '0',
        'value_delta' => '80000.0000',
        'value_after' => '80000.0000',
        'cost_source' => 'purchase',
        'reason' => 'Pembelian outlet B',
    ]);

    $this->requestA = StockMovementRequest::factory()->forMaterial($this->material)->create([
        'outlet_id' => $this->outletA->id,
        'requested_by' => $this->inventory->id,
    ]);

    $this->requestB = StockMovementRequest::factory()->forMaterial($this->material)->create([
        'outlet_id' => $this->outletB->id,
        'requested_by' => $this->inventory->id,
    ]);

    $this->actAsOutlet = function (Outlet $outlet): void {
        config(['outlet.default_code' => $outlet->code]);
        app()->forgetScopedInstances();
    };
});

describe('inventory outlet isolation', function () {
    it('scopes the stock movement index and cost history to the active outlet', function () {
        Sanctum::actingAs($this->admin);

        ($this->actAsOutlet)($this->outletA);
        $this->getJson('/api/v1/backoffice/inventory/movements')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->movementA->id);

        $this->getJson("/api/v1/backoffice/inventory/materials/{$this->material->id}/cost-history")
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->movementA->id);

        ($this->actAsOutlet)($this->outletB);
        $this->getJson('/api/v1/backoffice/inventory/movements')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->movementB->id);

        $this->getJson("/api/v1/backoffice/inventory/materials/{$this->material->id}/cost-history")
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->movementB->id);
    });

    it('scopes the movement request list to the active outlet', function () {
        Sanctum::actingAs($this->admin);

        ($this->actAsOutlet)($this->outletA);
        $this->getJson('/api/v1/backoffice/inventory/movement-requests')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->requestA->id);

        ($this->actAsOutlet)($this->outletB);
        $this->getJson('/api/v1/backoffice/inventory/movement-requests')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->requestB->id);
    });
});

describe('inventory role cost projection', function () {
    it('omits every cost field from stock movement responses for inventory', function () {
        Sanctum::actingAs($this->inventory);
        ($this->actAsOutlet)($this->outletA);

        $hidden = [
            'cost_input_mode',
            'gross_total_cost',
            'discount_amount',
            'allocated_extra_cost',
            'net_total_cost',
            'unit_cost_snapshot',
            'wac_before',
            'wac_after',
            'value_before',
            'value_delta',
            'value_after',
            'cost_source',
        ];

        $response = $this->getJson('/api/v1/backoffice/inventory/movements')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('data.0.id', $this->movementA->id)
            ->assertJsonPath('data.0.reason', 'Pembelian outlet A');

        foreach ($hidden as $field) {
            $response->assertJsonMissingPath("data.0.{$field}");
        }

        $row = $response->json('data.0');
        foreach ($hidden as $field) {
            expect($row)->not->toHaveKey($field);
        }
    });

    it('omits every cost field and payload cost key from movement requests for inventory', function () {
        Sanctum::actingAs($this->inventory);
        ($this->actAsOutlet)($this->outletA);

        $hiddenTopLevel = [
            'cost_input_mode',
            'gross_total_cost',
            'unit_cost',
            'discount_amount',
            'allocated_extra_cost',
            'unit_cost_snapshot',
            'wac_before',
        ];
        $hiddenPayload = [
            'cost_input_mode',
            'gross_total_cost',
            'unit_cost',
            'discount_amount',
            'allocated_extra_cost',
        ];

        $response = $this->getJson('/api/v1/backoffice/inventory/movement-requests')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('data.0.id', $this->requestA->id)
            ->assertJsonPath('data.0.payload.reason', 'Pembelian harga melonjak');

        foreach ($hiddenTopLevel as $field) {
            $response->assertJsonMissingPath("data.0.{$field}");
        }
        foreach ($hiddenPayload as $field) {
            $response->assertJsonMissingPath("data.0.payload.{$field}");
        }

        $row = $response->json('data.0');
        foreach ($hiddenTopLevel as $field) {
            expect($row)->not->toHaveKey($field);
        }
        foreach ($hiddenPayload as $field) {
            expect($row['payload'])->not->toHaveKey($field);
        }
        expect($row['payload'])->toHaveKey('reason')
            ->and($row['payload'])->toHaveKey('input_qty');
    });

    it('still shows the cost fields to admin and manager', function () {
        foreach ([$this->admin, $this->manager] as $user) {
            Sanctum::actingAs($user);
            ($this->actAsOutlet)($this->outletA);

            $this->getJson('/api/v1/backoffice/inventory/movements')
                ->assertStatus(Response::HTTP_OK)
                ->assertJsonPath('data.0.cost_input_mode', 'total')
                ->assertJsonPath('data.0.gross_total_cost', '150000.00')
                ->assertJsonPath('data.0.discount_amount', '5000.00')
                ->assertJsonPath('data.0.allocated_extra_cost', '2000.00')
                ->assertJsonPath('data.0.net_total_cost', '147000.00')
                ->assertJsonPath('data.0.cost_source', 'purchase')
                ->assertJsonPath('data.0.unit_cost_snapshot', '14700.0000');

            $this->getJson('/api/v1/backoffice/inventory/movement-requests')
                ->assertStatus(Response::HTTP_OK)
                ->assertJsonPath('data.0.cost_input_mode', 'total')
                ->assertJsonPath('data.0.gross_total_cost', '300000')
                ->assertJsonPath('data.0.payload.gross_total_cost', '300000')
                ->assertJsonPath('data.0.unit_cost_snapshot', '30000.0000');
        }
    });
});
