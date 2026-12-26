<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Exceptions\ReversalNotAllowedException;
use App\Models\GoodsReceipt;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Models\UserOutlet;
use App\Services\InventoryService;
use App\Services\Report\BomVarianceReportService;
use App\Services\Report\ReportDateRangeResolver;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(RefreshDatabase::class);

function purCall(TestCase $test, string $method, string $path, array $data = [], array $headers = [], ?int $outletId = null): TestResponse
{
    $test->flushHeaders();
    $allHeaders = array_merge(
        $outletId !== null ? ['X-Outlet-Id' => (string) $outletId] : [],
        $headers,
    );
    $response = $test->withHeaders($allHeaders)->json($method, '/api/v1/backoffice/purchasing'.$path, $data);
    $test->flushHeaders();

    return $response;
}

function purCreateSupplier(TestCase $test, array $overrides = []): array
{
    $code = $overrides['code'] ?? 'SUP-'.strtoupper(bin2hex(random_bytes(2)));
    $payload = array_merge([
        'code' => $code,
        'name' => 'Supplier '.$code,
        'contact_person' => 'Budi',
        'phone' => '08123456789',
        'email' => strtolower($code).'@example.test',
        'address' => 'Jl. Test 1',
        'npwp' => '01.234.567.8-901.000',
        'payment_terms_days' => 30,
        'bank_name' => 'Bank Test',
        'bank_account_number' => '1234567890',
        'bank_account_holder' => 'PT Test',
        'notes' => 'Catatan supplier',
    ], $overrides);

    $response = purCall($test, 'POST', '/suppliers', $payload);
    $response->assertCreated();

    return $response->json('data');
}

function purCreatePo(TestCase $test, int $outletId, int $supplierId, array $items, array $overrides = []): array
{
    $payload = array_merge([
        'supplier_id' => $supplierId,
        'order_date' => '2026-12-20',
        'expected_delivery_date' => '2026-12-27',
        'tax_treatment' => PurchaseOrder::TAX_TREATMENT_NON_PKP_CAPITALIZE,
        'tax_percent_snapshot' => '0',
        'is_tax_inclusive' => false,
        'items' => $items,
    ], $overrides);

    $response = purCall($test, 'POST', '/purchase-orders', $payload, [], $outletId);
    $response->assertCreated();

    return $response->json('data');
}

function purIssuePo(TestCase $test, int $outletId, int $poId, int $version): TestResponse
{
    $response = purCall($test, 'POST', "/purchase-orders/{$poId}/issue", ['version' => $version], [], $outletId);
    $response->assertOk();

    return $response;
}

function purCreateGr(TestCase $test, int $outletId, int $poId, array $items, array $overrides = []): TestResponse
{
    $payload = array_merge([
        'purchase_order_id' => $poId,
        'received_date' => '2026-12-22',
        'delivery_note_number' => 'DN-001',
        'items' => $items,
    ], $overrides);

    return purCall($test, 'POST', '/goods-receipts', $payload, [], $outletId);
}

function purPostGr(TestCase $test, int $outletId, int $grId, int $version, string $key): TestResponse
{
    return purCall($test, 'POST', "/goods-receipts/{$grId}/post", ['version' => $version], [
        'Idempotency-Key' => $key,
    ], $outletId);
}

function purRecursiveKeys(mixed $value, array &$keys): void
{
    if (is_array($value)) {
        foreach ($value as $key => $child) {
            if (is_string($key)) {
                $keys[$key] = true;
            }
            purRecursiveKeys($child, $keys);
        }
    }
}

beforeEach(function () {
    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
    $this->outletId = (int) $this->outlet->id;

    $this->admin = User::factory()->create(['role' => Role::Admin->value, 'is_active' => true, 'username' => 'pur_admin']);
    $this->manager = User::factory()->create(['role' => Role::Manager->value, 'is_active' => true, 'username' => 'pur_manager']);
    $this->inventory = User::factory()->create(['role' => Role::Inventory->value, 'is_active' => true, 'username' => 'pur_inventory']);
    $this->cashier = User::factory()->create(['role' => Role::Cashier->value, 'is_active' => true, 'username' => 'pur_cashier']);
    $this->kitchen = User::factory()->create(['role' => Role::Kitchen->value, 'is_active' => true, 'username' => 'pur_kitchen']);

    foreach ([$this->manager, $this->inventory, $this->cashier, $this->kitchen] as $user) {
        UserOutlet::factory()->create([
            'user_id' => $user->id,
            'outlet_id' => $this->outletId,
            'is_primary' => true,
        ]);
    }

    $this->category = RawMaterialCategory::factory()->create();
    $this->gram = Unit::firstOrCreate(['code' => 'G'], ['name' => 'Gram', 'dimension' => 'mass']);
    $this->karung = Unit::firstOrCreate(['code' => 'KARUNG'], ['name' => 'Karung', 'dimension' => 'packaging']);
    $this->kg = Unit::firstOrCreate(['code' => 'KG'], ['name' => 'Kilogram', 'dimension' => 'mass']);

    $this->material = RawMaterial::factory()->create([
        'category_id' => $this->category->id,
        'sku' => 'RM-PUR-001',
        'name' => 'Beras Purchasing',
        'base_unit_id' => $this->gram->id,
        'is_active' => true,
    ]);
    $this->material2 = RawMaterial::factory()->create([
        'category_id' => $this->category->id,
        'sku' => 'RM-PUR-002',
        'name' => 'Minyak Purchasing',
        'base_unit_id' => $this->gram->id,
        'is_active' => true,
    ]);

    Sanctum::actingAs($this->admin);
});

