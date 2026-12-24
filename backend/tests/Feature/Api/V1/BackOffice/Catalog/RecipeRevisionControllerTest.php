<?php

use App\Enums\Role;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\VariantRecipeRevision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => Role::Admin->value]);
    $this->manager = assignOutlet(User::factory()->create(['role' => Role::Manager->value]));
    $this->inventory = assignOutlet(User::factory()->create(['role' => Role::Inventory->value]));
    $this->cashier = assignOutlet(User::factory()->create(['role' => Role::Cashier->value]));

    $this->variant = ProductVariant::factory()->create([
        'product_id' => Product::factory()->create(['stock_mode' => 'recipe'])->id,
    ]);

    $this->otherVariant = ProductVariant::factory()->create([
        'product_id' => Product::factory()->create(['stock_mode' => 'recipe'])->id,
    ]);

    $this->revisionsUrl = fn (ProductVariant $variant): string => "/api/v1/backoffice/catalog/variants/{$variant->id}/recipe/revisions";

    $this->snapshot = fn (int $materialId, int $unitId, string $netQty): array => [
        'raw_material_id' => $materialId,
        'unit_id' => $unitId,
        'net_qty' => $netQty,
        'yield_percent' => '100',
        'net_qty_base' => $netQty,
        'gross_qty_base' => $netQty,
    ];

    $this->revision = function (
        ProductVariant $variant,
        int $version,
        array $snapshot,
        array $overrides = []
    ): VariantRecipeRevision {
        return VariantRecipeRevision::factory()->create([
            'product_variant_id' => $variant->id,
            'version' => $version,
            'change_type' => 'update',
            'items_snapshot' => $snapshot,
            'changed_by' => $this->admin->id,
            ...$overrides,
        ]);
    };
});

describe('list revisions', function () {

    it('lists versions newest first with their metadata', function () {
        ($this->revision)($this->variant, 1, [], ['change_type' => 'create', 'reason' => 'Awal']);
        ($this->revision)($this->variant, 2, [], ['change_type' => 'copy', 'source_version' => 1]);

        Sanctum::actingAs($this->admin);

        $this->getJson(($this->revisionsUrl)($this->variant))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.version', 2)
            ->assertJsonPath('data.0.change_type', 'copy')
            ->assertJsonPath('data.0.source_version', 1)
            ->assertJsonPath('data.0.changed_by', $this->admin->id)
            ->assertJsonPath('data.0.changed_by_name', $this->admin->name)
            ->assertJsonPath('data.1.version', 1)
            ->assertJsonPath('data.1.change_type', 'create')
            ->assertJsonPath('data.1.reason', 'Awal');
    });

    it('paginates the revision history', function () {
        foreach (range(1, 16) as $version) {
            ($this->revision)($this->variant, $version, []);
        }

        Sanctum::actingAs($this->admin);

        $this->getJson(($this->revisionsUrl)($this->variant))
            ->assertOk()
            ->assertJsonCount(15, 'data')
            ->assertJsonPath('data.0.version', 16)
            ->assertJsonPath('meta.total', 16)
            ->assertJsonPath('meta.per_page', 15);
    });

    it('only lists revisions of the requested variant', function () {
        ($this->revision)($this->variant, 1, []);
        ($this->revision)($this->otherVariant, 1, []);

        Sanctum::actingAs($this->admin);

        $this->getJson(($this->revisionsUrl)($this->variant))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 1);
    });

    it('answers 404 for a variant that does not exist', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/backoffice/catalog/variants/999999/recipe/revisions')->assertNotFound();
    });
});

