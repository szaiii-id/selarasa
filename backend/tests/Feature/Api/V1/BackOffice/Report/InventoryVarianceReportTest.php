<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\Unit;
use App\Models\User;
use App\Models\VariantRecipe;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

/**
 * @param  array<string, mixed>  $overrides
 */
function varianceMovement(
    Outlet $outlet,
    User $actor,
    RawMaterial $material,
    string $type,
    string $qtyDelta,
    array $overrides = [],
): int {
    return (int) DB::table('stock_movements')->insertGetId(array_merge([
        'raw_material_id' => $material->id,
        'user_id' => $actor->id,
        'outlet_id' => $outlet->id,
        'movement_type' => $type,
        'quantity' => $qtyDelta,
        'qty_delta' => $qtyDelta,
        'balance_before' => '0.0000',
        'balance_after' => $qtyDelta,
        'reason' => 'Variance test movement',
        'reference_id' => null,
        'unit_cost_snapshot' => '1000.0000',
        'wac_before' => '1000.0000',
        'wac_after' => '1000.0000',
        'value_before' => '0.0000',
        'value_delta' => bcmul($qtyDelta, '1000', 4),
        'value_after' => bcmul($qtyDelta, '1000', 4),
        'cost_source' => 'wac',
        'reference_movement_id' => null,
        'created_at' => now(),
    ], $overrides));
}