describe('purchasing supplier master', function () {
    it('manages suppliers and items with ringkas read access for inventory', function () {
        $supplier = purCreateSupplier($this, ['code' => 'sup-001']);
        expect($supplier['code'])->toBe('SUP-001')
            ->and($supplier['version'])->toBe(1);

        $items = purCall($this, 'PUT', "/suppliers/{$supplier['id']}/items", [
            'items' => [[
                'raw_material_id' => $this->material->id,
                'supplier_sku' => 'SKU-SUP-1',
                'purchase_unit_id' => $this->karung->id,
                'conversion_factor' => '25000',
                'last_unit_price' => '250000.00',
                'min_order_qty' => '1',
                'is_active' => true,
            ]],
        ], [], $this->outletId)->assertOk()
            ->assertJsonPath('data.items.0.conversion_factor', '25000.000000')
            ->assertJsonPath('data.items.0.raw_material.id', $this->material->id)
            ->assertJsonPath('data.items.0.purchase_unit.code', 'KARUNG');

        purCall($this, 'PUT', "/suppliers/{$supplier['id']}", [
            'version' => 1,
            'name' => 'Supplier Diperbarui',
            'payment_terms_days' => 45,
        ], [], $this->outletId)->assertOk()
            ->assertJsonPath('data.name', 'Supplier Diperbarui')
            ->assertJsonPath('data.payment_terms_days', 45)
            ->assertJsonPath('data.version', 2);

        purCall($this, 'PUT', "/suppliers/{$supplier['id']}", [
            'version' => 1,
            'name' => 'Stale',
        ], [], $this->outletId)->assertStatus(409)->assertJsonPath('code', 'version_conflict');

        // Inventory may read only a compact supplier projection.
        Sanctum::actingAs($this->inventory);
        $list = purCall($this, 'GET', '/suppliers', [], [], $this->outletId)->assertOk();
        $row = $list->json('data.0');
        expect($row)->toHaveKeys(['id', 'code', 'name', 'contact_person', 'phone', 'email', 'is_active', 'version'])
            ->and($row)->not->toHaveKeys(['address', 'npwp', 'payment_terms_days', 'bank_name', 'bank_account_number', 'bank_account_holder', 'notes', 'items'])
            ->and($row['name'])->toBe('Supplier Diperbarui');

        purCall($this, 'GET', "/suppliers/{$supplier['id']}", [], [], $this->outletId)
            ->assertOk()
            ->assertJsonMissingPath('data.items')
            ->assertJsonMissingPath('data.bank_name');

        purCall($this, 'POST', '/suppliers', ['code' => 'NOPE', 'name' => 'Nope'], [], $this->outletId)
            ->assertStatus(403);
        purCall($this, 'PUT', "/suppliers/{$supplier['id']}/items", ['items' => []], [], $this->outletId)
            ->assertStatus(403);
        purCall($this, 'DELETE', "/suppliers/{$supplier['id']}", [], [], $this->outletId)
            ->assertStatus(403);

        // Cashier/kitchen are denied the whole purchasing module.
        foreach ([$this->cashier, $this->kitchen] as $user) {
            Sanctum::actingAs($user);
            purCall($this, 'GET', '/suppliers', [], [], $this->outletId)->assertStatus(403);
        }

        // Manager can mutate and deactivate (soft inactive, no hard delete).
        Sanctum::actingAs($this->manager);
        purCall($this, 'DELETE', "/suppliers/{$supplier['id']}", [], [], $this->outletId)
            ->assertOk()
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.version', 3);
        expect(Supplier::query()->findOrFail($supplier['id'])->is_active)->toBeFalse();
    });
});

