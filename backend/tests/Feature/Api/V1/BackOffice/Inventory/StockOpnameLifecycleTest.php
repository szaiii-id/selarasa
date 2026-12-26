<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Models\Unit;
use App\Models\UnitConversion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(RefreshDatabase::class);

function opnameCreateSession(TestCase $test, User $actor, array $overrides = []): array
{
    Sanctum::actingAs($actor);

    $response = $test->postJson('/api/v1/backoffice/inventory/opnames', array_merge([
        'scope_type' => 'selected',
    ], $overrides));

    return [$response->json('data.id'), $response];
}

function opnameStart(TestCase $test, User $actor, int $id, array $payload = []): TestResponse
{
    Sanctum::actingAs($actor);

    return $test->postJson("/api/v1/backoffice/inventory/opnames/{$id}/start", $payload);
}

function opnameUpdate(TestCase $test, User $actor, int $id, int $version, array $items): TestResponse
{
    Sanctum::actingAs($actor);

    return $test->putJson("/api/v1/backoffice/inventory/opnames/{$id}/items", [
        'version' => $version,
        'items' => $items,
    ]);
}

function opnameAction(TestCase $test, User $actor, int $id, string $action, array $payload = [], array $headers = []): TestResponse
{
    Sanctum::actingAs($actor);
    $test->flushHeaders();

    $response = $test->withHeaders($headers)->postJson(
        "/api/v1/backoffice/inventory/opnames/{$id}/{$action}",
        $payload
    );
    $test->flushHeaders();

    return $response;
}

beforeEach(function () {
    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();

    $this->admin = User::factory()->create(['role' => Role::Admin->value, 'is_active' => true, 'username' => 'opname_admin']);
    $this->manager = User::factory()->create(['role' => Role::Manager->value, 'is_active' => true, 'username' => 'opname_manager']);
    $this->inventory = User::factory()->create(['role' => Role::Inventory->value, 'is_active' => true, 'username' => 'opname_inventory']);
    $this->cashier = User::factory()->create(['role' => Role::Cashier->value, 'is_active' => true, 'username' => 'opname_cashier']);

    assignOutlet($this->manager);
    assignOutlet($this->inventory);
    assignOutlet($this->cashier);

    $this->category = RawMaterialCategory::factory()->create(['name' => 'Opname Category']);

    $this->kg = Unit::firstOrCreate(['code' => 'KG'], ['name' => 'Kilogram', 'dimension' => 'mass']);
    $this->gram = Unit::firstOrCreate(['code' => 'G'], ['name' => 'Gram', 'dimension' => 'mass']);
    $this->pcs = Unit::firstOrCreate(['code' => 'PCS'], ['name' => 'Pieces', 'dimension' => 'count']);

    UnitConversion::firstOrCreate(
        ['from_unit_id' => $this->kg->id, 'to_unit_id' => $this->gram->id, 'ingredient_id' => null],
        ['multiplier' => '1000', 'is_active' => true]
    );

    $this->valued = RawMaterial::factory()->create([
        'category_id' => $this->category->id,
        'sku' => 'RM-OPN-VAL',
        'name' => 'Valued Material',
        'unit' => 'kg',
        'base_unit_id' => $this->kg->id,
        'is_active' => true,
    ]);
    $this->valuedBalance = OutletIngredient::factory()->create([
        'outlet_id' => $this->outlet->id,
        'raw_material_id' => $this->valued->id,
        'stock_qty' => '10',
        'minimum_stock' => '2',
        'wac_unit_cost' => '15000',
        'inventory_value' => '150000',
        'needs_cost_baseline' => false,
    ]);

    $this->unvalued = RawMaterial::factory()->create([
        'category_id' => $this->category->id,
        'sku' => 'RM-OPN-UNV',
        'name' => 'Unvalued Material',
        'unit' => 'kg',
        'base_unit_id' => $this->kg->id,
        'is_active' => true,
    ]);
    $this->unvaluedBalance = OutletIngredient::factory()->create([
        'outlet_id' => $this->outlet->id,
        'raw_material_id' => $this->unvalued->id,
        'stock_qty' => '5',
        'minimum_stock' => '0',
        'wac_unit_cost' => '0',
        'inventory_value' => '0',
        'needs_cost_baseline' => true,
    ]);
});