function varianceForbiddenFinancialKeys(mixed $payload): array
{
    $found = [];

    $walk = function (mixed $value) use (&$walk, &$found): void {
        if (! is_array($value)) {
            return;
        }

        foreach ($value as $key => $item) {
            if (is_string($key) && (
                str_contains($key, 'value')
                || str_starts_with($key, 'wac_')
                || str_contains($key, 'cost')
                || str_contains($key, 'unvalued')
            )) {
                $found[] = $key;
            }

            $walk($item);
        }
    };

    $walk($payload);

    return array_values(array_unique($found));
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-24 10:00:00', 'Asia/Makassar'));

    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();

    $this->admin = User::factory()->create(['role' => Role::Admin->value, 'is_active' => true, 'username' => 'var_admin']);
    $this->manager = assignOutlet(User::factory()->create(['role' => Role::Manager->value, 'is_active' => true, 'username' => 'var_manager']));
    $this->inventory = assignOutlet(User::factory()->create(['role' => Role::Inventory->value, 'is_active' => true, 'username' => 'var_inventory']));
    $this->cashier = assignOutlet(User::factory()->create(['role' => Role::Cashier->value, 'is_active' => true, 'username' => 'var_cashier']));

    $this->category = RawMaterialCategory::factory()->create(['name' => 'Kategori Variansi']);
    $this->unit = Unit::firstOrCreate(['code' => 'G'], ['name' => 'Gram', 'dimension' => 'mass']);

    $this->materialA = RawMaterial::factory()->create([
        'category_id' => $this->category->id,
        'sku' => 'RM-VAR-A',
        'name' => 'Bahan Variance A',
        'base_unit_id' => $this->unit->id,
        'yield_percent' => '100.00',
    ]);
    OutletIngredient::factory()->create([
        'outlet_id' => $this->outlet->id,
        'raw_material_id' => $this->materialA->id,
        'stock_qty' => '131',
        'wac_unit_cost' => '1000',
        'inventory_value' => '131000',
        'needs_cost_baseline' => false,
    ]);

    // Product with recipe 10 G per unit; a completed order for 2 units gives T = 20.
    $product = Product::factory()->create([
        'category_id' => ProductCategory::factory()->create()->id,
        'stock_mode' => 'recipe',
    ]);
    $this->variant = ProductVariant::factory()->create(['product_id' => $product->id]);
    VariantRecipe::factory()->create([
        'product_variant_id' => $this->variant->id,
        'raw_material_id' => $this->materialA->id,
        'unit_id' => $this->unit->id,
        'net_qty' => '10.0000',
    ]);

    $order = Order::factory()->create([
        'outlet_id' => $this->outlet->id,
        'status' => Order::STATUS_COMPLETED,
        'completed_at' => now(),
    ]);
    OrderItem::factory()->create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'product_variant_id' => $this->variant->id,
        'quantity' => 2,
    ]);

    // Voided orders never contribute theoretical usage.
    $voided = Order::factory()->create([
        'outlet_id' => $this->outlet->id,
        'status' => Order::STATUS_VOIDED,
        'completed_at' => now(),
    ]);
    OrderItem::factory()->create([
        'order_id' => $voided->id,
        'product_id' => $product->id,
        'product_variant_id' => $this->variant->id,
        'quantity' => 50,
    ]);

    // Opening 100 before range, inbound +50, sale -12 + SALE_REVERSAL +2,
    // waste -4, manual out -3, manual adjust -2 => closing 131, A = 19.
    $rangeStart = Carbon::parse('2026-12-24', 'Asia/Makassar')->startOfDay()->utc();
    varianceMovement($this->outlet, $this->admin, $this->materialA, 'PURCHASE_IN', '100.0000', [
        'created_at' => $rangeStart->subDay(),
        'balance_before' => '0.0000',
        'balance_after' => '100.0000',
    ]);
    varianceMovement($this->outlet, $this->admin, $this->materialA, 'PURCHASE_IN', '50.0000');
    varianceMovement($this->outlet, $this->admin, $this->materialA, 'SALE_OUT', '-12.0000', ['value_delta' => '-12000.0000']);
    varianceMovement($this->outlet, $this->admin, $this->materialA, 'SALE_REVERSAL', '2.0000', ['value_delta' => '2000.0000']);
    varianceMovement($this->outlet, $this->admin, $this->materialA, 'WASTE_OUT', '-4.0000', ['value_delta' => '-4000.0000']);
    varianceMovement($this->outlet, $this->admin, $this->materialA, 'MANUAL_OUT', '-3.0000', ['value_delta' => '-3000.0000']);
    varianceMovement($this->outlet, $this->admin, $this->materialA, 'MANUAL_ADJUST', '-2.0000', ['value_delta' => '-2000.0000']);

    $this->materialB = RawMaterial::factory()->create([
        'category_id' => $this->category->id,
        'sku' => 'RM-VAR-B',
        'name' => 'Bahan Waste Reversed',
        'base_unit_id' => $this->unit->id,
    ]);
    // WASTE_OUT -10 reversed +4 => net waste E = 6, T = 0 => variance_pct null.
    $wasteId = varianceMovement($this->outlet, $this->admin, $this->materialB, 'WASTE_OUT', '-10.0000', ['value_delta' => '-10000.0000']);
    varianceMovement($this->outlet, $this->admin, $this->materialB, 'REVERSAL', '4.0000', [
        'reference_movement_id' => $wasteId,
        'value_delta' => '4000.0000',
    ]);

    $this->materialD = RawMaterial::factory()->create([
        'category_id' => $this->category->id,
        'sku' => 'RM-VAR-D',
        'name' => 'Bahan Unvalued',
        'base_unit_id' => $this->unit->id,
    ]);
    OutletIngredient::factory()->create([
        'outlet_id' => $this->outlet->id,
        'raw_material_id' => $this->materialD->id,
        'stock_qty' => '8',
        'wac_unit_cost' => '0',
        'inventory_value' => '0',
        'needs_cost_baseline' => true,
    ]);
    varianceMovement($this->outlet, $this->admin, $this->materialD, 'MANUAL_OUT', '-2.0000', [
        'unit_cost_snapshot' => null,
        'value_delta' => null,
        'value_before' => null,
        'value_after' => null,
        'cost_source' => 'legacy_unvalued',
    ]);
});