describe('purchase order and goods receipt flow', function () {
    it('converts 1 karung = 25000g through receipt and writes exact PURCHASE_IN ledger rows', function () {
        $supplier = purCreateSupplier($this);
        purCall($this, 'PUT', "/suppliers/{$supplier['id']}/items", [
            'items' => [[
                'raw_material_id' => $this->material->id,
                'supplier_sku' => 'SKU-KARUNG',
                'purchase_unit_id' => $this->karung->id,
                'conversion_factor' => '25000',
                'last_unit_price' => '100000',
            ]],
        ], [], $this->outletId)->assertOk();

        $po = purCreatePo($this, $this->outletId, (int) $supplier['id'], [[
            'raw_material_id' => $this->material->id,
            'ordered_input_qty' => '2',
            'unit_price_gross' => '100000',
        ]]);
        expect($po['items'][0]['purchase_unit_id'])->toBe($this->karung->id)
            ->and($po['items'][0]['conversion_factor_snapshot'])->toBe('25000.000000')
            ->and($po['items'][0]['ordered_base_qty'])->toBe('50000.0000')
            ->and($po['items'][0]['ordered_input_qty'])->toBe('2.0000')
            ->and($po['subtotal_gross'])->toBe('200000.00')
            ->and($po['grand_total'])->toBe('200000.00')
            ->and($po['status'])->toBe(PurchaseOrder::STATUS_DRAFT);

        purIssuePo($this, $this->outletId, (int) $po['id'], 1)
            ->assertJsonPath('data.status', PurchaseOrder::STATUS_ISSUED)
            ->assertJsonPath('data.version', 2);

        // Inventory sees qty-only receivable POs.
        Sanctum::actingAs($this->inventory);
        $receivable = purCall($this, 'GET', '/receivable-pos', [], [], $this->outletId)->assertOk();
        $keys = [];
        purRecursiveKeys($receivable->json(), $keys);
        foreach (['unit_price_gross', 'line_discount_total', 'line_net_before_tax', 'line_tax_amount', 'line_total_gross', 'line_capitalizable_cost_total', 'subtotal_gross', 'discount_total', 'dpp_total', 'tax_total', 'grand_total', 'tax_treatment', 'tax_percent_snapshot', 'payment_terms_days_snapshot', 'payment_terms_days'] as $forbidden) {
            expect($keys)->not->toHaveKey($forbidden);
        }
        expect($receivable->json('data.0.items.0.ordered_base_qty'))->toBe('50000.0000');

        $poItemId = (int) $po['items'][0]['id'];
        $gr = purCreateGr($this, $this->outletId, (int) $po['id'], [[
            'purchase_order_item_id' => $poItemId,
            'received_input_qty' => '1',
            'rejected_input_qty' => '0',
        ]])->assertCreated()->json('data');

        expect($gr['gr_number'])->toMatch('/^GR-OUTLET-01-20261222-0001$/')
            ->and($gr['status'])->toBe(GoodsReceipt::STATUS_DRAFT)
            ->and($gr['items'][0]['received_base_qty'])->toBe('25000.0000')
            ->and($gr['items'][0])->not->toHaveKeys(['capitalized_line_cost', 'unit_cost_base_snapshot']);
        expect(StockMovement::query()->count())->toBe(0);

        $posted = purPostGr($this, $this->outletId, (int) $gr['id'], 1, 'gr-post-1')
            ->assertOk()
            ->assertJsonPath('data.status', GoodsReceipt::STATUS_POSTED)
            ->assertJsonPath('data.version', 2);
        expect($posted->json('data.items.0'))->not->toHaveKeys(['capitalized_line_cost', 'unit_cost_base_snapshot']);
        expect($posted->json('data.events'))->not->toBeEmpty();

        // Replay is idempotent and never writes a second movement.
        $replay = purPostGr($this, $this->outletId, (int) $gr['id'], 1, 'gr-post-1')->assertOk();
        expect($replay->headers->get('Idempotent-Replay'))->toBe('true');
        expect(StockMovement::query()->count())->toBe(1);

        $movement = StockMovement::query()->firstOrFail();
        expect($movement->movement_type)->toBe('PURCHASE_IN')
            ->and($movement->raw_material_id)->toBe($this->material->id)
            ->and($movement->outlet_id)->toBe($this->outletId)
            ->and($movement->qty_delta)->toBe('25000.0000')
            ->and($movement->reference_id)->toBe("goods_receipt:{$gr['id']}")
            ->and($movement->idempotency_key)->toBe("goods_receipt:{$gr['id']}:item:{$gr['items'][0]['id']}")
            ->and($movement->gross_total_cost)->toBe('100000.00')
            ->and($movement->net_total_cost)->toBe('100000.00')
            ->and($movement->value_delta)->toBe('100000.0000')
            ->and($movement->cost_source)->toBe('purchase');

        $this->assertDatabaseHas('outlet_ingredients', [
            'outlet_id' => $this->outletId,
            'raw_material_id' => $this->material->id,
            'stock_qty' => '25000.0000',
            'wac_unit_cost' => '4.0000',
            'inventory_value' => '100000.0000',
            'needs_cost_baseline' => false,
        ]);
        $this->assertDatabaseHas('purchase_orders', [
            'id' => $po['id'],
            'status' => PurchaseOrder::STATUS_PARTIALLY_RECEIVED,
        ]);

        // Generic reversal of a goods-receipt movement is blocked.
        expect(fn () => app(InventoryService::class)->reverseStockMovement(
            (int) $movement->id,
            $this->admin,
            'Tidak boleh',
            'reverse-gr-'.$gr['id'],
        ))->toThrow(ReversalNotAllowedException::class);

        // Second partial receipt closes the line and exact remaining cost.
        Sanctum::actingAs($this->manager);
        $gr2 = purCreateGr($this, $this->outletId, (int) $po['id'], [[
            'purchase_order_item_id' => $poItemId,
            'received_input_qty' => '1',
        ]])->assertCreated()->json('data');
        purPostGr($this, $this->outletId, (int) $gr2['id'], 1, 'gr-post-2')
            ->assertOk()
            ->assertJsonPath('data.items.0.capitalized_line_cost', '100000.00');

        $item = PurchaseOrderItem::query()->findOrFail($poItemId);
        expect($item->received_input_qty)->toBe('2.0000')
            ->and($item->received_base_qty)->toBe('50000.0000')
            ->and($item->posted_inventory_cost_total)->toBe('200000.00');
        expect(PurchaseOrder::query()->findOrFail($po['id'])->status)->toBe(PurchaseOrder::STATUS_RECEIVED);
        $this->assertDatabaseHas('outlet_ingredients', [
            'outlet_id' => $this->outletId,
            'raw_material_id' => $this->material->id,
            'stock_qty' => '50000.0000',
            'wac_unit_cost' => '4.0000',
            'inventory_value' => '200000.0000',
        ]);
    });

    it('handles partial receipts, rejected quantities and over-receive conflicts', function () {
        $supplier = purCreateSupplier($this);
        Sanctum::actingAs($this->manager);
        $po = purCreatePo($this, $this->outletId, (int) $supplier['id'], [[
            'raw_material_id' => $this->material->id,
            'purchase_unit_id' => $this->gram->id,
            'conversion_factor' => '1',
            'ordered_input_qty' => '10',
            'unit_price_gross' => '10000',
        ]]);
        $poItemId = (int) $po['items'][0]['id'];
        purIssuePo($this, $this->outletId, (int) $po['id'], 1);

        // Reject reason is required when rejected qty > 0.
        purCreateGr($this, $this->outletId, (int) $po['id'], [[
            'purchase_order_item_id' => $poItemId,
            'received_input_qty' => '4',
            'rejected_input_qty' => '1',
        ]])->assertStatus(422);

        $gr1 = purCreateGr($this, $this->outletId, (int) $po['id'], [[
            'purchase_order_item_id' => $poItemId,
            'received_input_qty' => '4',
            'rejected_input_qty' => '1',
            'reject_reason' => 'damaged',
            'reject_notes' => 'Kemasan rusak',
        ]])->assertCreated()->json('data');

        purPostGr($this, $this->outletId, (int) $gr1['id'], 1, 'partial-1')->assertOk();
        $item = PurchaseOrderItem::query()->findOrFail($poItemId);
        expect($item->received_input_qty)->toBe('4.0000')
            ->and($item->rejected_input_qty)->toBe('1.0000')
            ->and($item->posted_inventory_cost_total)->toBe('40000.00')
            ->and(PurchaseOrder::query()->findOrFail($po['id'])->status)->toBe(PurchaseOrder::STATUS_PARTIALLY_RECEIVED);
        $this->assertDatabaseHas('outlet_ingredients', [
            'outlet_id' => $this->outletId,
            'raw_material_id' => $this->material->id,
            'stock_qty' => '4.0000',
            'inventory_value' => '40000.0000',
        ]);

        // Over-receive is checked at posting and rolls back completely.
        $over = purCreateGr($this, $this->outletId, (int) $po['id'], [[
            'purchase_order_item_id' => $poItemId,
            'received_input_qty' => '7',
        ]])->assertCreated()->json('data');
        $overPost = purPostGr($this, $this->outletId, (int) $over['id'], 1, 'over-receive')
            ->assertStatus(409)
            ->assertJsonPath('code', 'gr_exceeds_po_remaining')
            ->assertJsonPath('details.0.purchase_order_item_id', $poItemId)
            ->assertJsonPath('details.0.remaining', '6.0000')
            ->assertJsonPath('details.0.requested', '7.0000');
        expect(GoodsReceipt::query()->findOrFail($over['id'])->status)->toBe(GoodsReceipt::STATUS_DRAFT)
            ->and(StockMovement::query()->count())->toBe(1);
        expect(PurchaseOrderItem::query()->findOrFail($poItemId)->received_input_qty)->toBe('4.0000');
        expect((int) PurchaseOrder::query()->findOrFail($po['id'])->version)->toBe(3);

        // Closing receipt: rejected qty does not reduce remaining, 6 accepted closes 10.
        $gr2 = purCreateGr($this, $this->outletId, (int) $po['id'], [[
            'purchase_order_item_id' => $poItemId,
            'received_input_qty' => '6',
        ]])->assertCreated()->json('data');
        purPostGr($this, $this->outletId, (int) $gr2['id'], 1, 'partial-2')
            ->assertOk()
            ->assertJsonPath('data.items.0.capitalized_line_cost', '60000.00');

        $item->refresh();
        expect($item->received_input_qty)->toBe('10.0000')
            ->and($item->rejected_input_qty)->toBe('1.0000')
            ->and($item->posted_inventory_cost_total)->toBe('100000.00');
        expect(PurchaseOrder::query()->findOrFail($po['id'])->status)->toBe(PurchaseOrder::STATUS_RECEIVED);
        $this->assertDatabaseHas('outlet_ingredients', [
            'outlet_id' => $this->outletId,
            'raw_material_id' => $this->material->id,
            'stock_qty' => '10.0000',
            'inventory_value' => '100000.0000',
        ]);
    });

    it('closes the last receipt with the exact remaining rupiah to cancel rounding drift', function () {
        $supplier = purCreateSupplier($this);
        $po = purCreatePo($this, $this->outletId, (int) $supplier['id'], [[
            'raw_material_id' => $this->material->id,
            'purchase_unit_id' => $this->gram->id,
            'conversion_factor' => '1',
            'ordered_input_qty' => '3',
            'unit_price_gross' => '40',
            'line_discount_total' => '20',
        ]]);
        expect($po['items'][0]['line_capitalizable_cost_total'])->toBe('100.00');
        $poItemId = (int) $po['items'][0]['id'];
        purIssuePo($this, $this->outletId, (int) $po['id'], 1);

        $costs = [];
        foreach ([1, 2, 3] as $round) {
            $gr = purCreateGr($this, $this->outletId, (int) $po['id'], [[
                'purchase_order_item_id' => $poItemId,
                'received_input_qty' => '1',
            ]])->assertCreated()->json('data');
            $posted = purPostGr($this, $this->outletId, (int) $gr['id'], 1, 'drift-'.$round)->assertOk();
            $costs[] = $posted->json('data.items.0.capitalized_line_cost');
        }

        expect($costs)->toBe(['33.33', '33.33', '33.34']);
        $item = PurchaseOrderItem::query()->findOrFail($poItemId);
        expect($item->received_input_qty)->toBe('3.0000')
            ->and($item->posted_inventory_cost_total)->toBe('100.00');
        $movements = StockMovement::query()->orderBy('id')->get();
        expect($movements->pluck('net_total_cost')->all())->toBe(['33.33', '33.33', '33.34'])
            ->and($movements->sum(fn (StockMovement $m): float => (float) $m->value_delta))->toBeFloat()->toEqualWithDelta(100.0, 0.0001);
        $this->assertDatabaseHas('outlet_ingredients', [
            'outlet_id' => $this->outletId,
            'raw_material_id' => $this->material->id,
            'stock_qty' => '3.0000',
            'inventory_value' => '100.0000',
        ]);
    });

    it('calculates PPN with bcmath for non-PKP vs PKP and tax-inclusive vs tax-exclusive', function () {
        $supplier = purCreateSupplier($this);
        $cases = [
            ['tax_treatment' => 'non_pkp_capitalize', 'is_tax_inclusive' => false, 'expected_dpp' => '100000.00', 'expected_tax' => '11000.00', 'expected_total' => '111000.00', 'expected_cap' => '111000.00'],
            ['tax_treatment' => 'pkp_exclude_from_cost', 'is_tax_inclusive' => false, 'expected_dpp' => '100000.00', 'expected_tax' => '11000.00', 'expected_total' => '111000.00', 'expected_cap' => '100000.00'],
            ['tax_treatment' => 'non_pkp_capitalize', 'is_tax_inclusive' => true, 'expected_dpp' => '100000.00', 'expected_tax' => '11000.00', 'expected_total' => '111000.00', 'expected_cap' => '111000.00'],
            ['tax_treatment' => 'pkp_exclude_from_cost', 'is_tax_inclusive' => true, 'expected_dpp' => '100000.00', 'expected_tax' => '11000.00', 'expected_total' => '111000.00', 'expected_cap' => '100000.00'],
        ];

        foreach ($cases as $index => $case) {
            $price = $case['is_tax_inclusive'] ? '111000' : '100000';
            $po = purCreatePo($this, $this->outletId, (int) $supplier['id'], [[
                'raw_material_id' => $this->material->id,
                'purchase_unit_id' => $this->gram->id,
                'conversion_factor' => '1',
                'ordered_input_qty' => '1',
                'unit_price_gross' => $price,
            ]], [
                'tax_treatment' => $case['tax_treatment'],
                'tax_percent_snapshot' => '11',
                'is_tax_inclusive' => $case['is_tax_inclusive'],
            ]);

            expect($po['items'][0]['line_net_before_tax'])->toBe($case['expected_dpp'])
                ->and($po['items'][0]['line_tax_amount'])->toBe($case['expected_tax'])
                ->and($po['items'][0]['line_total_gross'])->toBe($case['expected_total'])
                ->and($po['items'][0]['line_capitalizable_cost_total'])->toBe($case['expected_cap'])
                ->and($po['dpp_total'])->toBe($case['expected_dpp'])
                ->and($po['tax_total'])->toBe($case['expected_tax'])
                ->and($po['grand_total'])->toBe($case['expected_total']);

            purIssuePo($this, $this->outletId, (int) $po['id'], 1);
            $gr = purCreateGr($this, $this->outletId, (int) $po['id'], [[
                'purchase_order_item_id' => (int) $po['items'][0]['id'],
                'received_input_qty' => '1',
            ]])->assertCreated()->json('data');
            purPostGr($this, $this->outletId, (int) $gr['id'], 1, 'tax-'.$index)->assertOk();
            $movement = StockMovement::query()->where('reference_id', "goods_receipt:{$gr['id']}")->firstOrFail();
            expect($movement->net_total_cost)->toBe($case['expected_cap']);
        }
    });

    it('updates a draft goods receipt before posting', function () {
        $supplier = purCreateSupplier($this);
        $po = purCreatePo($this, $this->outletId, (int) $supplier['id'], [[
            'raw_material_id' => $this->material->id,
            'purchase_unit_id' => $this->gram->id,
            'conversion_factor' => '1',
            'ordered_input_qty' => '10',
            'unit_price_gross' => '1000',
        ]]);
        $poItemId = (int) $po['items'][0]['id'];
        purIssuePo($this, $this->outletId, (int) $po['id'], 1);
        $gr = purCreateGr($this, $this->outletId, (int) $po['id'], [[
            'purchase_order_item_id' => $poItemId,
            'received_input_qty' => '6',
        ]])->assertCreated()->json('data');

        purCall($this, 'PUT', "/goods-receipts/{$gr['id']}", [
            'version' => 1,
            'received_date' => '2026-12-23',
            'delivery_note_number' => 'DN-UPDATED',
            'notes' => 'Diperbarui',
            'items' => [[
                'purchase_order_item_id' => $poItemId,
                'received_input_qty' => '10.0000',
                'rejected_input_qty' => '0.0000',
                'reject_reason' => null,
                'reject_notes' => null,
            ]],
        ], [], $this->outletId)->assertOk()
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.delivery_note_number', 'DN-UPDATED')
            ->assertJsonPath('data.items.0.received_input_qty', '10.0000');

        purPostGr($this, $this->outletId, (int) $gr['id'], 2, 'gr-update-post')->assertOk();
        $this->assertDatabaseHas('outlet_ingredients', [
            'outlet_id' => $this->outletId,
            'raw_material_id' => $this->material->id,
            'stock_qty' => '10.0000',
        ]);
    });

    it('rolls back goods receipt posting when the target balance needs a cost baseline', function () {
        $supplier = purCreateSupplier($this);
        OutletIngredient::factory()->create([
            'outlet_id' => $this->outletId,
            'raw_material_id' => $this->material->id,
            'stock_qty' => '10',
            'minimum_stock' => '0',
            'wac_unit_cost' => '0',
            'inventory_value' => '0',
            'needs_cost_baseline' => true,
        ]);
        $po = purCreatePo($this, $this->outletId, (int) $supplier['id'], [[
            'raw_material_id' => $this->material->id,
            'purchase_unit_id' => $this->gram->id,
            'conversion_factor' => '1',
            'ordered_input_qty' => '5',
            'unit_price_gross' => '1000',
        ]]);
        $poItemId = (int) $po['items'][0]['id'];
        purIssuePo($this, $this->outletId, (int) $po['id'], 1);
        $gr = purCreateGr($this, $this->outletId, (int) $po['id'], [[
            'purchase_order_item_id' => $poItemId,
            'received_input_qty' => '5',
        ]])->assertCreated()->json('data');

        purPostGr($this, $this->outletId, (int) $gr['id'], 1, 'baseline-block')
            ->assertStatus(409)
            ->assertJsonPath('code', 'inventory_target_needs_cost_baseline')
            ->assertJsonPath('details.0.raw_material_id', $this->material->id);

        expect(StockMovement::query()->count())->toBe(0)
            ->and(GoodsReceipt::query()->findOrFail($gr['id'])->status)->toBe(GoodsReceipt::STATUS_DRAFT)
            ->and((int) GoodsReceipt::query()->findOrFail($gr['id'])->version)->toBe(1)
            ->and(PurchaseOrderItem::query()->findOrFail($poItemId)->received_input_qty)->toBe('0.0000')
            ->and(PurchaseOrder::query()->findOrFail($po['id'])->status)->toBe(PurchaseOrder::STATUS_ISSUED);
        $this->assertDatabaseHas('outlet_ingredients', [
            'outlet_id' => $this->outletId,
            'raw_material_id' => $this->material->id,
            'stock_qty' => '10.0000',
            'inventory_value' => '0.0000',
            'needs_cost_baseline' => true,
        ]);
    });

    it('posts receipts for soft-deleted raw materials using withTrashed relations', function () {
        $supplier = purCreateSupplier($this);
        $po = purCreatePo($this, $this->outletId, (int) $supplier['id'], [[
            'raw_material_id' => $this->material->id,
            'purchase_unit_id' => $this->gram->id,
            'conversion_factor' => '1',
            'ordered_input_qty' => '5',
            'unit_price_gross' => '1000',
        ]]);
        $poItemId = (int) $po['items'][0]['id'];
        purIssuePo($this, $this->outletId, (int) $po['id'], 1);
        $gr = purCreateGr($this, $this->outletId, (int) $po['id'], [[
            'purchase_order_item_id' => $poItemId,
            'received_input_qty' => '5',
        ]])->assertCreated()->json('data');

        $this->material->delete();

        purPostGr($this, $this->outletId, (int) $gr['id'], 1, 'trashed-gr')
            ->assertOk()
            ->assertJsonPath('data.items.0.raw_material.is_deleted', true);
        $this->assertDatabaseHas('outlet_ingredients', [
            'outlet_id' => $this->outletId,
            'raw_material_id' => $this->material->id,
            'stock_qty' => '5.0000',
            'inventory_value' => '5000.0000',
        ]);
        expect(StockMovement::query()->where('raw_material_id', $this->material->id)->count())->toBe(1);
    });

    it('keeps BOM variance neutral for purchase receipts', function () {
        $supplier = purCreateSupplier($this);
        $po = purCreatePo($this, $this->outletId, (int) $supplier['id'], [[
            'raw_material_id' => $this->material->id,
            'purchase_unit_id' => $this->gram->id,
            'conversion_factor' => '1',
            'ordered_input_qty' => '5',
            'unit_price_gross' => '1000',
        ]]);
        purIssuePo($this, $this->outletId, (int) $po['id'], 1);
        $gr = purCreateGr($this, $this->outletId, (int) $po['id'], [[
            'purchase_order_item_id' => (int) $po['items'][0]['id'],
            'received_input_qty' => '5',
        ]])->assertCreated()->json('data');
        purPostGr($this, $this->outletId, (int) $gr['id'], 1, 'bom-neutral')->assertOk();

        $range = app(ReportDateRangeResolver::class)->resolve(['preset' => 'today'], $this->outlet);
        $bom = app(BomVarianceReportService::class)->variance($range, $this->outlet, ['per_page' => 100], false);
        $row = collect($bom['data'])->firstWhere('raw_material_id', $this->material->id);
        expect($row)->not->toBeNull()
            ->and($row['inbound_qty'])->toBe('5.0000')
            ->and($row['actual_usage_qty'])->toBe('0.0000')
            ->and($row['theoretical_qty'])->toBe('0.0000')
            ->and($row['variance_qty'])->toBe('0.0000');
    });
});