describe('stock opname create and start', function () {

    it('creates draft sessions with atomic numbers, scope filtering and blind defaults', function () {
        $inactive = RawMaterial::factory()->create([
            'category_id' => $this->category->id,
            'sku' => 'RM-OPN-INACTIVE',
            'name' => 'Inactive Material',
            'base_unit_id' => $this->kg->id,
            'is_active' => false,
        ]);
        $deleted = RawMaterial::factory()->create([
            'category_id' => $this->category->id,
            'sku' => 'RM-OPN-DELETED',
            'name' => 'Deleted Material',
            'base_unit_id' => $this->kg->id,
            'is_active' => true,
        ]);
        $deleted->delete();

        [$id, $response] = opnameCreateSession($this, $this->inventory, [
            'scope_type' => 'full',
        ]);

        $today = now($this->outlet->timezone)->format('Ymd');

        $response->assertCreated()
            ->assertJsonPath('data.status', StockOpname::STATUS_DRAFT)
            ->assertJsonPath('data.opname_number', "OPN-{$this->outlet->code}-{$today}-0001")
            ->assertJsonPath('data.is_blind_count', true)
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.items_count', 2);

        $itemMaterialIds = collect($response->json('data.items'))->pluck('raw_material_id')->all();
        expect($itemMaterialIds)->toContain($this->valued->id, $this->unvalued->id)
            ->and($itemMaterialIds)->not->toContain($inactive->id, $deleted->id);

        [$secondId, $second] = opnameCreateSession($this, $this->admin, [
            'scope_type' => 'category',
            'scope_meta' => ['category_ids' => [$this->category->id]],
            'is_blind_count' => false,
        ]);

        $second->assertCreated()
            ->assertJsonPath('data.opname_number', "OPN-{$this->outlet->code}-{$today}-0002")
            ->assertJsonPath('data.is_blind_count', false)
            ->assertJsonPath('data.scope_meta.category_ids', [$this->category->id])
            ->assertJsonPath('data.items_count', 2);

        expect($secondId)->not->toBe($id);

        [$selectedId, $selected] = opnameCreateSession($this, $this->admin, [
            'scope_type' => 'selected',
            'scope_meta' => ['raw_material_ids' => [$this->valued->id, $inactive->id, $deleted->id]],
        ]);

        $selected->assertCreated()
            ->assertJsonPath('data.items_count', 1)
            ->assertJsonPath('data.items.0.raw_material_id', $this->valued->id)
            ->assertJsonPath('data.items.0.base_unit_id', $this->kg->id);

        // Explicit inventory blind attempt stays true.
        [$blindId, $blind] = opnameCreateSession($this, $this->inventory, [
            'raw_material_ids' => [$this->unvalued->id],
            'is_blind_count' => false,
        ]);

        $blind->assertCreated()->assertJsonPath('data.is_blind_count', true);

        expect($selectedId)->not->toBe($blindId);
    });

    it('starts a session with snapshots and material locks', function () {
        [$id] = opnameCreateSession($this, $this->manager, [
            'raw_material_ids' => [$this->valued->id, $this->unvalued->id],
        ]);

        // Draft cannot be edited yet.
        opnameUpdate($this, $this->manager, $id, 1, [
            ['raw_material_id' => $this->valued->id, 'counted_qty' => '10'],
        ])->assertStatus(409)->assertJsonPath('code', 'invalid_status');

        $started = opnameStart($this, $this->manager, $id)
            ->assertOk()
            ->assertJsonPath('data.status', StockOpname::STATUS_IN_PROGRESS)
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.snapshot_refresh_count', 0);

        expect($started->json('data.cutoff_at'))->not->toBeNull();

        $items = collect($started->json('data.items'))->keyBy('raw_material_id');

        expect($items[$this->valued->id]['system_qty_snapshot'])->toBe('10.0000')
            ->and($items[$this->valued->id]['wac_snapshot'])->toBe('15000.0000')
            ->and($items[$this->unvalued->id]['system_qty_snapshot'])->toBe('5.0000')
            ->and($items[$this->unvalued->id]['wac_snapshot'])->toBeNull();

        $this->assertDatabaseHas('stock_opname_active_locks', [
            'outlet_id' => $this->outlet->id,
            'raw_material_id' => $this->valued->id,
            'stock_opname_id' => $id,
        ]);
        $this->assertDatabaseHas('stock_opname_active_locks', [
            'outlet_id' => $this->outlet->id,
            'raw_material_id' => $this->unvalued->id,
            'stock_opname_id' => $id,
        ]);

        $this->assertDatabaseHas('stock_opname_events', [
            'stock_opname_id' => $id,
            'event_type' => 'started',
        ]);
    });

    it('rejects start when another active session already locks a material', function () {
        [$firstId, $first] = opnameCreateSession($this, $this->manager, [
            'raw_material_ids' => [$this->valued->id],
        ]);
        $firstNumber = $first->json('data.opname_number');
        opnameStart($this, $this->manager, $firstId)->assertOk();

        [$secondId] = opnameCreateSession($this, $this->manager, [
            'raw_material_ids' => [$this->valued->id, $this->unvalued->id],
        ]);

        $response = opnameStart($this, $this->manager, $secondId);

        $response->assertStatus(409)
            ->assertJsonPath('code', 'opname_material_overlap')
            ->assertJsonPath('details.0.raw_material_id', $this->valued->id)
            ->assertJsonPath('details.0.sku', 'RM-OPN-VAL')
            ->assertJsonPath('details.0.opname_number', $firstNumber);

        expect($response->json('message'))->toContain('RM-OPN-VAL')->toContain($firstNumber);

        $this->assertDatabaseMissing('stock_opname_active_locks', [
            'stock_opname_id' => $secondId,
        ]);
    });
});

