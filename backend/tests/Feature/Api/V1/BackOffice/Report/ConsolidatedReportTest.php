<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\StockTransfer;
use App\Models\Unit;
use App\Models\User;
use App\Services\StockTransferService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function consolidatedOrder(
    Outlet $outlet,
    string $completedAtUtc,
    string $grandTotal,
    string $netProceeds,
    ?string $hpp,
    string $hppStatus = 'complete',
): Order {
    return Order::factory()->create([
        'outlet_id' => $outlet->id,
        'status' => Order::STATUS_COMPLETED,
        'completed_at' => Carbon::parse($completedAtUtc, 'UTC'),
        'subtotal_amount' => $grandTotal,
        'grand_total' => $grandTotal,
        'commission_amount' => '0.00',
        'net_proceeds' => $netProceeds,
        'merchant_payout_estimate' => $netProceeds,
        'total_hpp_snapshot' => $hpp,
        'hpp_status' => $hppStatus,
    ]);
}

function assertNoConsolidatedInventoryFinancialKeys(mixed $payload): void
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

    expect(array_values(array_unique($found)))->toBe([]);
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-24 10:00:00', 'Asia/Makassar'));

    $this->outletA = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
    $this->outletB = Outlet::factory()->create([
        'code' => 'OUTLET-02',
        'name' => 'Outlet Dua',
        'timezone' => 'Asia/Jakarta',
        'is_active' => true,
    ]);
    $this->outletInactive = Outlet::factory()->create([
        'code' => 'OUTLET-03',
        'name' => 'Outlet Tiga',
        'timezone' => 'Asia/Jayapura',
        'is_active' => false,
    ]);

    $this->admin = User::factory()->create([
        'role' => Role::Admin->value,
        'is_active' => true,
        'username' => 'cons_admin',
    ]);
    $this->manager = assignOutlet(User::factory()->create([
        'role' => Role::Manager->value,
        'is_active' => true,
        'username' => 'cons_manager',
    ]), $this->outletA);
    assignOutlet($this->manager, $this->outletB, false);
    $this->inventory = assignOutlet(User::factory()->create([
        'role' => Role::Inventory->value,
        'is_active' => true,
        'username' => 'cons_inventory',
    ]), $this->outletA);
    $this->cashier = assignOutlet(User::factory()->create([
        'role' => Role::Cashier->value,
        'is_active' => true,
        'username' => 'cons_cashier',
    ]), $this->outletA);

    $this->unit = Unit::firstOrCreate(['code' => 'G'], ['name' => 'Gram', 'dimension' => 'mass']);
    $this->category = RawMaterialCategory::factory()->create();
});

afterEach(function () {
    Carbon::setTestNow();
});

