<?php

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => Role::Admin->value, 'is_active' => true, 'username' => 'admin_sanitize']);
    $this->inventory = User::factory()->create(['role' => Role::Inventory->value, 'is_active' => true, 'username' => 'inventory_sanitize']);

    $this->movement = StockMovement::factory()->create([
        'outlet_id' => Outlet::query()->where('code', Outlet::DEFAULT_CODE)->value('id'),
        'movement_type' => 'PURCHASE_IN',
        'value_before' => '100000',
        'value_delta' => '50000',
        'value_after' => '150000',
        'wac_before' => '10000',
        'wac_after' => '15000',
    ]);
    assignOutlet($this->inventory);
});

describe('movement recap sanitization per role', function () {

    it('shows the movement valuation to admin', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/backoffice/inventory/movements')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('data.0.value_before', '100000.0000')
            ->assertJsonPath('data.0.value_delta', '50000.0000')
            ->assertJsonPath('data.0.value_after', '150000.0000');
    });

    it('hides the cost trail from inventory', function () {
        Sanctum::actingAs($this->inventory);

        $response = $this->getJson('/api/v1/backoffice/inventory/movements')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonMissingPath('data.0.unit_cost_snapshot')
            ->assertJsonMissingPath('data.0.wac_before')
            ->assertJsonMissingPath('data.0.wac_after')
            ->assertJsonMissingPath('data.0.value_before')
            ->assertJsonMissingPath('data.0.value_delta')
            ->assertJsonMissingPath('data.0.value_after');

        $row = $response->json('data.0');

        expect($row)->not->toHaveKey('unit_cost_snapshot')
            ->and($row)->not->toHaveKey('wac_before')
            ->and($row)->not->toHaveKey('wac_after')
            ->and($row)->not->toHaveKey('value_before')
            ->and($row)->not->toHaveKey('value_delta')
            ->and($row)->not->toHaveKey('value_after');
    });
});
