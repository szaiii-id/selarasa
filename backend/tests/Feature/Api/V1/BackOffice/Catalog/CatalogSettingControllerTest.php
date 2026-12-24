<?php

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\OutletCatalogSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();

    // The migration seeds the default outlet row; start from a clean slate.
    OutletCatalogSetting::query()->delete();

    $this->admin = User::factory()->create(['role' => Role::Admin->value]);
    $this->manager = assignOutlet(User::factory()->create(['role' => Role::Manager->value]));
    $this->inventory = assignOutlet(User::factory()->create(['role' => Role::Inventory->value]));
    $this->cashier = assignOutlet(User::factory()->create(['role' => Role::Cashier->value]));

    $this->url = '/api/v1/backoffice/catalog/settings';
});

describe('read settings', function () {

    it('returns the 35 percent default without creating a row', function () {
        Sanctum::actingAs($this->manager);

        $this->getJson($this->url)
            ->assertOk()
            ->assertJsonPath('data.target_food_cost_percent', '35.00')
            ->assertJsonPath('data.updated_by', null)
            ->assertJsonPath('data.updated_at', null);

        expect(OutletCatalogSetting::query()->count())->toBe(0);
    });

    it('returns the stored target of the active outlet', function () {
        OutletCatalogSetting::factory()->create([
            'outlet_id' => $this->outlet->id,
            'target_food_cost_percent' => '42.50',
        ]);

        Sanctum::actingAs($this->admin);

        $this->getJson($this->url)
            ->assertOk()
            ->assertJsonPath('data.target_food_cost_percent', '42.50');
    });
});

describe('update settings', function () {

    it('creates the outlet row and records who changed it', function () {
        Sanctum::actingAs($this->admin);

        $this->putJson($this->url, ['target_food_cost_percent' => '42.5'])
            ->assertOk()
            ->assertJsonPath('data.target_food_cost_percent', '42.50')
            ->assertJsonPath('data.updated_by', $this->admin->id);

        $setting = OutletCatalogSetting::query()->sole();

        expect($setting->outlet_id)->toBe($this->outlet->id)
            ->and($setting->target_food_cost_percent)->toBe('42.50')
            ->and($setting->updated_by)->toBe($this->admin->id);
    });

    it('updates the existing row instead of creating a second one', function () {
        $setting = OutletCatalogSetting::factory()->create([
            'outlet_id' => $this->outlet->id,
            'target_food_cost_percent' => '20.00',
        ]);

        Sanctum::actingAs($this->admin);

        $this->putJson($this->url, ['target_food_cost_percent' => '30.00'])->assertOk();

        expect(OutletCatalogSetting::query()->count())->toBe(1)
            ->and($setting->fresh()->target_food_cost_percent)->toBe('30.00');
    });

    it('only touches the active outlet', function () {
        $other = Outlet::factory()->create(['code' => 'OUTLET-02']);
        $otherSetting = OutletCatalogSetting::factory()->create([
            'outlet_id' => $other->id,
            'target_food_cost_percent' => '10.00',
        ]);

        Sanctum::actingAs($this->admin);

        $this->putJson($this->url, ['target_food_cost_percent' => '55.00'])->assertOk();

        expect($otherSetting->fresh()->target_food_cost_percent)->toBe('10.00')
            ->and(OutletCatalogSetting::query()->where('outlet_id', $this->outlet->id)->value('target_food_cost_percent'))
            ->toBe('55.00');
    });

    it('accepts the boundary values', function (string $percent, string $stored) {
        Sanctum::actingAs($this->admin);

        $this->putJson($this->url, ['target_food_cost_percent' => $percent])
            ->assertOk()
            ->assertJsonPath('data.target_food_cost_percent', $stored);
    })->with([
        ['0.01', '0.01'],
        ['100', '100.00'],
        ['100.00', '100.00'],
        ['35', '35.00'],
    ]);

    it('rejects an invalid target', function (string $percent) {
        Sanctum::actingAs($this->admin);

        $this->putJson($this->url, ['target_food_cost_percent' => $percent])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['target_food_cost_percent']);

        expect(OutletCatalogSetting::query()->count())->toBe(0);
    })->with(['0', '0.00', '100.01', '1e2', '12.345', '-1', 'abc', '']);

    it('requires the target', function () {
        Sanctum::actingAs($this->admin);

        $this->putJson($this->url, [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['target_food_cost_percent']);
    });
});

describe('settings role matrix', function () {

    it('lets admin read and write', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson($this->url)->assertOk();
        $this->putJson($this->url, ['target_food_cost_percent' => '40.00'])->assertOk();
    });

    it('lets manager read but not write', function () {
        Sanctum::actingAs($this->manager);

        $this->getJson($this->url)->assertOk();
        $this->putJson($this->url, ['target_food_cost_percent' => '40.00'])->assertForbidden();
    });

    it('forbids inventory from reading and writing', function () {
        Sanctum::actingAs($this->inventory);

        $this->getJson($this->url)->assertForbidden();
        $this->putJson($this->url, ['target_food_cost_percent' => '40.00'])->assertForbidden();
    });

    it('forbids cashier from reading and writing', function () {
        Sanctum::actingAs($this->cashier);

        $this->getJson($this->url)->assertForbidden();
        $this->putJson($this->url, ['target_food_cost_percent' => '40.00'])->assertForbidden();
    });
});