describe('purchase order lifecycle and database immutability', function () {
    it('supports short close, cancel, draft edit and protects terminal rows with triggers', function () {
        $supplier = purCreateSupplier($this);

        // Draft PO can be edited and items removed/replaced.
        $draft = purCreatePo($this, $this->outletId, (int) $supplier['id'], [
            ['raw_material_id' => $this->material->id, 'purchase_unit_id' => $this->gram->id, 'conversion_factor' => '1', 'ordered_input_qty' => '2', 'unit_price_gross' => '1000'],
            ['raw_material_id' => $this->material2->id, 'purchase_unit_id' => $this->gram->id, 'conversion_factor' => '1', 'ordered_input_qty' => '1', 'unit_price_gross' => '2000'],
        ]);
        $updated = purCall($this, 'PUT', "/purchase-orders/{$draft['id']}", [
            'version' => 1,
            'items' => [[
                'raw_material_id' => $this->material->id,
                'purchase_unit_id' => $this->gram->id,
                'conversion_factor' => '1',
                'ordered_input_qty' => '3',
                'unit_price_gross' => '1000',
            ]],
        ], [], $this->outletId)->assertOk();
        expect($updated->json('data.items'))->toHaveCount(1)
            ->and($updated->json('data.grand_total'))->toBe('3000.00')
            ->and($updated->json('data.version'))->toBe(2);

        // Cancel requires a reason.
        purCall($this, 'POST', "/purchase-orders/{$draft['id']}/cancel", ['version' => 2], [], $this->outletId)
            ->assertStatus(422);
        $cancelled = purCall($this, 'POST', "/purchase-orders/{$draft['id']}/cancel", [
            'version' => 2,
            'reason' => 'Salah input supplier',
        ], [], $this->outletId)->assertOk()
            ->assertJsonPath('data.status', PurchaseOrder::STATUS_CANCELLED)
            ->assertJsonPath('data.cancel_reason', 'Salah input supplier');
        expect($cancelled->json('data.version'))->toBe(3);

        // Draft receipts block short-close and cancellation.
        $po = purCreatePo($this, $this->outletId, (int) $supplier['id'], [[
            'raw_material_id' => $this->material->id,
            'purchase_unit_id' => $this->gram->id,
            'conversion_factor' => '1',
            'ordered_input_qty' => '4',
            'unit_price_gross' => '1000',
        ]]);
        $poItemId = (int) $po['items'][0]['id'];
        purIssuePo($this, $this->outletId, (int) $po['id'], 1);
        $draftGr = purCreateGr($this, $this->outletId, (int) $po['id'], [[
            'purchase_order_item_id' => $poItemId,
            'received_input_qty' => '1',
        ]])->assertCreated()->json('data');

        purCall($this, 'POST', "/purchase-orders/{$po['id']}/short-close", [
            'version' => 2,
            'reason' => 'Tidak jadi',
        ], [], $this->outletId)->assertStatus(409)->assertJsonPath('code', 'po_has_draft_receipts');
        purCall($this, 'POST', "/purchase-orders/{$po['id']}/cancel", [
            'version' => 2,
            'reason' => 'Batal',
        ], [], $this->outletId)->assertStatus(409)->assertJsonPath('code', 'po_has_draft_receipts');

        purCall($this, 'POST', "/goods-receipts/{$draftGr['id']}/cancel", [
            'version' => 1,
            'reason' => 'Batal terima',
        ], [], $this->outletId)->assertOk();

        // Short-close an issued PO after cancelling drafts.
        $short = purCall($this, 'POST', "/purchase-orders/{$po['id']}/short-close", [
            'version' => 2,
            'reason' => 'Sisa tidak dikirim',
        ], [], $this->outletId)->assertOk()
            ->assertJsonPath('data.status', PurchaseOrder::STATUS_SHORT_CLOSED);
        expect($short->json('data.version'))->toBe(3);

        // No more drafts or mutations after short_closed.
        purCreateGr($this, $this->outletId, (int) $po['id'], [[
            'purchase_order_item_id' => $poItemId,
            'received_input_qty' => '1',
        ]])->assertStatus(409)->assertJsonPath('code', 'invalid_status');
        purCall($this, 'PUT', "/purchase-orders/{$po['id']}", [
            'version' => 3,
            'notes' => 'Tidak boleh',
        ], [], $this->outletId)->assertStatus(409)->assertJsonPath('code', 'invalid_status');

        // Terminal PO and item rows are immutable at DB level.
        expect(fn () => DB::transaction(fn () => DB::table('purchase_orders')->where('id', $po['id'])->update(['notes' => 'x'])))
            ->toThrow(QueryException::class);
        expect(fn () => DB::transaction(fn () => DB::table('purchase_order_items')->where('id', $poItemId)->update(['unit_price_gross' => '9999'])))
            ->toThrow(QueryException::class);
        expect(fn () => DB::transaction(fn () => DB::table('purchase_order_items')->where('id', $poItemId)->delete()))
            ->toThrow(QueryException::class);

        // purchasing_events is append-only.
        $eventId = (int) DB::table('purchasing_events')->value('id');
        expect(fn () => DB::transaction(fn () => DB::table('purchasing_events')->where('id', $eventId)->update(['event_type' => 'updated'])))
            ->toThrow(QueryException::class);
        expect(fn () => DB::transaction(fn () => DB::table('purchasing_events')->where('id', $eventId)->delete()))
            ->toThrow(QueryException::class);
    });

    it('protects posted goods receipts and their items with database triggers', function () {
        $supplier = purCreateSupplier($this);
        $po = purCreatePo($this, $this->outletId, (int) $supplier['id'], [[
            'raw_material_id' => $this->material->id,
            'purchase_unit_id' => $this->gram->id,
            'conversion_factor' => '1',
            'ordered_input_qty' => '2',
            'unit_price_gross' => '1000',
        ]]);
        purIssuePo($this, $this->outletId, (int) $po['id'], 1);
        $gr = purCreateGr($this, $this->outletId, (int) $po['id'], [[
            'purchase_order_item_id' => (int) $po['items'][0]['id'],
            'received_input_qty' => '2',
        ]])->assertCreated()->json('data');
        purPostGr($this, $this->outletId, (int) $gr['id'], 1, 'trigger-gr')->assertOk();

        expect(fn () => DB::transaction(fn () => DB::table('goods_receipts')->where('id', $gr['id'])->update(['notes' => 'x'])))
            ->toThrow(QueryException::class);
        expect(fn () => DB::transaction(fn () => DB::table('goods_receipt_items')->where('goods_receipt_id', $gr['id'])->update(['reject_notes' => 'x'])))
            ->toThrow(QueryException::class);
        expect(fn () => DB::transaction(fn () => DB::table('goods_receipt_items')->where('goods_receipt_id', $gr['id'])->delete()))
            ->toThrow(QueryException::class);
    });

    it('enforces outlet context and inactive outlet rules across purchasing endpoints', function () {
        $supplier = purCreateSupplier($this);
        $po = purCreatePo($this, $this->outletId, (int) $supplier['id'], [[
            'raw_material_id' => $this->material->id,
            'purchase_unit_id' => $this->gram->id,
            'conversion_factor' => '1',
            'ordered_input_qty' => '1',
            'unit_price_gross' => '1000',
        ]]);

        $other = Outlet::factory()->create(['code' => 'OUT-PUR-2', 'name' => 'Outlet Lain', 'timezone' => 'Asia/Makassar', 'is_active' => true]);
        UserOutlet::factory()->create(['user_id' => $this->manager->id, 'outlet_id' => $other->id, 'is_primary' => false]);

        // Document belonging to another outlet is not visible.
        Sanctum::actingAs($this->manager);
        purCall($this, 'GET', "/purchase-orders/{$po['id']}", [], [], $other->id)->assertNotFound();
        purCall($this, 'GET', "/purchase-orders/{$po['id']}", [], [], $this->outletId)->assertOk();

        // Admin GET on inactive outlet works read-only; mutations are rejected by middleware.
        $this->outlet->update(['is_active' => false]);
        Sanctum::actingAs($this->admin);
        purCall($this, 'GET', '/purchase-orders', [], [], $this->outletId)->assertOk();
        purCall($this, 'POST', "/purchase-orders/{$po['id']}/issue", ['version' => 1], [], $this->outletId)
            ->assertStatus(409);
    });
});

