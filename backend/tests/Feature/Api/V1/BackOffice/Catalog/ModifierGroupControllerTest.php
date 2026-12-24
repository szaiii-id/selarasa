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

    $this->url = '/api/v1/backoffice/catalog/modifier-groups';

    $this->group = fn (array $attributes = []): ModifierGroup => ModifierGroup::factory()->create($attributes);

    $this->option = function (ModifierGroup $group, array $attributes = []): ModifierOption {
        $option = ModifierOption::factory()->create([
            'modifier_group_id' => $group->id,
            ...$attributes,
        ]);

        OutletModifierOption::factory()->create([
            'outlet_id' => $this->outlet->id,
            'modifier_option_id' => $option->id,
            'price_delta' => '3000.00',
            'is_available' => true,
            'unavailable_reason' => null,
        ]);

        return $option;
    };
});

// ==========================================
// AUTHORIZATION
// ==========================================

describe('authorization', function () {

    it('lets back-office roles list and view groups', function (string $role) {
        $group = ($this->group)();

        Sanctum::actingAs($this->{$role});

        $this->getJson($this->url)->assertOk()->assertJsonStructure(['data', 'meta']);
        $this->getJson("{$this->url}/{$group->id}")->assertOk()->assertJsonPath('data.id', $group->id);
    })->with(['admin', 'manager', 'inventory']);

    it('forbids cashier from every group endpoint', function () {
        $group = ($this->group)();

        Sanctum::actingAs($this->cashier);

        $this->getJson($this->url)->assertForbidden();
        $this->getJson("{$this->url}/{$group->id}")->assertForbidden();
        $this->postJson($this->url, ['name' => 'Baru'])->assertForbidden();
        $this->putJson("{$this->url}/{$group->id}", ['name' => 'Baru', 'expected_version' => 0])->assertForbidden();
        $this->deleteJson("{$this->url}/{$group->id}")->assertForbidden();
    });

    it('keeps inventory read-only', function () {
        $group = ($this->group)();

        Sanctum::actingAs($this->inventory);

        $this->getJson($this->url)->assertOk();
        $this->getJson("{$this->url}/{$group->id}")->assertOk();
        $this->postJson($this->url, ['name' => 'Baru'])->assertForbidden();
        $this->putJson("{$this->url}/{$group->id}", ['name' => 'Baru', 'expected_version' => 0])->assertForbidden();
        $this->deleteJson("{$this->url}/{$group->id}")->assertForbidden();
    });

    it('lets admin and manager manage groups', function (string $role) {
        Sanctum::actingAs($this->{$role});

        $created = $this->postJson($this->url, [
            'name' => 'Pilihan Susu',
            'selection_type' => 'multiple',
            'min_select' => 1,
            'max_select' => 3,
        ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Pilihan Susu')
            ->assertJsonPath('data.version', 0)
            ->json('data');

        $this->putJson("{$this->url}/{$created['id']}", [
            'name' => 'Pilihan Susu Dingin',
            'expected_version' => 0,
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Pilihan Susu Dingin')
            ->assertJsonPath('data.version', 1);

        $this->deleteJson("{$this->url}/{$created['id']}")->assertOk();

        $this->assertSoftDeleted('modifier_groups', ['id' => $created['id']]);
    })->with(['admin', 'manager']);
});

// ==========================================
// INDEX
// ==========================================

describe('index', function () {

    it('returns every group without pagination when all=true', function () {
        Sanctum::actingAs($this->admin);
        ($this->group)(); // 1
        ($this->group)(); // 2
        ($this->group)(); // 3

        $response = $this->getJson("{$this->url}?all=true")->assertOk();

        expect($response->json('data'))->toHaveCount(3)
            ->and($response->json('meta'))->toBeNull();

        $this->getJson($this->url)->assertOk()->assertJsonPath('meta.total', 3);
    });

    it('filters by search, selection type and active state', function () {
        Sanctum::actingAs($this->admin);
        ($this->group)(['name' => 'Pilihan Susu', 'selection_type' => 'single']);
        ($this->group)(['name' => 'Extra Topping', 'selection_type' => 'multiple']);
        ($this->group)(['name' => 'Level Gula', 'is_active' => false]);

        $this->getJson($this->url.'?search=Susu')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Pilihan Susu');

        $this->getJson($this->url.'?selection_type=multiple')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Extra Topping');

        $this->getJson($this->url.'?is_active=false')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Level Gula');
    });

    it('validates index filters', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson($this->url.'?selection_type=invalid')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['selection_type']);
    });
});

// ==========================================
// SHOW
// ==========================================

describe('show', function () {

    it('returns options with outlet settings and counts', function () {
        Sanctum::actingAs($this->admin);
        $group = ($this->group)();
        $option = ($this->option)($group, ['name' => 'Oat Milk', 'default_price_delta' => '3000.00']);

        $this->getJson("{$this->url}/{$group->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $group->id)
            ->assertJsonPath('data.options_count', 1)
            ->assertJsonPath('data.options.0.id', $option->id)
            ->assertJsonPath('data.options.0.default_price_delta', '3000.00')
            ->assertJsonPath('data.options.0.outlet_settings.0.price_delta', '3000.00')
            ->assertJsonPath('data.options.0.outlet_settings.0.unavailable_reason', null);
    });

    it('hides every money field from inventory, nested included', function () {
        Sanctum::actingAs($this->inventory);
        $group = ($this->group)();
        $option = ($this->option)($group);

        $option->outletSettings()->update(['unavailable_reason' => 'Sold out']);

        $response = $this->getJson("{$this->url}/{$group->id}")->assertOk();

        $optionPayload = $response->json('data.options.0');
        $settingPayload = $optionPayload['outlet_settings'][0];

        expect($optionPayload)->not->toHaveKey('default_price_delta')
            ->and($settingPayload)->not->toHaveKey('price_delta')
            ->and($settingPayload)->not->toHaveKey('unavailable_reason')
            ->and($settingPayload['is_available'])->toBeTrue();
    });

    it('returns 404 for a missing or soft-deleted group', function () {
        Sanctum::actingAs($this->admin);
        $group = ($this->group)();
        $group->delete();

        $this->getJson("{$this->url}/{$group->id}")->assertNotFound();
        $this->getJson("{$this->url}/999999")->assertNotFound();
    });
});

// ==========================================
// WRITE VALIDATION
// ==========================================

describe('write validation', function () {

    it('rejects a duplicate name case-insensitively', function () {
        Sanctum::actingAs($this->admin);
        ($this->group)(['name' => 'Pilihan Susu']);

        $this->postJson($this->url, ['name' => 'pilihan susu'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);
    });

    it('rejects a single-select group with max above one', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, [
            'name' => 'Ukuran',
            'selection_type' => 'single',
            'min_select' => 0,
            'max_select' => 2,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['max_select']);
    });

    it('rejects max below min', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, [
            'name' => 'Topping',
            'selection_type' => 'multiple',
            'min_select' => 3,
            'max_select' => 2,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['max_select']);
    });

    it('rejects a stale expected_version with 409', function () {
        Sanctum::actingAs($this->admin);
        $group = ($this->group)(['version' => 2]);

        $this->putJson("{$this->url}/{$group->id}", [
            'name' => 'Baru',
            'expected_version' => 1,
        ])->assertStatus(409);
    });

    it('requires expected_version on update', function () {
        Sanctum::actingAs($this->admin);
        $group = ($this->group)();

        $this->putJson("{$this->url}/{$group->id}", ['name' => 'Baru'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['expected_version']);
    });
});
