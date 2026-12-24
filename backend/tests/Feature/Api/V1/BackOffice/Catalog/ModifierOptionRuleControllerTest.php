<?php

use App\Enums\Role;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\ModifierRecipeRule;
use App\Models\Outlet;
use App\Models\OutletModifierOption;
use App\Models\RawMaterial;
use App\Models\Unit;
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

    $this->base = '/api/v1/backoffice/catalog';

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
        ]);

        return $option;
    };

    $this->material = fn (array $attributes = []): RawMaterial => RawMaterial::factory()->create($attributes);

    $this->optionUrl = fn (ModifierOption $option): string => "{$this->base}/modifier-options/{$option->id}";
    $this->rulesUrl = fn (ModifierOption $option): string => "{$this->base}/modifier-options/{$option->id}/rules";
});

// ==========================================
// AUTHORIZATION
// ==========================================

describe('authorization', function () {

    it('lets inventory read rules but not write them', function () {
        $group = ($this->group)();
        $option = ($this->option)($group);

        Sanctum::actingAs($this->inventory);

        $this->getJson(($this->rulesUrl)($option))->assertOk();

        $this->putJson(($this->rulesUrl)($option), [
            'expected_version' => 0,
            'rules' => [],
        ])->assertForbidden();
    });

    it('forbids cashier from every option and rule endpoint', function () {
        $group = ($this->group)();
        $option = ($this->option)($group);

        Sanctum::actingAs($this->cashier);

        $this->postJson("{$this->base}/modifier-groups/{$group->id}/options", ['name' => 'Baru'])->assertForbidden();
        $this->putJson(($this->optionUrl)($option), ['name' => 'Baru', 'expected_version' => 0])->assertForbidden();
        $this->deleteJson(($this->optionUrl)($option))->assertForbidden();
        $this->getJson(($this->rulesUrl)($option))->assertForbidden();
        $this->putJson(($this->rulesUrl)($option), ['expected_version' => 0, 'rules' => []])->assertForbidden();
    });

    it('forbids inventory from mutating options', function () {
        $group = ($this->group)();
        $option = ($this->option)($group);

        Sanctum::actingAs($this->inventory);

        $this->postJson("{$this->base}/modifier-groups/{$group->id}/options", ['name' => 'Baru'])->assertForbidden();
        $this->putJson(($this->optionUrl)($option), ['name' => 'Baru', 'expected_version' => 0])->assertForbidden();
        $this->deleteJson(($this->optionUrl)($option))->assertForbidden();
    });
});

// ==========================================
// OPTIONS
// ==========================================