describe('purchasing RBAC and qty-only projections', function () {
    it('strips valuation keys from inventory goods receipt JSON and event payloads', function () {
        $supplier = purCreateSupplier($this);
        $po = purCreatePo($this, $this->outletId, (int) $supplier['id'], [[
            'raw_material_id' => $this->material->id,
            'purchase_unit_id' => $this->gram->id,
            'conversion_factor' => '1',
            'ordered_input_qty' => '2',
            'unit_price_gross' => '100000',
        ]], [
            'tax_percent_snapshot' => '11',
        ]);
        purIssuePo($this, $this->outletId, (int) $po['id'], 1);

        // Inventory cannot access PO, invoice, payment or AP aging routes.
        Sanctum::actingAs($this->inventory);
        purCall($this, 'GET', '/purchase-orders', [], [], $this->outletId)->assertStatus(403);
        purCall($this, 'GET', "/purchase-orders/{$po['id']}", [], [], $this->outletId)->assertStatus(403);
        purCall($this, 'POST', '/purchase-orders', [], [], $this->outletId)->assertStatus(403);

        $gr = purCreateGr($this, $this->outletId, (int) $po['id'], [[
            'purchase_order_item_id' => (int) $po['items'][0]['id'],
            'received_input_qty' => '2',
        ]])->assertCreated()->json('data');

        $draftKeys = [];
        purRecursiveKeys($gr, $draftKeys);
        $financialKeys = [
            'capitalized_line_cost', 'unit_cost_base_snapshot', 'unit_price_gross',
            'line_discount_total', 'line_net_before_tax', 'line_tax_amount', 'line_total_gross',
            'line_capitalizable_cost_total', 'subtotal_gross', 'discount_total', 'dpp_total',
            'tax_total', 'grand_total', 'gross_total_cost', 'net_total_cost', 'value_delta',
            'unit_cost_snapshot', 'wac_before', 'wac_after', 'value_before', 'value_after',
        ];
        foreach ($financialKeys as $key) {
            expect($draftKeys)->not->toHaveKey($key);
        }

        $posted = purPostGr($this, $this->outletId, (int) $gr['id'], 1, 'qty-only-'.$gr['id'])->assertOk();
        $postedKeys = [];
        purRecursiveKeys($posted->json('data'), $postedKeys);
        foreach ($financialKeys as $key) {
            expect($postedKeys)->not->toHaveKey($key);
        }
        $eventPayloadKeys = [];
        foreach ($posted->json('data.events') as $event) {
            purRecursiveKeys($event['payload'] ?? [], $eventPayloadKeys);
        }
        foreach ($financialKeys as $key) {
            expect($eventPayloadKeys)->not->toHaveKey($key);
        }
        expect($postedKeys)->toHaveKey('received_base_qty');

        // Inventory list remains qty-only too.
        $list = purCall($this, 'GET', '/goods-receipts', [], [], $this->outletId)->assertOk();
        $listKeys = [];
        purRecursiveKeys($list->json('data.0'), $listKeys);
        expect($listKeys)->not->toHaveKey('unit_cost_base_snapshot');

        // Admin/manager detail retains valuation for audit.
        Sanctum::actingAs($this->admin);
        $adminGr = purCall($this, 'GET', "/goods-receipts/{$gr['id']}", [], [], $this->outletId)->assertOk();
        expect($adminGr->json('data.items.0.capitalized_line_cost'))->toBe('222000.00')
            ->and($adminGr->json('data.items.0.unit_cost_base_snapshot'))->toBe('111000.000000');
        $adminPo = purCall($this, 'GET', "/purchase-orders/{$po['id']}", [], [], $this->outletId)->assertOk();
        expect($adminPo->json('data.grand_total'))->toBe('222000.00');

        // Cashier and kitchen are denied all purchasing endpoints.
        foreach ([$this->cashier, $this->kitchen] as $user) {
            Sanctum::actingAs($user);
            purCall($this, 'GET', '/goods-receipts', [], [], $this->outletId)->assertStatus(403);
            purCall($this, 'GET', '/receivable-pos', [], [], $this->outletId)->assertStatus(403);
        }

        // PO validation rejects a zero unit price.
        Sanctum::actingAs($this->manager);
        purCall($this, 'POST', '/purchase-orders', [
            'supplier_id' => $supplier['id'],
            'items' => [[
                'raw_material_id' => $this->material2->id,
                'purchase_unit_id' => $this->gram->id,
                'conversion_factor' => '1',
                'ordered_input_qty' => '1',
                'unit_price_gross' => '0',
            ]],
        ], [], $this->outletId)->assertStatus(422)->assertJsonValidationErrors(['items.0.unit_price_gross']);
    });
});
