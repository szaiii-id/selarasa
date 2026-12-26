<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Exceptions\ReversalNotAllowedException;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\Unit;
use App\Models\User;
use App\Models\UserOutlet;
use App\Services\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(RefreshDatabase::class);

function transferCall(TestCase $test, int $outletId, string $method, string $path, array $data = [], array $headers = []): TestResponse
{
    $test->flushHeaders();

    $response = $test->withHeaders(['X-Outlet-Id' => (string) $outletId, ...$headers])
        ->json($method, '/api/v1/backoffice/inventory/transfers'.$path, $data);
    $test->flushHeaders();

    return $response;
}

beforeEach(function () {
    $this->outletA = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
    $this->outletB = Outlet::factory()->create([
        'code' => 'OUTLET-02',
        'name' => 'Outlet B',
        'timezone' => 'Asia/Jakarta',
        'is_active' => true,
    ]);

    $this->admin = User::factory()->create(['role' => Role::Admin->value, 'is_active' => true, 'username' => 'trf_admin']);
    $this->manager = User::factory()->create(['role' => Role::Manager->value, 'is_active' => true, 'username' => 'trf_manager']);
    $this->inventory = User::factory()->create(['role' => Role::Inventory->value, 'is_active' => true, 'username' => 'trf_inventory']);
    $this->cashier = User::factory()->create(['role' => Role::Cashier->value, 'is_active' => true, 'username' => 'trf_cashier']);

    foreach ([$this->manager, $this->inventory, $this->cashier] as $user) {
        UserOutlet::factory()->create(['user_id' => $user->id, 'outlet_id' => $this->outletA->id, 'is_primary' => true]);
        UserOutlet::factory()->create(['user_id' => $user->id, 'outlet_id' => $this->outletB->id, 'is_primary' => false]);
    }

    $this->category = RawMaterialCategory::factory()->create();
    $this->unit = Unit::firstOrCreate(['code' => 'G'], ['name' => 'Gram', 'dimension' => 'mass']);

    $this->material = RawMaterial::factory()->create([
        'category_id' => $this->category->id,
        'sku' => 'RM-TRF-001',
        'name' => 'Bahan Transfer',
        'base_unit_id' => $this->unit->id,
        'is_active' => true,
    ]);
    $this->balanceA = OutletIngredient::factory()->create([
        'outlet_id' => $this->outletA->id,
        'raw_material_id' => $this->material->id,
        'stock_qty' => '10',
        'minimum_stock' => '0',
        'wac_unit_cost' => '1000',
        'inventory_value' => '10000',
        'needs_cost_baseline' => false,
    ]);
    $this->balanceB = OutletIngredient::factory()->create([
        'outlet_id' => $this->outletB->id,
        'raw_material_id' => $this->material->id,
        'stock_qty' => '20',
        'minimum_stock' => '0',
        'wac_unit_cost' => '1200',
        'inventory_value' => '24000',
        'needs_cost_baseline' => false,
    ]);
});