describe('show revision', function () {

    it('returns the snapshot and a diff against the previous version', function () {
        $gram = 1;
        $milliliter = 2;

        ($this->revision)($this->variant, 1, [
            ($this->snapshot)(10, $gram, '100.0000'),
            ($this->snapshot)(20, $gram, '50.0000'),
            ($this->snapshot)(30, $milliliter, '10.0000'),
        ]);

        $current = ($this->revision)($this->variant, 2, [
            ($this->snapshot)(10, $gram, '120.0000'),
            ($this->snapshot)(20, $milliliter, '50.0000'),
            ($this->snapshot)(40, $gram, '5.0000'),
        ]);

        Sanctum::actingAs($this->admin);

        $this->getJson(($this->revisionsUrl)($this->variant)."/{$current->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $current->id)
            ->assertJsonPath('data.version', 2)
            ->assertJsonCount(3, 'data.items_snapshot')
            // added: only material 40
            ->assertJsonCount(1, 'data.diff.added')
            ->assertJsonPath('data.diff.added.0.raw_material_id', 40)
            ->assertJsonPath('data.diff.added.0.unit_id', $gram)
            ->assertJsonPath('data.diff.added.0.net_qty', '5.0000')
            // removed: only material 30
            ->assertJsonCount(1, 'data.diff.removed')
            ->assertJsonPath('data.diff.removed.0.raw_material_id', 30)
            // changed: net quantity and unit, ordered by material id
            ->assertJsonCount(2, 'data.diff.changed')
            ->assertJsonPath('data.diff.changed.0.raw_material_id', 10)
            ->assertJsonPath('data.diff.changed.0.net_qty', '120.0000')
            ->assertJsonPath('data.diff.changed.0.previous_net_qty', '100.0000')
            ->assertJsonPath('data.diff.changed.1.raw_material_id', 20)
            ->assertJsonPath('data.diff.changed.1.unit_id', $milliliter)
            ->assertJsonPath('data.diff.changed.1.previous_unit_id', $gram);
    });

    it('treats equal quantities with different padding as unchanged', function () {
        ($this->revision)($this->variant, 1, [($this->snapshot)(10, 1, '100.0000')]);
        $current = ($this->revision)($this->variant, 2, [($this->snapshot)(10, 1, '100')]);

        Sanctum::actingAs($this->admin);

        $this->getJson(($this->revisionsUrl)($this->variant)."/{$current->id}")
            ->assertOk()
            ->assertJsonPath('data.diff.added', [])
            ->assertJsonPath('data.diff.removed', [])
            ->assertJsonPath('data.diff.changed', []);
    });

    it('reports an empty diff for the first revision', function () {
        $first = ($this->revision)($this->variant, 1, [($this->snapshot)(10, 1, '100.0000')], ['change_type' => 'create']);

        Sanctum::actingAs($this->admin);

        $this->getJson(($this->revisionsUrl)($this->variant)."/{$first->id}")
            ->assertOk()
            ->assertJsonPath('data.diff.added', [])
            ->assertJsonPath('data.diff.removed', [])
            ->assertJsonPath('data.diff.changed', []);
    });

    it('answers 404 when the revision belongs to another variant', function () {
        $foreign = ($this->revision)($this->otherVariant, 1, []);

        Sanctum::actingAs($this->admin);

        $this->getJson(($this->revisionsUrl)($this->variant)."/{$foreign->id}")->assertNotFound();
    });

    it('answers 404 for an unknown revision', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson(($this->revisionsUrl)($this->variant).'/999999')->assertNotFound();
    });
});

describe('revision role matrix', function () {

    it('lets back-office roles read the history', function (string $role) {
        $revision = ($this->revision)($this->variant, 1, []);

        Sanctum::actingAs($this->{$role});

        $this->getJson(($this->revisionsUrl)($this->variant))->assertOk();
        $this->getJson(($this->revisionsUrl)($this->variant)."/{$revision->id}")->assertOk();
    })->with(['admin', 'manager', 'inventory']);

    it('forbids cashier from the history', function () {
        $revision = ($this->revision)($this->variant, 1, []);

        Sanctum::actingAs($this->cashier);

        $this->getJson(($this->revisionsUrl)($this->variant))->assertForbidden();
        $this->getJson(($this->revisionsUrl)($this->variant)."/{$revision->id}")->assertForbidden();
    });

    it('hides every rupiah field from inventory', function () {
        $revision = ($this->revision)($this->variant, 1, [($this->snapshot)(10, 1, '100.0000')]);

        Sanctum::actingAs($this->inventory);

        $response = $this->getJson(($this->revisionsUrl)($this->variant)."/{$revision->id}")
            ->assertOk()
            ->assertJsonPath('data.items_snapshot.0.raw_material_id', 10);

        foreach ([
            'data.items_snapshot.0.wac_unit_cost',
            'data.items_snapshot.0.line_hpp',
            'data.diff.added.0.wac_unit_cost',
            'data.diff.added.0.line_hpp',
            'data.total_hpp',
        ] as $path) {
            $response->assertJsonMissingPath($path);
        }
    });
});