describe('inventory BOM variance report', function () {

    it('computes T, S, E, O, A, V and U from current recipe and movement ledger', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/backoffice/reports/inventory/variance?preset=custom&date_from=2026-12-24&date_to=2026-12-24')
            ->assertOk()
            ->assertJsonPath('bom_source', 'current_recipe')
            ->assertJsonPath('anchor_status', 'book_only')
            ->assertJsonPath('anchor.posted_opname_count', 0);

        $rows = collect($response->json('data'))->keyBy('raw_material_id');

        expect($rows)->toHaveKey($this->materialA->id)
            ->and($rows[$this->materialA->id])->toMatchArray([
                'opening_qty' => '100.0000',
                'inbound_qty' => '50.0000',
                'closing_qty' => '131.0000',
                'sale_usage_qty' => '10.0000',
                'waste_usage_qty' => '4.0000',
                'other_usage_qty' => '5.0000',
                'actual_usage_qty' => '19.0000',
                'theoretical_qty' => '20.0000',
                'variance_qty' => '-1.0000',
                'variance_percent' => '-5.00',
                'unexplained_variance_qty' => '-5.0000',
                'wac_unit_cost' => '1000.0000',
                'theoretical_value' => '20000.00',
                'actual_usage_value' => '19000.00',
                'variance_value' => '-1000.00',
                'unexplained_variance_value' => '-5000.00',
                'unvalued_movements_count' => 0,
                'has_legacy_unvalued' => false,
            ]);

        // T=0 material: variance_pct null, waste E=6 after reversal.
        expect($rows[$this->materialB->id])->toMatchArray([
            'opening_qty' => '0.0000',
            'actual_usage_qty' => '6.0000',
            'theoretical_qty' => '0.0000',
            'variance_qty' => '6.0000',
            'variance_percent' => null,
            'unexplained_variance_qty' => '0.0000',
        ]);

        // Unvalued movement is never silently treated as Rp 0.
        expect($rows[$this->materialD->id])->toMatchArray([
            'actual_usage_qty' => '2.0000',
            'theoretical_qty' => '0.0000',
            'variance_qty' => '2.0000',
            'wac_unit_cost' => null,
            'theoretical_value' => null,
            'actual_usage_value' => null,
            'variance_value' => null,
            'unexplained_variance_value' => null,
            'unvalued_movements_count' => 1,
            'has_legacy_unvalued' => true,
        ]);
    });

    it('excludes TRANSFER_OUT, TRANSFER_IN and TRANSFER_RETURN from usage without false variance', function () {
        Sanctum::actingAs($this->admin);

        $material = RawMaterial::factory()->create([
            'category_id' => $this->category->id,
            'sku' => 'RM-VAR-TRF',
            'name' => 'Bahan Transfer Variance',
            'base_unit_id' => $this->unit->id,
        ]);
        OutletIngredient::factory()->create([
            'outlet_id' => $this->outlet->id,
            'raw_material_id' => $material->id,
            'stock_qty' => '46',
            'wac_unit_cost' => '1000',
            'inventory_value' => '46000',
            'needs_cost_baseline' => false,
        ]);

        $rangeStart = Carbon::parse('2026-12-24', 'Asia/Makassar')->startOfDay()->utc();
        varianceMovement($this->outlet, $this->admin, $material, 'PURCHASE_IN', '50.0000', [
            'created_at' => $rangeStart->subDay(),
            'balance_before' => '0.0000',
            'balance_after' => '50.0000',
        ]);
        varianceMovement($this->outlet, $this->admin, $material, 'TRANSFER_OUT', '-10.0000', ['value_delta' => '-10000.0000']);
        varianceMovement($this->outlet, $this->admin, $material, 'TRANSFER_IN', '4.0000', ['value_delta' => '4000.0000']);
        varianceMovement($this->outlet, $this->admin, $material, 'TRANSFER_RETURN', '2.0000', ['value_delta' => '2000.0000']);

        $rows = collect(
            $this->getJson('/api/v1/backoffice/reports/inventory/variance?preset=custom&date_from=2026-12-24&date_to=2026-12-24')
                ->assertOk()
                ->json('data')
        )->keyBy('raw_material_id');

        expect($rows[$material->id])->toMatchArray([
            'opening_qty' => '50.0000',
            'inbound_qty' => '-4.0000',
            'closing_qty' => '46.0000',
            'sale_usage_qty' => '0.0000',
            'waste_usage_qty' => '0.0000',
            'other_usage_qty' => '0.0000',
            'actual_usage_qty' => '0.0000',
            'variance_qty' => '0.0000',
            'unexplained_variance_qty' => '0.0000',
            'actual_usage_value' => '0.00',
        ]);
    });

    it('anchors to posted opnames in the period and supports anchor_only and filters', function () {
        Sanctum::actingAs($this->admin);

        $opnameId = (int) DB::table('stock_opnames')->insertGetId([
            'outlet_id' => $this->outlet->id,
            'opname_number' => 'OPN-VAR-0001',
            'scope_type' => 'selected',
            'status' => 'draft',
            'created_by' => $this->admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('stock_opname_items')->insert([
            'stock_opname_id' => $opnameId,
            'raw_material_id' => $this->materialA->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('stock_opnames')->where('id', $opnameId)->update([
            'status' => 'posted',
            'approved_by' => $this->admin->id,
            'posted_at' => now(),
            'updated_at' => now(),
        ]);

        $this->getJson('/api/v1/backoffice/reports/inventory/variance?preset=custom&date_from=2026-12-24&date_to=2026-12-24&anchor_only=1')
            ->assertOk()
            ->assertJsonPath('anchor_status', 'anchored')
            ->assertJsonPath('anchor.posted_opname_count', 1)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.raw_material_id', $this->materialA->id)
            ->assertJsonPath('data.0.is_anchored', true);

        $this->getJson('/api/v1/backoffice/reports/inventory/variance?preset=custom&date_from=2026-12-24&date_to=2026-12-24&search=RM-VAR-D')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.raw_material_id', $this->materialD->id);

        $this->getJson('/api/v1/backoffice/reports/inventory/variance?preset=custom&date_from=2026-12-24&date_to=2026-12-24&category_id='.$this->category->id.'&sort=variance_qty_asc')
            ->assertOk()
            ->assertJsonPath('data.0.raw_material_id', $this->materialA->id);
    });

    it('rejects ranges longer than 92 days and enforces RBAC plus Qty-only projection', function () {
        Sanctum::actingAs($this->cashier);
        $this->getJson('/api/v1/backoffice/reports/inventory/variance')->assertForbidden();

        Sanctum::actingAs($this->inventory);
        $inventoryResponse = $this->getJson('/api/v1/backoffice/reports/inventory/variance?preset=custom&date_from=2026-12-24&date_to=2026-12-24')
            ->assertOk();

        expect(varianceForbiddenFinancialKeys($inventoryResponse->json()))->toBe([]);

        foreach ($inventoryResponse->json('data') as $row) {
            expect($row)->not->toHaveKeys([
                'wac_unit_cost', 'theoretical_value', 'actual_usage_value', 'variance_value',
                'unexplained_variance_value', 'unvalued_movements_count', 'has_legacy_unvalued',
            ]);
        }

        $this->getJson('/api/v1/backoffice/reports/inventory/variance?preset=custom&date_from=2026-12-24&date_to=2026-12-24')
            ->assertStatus(Response::HTTP_OK);
        $this->getJson('/api/v1/backoffice/reports/inventory/variance?preset=custom&date_from=2026-09-01&date_to=2026-12-24')
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);

        Sanctum::actingAs($this->manager);
        $this->getJson('/api/v1/backoffice/reports/inventory/variance?preset=today')
            ->assertOk()
            ->assertJsonPath('bom_source', 'current_recipe');
    });

    it('exports variance CSV with valuation for admin/manager and qty-only for inventory', function () {
        Sanctum::actingAs($this->admin);

        $this->materialD->update([
            'name' => '=1+1',
            'sku' => '+2+2',
        ]);

        $adminCsv = $this->getJson('/api/v1/backoffice/reports/inventory/export?type=variance&preset=custom&date_from=2026-12-24&date_to=2026-12-24')
            ->assertOk();

        expect($adminCsv->headers->get('Content-Disposition'))
            ->toContain('laporan-inventory-variance-OUTLET-01-2026-12-24_2026-12-24.csv');

        $adminBody = $adminCsv->streamedContent();
        expect($adminBody)->toContain('theoretical_qty')
            ->and($adminBody)->toContain('variance_value')
            ->and($adminBody)->toContain('Bahan Variance A');

        $injectedLine = collect(explode("\n", $adminBody))
            ->first(fn (string $line): bool => str_contains($line, '=1+1'));
        expect($injectedLine)->not->toBeNull()
            ->and($injectedLine)->toContain("'=1+1")
            ->and($injectedLine)->toContain("'+2+2");

        Sanctum::actingAs($this->inventory);
        $inventoryCsv = $this->getJson('/api/v1/backoffice/reports/inventory/export?type=variance&preset=custom&date_from=2026-12-24&date_to=2026-12-24')
            ->assertOk();

        $inventoryHeader = strtok($inventoryCsv->streamedContent(), "\n");
        expect($inventoryHeader)->toContain('theoretical_qty')
            ->and($inventoryHeader)->toContain('variance_qty')
            ->and($inventoryHeader)->not->toContain('value')
            ->and($inventoryHeader)->not->toContain('wac')
            ->and($inventoryHeader)->not->toContain('cost');

        Carbon::setTestNow();
    });
});
