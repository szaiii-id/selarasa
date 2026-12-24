<?php

use App\Enums\Role;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\Outlet;
use App\Models\OutletModifierOption;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();

    $this->admin = User::factory()->create(['role' => Role::Admin->value]);
    $this->manager = assignOutlet(User::factory()->create(['role' => Role::Manager->value]));
    $this->inventory = assignOutlet(User::factory()->create(['role' => Role::Inventory->value]));
    $this->cashier = assignOutlet(User::factory()->create(['role' => Role::Cashier->value]));

    $this->group = ModifierGroup::factory()->create();
    $this->option = ModifierOption::factory()->create([
        'modifier_group_id' => $this->group->id,
        'default_price_delta' => '3000.00',
    ]);

    $this->url = fn (ModifierOption $option): string => "/api/v1/backoffice/catalog/modifier-options/{$option->id}/outlet-settings";
});

describe('authorization', function () {

    it('lets admin and manager update the outlet setting', function (string $role) {
        Sanctum::actingAs($this->{$role});

        $this->putJson(($this->url)($this->option), [
            'price_delta' => '4500.00',
            'is_available' => true,
        ])
            ->assertOk()
            ->assertJsonPath('data.outlet_id', $this->outlet->id)
            ->assertJsonPath('data.modifier_option_id', $this->option->id)
            ->assertJsonPath('data.price_delta', '4500.00');
    })->with(['admin', 'manager']);

    it('forbids inventory and cashier', function (string $role) {
        Sanctum::actingAs($this->{$role});

        $this->putJson(($this->url)($this->option), ['price_delta' => '4500.00'])
            ->assertForbidden();
    })->with(['inventory', 'cashier']);
});

describe('update', function () {

    it('updates price, availability and reason', function () {
        OutletModifierOption::factory()->create([
            'outlet_id' => $this->outlet->id,
            'modifier_option_id' => $this->option->id,
            'price_delta' => '3000.00',
            'is_available' => true,
        ]);

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->url)($this->option), [
            'price_delta' => '3500.00',
            'is_available' => false,
            'unavailable_reason' => 'Sold out',
        ])
            ->assertOk()
            ->assertJsonPath('data.price_delta', '3500.00')
            ->assertJsonPath('data.is_available', false)
            ->assertJsonPath('data.unavailable_reason', 'Sold out');
    });

    it('clears the reason when the option becomes available', function () {
        OutletModifierOption::factory()->create([
            'outlet_id' => $this->outlet->id,
            'modifier_option_id' => $this->option->id,
            'is_available' => false,
            'unavailable_reason' => 'Sold out',
        ]);

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->url)($this->option), [
            'price_delta' => '3000.00',
            'is_available' => true,
        ])
            ->assertOk()
            ->assertJsonPath('data.is_available', true)
            ->assertJsonPath('data.unavailable_reason', null);
    });

    it('creates the current outlet row when it is missing', function () {
        expect(OutletModifierOption::query()
            ->where('outlet_id', $this->outlet->id)
            ->where('modifier_option_id', $this->option->id)
            ->exists())->toBeFalse();

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->url)($this->option), ['price_delta' => '2500.00'])
            ->assertOk()
            ->assertJsonPath('data.price_delta', '2500.00')
            ->assertJsonPath('data.is_available', true);

        expect(OutletModifierOption::query()
            ->where('outlet_id', $this->outlet->id)
            ->where('modifier_option_id', $this->option->id)
            ->value('price_delta'))->toBe('2500.00');
    });

    it('never touches another outlet row', function () {
        $other = Outlet::factory()->create(['code' => 'OUTLET-02']);

        OutletModifierOption::factory()->create([
            'outlet_id' => $this->outlet->id,
            'modifier_option_id' => $this->option->id,
            'price_delta' => '1000.00',
        ]);
        $otherRow = OutletModifierOption::factory()->create([
            'outlet_id' => $other->id,
            'modifier_option_id' => $this->option->id,
            'price_delta' => '9000.00',
        ]);

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->url)($this->option), ['price_delta' => '2000.00'])->assertOk();

        expect($otherRow->fresh()->price_delta)->toBe('9000.00');
    });

    it('validates the payload', function () {
        Sanctum::actingAs($this->admin);

        $this->putJson(($this->url)($this->option), [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['price_delta']);

        $this->putJson(($this->url)($this->option), ['price_delta' => '-1'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['price_delta']);

        $this->putJson(($this->url)($this->option), ['price_delta' => '1.234'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['price_delta']);
    });

    it('returns 404 for a missing or soft-deleted option', function () {
        Sanctum::actingAs($this->admin);

        $this->putJson('/api/v1/backoffice/catalog/modifier-options/999999/outlet-settings', ['price_delta' => '1000.00'])
            ->assertNotFound();

        $this->option->delete();

        $this->putJson(($this->url)($this->option), ['price_delta' => '1000.00'])->assertNotFound();
    });
});