describe('stock opname counting and lifecycle', function () {

    it('completes the valued lifecycle and appears in the adjustment report', function () {
        [$id] = opnameCreateSession($this, $this->manager, [
            'raw_material_ids' => [$this->valued->id],
        ]);
        opnameStart($this, $this->manager, $id)->assertOk();
        $itemId = (int) StockOpname::query()->findOrFail($id)->items()->value('id');

        $updated = opnameUpdate($this, $this->manager, $id, 2, [[
            'id' => $itemId,
            'counted_qty' => '11.5',
            'reason_code' => 'found_stock',
            'variance_qty' => '999.0000', // ignored, server recomputes
        ]])->assertOk()
            ->assertJsonPath('data.version', 3)
            ->assertJsonPath('data.items.0.counted_qty', '11.5000')
            ->assertJsonPath('data.items.0.variance_qty', '1.5000')
            ->assertJsonPath('data.items.0.counted_by', $this->manager->id);

        expect($updated->json('data.items.0.counted_at'))->not->toBeNull();

        opnameUpdate($this, $this->manager, $id, 2, [[
            'id' => $itemId,
            'counted_qty' => '11.5',
        ]])->assertStatus(409)->assertJsonPath('code', 'version_conflict');

        opnameAction($this, $this->manager, $id, 'submit', ['version' => 3])
            ->assertOk()
            ->assertJsonPath('data.status', StockOpname::STATUS_SUBMITTED)
            ->assertJsonPath('data.version', 4);

        $approve = opnameAction($this, $this->manager, $id, 'approve', ['version' => 4], [
            'Idempotency-Key' => 'opname-approve-valued-1',
        ])->assertOk()
            ->assertJsonPath('data.status', StockOpname::STATUS_POSTED)
            ->assertJsonPath('data.version', 5)
            ->assertJsonPath('data.approved_by', $this->manager->id)
            ->assertJsonPath('data.items.0.stock_movement_id', StockMovement::query()->value('id'));

        expect($approve->headers->get('Idempotent-Replay'))->toBeNull();

        $movement = StockMovement::query()->firstOrFail();

        expect($movement->movement_type)->toBe('MANUAL_ADJUST')
            ->and($movement->qty_delta)->toBe('1.5000')
            ->and($movement->balance_before)->toBe('10.0000')
            ->and($movement->balance_after)->toBe('11.5000')
            ->and($movement->reference_id)->toBe("stock_opname:{$id}")
            ->and($movement->idempotency_key)->toBe("stock_opname:{$id}:item:{$itemId}")
            ->and($movement->cost_source)->toBe('wac')
            ->and($movement->unit_cost_snapshot)->toBe('15000.0000')
            ->and($movement->value_delta)->toBe('22500.0000')
            ->and($movement->value_after)->toBe('172500.0000');

        $this->assertDatabaseHas('outlet_ingredients', [
            'id' => $this->valuedBalance->id,
            'stock_qty' => '11.5000',
            'wac_unit_cost' => '15000.0000',
            'inventory_value' => '172500.0000',
        ]);
        $this->assertDatabaseHas('stock_opname_items', [
            'id' => $itemId,
            'variance_value' => '22500.00',
            'stock_movement_id' => $movement->id,
        ]);
        $this->assertDatabaseMissing('stock_opname_active_locks', [
            'stock_opname_id' => $id,
        ]);

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/v1/backoffice/reports/inventory/adjustments?preset=today')
            ->assertOk()
            ->assertJsonFragment(['reference_id' => "stock_opname:{$id}"])
            ->assertJsonFragment(['qty_system' => '10.0000', 'qty_actual' => '11.5000', 'variance_qty' => '1.5000']);

        // Idempotent replay: same key + same fingerprint returns 200 without duplication.
        $replay = opnameAction($this, $this->manager, $id, 'approve', ['version' => 4], [
            'Idempotency-Key' => 'opname-approve-valued-1',
        ])->assertOk()
            ->assertJsonPath('data.status', StockOpname::STATUS_POSTED)
            ->assertJsonPath('data.version', 5);

        expect($replay->headers->get('Idempotent-Replay'))->toBe('true')
            ->and(StockMovement::query()->count())->toBe(1);

        // Same key with a different fingerprint is rejected.
        opnameAction($this, $this->manager, $id, 'approve', ['version' => 3], [
            'Idempotency-Key' => 'opname-approve-valued-1',
        ])->assertStatus(409)->assertJsonPath('code', 'idempotency_conflict');
    });

    it('rejects invalid transitions, missing reasons and missing idempotency keys', function () {
        [$id] = opnameCreateSession($this, $this->manager, [
            'raw_material_ids' => [$this->valued->id],
        ]);
        $itemId = (int) StockOpname::query()->findOrFail($id)->items()->value('id');

        // draft: submit/refresh/reject/approve all invalid.
        opnameAction($this, $this->manager, $id, 'submit')->assertStatus(409);
        opnameAction($this, $this->manager, $id, 'refresh-snapshot')->assertStatus(409);
        opnameAction($this, $this->manager, $id, 'reject', ['rejection_reason' => 'not submitted'])->assertStatus(409);
        opnameAction($this, $this->manager, $id, 'approve', ['version' => 1], ['Idempotency-Key' => 'approve-draft'])
            ->assertStatus(409);

        opnameStart($this, $this->manager, $id)->assertOk();
        opnameStart($this, $this->manager, $id)->assertStatus(409);
        opnameAction($this, $this->manager, $id, 'reject', ['rejection_reason' => 'not submitted'])->assertStatus(409);

        opnameUpdate($this, $this->manager, $id, 2, [[
            'id' => $itemId,
            'counted_qty' => '9',
        ]])->assertOk();

        // Variance requires reason_code.
        opnameAction($this, $this->manager, $id, 'submit')->assertStatus(422)
            ->assertJsonValidationErrors(['reason_code']);

        opnameUpdate($this, $this->manager, $id, 3, [[
            'id' => $itemId,
            'reason_code' => 'other',
        ]])->assertOk();

        // reason_code=other requires notes.
        opnameAction($this, $this->manager, $id, 'submit')->assertStatus(422)
            ->assertJsonValidationErrors(['notes']);

        opnameUpdate($this, $this->manager, $id, 4, [[
            'id' => $itemId,
            'reason_code' => 'shrinkage',
            'notes' => 'susut timbangan',
        ]])->assertOk();

        opnameAction($this, $this->manager, $id, 'submit', ['version' => 5])
            ->assertOk()
            ->assertJsonPath('data.status', StockOpname::STATUS_SUBMITTED);

        // Approve requires header and matching version.
        opnameAction($this, $this->manager, $id, 'approve', ['version' => 6])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['idempotency_key']);

        opnameAction($this, $this->manager, $id, 'approve', ['version' => 99], ['Idempotency-Key' => 'bad-version'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'version_conflict');

        // Cancel is allowed from submitted and releases locks.
        opnameAction($this, $this->manager, $id, 'cancel', ['cancel_reason' => 'salah jadwal'])
            ->assertOk()
            ->assertJsonPath('data.status', StockOpname::STATUS_CANCELLED)
            ->assertJsonPath('data.cancel_reason', 'salah jadwal');

        $this->assertDatabaseMissing('stock_opname_active_locks', ['stock_opname_id' => $id]);

        // A new session can lock the material after cancellation.
        [$nextId] = opnameCreateSession($this, $this->manager, [
            'raw_material_ids' => [$this->valued->id],
        ]);
        opnameStart($this, $this->manager, $nextId)->assertOk();
    });

    it('keeps locks when rejected, refreshes snapshot and clears recount after recount', function () {
        [$id] = opnameCreateSession($this, $this->manager, [
            'raw_material_ids' => [$this->valued->id],
        ]);
        $started = opnameStart($this, $this->manager, $id)->assertOk();
        $oldCutoff = $started->json('data.cutoff_at');
        $itemId = (int) StockOpname::query()->findOrFail($id)->items()->value('id');

        opnameUpdate($this, $this->manager, $id, 2, [[
            'id' => $itemId,
            'counted_qty' => '9',
            'reason_code' => 'shrinkage',
        ]])->assertOk();

        opnameAction($this, $this->manager, $id, 'submit')->assertOk();

        Carbon::setTestNow(now()->addSeconds(1));
        opnameAction($this, $this->manager, $id, 'reject', [
            'rejection_reason' => 'hitung ulang setelah refresh',
            'version' => 4,
        ])->assertOk()
            ->assertJsonPath('data.status', StockOpname::STATUS_IN_PROGRESS)
            ->assertJsonPath('data.rejection_reason', 'hitung ulang setelah refresh');

        // Reject MUST keep the active locks.
        $this->assertDatabaseHas('stock_opname_active_locks', [
            'outlet_id' => $this->outlet->id,
            'raw_material_id' => $this->valued->id,
            'stock_opname_id' => $id,
        ]);

        // A concurrent adjustment changes the live balance after cutoff.
        $this->valuedBalance->update(['stock_qty' => '8.0000', 'inventory_value' => '120000.0000']);

        Carbon::setTestNow(now()->addSeconds(1));
        $refreshed = opnameAction($this, $this->manager, $id, 'refresh-snapshot', ['version' => 5])
            ->assertOk()
            ->assertJsonPath('data.status', StockOpname::STATUS_IN_PROGRESS)
            ->assertJsonPath('data.snapshot_refresh_count', 1)
            ->assertJsonPath('data.items.0.system_qty_snapshot', '8.0000')
            ->assertJsonPath('data.items.0.is_recount_flagged', true);

        expect($refreshed->json('data.cutoff_at'))->not->toBe($oldCutoff)
            ->and($refreshed->json('data.items.0.counted_qty'))->toBe('9.0000')
            ->and($refreshed->json('data.items.0.variance_qty'))->toBe('-1.0000');

        $this->assertDatabaseHas('stock_opname_events', [
            'stock_opname_id' => $id,
            'event_type' => 'snapshot_refreshed',
        ]);

        // Submit is blocked while recount is flagged.
        opnameAction($this, $this->manager, $id, 'submit')->assertStatus(422)
            ->assertJsonValidationErrors(['recount']);

        opnameUpdate($this, $this->manager, $id, 6, [[
            'id' => $itemId,
            'counted_qty' => '8',
        ]])->assertOk()
            ->assertJsonPath('data.items.0.is_recount_flagged', false)
            ->assertJsonPath('data.items.0.variance_qty', '0.0000');

        opnameAction($this, $this->manager, $id, 'submit')->assertOk();

        // Rejecting from submitted keeps locks; post and verify locks are released.
        $approve = opnameAction($this, $this->manager, $id, 'approve', ['version' => 8], [
            'Idempotency-Key' => 'approve-after-reject',
        ])->assertOk();

        expect($approve->json('data.status'))->toBe(StockOpname::STATUS_POSTED);
        $this->assertDatabaseMissing('stock_opname_active_locks', ['stock_opname_id' => $id]);
        Carbon::setTestNow();
    });

    it('supports unit conversion input with 4-decimal rounding and rejects invalid conversion', function () {
        $noBase = RawMaterial::factory()->create([
            'category_id' => $this->category->id,
            'sku' => 'RM-OPN-NOBASE',
            'name' => 'No Base',
            'base_unit_id' => null,
            'is_active' => true,
        ]);
        OutletIngredient::factory()->create([
            'outlet_id' => $this->outlet->id,
            'raw_material_id' => $noBase->id,
            'stock_qty' => '4',
            'wac_unit_cost' => '5000',
            'inventory_value' => '20000',
            'needs_cost_baseline' => false,
        ]);

        [$id] = opnameCreateSession($this, $this->manager, [
            'raw_material_ids' => [$this->valued->id, $noBase->id],
        ]);
        $started = opnameStart($this, $this->manager, $id)->assertOk();
        $items = collect($started->json('data.items'))->keyBy('raw_material_id');
        $valuedItemId = (int) $items[$this->valued->id]['id'];
        $noBaseItemId = (int) $items[$noBase->id]['id'];

        opnameUpdate($this, $this->manager, $id, 2, [[
            'id' => $valuedItemId,
            'input_unit_id' => $this->gram->id,
            'input_qty' => '1500',
            'counted_qty' => '999',
        ]])->assertOk()
            ->assertJsonPath('data.items.0.counted_qty', '1.5000')
            ->assertJsonPath('data.items.0.input_qty', '1500.0000')
            ->assertJsonPath('data.items.0.input_unit_id', $this->gram->id)
            ->assertJsonPath('data.items.0.variance_qty', '-8.5000');

        // base_unit_id NULL + conversion -> 422.
        opnameUpdate($this, $this->manager, $id, 3, [[
            'id' => $noBaseItemId,
            'input_unit_id' => $this->gram->id,
            'input_qty' => '100',
        ]])->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.input_unit_id']);

        // Incompatible dimension -> 422.
        opnameUpdate($this, $this->manager, $id, 3, [[
            'id' => $valuedItemId,
            'input_unit_id' => $this->pcs->id,
            'input_qty' => '2',
        ]])->assertStatus(422);

        // Negative counted_qty -> 422.
        opnameUpdate($this, $this->manager, $id, 3, [[
            'id' => $valuedItemId,
            'counted_qty' => '-1',
        ]])->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.counted_qty']);
    });

    it('posts unvalued adjustments without inventing zero value and allows zero-variance sessions', function () {
        // Unvalued: needs_cost_baseline = true.
        [$unvaluedId] = opnameCreateSession($this, $this->manager, [
            'raw_material_ids' => [$this->unvalued->id],
        ]);
        opnameStart($this, $this->manager, $unvaluedId)->assertOk();
        opnameUpdate($this, $this->manager, $unvaluedId, 2, [[
            'raw_material_id' => $this->unvalued->id,
            'counted_qty' => '3',
            'reason_code' => 'shrinkage',
        ]])->assertOk();
        opnameAction($this, $this->manager, $unvaluedId, 'submit')->assertOk();
        $approve = opnameAction($this, $this->manager, $unvaluedId, 'approve', ['version' => 4], [
            'Idempotency-Key' => 'approve-unvalued',
        ])->assertOk();

        expect($approve->json('data.status'))->toBe(StockOpname::STATUS_POSTED);

        $movement = StockMovement::query()
            ->where('reference_id', "stock_opname:{$unvaluedId}")
            ->firstOrFail();

        expect($movement->movement_type)->toBe('MANUAL_ADJUST')
            ->and($movement->qty_delta)->toBe('-2.0000')
            ->and($movement->balance_before)->toBe('5.0000')
            ->and($movement->balance_after)->toBe('3.0000')
            ->and($movement->cost_source)->toBe('legacy_unvalued')
            ->and($movement->unit_cost_snapshot)->toBeNull()
            ->and($movement->value_delta)->toBeNull()
            ->and($movement->value_before)->toBe('0.0000')
            ->and($movement->value_after)->toBe('0.0000');

        $this->assertDatabaseHas('outlet_ingredients', [
            'id' => $this->unvaluedBalance->id,
            'stock_qty' => '3.0000',
            'needs_cost_baseline' => true,
            'wac_unit_cost' => '0.0000',
            'inventory_value' => '0.0000',
        ]);
        $this->assertDatabaseHas('stock_opname_items', [
            'stock_opname_id' => $unvaluedId,
            'variance_value' => null,
            'stock_movement_id' => $movement->id,
        ]);

        // wac <= 0 even without needs_cost_baseline is also unvalued.
        $zeroWac = RawMaterial::factory()->create([
            'category_id' => $this->category->id,
            'sku' => 'RM-OPN-ZEROWAC',
            'name' => 'Zero WAC',
            'base_unit_id' => $this->kg->id,
            'is_active' => true,
        ]);
        $zeroWacBalance = OutletIngredient::factory()->create([
            'outlet_id' => $this->outlet->id,
            'raw_material_id' => $zeroWac->id,
            'stock_qty' => '4',
            'wac_unit_cost' => '0',
            'inventory_value' => '0',
            'needs_cost_baseline' => false,
        ]);

        [$zeroWacId] = opnameCreateSession($this, $this->manager, [
            'raw_material_ids' => [$zeroWac->id],
        ]);
        opnameStart($this, $this->manager, $zeroWacId)->assertOk();
        opnameUpdate($this, $this->manager, $zeroWacId, 2, [
            ['raw_material_id' => $zeroWac->id, 'counted_qty' => '6', 'reason_code' => 'found_stock'],
        ])->assertOk();
        opnameAction($this, $this->manager, $zeroWacId, 'submit')->assertOk();
        opnameAction($this, $this->manager, $zeroWacId, 'approve', ['version' => 4], [
            'Idempotency-Key' => 'approve-zero-wac',
        ])->assertOk();

        $zeroWacMovement = StockMovement::query()
            ->where('reference_id', "stock_opname:{$zeroWacId}")
            ->firstOrFail();
        expect($zeroWacMovement->cost_source)->toBe('legacy_unvalued')
            ->and($zeroWacMovement->unit_cost_snapshot)->toBeNull()
            ->and($zeroWacMovement->value_delta)->toBeNull();
        $this->assertDatabaseHas('outlet_ingredients', [
            'id' => $zeroWacBalance->id,
            'stock_qty' => '6.0000',
            'inventory_value' => '0.0000',
        ]);

        // Zero-variance session posts without any stock movement.
        [$zeroId] = opnameCreateSession($this, $this->manager, [
            'raw_material_ids' => [$this->valued->id],
        ]);
        opnameStart($this, $this->manager, $zeroId)->assertOk();
        opnameUpdate($this, $this->manager, $zeroId, 2, [
            ['raw_material_id' => $this->valued->id, 'counted_qty' => '10'],
        ])->assertOk();
        opnameAction($this, $this->manager, $zeroId, 'submit')->assertOk();
        opnameAction($this, $this->manager, $zeroId, 'approve', ['version' => 4], [
            'Idempotency-Key' => 'approve-zero-variance',
        ])->assertOk();

        expect(StockMovement::query()->where('reference_id', "stock_opname:{$zeroId}")->count())->toBe(0)
            ->and($this->valuedBalance->fresh()->stock_qty)->toBe('10.0000');
    });

    it('rolls back fully with 409 opname_would_cause_negative_stock and concurrent details', function () {
        [$id] = opnameCreateSession($this, $this->manager, [
            'raw_material_ids' => [$this->valued->id],
        ]);
        opnameStart($this, $this->manager, $id)->assertOk();
        opnameUpdate($this, $this->manager, $id, 2, [[
            'raw_material_id' => $this->valued->id,
            'counted_qty' => '2',
            'reason_code' => 'shrinkage',
        ]])->assertOk();
        opnameAction($this, $this->manager, $id, 'submit')->assertOk();

        // Concurrent outbound movement after cutoff reduces stock 10 -> 5.
        Sanctum::actingAs($this->admin);
        postMovement($this, [
            'raw_material_id' => $this->valued->id,
            'movement_type' => 'MANUAL_OUT',
            'quantity' => '5',
            'reason' => 'Pemakaian bersamaan',
        ])->assertCreated();

        $response = opnameAction($this, $this->manager, $id, 'approve', ['version' => 4], [
            'Idempotency-Key' => 'approve-negative',
        ]);

        $response->assertStatus(409)
            ->assertJsonPath('code', 'opname_would_cause_negative_stock')
            ->assertJsonPath('details.0.raw_material_id', $this->valued->id)
            ->assertJsonPath('details.0.sku', 'RM-OPN-VAL')
            ->assertJsonPath('details.0.current_qty', '5.0000')
            ->assertJsonPath('details.0.variance_qty', '-8.0000')
            ->assertJsonPath('details.0.concurrent_movements_qty', '-5.0000');

        expect(StockMovement::query()->where('movement_type', 'MANUAL_ADJUST')->count())->toBe(0)
            ->and(StockOpname::query()->findOrFail($id)->status)->toBe(StockOpname::STATUS_SUBMITTED)
            ->and($this->valuedBalance->fresh()->stock_qty)->toBe('5.0000')
            ->and(DB::table('stock_opname_active_locks')->where('stock_opname_id', $id)->count())->toBe(1);
    });
});