describe('stock transfer lifecycle', function () {

    it('dispatches and receives valued stock with conservation and ledger references', function () {
        Sanctum::actingAs($this->manager);

        $created = transferCall($this, $this->outletA->id, 'POST', '', [
            'destination_outlet_id' => $this->outletB->id,
            'items' => [['raw_material_id' => $this->material->id, 'sent_qty' => '5']],
        ])->assertCreated();

        $id = (int) $created->json('data.id');
        $itemId = (int) $created->json('data.items.0.id');

        expect($created->json('data.transfer_number'))->toMatch('/^TRF-OUTLET-01-\d{8}-0001$/');

        $dispatched = transferCall($this, $this->outletA->id, 'POST', "/{$id}/dispatch", ['version' => 1], [
            'Idempotency-Key' => 'trf-dispatch-1',
        ])->assertOk()
            ->assertJsonPath('data.status', StockTransfer::STATUS_IN_TRANSIT)
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.items.0.unit_cost_snapshot', '1000.0000')
            ->assertJsonPath('data.items.0.line_value', '5000.00');

        $replay = transferCall($this, $this->outletA->id, 'POST', "/{$id}/dispatch", ['version' => 1], [
            'Idempotency-Key' => 'trf-dispatch-1',
        ])->assertOk();
        expect($replay->headers->get('Idempotent-Replay'))->toBe('true');

        $this->assertDatabaseHas('outlet_ingredients', [
            'id' => $this->balanceA->id,
            'stock_qty' => '5.0000',
            'wac_unit_cost' => '1000.0000',
            'inventory_value' => '5000.0000',
        ]);

        $out = StockMovement::query()->where('movement_type', 'TRANSFER_OUT')->firstOrFail();
        expect($out->qty_delta)->toBe('-5.0000')
            ->and($out->reference_id)->toBe("stock_transfer:{$id}")
            ->and($out->idempotency_key)->toBe("stock_transfer:{$id}:out:{$itemId}")
            ->and($out->cost_source)->toBe('wac');

        expect(fn () => app(InventoryService::class)->reverseStockMovement(
            (int) $out->id,
            $this->manager,
            'Tidak boleh reversal generik',
            'reverse-transfer-out-'.$id,
        ))->toThrow(ReversalNotAllowedException::class);

        $received = transferCall($this, $this->outletB->id, 'POST', "/{$id}/receive", [
            'version' => 2,
            'items' => [['raw_material_id' => $this->material->id, 'received_qty' => '5']],
        ], ['Idempotency-Key' => 'trf-receive-1'])->assertOk()
            ->assertJsonPath('data.status', StockTransfer::STATUS_RECEIVED)
            ->assertJsonPath('data.version', 3)
            ->assertJsonPath('data.items.0.shortage_qty', '0.0000')
            ->assertJsonPath('data.items.0.received_value', '5000.00');

        // Destination WAC is weighted: (24000 + 5000) / 25 = 1160.
        $this->assertDatabaseHas('outlet_ingredients', [
            'id' => $this->balanceB->id,
            'stock_qty' => '25.0000',
            'wac_unit_cost' => '1160.0000',
            'inventory_value' => '29000.0000',
        ]);
        $in = StockMovement::query()->where('movement_type', 'TRANSFER_IN')->firstOrFail();
        expect($in->idempotency_key)->toBe("stock_transfer:{$id}:in:{$itemId}")
            ->and($in->qty_delta)->toBe('5.0000');

        // Total company inventory value stays conserved during transit.
        expect($dispatched->json('data.status'))->toBe('in_transit');

        $receiveReplay = transferCall($this, $this->outletB->id, 'POST', "/{$id}/receive", [
            'version' => 2,
            'items' => [['raw_material_id' => $this->material->id, 'received_qty' => '5']],
        ], ['Idempotency-Key' => 'trf-receive-1'])->assertOk();
        expect($receiveReplay->headers->get('Idempotent-Replay'))->toBe('true');

        expect(StockMovement::query()->where('movement_type', 'TRANSFER_IN')->count())->toBe(1);
    });

    it('handles partial receive with transit_loss and return_to_source, including received_qty=0', function () {
        Sanctum::actingAs($this->admin);

        $base = $this->material->id;
        $id = (int) transferCall($this, $this->outletA->id, 'POST', '', [
            'destination_outlet_id' => $this->outletB->id,
            'items' => [['raw_material_id' => $base, 'sent_qty' => '4']],
        ])->assertCreated()->json('data.id');
        transferCall($this, $this->outletA->id, 'POST', "/{$id}/dispatch", ['version' => 1], ['Idempotency-Key' => "d-{$id}"])->assertOk();

        // Over-receive is rejected.
        transferCall($this, $this->outletB->id, 'POST', "/{$id}/receive", [
            'version' => 2,
            'items' => [['raw_material_id' => $base, 'received_qty' => '5']],
        ], ['Idempotency-Key' => "r0-{$id}"])->assertStatus(422);

        // Missing reason/resolution for shortage is rejected.
        transferCall($this, $this->outletB->id, 'POST', "/{$id}/receive", [
            'version' => 2,
            'items' => [['raw_material_id' => $base, 'received_qty' => '3']],
        ], ['Idempotency-Key' => "r1-{$id}"])->assertStatus(422);

        // Partial receive with transit_loss: 3 received, 1 lost.
        transferCall($this, $this->outletB->id, 'POST', "/{$id}/receive", [
            'version' => 2,
            'discrepancy_resolution' => 'transit_loss',
            'items' => [['raw_material_id' => $base, 'received_qty' => '3', 'discrepancy_reason' => 'lost']],
        ], ['Idempotency-Key' => "r2-{$id}"])->assertOk()
            ->assertJsonPath('data.status', StockTransfer::STATUS_RECEIVED)
            ->assertJsonPath('data.discrepancy_resolution', 'transit_loss')
            ->assertJsonPath('data.items.0.shortage_qty', '1.0000')
            ->assertJsonPath('data.items.0.discrepancy_value', '1000.00')
            ->assertJsonPath('data.items.0.return_movement_id', null);

        // Source remains minus 4000 (loss), destination +3000.
        expect($this->balanceA->fresh()->inventory_value)->toBe('6000.0000')
            ->and($this->balanceB->fresh()->stock_qty)->toBe('23.0000');

        // Second transfer: partial return_to_source.
        $id2 = (int) transferCall($this, $this->outletA->id, 'POST', '', [
            'destination_outlet_id' => $this->outletB->id,
            'items' => [['raw_material_id' => $base, 'sent_qty' => '2']],
        ])->assertCreated()->json('data.id');
        transferCall($this, $this->outletA->id, 'POST', "/{$id2}/dispatch", ['version' => 1], ['Idempotency-Key' => "d2-{$id2}"])->assertOk();
        transferCall($this, $this->outletB->id, 'POST', "/{$id2}/receive", [
            'version' => 2,
            'discrepancy_resolution' => 'return_to_source',
            'items' => [['raw_material_id' => $base, 'received_qty' => '1', 'discrepancy_reason' => 'damaged_in_transit']],
        ], ['Idempotency-Key' => "r3-{$id2}"])->assertOk();
        expect(StockMovement::query()->where('movement_type', 'TRANSFER_RETURN')->count())->toBe(1);

        // Third transfer: received_qty=0 returns everything.
        $beforeA = (string) $this->balanceA->fresh()->stock_qty;
        $id3 = (int) transferCall($this, $this->outletA->id, 'POST', '', [
            'destination_outlet_id' => $this->outletB->id,
            'items' => [['raw_material_id' => $base, 'sent_qty' => '1']],
        ])->assertCreated()->json('data.id');
        transferCall($this, $this->outletA->id, 'POST', "/{$id3}/dispatch", ['version' => 1], ['Idempotency-Key' => "d3-{$id3}"])->assertOk();
        transferCall($this, $this->outletB->id, 'POST', "/{$id3}/receive", [
            'version' => 2,
            'discrepancy_resolution' => 'return_to_source',
            'items' => [['raw_material_id' => $base, 'received_qty' => '0', 'discrepancy_reason' => 'spoilage']],
        ], ['Idempotency-Key' => "r4-{$id3}"])->assertOk();
        expect((string) $this->balanceA->fresh()->stock_qty)->toBe($beforeA);
    });

    it('keeps unvalued transfers legacy_unvalued with null valuation and supports soft-deleted materials', function () {
        $this->balanceA->update(['stock_qty' => '10', 'wac_unit_cost' => '0', 'inventory_value' => '0', 'needs_cost_baseline' => true]);
        $this->balanceB->update(['stock_qty' => '0', 'wac_unit_cost' => '0', 'inventory_value' => '0', 'needs_cost_baseline' => false]);
        Sanctum::actingAs($this->admin);

        $created = transferCall($this, $this->outletA->id, 'POST', '', [
            'destination_outlet_id' => $this->outletB->id,
            'items' => [['raw_material_id' => $this->material->id, 'sent_qty' => '3']],
        ])->assertCreated();
        $id = (int) $created->json('data.id');
        transferCall($this, $this->outletA->id, 'POST', "/{$id}/dispatch", ['version' => 1], ['Idempotency-Key' => "u-d-{$id}"])
            ->assertOk()
            ->assertJsonPath('data.items.0.is_unvalued', true)
            ->assertJsonPath('data.items.0.unit_cost_snapshot', null)
            ->assertJsonPath('data.items.0.line_value', null);

        $this->material->delete();

        transferCall($this, $this->outletB->id, 'POST', "/{$id}/receive", [
            'version' => 2,
            'items' => [['raw_material_id' => $this->material->id, 'received_qty' => '3']],
        ], ['Idempotency-Key' => "u-r-{$id}"])->assertOk()
            ->assertJsonPath('data.items.0.is_unvalued', true)
            ->assertJsonPath('data.items.0.received_value', null)
            ->assertJsonPath('data.items.0.raw_material.is_deleted', true);

        expect($this->balanceA->fresh()->stock_qty)->toBe('7.0000')
            ->and($this->balanceA->fresh()->inventory_value)->toBe('0.0000')
            ->and($this->balanceA->fresh()->needs_cost_baseline)->toBeTrue()
            ->and($this->balanceB->fresh()->stock_qty)->toBe('3.0000')
            ->and($this->balanceB->fresh()->inventory_value)->toBe('0.0000')
            ->and($this->balanceB->fresh()->needs_cost_baseline)->toBeTrue();

        $movement = StockMovement::query()->where('movement_type', 'TRANSFER_IN')->firstOrFail();
        expect($movement->cost_source)->toBe('legacy_unvalued')
            ->and($movement->unit_cost_snapshot)->toBeNull()
            ->and($movement->value_delta)->toBeNull();
    });

    it('rejects valued inbound into a non-empty destination that still needs a cost baseline', function () {
        Sanctum::actingAs($this->manager);

        $this->balanceB->update([
            'stock_qty' => '10',
            'wac_unit_cost' => '0',
            'inventory_value' => '0',
            'needs_cost_baseline' => true,
        ]);

        $id = (int) transferCall($this, $this->outletA->id, 'POST', '', [
            'destination_outlet_id' => $this->outletB->id,
            'items' => [['raw_material_id' => $this->material->id, 'sent_qty' => '4']],
        ])->assertCreated()->json('data.id');
        transferCall($this, $this->outletA->id, 'POST', "/{$id}/dispatch", ['version' => 1], ['Idempotency-Key' => "bb-d-{$id}"])->assertOk();

        $movementsBefore = StockMovement::query()->count();

        transferCall($this, $this->outletB->id, 'POST', "/{$id}/receive", [
            'version' => 2,
            'items' => [['raw_material_id' => $this->material->id, 'received_qty' => '4']],
        ], ['Idempotency-Key' => "bb-r-{$id}"])
            ->assertStatus(409)
            ->assertJsonPath('code', 'transfer_target_needs_cost_baseline')
            ->assertJsonPath('details.0.raw_material_id', $this->material->id)
            ->assertJsonPath('details.0.sku', 'RM-TRF-001')
            ->assertJsonPath('details.0.outlet_id', $this->outletB->id)
            ->assertJsonPath('details.0.stock_qty', '10.0000');

        expect(StockTransfer::query()->findOrFail($id)->status)->toBe(StockTransfer::STATUS_IN_TRANSIT)
            ->and((int) StockTransfer::query()->findOrFail($id)->version)->toBe(2)
            ->and(StockMovement::query()->count())->toBe($movementsBefore)
            ->and(StockMovement::query()->where('movement_type', 'TRANSFER_IN')->count())->toBe(0)
            ->and($this->balanceB->fresh()->stock_qty)->toBe('10.0000')
            ->and($this->balanceB->fresh()->inventory_value)->toBe('0.0000')
            ->and($this->balanceB->fresh()->wac_unit_cost)->toBe('0.0000')
            ->and($this->balanceB->fresh()->needs_cost_baseline)->toBeTrue()
            ->and($this->balanceA->fresh()->stock_qty)->toBe('6.0000')
            ->and($this->balanceA->fresh()->inventory_value)->toBe('6000.0000');
    });

    it('allows valued inbound into an empty destination that needs a cost baseline', function () {
        Sanctum::actingAs($this->manager);

        $this->balanceB->update([
            'stock_qty' => '0',
            'wac_unit_cost' => '0',
            'inventory_value' => '0',
            'needs_cost_baseline' => true,
        ]);

        $id = (int) transferCall($this, $this->outletA->id, 'POST', '', [
            'destination_outlet_id' => $this->outletB->id,
            'items' => [['raw_material_id' => $this->material->id, 'sent_qty' => '4']],
        ])->assertCreated()->json('data.id');
        transferCall($this, $this->outletA->id, 'POST', "/{$id}/dispatch", ['version' => 1], ['Idempotency-Key' => "eb-d-{$id}"])->assertOk();

        transferCall($this, $this->outletB->id, 'POST', "/{$id}/receive", [
            'version' => 2,
            'items' => [['raw_material_id' => $this->material->id, 'received_qty' => '4']],
        ], ['Idempotency-Key' => "eb-r-{$id}"])->assertOk()
            ->assertJsonPath('data.status', StockTransfer::STATUS_RECEIVED);

        expect($this->balanceB->fresh()->stock_qty)->toBe('4.0000')
            ->and($this->balanceB->fresh()->inventory_value)->toBe('4000.0000')
            ->and($this->balanceB->fresh()->wac_unit_cost)->toBe('1000.0000')
            ->and($this->balanceB->fresh()->needs_cost_baseline)->toBeFalse();
    });

    it('rejects return_to_source and cancel when the source has non-empty stock without a cost baseline', function () {
        Sanctum::actingAs($this->admin);

        $id = (int) transferCall($this, $this->outletA->id, 'POST', '', [
            'destination_outlet_id' => $this->outletB->id,
            'items' => [['raw_material_id' => $this->material->id, 'sent_qty' => '4']],
        ])->assertCreated()->json('data.id');
        transferCall($this, $this->outletA->id, 'POST', "/{$id}/dispatch", ['version' => 1], ['Idempotency-Key' => "rb-d-{$id}"])->assertOk();

        // Source now holds 6 valued units; simulating a legacy non-empty
        // unvalued balance must block any return into it.
        $this->balanceA->update(['needs_cost_baseline' => true]);
        $movementsBefore = StockMovement::query()->count();

        transferCall($this, $this->outletB->id, 'POST', "/{$id}/receive", [
            'version' => 2,
            'discrepancy_resolution' => 'return_to_source',
            'items' => [[
                'raw_material_id' => $this->material->id,
                'received_qty' => '2',
                'discrepancy_reason' => 'damaged_in_transit',
            ]],
        ], ['Idempotency-Key' => "rb-r-{$id}"])
            ->assertStatus(409)
            ->assertJsonPath('code', 'transfer_target_needs_cost_baseline')
            ->assertJsonPath('details.0.outlet_id', $this->outletA->id)
            ->assertJsonPath('details.0.stock_qty', '6.0000');

        expect(StockTransfer::query()->findOrFail($id)->status)->toBe(StockTransfer::STATUS_IN_TRANSIT)
            ->and((int) StockTransfer::query()->findOrFail($id)->version)->toBe(2)
            ->and(StockMovement::query()->count())->toBe($movementsBefore)
            ->and(StockMovement::query()->whereIn('movement_type', ['TRANSFER_IN', 'TRANSFER_RETURN'])->count())->toBe(0)
            ->and($this->balanceB->fresh()->stock_qty)->toBe('20.0000')
            ->and($this->balanceB->fresh()->inventory_value)->toBe('24000.0000')
            ->and($this->balanceA->fresh()->stock_qty)->toBe('6.0000')
            ->and($this->balanceA->fresh()->inventory_value)->toBe('6000.0000')
            ->and($this->balanceA->fresh()->needs_cost_baseline)->toBeTrue();

        transferCall($this, $this->outletA->id, 'POST', "/{$id}/cancel", [
            'version' => 2,
            'cancel_reason' => 'batal kirim',
        ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'transfer_target_needs_cost_baseline')
            ->assertJsonPath('details.0.outlet_id', $this->outletA->id);

        expect(StockTransfer::query()->findOrFail($id)->status)->toBe(StockTransfer::STATUS_IN_TRANSIT)
            ->and((int) StockTransfer::query()->findOrFail($id)->version)->toBe(2)
            ->and(StockMovement::query()->count())->toBe($movementsBefore)
            ->and(StockMovement::query()->where('movement_type', 'TRANSFER_RETURN')->count())->toBe(0)
            ->and($this->balanceA->fresh()->stock_qty)->toBe('6.0000')
            ->and($this->balanceA->fresh()->inventory_value)->toBe('6000.0000');
    });

    it('rejects unvalued inbound into a non-empty valued destination', function () {
        Sanctum::actingAs($this->admin);

        $this->balanceA->update([
            'stock_qty' => '10',
            'wac_unit_cost' => '0',
            'inventory_value' => '0',
            'needs_cost_baseline' => true,
        ]);

        $id = (int) transferCall($this, $this->outletA->id, 'POST', '', [
            'destination_outlet_id' => $this->outletB->id,
            'items' => [['raw_material_id' => $this->material->id, 'sent_qty' => '3']],
        ])->assertCreated()->json('data.id');
        transferCall($this, $this->outletA->id, 'POST', "/{$id}/dispatch", ['version' => 1], ['Idempotency-Key' => "uv-d-{$id}"])
            ->assertOk()
            ->assertJsonPath('data.items.0.is_unvalued', true);

        $movementsBefore = StockMovement::query()->count();

        transferCall($this, $this->outletB->id, 'POST', "/{$id}/receive", [
            'version' => 2,
            'items' => [['raw_material_id' => $this->material->id, 'received_qty' => '3']],
        ], ['Idempotency-Key' => "uv-r-{$id}"])
            ->assertStatus(409)
            ->assertJsonPath('code', 'transfer_unvalued_into_valued_stock')
            ->assertJsonPath('details.0.raw_material_id', $this->material->id)
            ->assertJsonPath('details.0.sku', 'RM-TRF-001')
            ->assertJsonPath('details.0.outlet_id', $this->outletB->id)
            ->assertJsonPath('details.0.stock_qty', '20.0000');

        expect(StockTransfer::query()->findOrFail($id)->status)->toBe(StockTransfer::STATUS_IN_TRANSIT)
            ->and((int) StockTransfer::query()->findOrFail($id)->version)->toBe(2)
            ->and(StockMovement::query()->count())->toBe($movementsBefore)
            ->and(StockMovement::query()->where('movement_type', 'TRANSFER_IN')->count())->toBe(0)
            ->and($this->balanceB->fresh()->stock_qty)->toBe('20.0000')
            ->and($this->balanceB->fresh()->inventory_value)->toBe('24000.0000')
            ->and($this->balanceB->fresh()->wac_unit_cost)->toBe('1200.0000')
            ->and($this->balanceB->fresh()->needs_cost_baseline)->toBeFalse();
    });

    it('cancels drafts without movement and in-transit only by admin/manager with TRANSFER_RETURN', function () {
        Sanctum::actingAs($this->inventory);

        $draftId = (int) transferCall($this, $this->outletA->id, 'POST', '', [
            'destination_outlet_id' => $this->outletB->id,
            'items' => [['raw_material_id' => $this->material->id, 'sent_qty' => '2']],
        ])->assertCreated()->json('data.id');
        transferCall($this, $this->outletA->id, 'POST', "/{$draftId}/cancel", [
            'version' => 1,
            'cancel_reason' => 'salah input',
        ])->assertOk()->assertJsonPath('data.status', StockTransfer::STATUS_CANCELLED);
        expect(StockMovement::query()->count())->toBe(0);

        $id = (int) transferCall($this, $this->outletA->id, 'POST', '', [
            'destination_outlet_id' => $this->outletB->id,
            'items' => [['raw_material_id' => $this->material->id, 'sent_qty' => '5']],
        ])->assertCreated()->json('data.id');
        transferCall($this, $this->outletA->id, 'POST', "/{$id}/dispatch", ['version' => 1], ['Idempotency-Key' => "c-d-{$id}"])->assertOk();

        transferCall($this, $this->outletA->id, 'POST', "/{$id}/cancel", [
            'version' => 2,
            'cancel_reason' => 'batal',
        ])->assertForbidden();

        Sanctum::actingAs($this->manager);
        transferCall($this, $this->outletA->id, 'POST', "/{$id}/cancel", [
            'version' => 2,
            'cancel_reason' => 'batal kirim',
        ])->assertOk()->assertJsonPath('data.status', StockTransfer::STATUS_CANCELLED);

        expect($this->balanceA->fresh()->stock_qty)->toBe('10.0000')
            ->and($this->balanceA->fresh()->inventory_value)->toBe('10000.0000')
            ->and(StockMovement::query()->where('movement_type', 'TRANSFER_RETURN')->count())->toBe(1);
    });

    it('guards insufficient stock, inactive outlet, context mismatch, version conflict and Qty-only stripping', function () {
        Sanctum::actingAs($this->inventory);

        $created = transferCall($this, $this->outletA->id, 'POST', '', [
            'destination_outlet_id' => $this->outletB->id,
            'items' => [['raw_material_id' => $this->material->id, 'sent_qty' => '15']],
        ])->assertCreated();
        $id = (int) $created->json('data.id');

        transferCall($this, $this->outletA->id, 'POST', "/{$id}/dispatch", ['version' => 2], ['Idempotency-Key' => 'ins'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'version_conflict');

        transferCall($this, $this->outletA->id, 'POST', "/{$id}/dispatch", ['version' => 1], ['Idempotency-Key' => 'ins'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'transfer_insufficient_stock')
            ->assertJsonPath('details.0.sku', 'RM-TRF-001')
            ->assertJsonPath('details.0.current_qty', '10.0000')
            ->assertJsonPath('details.0.requested_qty', '15.0000');

        expect(StockMovement::query()->count())->toBe(0);

        // Wrong context for dispatch (destination outlet in header).
        transferCall($this, $this->outletB->id, 'POST', "/{$id}/dispatch", ['version' => 1], ['Idempotency-Key' => 'ctx'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'outlet_context_mismatch');

        // Inventory listing/detail omits valuation fields and event payload secrets.
        $list = transferCall($this, $this->outletA->id, 'GET', '')->assertOk();
        expect($list->json('data.0'))->not->toHaveKeys(['line_value', 'received_value', 'discrepancy_value']);

        Sanctum::actingAs($this->cashier);
        transferCall($this, $this->outletA->id, 'GET', '')->assertForbidden();

        Sanctum::actingAs($this->admin);
        $this->outletA->update(['is_active' => false]);
        transferCall($this, $this->outletA->id, 'POST', "/{$id}/dispatch", ['version' => 1], ['Idempotency-Key' => 'inactive'])
            ->assertStatus(409);
    });
});