describe('options', function () {

    it('seeds the active outlet setting from the option template', function () {
        $group = ($this->group)();

        Sanctum::actingAs($this->admin);

        $this->postJson("{$this->base}/modifier-groups/{$group->id}/options", [
            'name' => 'Oat Milk',
            'default_price_delta' => '4000.00',
        ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Oat Milk')
            ->assertJsonPath('data.default_price_delta', '4000.00')
            ->assertJsonPath('data.outlet_settings.0.outlet_id', $this->outlet->id)
            ->assertJsonPath('data.outlet_settings.0.price_delta', '4000.00')
            ->assertJsonPath('data.outlet_settings.0.is_available', true);
    });

    it('rejects a duplicate name within the group case-insensitively', function () {
        $group = ($this->group)();
        ($this->option)($group, ['name' => 'Oat Milk']);

        Sanctum::actingAs($this->admin);

        $this->postJson("{$this->base}/modifier-groups/{$group->id}/options", ['name' => 'oat milk'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);
    });

    it('allows the same option name in another group', function () {
        ($this->option)(($this->group)(), ['name' => 'Oat Milk']);
        $other = ($this->group)();

        Sanctum::actingAs($this->admin);

        $this->postJson("{$this->base}/modifier-groups/{$other->id}/options", ['name' => 'Oat Milk'])
            ->assertCreated();
    });

    it('rejects a 51st option in one group', function () {
        $group = ($this->group)();

        for ($i = 0; $i < 50; $i++) {
            ModifierOption::factory()->create([
                'modifier_group_id' => $group->id,
                'name' => "Option {$i}",
            ]);
        }

        Sanctum::actingAs($this->admin);

        $this->postJson("{$this->base}/modifier-groups/{$group->id}/options", ['name' => 'One Too Many'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['modifier_group_id']);
    });

    it('updates with expected_version and never rewrites the outlet price', function () {
        $group = ($this->group)();
        $option = ($this->option)($group);

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->optionUrl)($option), [
            'name' => 'Oat Milk',
            'default_price_delta' => '5000.00',
            'expected_version' => 0,
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Oat Milk')
            ->assertJsonPath('data.default_price_delta', '5000.00')
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.outlet_settings.0.price_delta', '3000.00');

        expect(OutletModifierOption::query()
            ->where('modifier_option_id', $option->id)
            ->value('price_delta'))->toBe('3000.00');
    });

    it('rejects a stale expected_version with 409', function () {
        $option = ($this->option)(($this->group)(), ['version' => 2]);

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->optionUrl)($option), [
            'name' => 'Baru',
            'expected_version' => 1,
        ])->assertStatus(409);
    });

    it('soft deletes an option and makes its rules unreachable', function () {
        $option = ($this->option)(($this->group)());

        Sanctum::actingAs($this->admin);

        $this->deleteJson(($this->optionUrl)($option))->assertOk();

        $this->assertSoftDeleted('modifier_options', ['id' => $option->id]);
        $this->getJson(($this->rulesUrl)($option))->assertNotFound();
    });

    it('treats options of a deleted group as gone', function () {
        $group = ($this->group)();
        $option = ($this->option)($group);

        Sanctum::actingAs($this->admin);

        $this->deleteJson("{$this->base}/modifier-groups/{$group->id}")->assertOk();

        $this->getJson(($this->rulesUrl)($option))->assertNotFound();
        $this->putJson(($this->optionUrl)($option), ['name' => 'Baru', 'expected_version' => 0])->assertNotFound();
        $this->postJson("{$this->base}/modifier-groups/{$group->id}/options", ['name' => 'Baru'])->assertNotFound();
    });
});

// ==========================================
// RULES
// ==========================================

describe('rules', function () {

    it('returns the rules with the option version', function () {
        $option = ($this->option)(($this->group)());
        $material = ($this->material)();
        ModifierRecipeRule::factory()->create([
            'modifier_option_id' => $option->id,
            'target_raw_material_id' => $material->id,
            'action' => 'REMOVE',
        ]);

        Sanctum::actingAs($this->admin);

        $this->getJson(($this->rulesUrl)($option))
            ->assertOk()
            ->assertJsonPath('data.modifier_option_id', $option->id)
            ->assertJsonPath('data.version', 0)
            ->assertJsonPath('data.rules.0.action', 'REMOVE')
            ->assertJsonPath('data.rules.0.target_raw_material_id', $material->id);
    });

    it('replaces all rules and bumps the option version', function () {
        $option = ($this->option)(($this->group)());
        $target = ($this->material)();
        $replacement = ($this->material)();
        $unit = Unit::factory()->create();

        ModifierRecipeRule::factory()->create([
            'modifier_option_id' => $option->id,
            'target_raw_material_id' => $target->id,
        ]);

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->rulesUrl)($option), [
            'expected_version' => 0,
            'rules' => [
                [
                    'action' => 'REPLACE',
                    'target_raw_material_id' => $target->id,
                    'replacement_raw_material_id' => $replacement->id,
                ],
                [
                    'action' => 'ADD',
                    'target_raw_material_id' => $replacement->id,
                    'qty' => '10.0000',
                    'unit_id' => $unit->id,
                ],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.rules.0.action', 'REPLACE')
            ->assertJsonPath('data.rules.1.action', 'ADD');

        expect($option->fresh()->version)->toBe(1)
            ->and(ModifierRecipeRule::query()->where('modifier_option_id', $option->id)->count())->toBe(2);
    });

    it('allows an empty rule set to clear the option', function () {
        $option = ($this->option)(($this->group)());
        ModifierRecipeRule::factory()->create(['modifier_option_id' => $option->id]);

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->rulesUrl)($option), [
            'expected_version' => 0,
            'rules' => [],
        ])
            ->assertOk()
            ->assertJsonPath('data.rules', []);

        expect(ModifierRecipeRule::query()->where('modifier_option_id', $option->id)->count())->toBe(0);
    });

    it('rejects a stale expected_version with 409', function () {
        $option = ($this->option)(($this->group)(), ['version' => 3]);

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->rulesUrl)($option), [
            'expected_version' => 2,
            'rules' => [],
        ])->assertStatus(409);
    });

    it('requires expected_version', function () {
        $option = ($this->option)(($this->group)());

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->rulesUrl)($option), ['rules' => []])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['expected_version']);
    });

    it('rejects more than 20 rules', function () {
        $option = ($this->option)(($this->group)());
        $material = ($this->material)();

        $rules = array_fill(0, 21, [
            'action' => 'REMOVE',
            'target_raw_material_id' => $material->id,
        ]);

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->rulesUrl)($option), [
            'expected_version' => 0,
            'rules' => $rules,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rules']);
    });

    it('rejects the same target twice', function () {
        $option = ($this->option)(($this->group)());
        $material = ($this->material)();

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->rulesUrl)($option), [
            'expected_version' => 0,
            'rules' => [
                ['action' => 'REMOVE', 'target_raw_material_id' => $material->id],
                ['action' => 'SCALE', 'target_raw_material_id' => $material->id, 'qty' => '0.5000'],
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rules.1.target_raw_material_id']);
    });

    it('validates the shape of every action', function () {
        $option = ($this->option)(($this->group)());
        $material = ($this->material)();
        $other = ($this->material)();
        $unit = Unit::factory()->create();

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->rulesUrl)($option), [
            'expected_version' => 0,
            'rules' => [
                ['action' => 'REMOVE', 'target_raw_material_id' => $material->id, 'qty' => '1.0000', 'unit_id' => $unit->id, 'replacement_raw_material_id' => $other->id],
                ['action' => 'REPLACE', 'target_raw_material_id' => $other->id, 'qty' => '1.0000'],
                ['action' => 'SCALE', 'target_raw_material_id' => $material->id, 'qty' => '0.5000', 'unit_id' => $unit->id],
                ['action' => 'ADD', 'target_raw_material_id' => $other->id, 'qty' => '1.0000'],
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'rules.0.qty',
                'rules.0.replacement_raw_material_id',
                'rules.1.replacement_raw_material_id',
                'rules.1.qty',
                'rules.2.unit_id',
                'rules.3.unit_id',
            ]);
    });

    it('rejects a replacement equal to the target', function () {
        $option = ($this->option)(($this->group)());
        $material = ($this->material)();

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->rulesUrl)($option), [
            'expected_version' => 0,
            'rules' => [[
                'action' => 'REPLACE',
                'target_raw_material_id' => $material->id,
                'replacement_raw_material_id' => $material->id,
            ]],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rules.0.replacement_raw_material_id']);
    });

    it('rejects a non-positive or malformed quantity', function () {
        $option = ($this->option)(($this->group)());
        $material = ($this->material)();

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->rulesUrl)($option), [
            'expected_version' => 0,
            'rules' => [
                ['action' => 'SCALE', 'target_raw_material_id' => $material->id, 'qty' => '0.0000'],
                ['action' => 'SCALE', 'target_raw_material_id' => ($this->material)()->id, 'qty' => '1e2'],
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rules.0.qty', 'rules.1.qty']);
    });

    it('rejects an inactive target material', function () {
        $option = ($this->option)(($this->group)());
        $material = ($this->material)(['is_active' => false]);

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->rulesUrl)($option), [
            'expected_version' => 0,
            'rules' => [['action' => 'REMOVE', 'target_raw_material_id' => $material->id]],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rules.0.target_raw_material_id']);
    });
});
