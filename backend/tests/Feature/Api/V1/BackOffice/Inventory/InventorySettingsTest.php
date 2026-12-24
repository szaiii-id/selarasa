<?php

use App\Enums\Role;
use App\Models\InventorySetting;
use App\Models\Outlet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => Role::Admin->value, 'is_active' => true, 'username' => 'admin_settings']);
    $this->manager = User::factory()->create(['role' => Role::Manager->value, 'is_active' => true, 'username' => 'manager_settings']);
    $this->inventory = User::factory()->create(['role' => Role::Inventory->value, 'is_active' => true, 'username' => 'inventory_settings']);
    $this->cashier = User::factory()->create(['role' => Role::Cashier->value, 'is_active' => true, 'username' => 'cashier_settings']);

    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();

    assignOutlet($this->manager, $this->outlet);
    assignOutlet($this->inventory, $this->outlet);
    assignOutlet($this->cashier, $this->outlet);
});

describe('reading inventory settings', function () {

    it('returns the default outlet settings', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/backoffice/inventory/settings')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('data.outlet_id', $this->outlet->id)
            ->assertJsonPath('data.outlet_code', Outlet::DEFAULT_CODE)
            ->assertJsonPath('data.cost_variance_threshold_percent', '30.00');
    });

    it('lets every back-office role read the settings', function (string $role) {
        Sanctum::actingAs($this->{$role});

        $this->getJson('/api/v1/backoffice/inventory/settings')
            ->assertStatus(Response::HTTP_OK);
    })->with(['admin', 'manager', 'inventory']);

    it('forbids cashiers', function () {
        Sanctum::actingAs($this->cashier);

        $this->getJson('/api/v1/backoffice/inventory/settings')
            ->assertStatus(Response::HTTP_FORBIDDEN);
    });
});

describe('updating inventory settings', function () {

    it('lets an admin change the anomaly threshold', function () {
        Sanctum::actingAs($this->admin);

        $this->putJson('/api/v1/backoffice/inventory/settings', [
            'cost_variance_threshold_percent' => '12.50',
        ])
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('data.cost_variance_threshold_percent', '12.50');

        expect(InventorySetting::query()->where('outlet_id', $this->outlet->id)->value('cost_variance_threshold_percent'))
            ->toBe('12.50');
    });

    it('forbids managers and inventory from changing it', function (string $role) {
        Sanctum::actingAs($this->{$role});

        $this->putJson('/api/v1/backoffice/inventory/settings', [
            'cost_variance_threshold_percent' => '12.50',
        ])->assertStatus(Response::HTTP_FORBIDDEN);

        expect(InventorySetting::query()->where('outlet_id', $this->outlet->id)->value('cost_variance_threshold_percent'))
            ->toBe('30.00');
    })->with(['manager', 'inventory']);

    it('validates the threshold range', function (array $payload, string $field) {
        Sanctum::actingAs($this->admin);

        $this->putJson('/api/v1/backoffice/inventory/settings', $payload)
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors($field);
    })->with([
        'above 100' => [['cost_variance_threshold_percent' => '100.01'], 'cost_variance_threshold_percent'],
        'negative' => [['cost_variance_threshold_percent' => '-1'], 'cost_variance_threshold_percent'],
        'not a number' => [['cost_variance_threshold_percent' => 'abc'], 'cost_variance_threshold_percent'],
        'missing' => [[], 'cost_variance_threshold_percent'],
    ]);
});