describe('consolidated multi-outlet reports', function () {

    it('resolves per-outlet local windows in outlet_local mode and single reference timezone windows', function () {
        // Outlet A (Asia/Makassar, UTC+8) local range 24 Dec = 23 Dec 16:00Z .. 24 Dec 16:00Z.
        // Outlet B (Asia/Jakarta, UTC+7) local range 24 Dec = 23 Dec 17:00Z .. 24 Dec 17:00Z.
        consolidatedOrder($this->outletA, '2026-12-24 01:00:00', '100000.00', '90000.00', '50000.00');
        consolidatedOrder($this->outletA, '2026-12-24 02:00:00', '50000.00', '45000.00', null, 'pending');
        consolidatedOrder($this->outletA, '2026-12-24 03:00:00', '20000.00', '18000.00', '6000.00');
        // Boundary order: local 25 Dec at outlet A, local 24 Dec at outlet B.
        consolidatedOrder($this->outletA, '2026-12-24 16:30:00', '30000.00', '27000.00', '9000.00');
        consolidatedOrder($this->outletB, '2026-12-24 03:00:00', '70000.00', '63000.00', '21000.00');
        consolidatedOrder($this->outletB, '2026-12-24 16:30:00', '40000.00', '36000.00', '12000.00');

        Sanctum::actingAs($this->manager);
        $local = $this->getJson('/api/v1/backoffice/reports/consolidated/sales?preset=custom&date_from=2026-12-24&date_to=2026-12-24')
            ->assertOk()
            ->assertJsonPath('period.tz_mode', 'outlet_local');

        $metaByCode = collect($local->json('meta.outlets'))->keyBy('code');

        expect(collect($local->json('meta.outlets'))->pluck('code')->all())
            ->toBe(['OUTLET-01', 'OUTLET-02'])
            ->and($metaByCode['OUTLET-01']['timezone'])->toBe('Asia/Makassar')
            ->and($metaByCode['OUTLET-02']['timezone'])->toBe('Asia/Jakarta')
            ->and(CarbonImmutable::parse($metaByCode['OUTLET-01']['window_start_utc'])->utc()->format('Y-m-d H:i:s'))
            ->toBe('2026-12-23 16:00:00')
            ->and(CarbonImmutable::parse($metaByCode['OUTLET-01']['window_end_utc'])->utc()->format('Y-m-d H:i:s'))
            ->toBe('2026-12-24 16:00:00')
            ->and(CarbonImmutable::parse($metaByCode['OUTLET-02']['window_start_utc'])->utc()->format('Y-m-d H:i:s'))
            ->toBe('2026-12-23 17:00:00')
            ->and(CarbonImmutable::parse($metaByCode['OUTLET-02']['window_end_utc'])->utc()->format('Y-m-d H:i:s'))
            ->toBe('2026-12-24 17:00:00');

        expect($local->json('data.summary'))->toMatchArray([
            'completed_order_count' => 5,
            'grand_total' => '280000.00',
            'net_proceeds' => '252000.00',
            'costed_order_count' => 4,
            'uncosted_order_count' => 1,
            'unvalued_order_count' => 1,
            'costed_net_proceeds' => '207000.00',
            'costed_total_hpp' => '89000.00',
            'gross_margin_amount' => '118000.00',
            'gross_margin_pct' => '57.00',
            'food_cost_pct' => '43.00',
            'aov_total' => '56000.00',
        ]);

        $byOutlet = collect($local->json('data.by_outlet'))->keyBy('outlet_code');
        expect($byOutlet['OUTLET-01'])->toMatchArray([
            'completed_order_count' => 3,
            'grand_total' => '170000.00',
            'costed_order_count' => 2,
            'uncosted_order_count' => 1,
            'gross_margin_pct' => '48.15',
            'aov_total' => '56666.67',
        ])->and($byOutlet['OUTLET-02'])->toMatchArray([
            'completed_order_count' => 2,
            'grand_total' => '110000.00',
            'gross_margin_pct' => '66.67',
            'aov_total' => '55000.00',
        ]);

        expect($local->json('data.trend'))->toHaveCount(1)
            ->and($local->json('data.trend.0'))->toMatchArray([
                'date' => '2026-12-24',
                'completed_order_count' => 5,
                'grand_total' => '280000.00',
            ]);

        // The total AOV is not the average of outlet AOVs (56,000 vs 55,833.34).
        expect($local->json('data.summary.aov_total'))->not->toBe('55833.34');

        $reference = $this->getJson('/api/v1/backoffice/reports/consolidated/sales?preset=custom&date_from=2026-12-24&date_to=2026-12-24&tz_mode=reference_tz&reference_timezone=Asia/Jakarta')
            ->assertOk()
            ->assertJsonPath('period.tz_mode', 'reference_tz')
            ->assertJsonPath('period.reference_timezone', 'Asia/Jakarta');

        $refMeta = collect($reference->json('meta.outlets'))->keyBy('code');
        expect(CarbonImmutable::parse($refMeta['OUTLET-01']['window_start_utc'])->utc()->format('Y-m-d H:i:s'))
            ->toBe('2026-12-23 17:00:00')
            ->and(CarbonImmutable::parse($refMeta['OUTLET-02']['window_end_utc'])->utc()->format('Y-m-d H:i:s'))
            ->toBe('2026-12-24 17:00:00');

        // Outlet A's 16:30Z boundary order is included under the Jakarta cutoff.
        expect($reference->json('data.summary.completed_order_count'))->toBe(6)
            ->and($reference->json('data.summary.grand_total'))->toBe('310000.00')
            ->and($reference->json('data.summary.aov_total'))->toBe('51666.67')
            ->and(collect($reference->json('data.by_outlet'))->firstWhere('outlet_code', 'OUTLET-01')['completed_order_count'])->toBe(4)
            ->and($reference->json('data.trend.0.completed_order_count'))->toBe(6);

        // Sales export CSV carries per-outlet rows plus total row.
        $export = $this->getJson('/api/v1/backoffice/reports/consolidated/sales/export?preset=custom&date_from=2026-12-24&date_to=2026-12-24')
            ->assertOk();
        expect($export->headers->get('Content-Disposition'))
            ->toContain('laporan-konsolidasi-penjualan-2026-12-24_2026-12-24.csv');
        $csv = $export->streamedContent();
        expect($csv)->toContain('aov_total')
            ->and($csv)->toContain('OUTLET-01')
            ->and($csv)->toContain('OUTLET-02')
            ->and($csv)->toContain('TOTAL')
            ->and($csv)->toContain('56000.00');
    });

    it('enforces RBAC, include_inactive, outlet assignment, export guards and stays outside outlet.context', function () {
        Sanctum::actingAs($this->inventory);
        $this->getJson('/api/v1/backoffice/reports/consolidated/sales')->assertForbidden();
        $this->getJson('/api/v1/backoffice/reports/consolidated/sales/export')->assertForbidden();
        $this->getJson('/api/v1/backoffice/reports/consolidated/inventory')
            ->assertOk()
            ->assertJsonPath('meta.total_outlets', 1);
        $this->getJson('/api/v1/backoffice/reports/consolidated/inventory/export')->assertOk();

        $inventoryPayload = $this->getJson('/api/v1/backoffice/reports/consolidated/inventory')->json();
        assertNoConsolidatedInventoryFinancialKeys($inventoryPayload);
        expect($inventoryPayload['meta']['outlets'][0]['code'])->toBe('OUTLET-01');

        $inventoryCsv = $this->getJson('/api/v1/backoffice/reports/consolidated/inventory/export')->streamedContent();
        $inventoryHeader = strtok($inventoryCsv, "\n");
        expect($inventoryHeader)->toContain('inventory_qty')
            ->and($inventoryHeader)->not->toContain('value')
            ->and($inventoryHeader)->not->toContain('wac')
            ->and($inventoryHeader)->not->toContain('cost')
            ->and($inventoryHeader)->not->toContain('unvalued');

        Sanctum::actingAs($this->cashier);
        $this->getJson('/api/v1/backoffice/reports/consolidated/sales')->assertForbidden();
        $this->getJson('/api/v1/backoffice/reports/consolidated/inventory')->assertForbidden();

        Sanctum::actingAs($this->manager);
        $this->getJson('/api/v1/backoffice/reports/consolidated/inventory?include_inactive=1')->assertForbidden();
        $this->getJson('/api/v1/backoffice/reports/consolidated/sales?outlet_ids[]='.$this->outletInactive->id)
            ->assertForbidden();

        // Header is deliberately ignored: consolidated routes are outside outlet.context.
        $this->withHeaders(['X-Outlet-Id' => (string) $this->outletInactive->id])
            ->getJson('/api/v1/backoffice/reports/consolidated/sales?preset=today')
            ->assertOk()
            ->assertJsonPath('meta.total_outlets', 2);
        $this->flushHeaders();

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/v1/backoffice/reports/consolidated/sales?outlet_ids[]='.$this->outletInactive->id)
            ->assertStatus(422);

        $inactive = $this->getJson('/api/v1/backoffice/reports/consolidated/sales?include_inactive=1&preset=today')
            ->assertOk();
        expect($inactive->json('meta.total_outlets'))->toBe(3)
            ->and(collect($inactive->json('meta.outlets'))->pluck('code')->all())
            ->toContain('OUTLET-03');

        $this->getJson('/api/v1/backoffice/reports/consolidated/sales?preset=custom&date_from=2026-09-01&date_to=2026-12-24')
            ->assertStatus(422);
        $this->getJson('/api/v1/backoffice/reports/consolidated/sales?tz_mode=reference_tz')
            ->assertStatus(422);
        $this->getJson('/api/v1/backoffice/reports/consolidated/sales?tz_mode=reference_tz&reference_timezone=Not/AZone')
            ->assertStatus(422);
    });

    it('rolls up inventory value with active in-transit and strips valuation fields for inventory role', function () {
        $valued = RawMaterial::factory()->create([
            'category_id' => $this->category->id,
            'sku' => 'RM-CONS-V',
            'name' => 'Bahan Bernilai',
            'base_unit_id' => $this->unit->id,
            'is_active' => true,
        ]);
        $unvalued = RawMaterial::factory()->create([
            'category_id' => $this->category->id,
            'sku' => 'RM-CONS-U',
            'name' => 'Bahan Tanpa Nilai',
            'base_unit_id' => $this->unit->id,
            'is_active' => true,
        ]);

        OutletIngredient::factory()->create([
            'outlet_id' => $this->outletA->id,
            'raw_material_id' => $valued->id,
            'stock_qty' => '10',
            'minimum_stock' => '0',
            'wac_unit_cost' => '1000',
            'inventory_value' => '10000',
            'needs_cost_baseline' => false,
        ]);
        OutletIngredient::factory()->create([
            'outlet_id' => $this->outletB->id,
            'raw_material_id' => $valued->id,
            'stock_qty' => '5',
            'minimum_stock' => '0',
            'wac_unit_cost' => '1000',
            'inventory_value' => '5000',
            'needs_cost_baseline' => false,
        ]);
        OutletIngredient::factory()->create([
            'outlet_id' => $this->outletA->id,
            'raw_material_id' => $unvalued->id,
            'stock_qty' => '4',
            'minimum_stock' => '0',
            'wac_unit_cost' => '0',
            'inventory_value' => '0',
            'needs_cost_baseline' => true,
        ]);

        $service = app(StockTransferService::class);
        $transfer = $service->create($this->manager, (int) $this->outletA->id, [
            'destination_outlet_id' => (int) $this->outletB->id,
            'items' => [
                ['raw_material_id' => $valued->id, 'sent_qty' => '4'],
                ['raw_material_id' => $unvalued->id, 'sent_qty' => '2'],
            ],
        ]);
        $dispatch = $service->dispatch(
            (int) $transfer->id,
            $this->manager,
            (int) $this->outletA->id,
            (int) $transfer->version,
            'consolidated-dispatch-'.$transfer->id,
        );
        expect($dispatch['transfer']->status)->toBe(StockTransfer::STATUS_IN_TRANSIT);

        Sanctum::actingAs($this->admin);
        $response = $this->getJson('/api/v1/backoffice/reports/consolidated/inventory?preset=custom&date_from=2026-12-24&date_to=2026-12-24')
            ->assertOk();

        expect($response->json('data.summary'))->toMatchArray([
            'outlet_count' => 2,
            'inventory_qty' => '13.0000',
            'outlet_inventory_value' => '11000.00',
            'in_transit_value' => '4000.00',
            'total_company_inventory_value' => '15000.00',
            'active_transfer_count' => 1,
            'active_in_transit_qty' => '6.0000',
            'in_transit_unvalued_item_count' => 1,
            'has_unvalued_in_transit' => true,
            'transfer_out_qty' => '-6.0000',
        ]);

        $byCode = collect($response->json('data.by_outlet'))->keyBy('outlet_code');
        expect($byCode['OUTLET-01'])->toMatchArray([
            'inventory_qty' => '8.0000',
            'outlet_inventory_value' => '6000.00',
            'in_transit_out_count' => 1,
            'in_transit_in_count' => 0,
            'in_transit_out_qty' => '6.0000',
            'in_transit_out_value' => '4000.00',
            'in_transit_out_unvalued_item_count' => 1,
        ])->and($byCode['OUTLET-02'])->toMatchArray([
            'inventory_qty' => '5.0000',
            'outlet_inventory_value' => '5000.00',
            'in_transit_in_count' => 1,
            'in_transit_in_qty' => '6.0000',
            'in_transit_in_value' => '4000.00',
            'in_transit_in_unvalued_item_count' => 1,
        ]);

        $active = $response->json('data.active_transfers');
        expect($active)->toHaveCount(1)
            ->and($active[0])->toMatchArray([
                'transfer_number' => $dispatch['transfer']->transfer_number,
                'source_outlet_code' => 'OUTLET-01',
                'destination_outlet_code' => 'OUTLET-02',
                'total_qty' => '6.0000',
                'value' => '4000.00',
                'unvalued_item_count' => 1,
            ]);

        Sanctum::actingAs($this->inventory);
        $qtyOnly = $this->getJson('/api/v1/backoffice/reports/consolidated/inventory?preset=custom&date_from=2026-12-24&date_to=2026-12-24')
            ->assertOk();
        assertNoConsolidatedInventoryFinancialKeys($qtyOnly->json());
        expect($qtyOnly->json('data.summary.active_transfer_count'))->toBe(1)
            ->and($qtyOnly->json('data.active_transfers.0'))->not->toHaveKeys(['value', 'unvalued_item_count']);

        $inventoryExport = $this->getJson('/api/v1/backoffice/reports/consolidated/inventory/export?preset=custom&date_from=2026-12-24&date_to=2026-12-24')
            ->assertOk();
        expect($inventoryExport->headers->get('Content-Disposition'))
            ->toContain('laporan-konsolidasi-stok-2026-12-24_2026-12-24.csv');

        // Admin export includes the value columns.
        Sanctum::actingAs($this->admin);
        $adminCsv = $this->getJson('/api/v1/backoffice/reports/consolidated/inventory/export?preset=custom&date_from=2026-12-24&date_to=2026-12-24')
            ->assertOk()
            ->streamedContent();
        expect(strtok($adminCsv, "\n"))->toContain('outlet_inventory_value')
            ->and($adminCsv)->toContain('11000.00');
    });
});