describe('stock opname roles, blind count and Qty-only projection', function () {

    it('strips valuation and blind-count fields for inventory while keeping admin view', function () {
        Sanctum::actingAs($this->inventory);
        $created = $this->postJson('/api/v1/backoffice/inventory/opnames', [
            'scope_type' => 'selected',
            'raw_material_ids' => [$this->valued->id],
        ])->assertCreated();

        $id = (int) $created->json('data.id');
        $itemId = (int) $created->json('data.items.0.id');

        $started = opnameStart($this, $this->inventory, $id)
            ->assertOk()
            ->assertJsonMissingPath('data.items.0.wac_snapshot')
            ->assertJsonMissingPath('data.items.0.variance_value')
            ->assertJsonMissingPath('data.items.0.system_qty_snapshot')
            ->assertJsonMissingPath('data.items.0.variance_qty')
            ->assertJsonMissingPath('data.items.0.concurrent_movements_qty')
            ->assertJsonPath('data.items.0.has_concurrent_movements', false);

        expect($started->json('data.items.0'))->not->toHaveKeys([
            'wac_snapshot', 'variance_value', 'system_qty_snapshot', 'variance_qty', 'concurrent_movements_qty',
        ]);

        // Add a concurrent movement and a crafted event payload containing cost keys.
        Sanctum::actingAs($this->admin);
        postMovement($this, [
            'raw_material_id' => $this->valued->id,
            'movement_type' => 'MANUAL_OUT',
            'quantity' => '1',
            'reason' => 'Pemakaian paralel',
        ])->assertCreated();

        DB::table('stock_opname_events')->insert([
            'stock_opname_id' => $id,
            'event_type' => 'crafted',
            'actor_id' => $this->admin->id,
            'payload' => json_encode([
                'scope_type' => 'selected',
                'wac_snapshot' => '15000.0000',
                'variance_value' => '15000.00',
                'unit_cost_snapshot' => '15000.0000',
                'value_delta' => '15000.0000',
                'cost_source' => 'wac',
                'idempotency_key' => 'secret',
                'request_fingerprint' => 'secret',
            ]),
            'created_at' => now(),
        ]);

        Sanctum::actingAs($this->inventory);
        $inventoryShow = $this->getJson("/api/v1/backoffice/inventory/opnames/{$id}")
            ->assertOk()
            ->assertJsonPath('data.items.0.has_concurrent_movements', true)
            ->assertJsonMissingPath('data.items.0.concurrent_movements_qty')
            ->assertJsonMissingPath('data.items.0.wac_snapshot')
            ->assertJsonMissingPath('data.items.0.variance_value')
            ->assertJsonMissingPath('data.items.0.system_qty_snapshot')
            ->assertJsonMissingPath('data.items.0.variance_qty');

        $crafted = collect($inventoryShow->json('data.events'))->firstWhere('event_type', 'crafted');
        expect($crafted['payload'])->toHaveKey('scope_type')
            ->and($crafted['payload'])->not->toHaveKeys([
                'wac_snapshot', 'variance_value', 'unit_cost_snapshot', 'value_delta', 'cost_source',
                'idempotency_key', 'request_fingerprint',
            ]);

        Sanctum::actingAs($this->admin);
        $this->getJson("/api/v1/backoffice/inventory/opnames/{$id}")
            ->assertOk()
            ->assertJsonPath('data.items.0.system_qty_snapshot', '10.0000')
            ->assertJsonPath('data.items.0.variance_qty', null)
            ->assertJsonPath('data.items.0.wac_snapshot', '15000.0000')
            ->assertJsonPath('data.items.0.concurrent_movements_qty', '-1.0000');

        // Submit still works and inventory may view the shared schema.
        Sanctum::actingAs($this->inventory);
        opnameUpdate($this, $this->inventory, $id, 2, [[
            'id' => $itemId,
            'counted_qty' => '10',
        ]])->assertOk();
        opnameAction($this, $this->inventory, $id, 'submit')->assertOk();
    });

    it('enforces RBAC and outlet_inactive guards', function () {
        [$id] = opnameCreateSession($this, $this->inventory, [
            'raw_material_ids' => [$this->valued->id],
        ]);

        // Cashier denied at route middleware.
        Sanctum::actingAs($this->cashier);
        $this->getJson('/api/v1/backoffice/inventory/opnames')->assertForbidden();
        $this->getJson("/api/v1/backoffice/inventory/opnames/{$id}")->assertForbidden();

        // Inventory may view/create/start/submit but not approve/reject/cancel.
        Sanctum::actingAs($this->inventory);
        $this->getJson('/api/v1/backoffice/inventory/opnames')->assertOk()
            ->assertJsonPath('data.0.id', $id);
        opnameStart($this, $this->inventory, $id)->assertOk();

        opnameAction($this, $this->inventory, $id, 'reject', ['rejection_reason' => 'coba'])->assertForbidden();
        opnameAction($this, $this->inventory, $id, 'cancel', ['cancel_reason' => 'coba'])->assertForbidden();
        opnameAction($this, $this->inventory, $id, 'approve', ['version' => 2], ['Idempotency-Key' => 'inv'])
            ->assertForbidden();

        // Outlet inactive: mutations return 409, manager read also 409, admin audit read allowed.
        $this->outlet->update(['is_active' => false]);
        $inactiveHeaders = ['X-Outlet-Id' => (string) $this->outlet->id];

        Sanctum::actingAs($this->inventory);
        $this->postJson('/api/v1/backoffice/inventory/opnames', [
            'scope_type' => 'full',
        ], $inactiveHeaders)->assertStatus(409);

        $this->getJson('/api/v1/backoffice/inventory/opnames', $inactiveHeaders)->assertStatus(409);

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/v1/backoffice/inventory/opnames', $inactiveHeaders)->assertOk();

        $this->postJson("/api/v1/backoffice/inventory/opnames/{$id}/start", [], $inactiveHeaders)
            ->assertStatus(409);
    });

    it('approves even when a material is soft-deleted mid-session', function () {
        [$id] = opnameCreateSession($this, $this->manager, [
            'raw_material_ids' => [$this->valued->id],
        ]);
        opnameStart($this, $this->manager, $id)->assertOk();
        opnameUpdate($this, $this->manager, $id, 2, [[
            'raw_material_id' => $this->valued->id,
            'counted_qty' => '9',
            'reason_code' => 'shrinkage',
        ]])->assertOk();
        opnameAction($this, $this->manager, $id, 'submit')->assertOk();

        $this->valued->delete();

        $approve = opnameAction($this, $this->manager, $id, 'approve', ['version' => 4], [
            'Idempotency-Key' => 'approve-soft-deleted',
        ])->assertOk()
            ->assertJsonPath('data.status', StockOpname::STATUS_POSTED)
            ->assertJsonPath('data.items.0.raw_material.is_deleted', true)
            ->assertJsonPath('data.items.0.raw_material.sku', 'RM-OPN-VAL');

        expect($approve->json('data.items.0.stock_movement_id'))->not->toBeNull()
            ->and(StockMovement::query()->where('reference_id', "stock_opname:{$id}")->count())->toBe(1)
            ->and($this->valuedBalance->fresh()->stock_qty)->toBe('9.0000');
    });
});
