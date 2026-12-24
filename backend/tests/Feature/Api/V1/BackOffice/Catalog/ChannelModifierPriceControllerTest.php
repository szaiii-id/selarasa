<?php

use App\Enums\Role;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\Outlet;
use App\Models\OutletModifierChannelPrice;
use App\Models\OutletModifierOption;
use App\Models\SalesChannel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => Role::Admin->value]);
    $this->manager = assignOutlet(User::factory()->create(['role' => Role::Manager->value]));
    $this->inventory = assignOutlet(User::factory()->create(['role' => Role::Inventory->value]));

    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
    $this->channel = SalesChannel::factory()->create();

    $this->group = ModifierGroup::factory()->create();
    $this->option = ModifierOption::factory()->create([
        'modifier_group_id' => $this->group->id,
        'default_price_delta' => '3000.00',
    ]);
    $this->outletOption = OutletModifierOption::factory()->create([
        'outlet_id' => $this->outlet->id,
        'modifier_option_id' => $this->option->id,
        'price_delta' => '3000.00',
    ]);

    $this->url = "/api/v1/backoffice/catalog/sales-channels/{$this->channel->id}/modifier-prices";
});

describe('modifier channel prices', function () {
    it('lets admin and manager maintain prices and forbids inventory', function () {
        Sanctum::actingAs($this->manager);

        $this->getJson($this->url)
            ->assertOk()
            ->assertJsonPath('data.0.modifier_option_id', $this->option->id)
            ->assertJsonPath('data.0.status', 'channel_price_missing');

        $this->putJson("{$this->url}/{$this->option->id}", [
            'price_delta' => '4500.00',
            'expected_version' => 0,
        ])->assertOk()
            ->assertJsonPath('data.price_delta', '4500.00')
            ->assertJsonPath('data.version', 1);

        Sanctum::actingAs($this->inventory);

        $this->getJson($this->url)->assertForbidden();
        $this->putJson("{$this->url}/{$this->option->id}", ['price_delta' => '1.00', 'expected_version' => 1])->assertForbidden();
        $this->patchJson("{$this->url}/{$this->option->id}/availability", ['is_available_on_channel' => false, 'expected_version' => 1])->assertForbidden();
    });

    it('patches availability of an existing row', function () {
        Sanctum::actingAs($this->admin);
        OutletModifierChannelPrice::factory()->create([
            'outlet_id' => $this->outlet->id,
            'modifier_option_id' => $this->option->id,
            'sales_channel_id' => $this->channel->id,
            'version' => 1,
        ]);

        $this->patchJson("{$this->url}/{$this->option->id}/availability", [
            'is_available_on_channel' => false,
            'unavailable_reason' => 'Sold out',
            'expected_version' => 1,
        ])->assertOk()
            ->assertJsonPath('data.is_available_on_channel', false)
            ->assertJsonPath('data.unavailable_reason', 'Sold out')
            ->assertJsonPath('data.version', 2);
    });

    it('filters by modifier group and search', function () {
        Sanctum::actingAs($this->admin);

        $byGroup = $this->getJson("{$this->url}?modifier_group_id={$this->group->id}")->assertOk();
        $bySearch = $this->getJson("{$this->url}?search={$this->group->name}")->assertOk();

        expect($byGroup->json('data'))->toHaveCount(1)
            ->and($bySearch->json('data'))->toHaveCount(1);
    });
});
