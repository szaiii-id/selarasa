<?php

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\StockMovement;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

function assertNoInventoryFinancialKeys(mixed $payload): void
{
    $forbidden = [
        'unit_cost_snapshot',
        'gross_total_cost',
        'discount_amount',
        'allocated_extra_cost',
        'net_total_cost',
        'cost_source',
        'cost_input_mode',
        'opening_value',
        'closing_value',
        'net_waste_value',
        'gross_waste_value',
        'reversed_waste_value',
        'unvalued_movements_count',
        'has_legacy_unvalued',
        'period_opening_value',
        'period_closing_value',
        'is_unvalued',
    ];

    $found = [];

    $walk = function (mixed $value) use (&$walk, &$found, $forbidden): void {
        if (! is_array($value)) {
            return;
        }

        foreach ($value as $key => $item) {
            if (is_string($key)) {
                $isFinancial = in_array($key, $forbidden, true)
                    || str_starts_with($key, 'value_')
                    || str_starts_with($key, 'wac_')
                    || str_starts_with($key, 'cost_');

                if ($isFinancial) {
                    $found[] = $key;
                }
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
    ]);

    $this->admin = User::factory()->create([
        'role' => Role::Admin->value,
        'is_active' => true,
        'username' => 'admin_inv_report',
    ]);
    $this->manager = assignOutlet(User::factory()->create([
        'role' => Role::Manager->value,
        'is_active' => true,
        'username' => 'manager_inv_report',
    ]), $this->outletA);
    $this->inventory = assignOutlet(User::factory()->create([
        'role' => Role::Inventory->value,
        'is_active' => true,
        'username' => 'inventory_inv_report',
    ]), $this->outletA);
    $this->cashier = assignOutlet(User::factory()->create([
        'role' => Role::Cashier->value,
        'is_active' => true,
        'username' => 'cashier_inv_report',
    ]), $this->outletA);

    $this->category = RawMaterialCategory::factory()->create(['name' => 'Bahan Pokok']);

    $this->materialA = RawMaterial::factory()->create([
        'category_id' => $this->category->id,
        'sku' => 'RM-INV-A',
        'name' => 'Beras Laporan',
    ]);
    $this->materialB = RawMaterial::factory()->create([
        'category_id' => RawMaterialCategory::factory()->create(['name' => 'Bahan Cabang'])->id,
        'sku' => 'RM-INV-B',
        'name' => 'Gula Cabang',
    ]);

    $this->balanceA = OutletIngredient::factory()->create([
        'outlet_id' => $this->outletA->id,
        'raw_material_id' => $this->materialA->id,
        'stock_qty' => '0',
        'minimum_stock' => '2',
        'wac_unit_cost' => '999999.0000',
        'inventory_value' => '999999.0000',
    ]);
    $this->balanceB = OutletIngredient::factory()->create([
        'outlet_id' => $this->outletB->id,
        'raw_material_id' => $this->materialB->id,
        'stock_qty' => '0',
        'minimum_stock' => '2',
        'wac_unit_cost' => '888888.0000',
        'inventory_value' => '888888.0000',
    ]);

    $this->makeMovement = function (array $overrides = []): StockMovement {
        $defaults = [
            'raw_material_id' => $this->materialA->id,
            'user_id' => $this->admin->id,
            'outlet_id' => $this->outletA->id,
            'movement_type' => 'MANUAL_OUT',
            'quantity' => '-1.0000',
            'qty_delta' => '-1.0000',
            'balance_before' => '10.0000',
            'balance_after' => '9.0000',
            'reason' => 'Aktivitas uji laporan',
            'reference_id' => 'REF-REPORT',
            'cost_input_mode' => null,
            'gross_total_cost' => null,
            'discount_amount' => null,
            'allocated_extra_cost' => null,
            'net_total_cost' => null,
            'unit_cost_snapshot' => '1000.0000',
            'wac_before' => '1000.0000',
            'wac_after' => '1000.0000',
            'value_before' => '10000.0000',
            'value_delta' => '-1000.0000',
            'value_after' => '9000.0000',
            'cost_source' => 'manual',
            'created_at' => Carbon::parse('2026-12-24 09:00:00', 'Asia/Makassar')->utc(),
        ];

        return StockMovement::factory()->create(array_merge($defaults, $overrides));
    };

    $this->range = 'preset=custom&date_from=2026-12-24&date_to=2026-12-24';
});

afterEach(function () {
    Carbon::setTestNow();
});

describe('inventory report access and validation', function () {
    it('denies cashier on every inventory report endpoint and keeps old exports restricted from inventory', function () {
        $urls = [
            "/api/v1/backoffice/reports/inventory/summary?{$this->range}",
            "/api/v1/backoffice/reports/inventory/adjustments?{$this->range}",
            "/api/v1/backoffice/reports/inventory/waste?{$this->range}",
            "/api/v1/backoffice/reports/inventory/stock-card?{$this->range}&raw_material_id={$this->materialA->id}",
            "/api/v1/backoffice/reports/inventory/export?type=summary&{$this->range}",
        ];

        Sanctum::actingAs($this->cashier);

        foreach ($urls as $url) {
            $this->getJson($url)->assertForbidden();
        }

        Sanctum::actingAs($this->inventory);

        foreach (['sales', 'products', 'shifts'] as $type) {
            $this->get("/api/v1/backoffice/reports/{$type}/export?preset=today")
                ->assertStatus(Response::HTTP_FORBIDDEN);
        }
    });

    it('allows admin manager and inventory and rejects ranges over 92 days', function () {
        foreach ([$this->admin, $this->manager, $this->inventory] as $user) {
            Sanctum::actingAs($user);

            $this->getJson("/api/v1/backoffice/reports/inventory/summary?{$this->range}")->assertOk();
            $this->getJson("/api/v1/backoffice/reports/inventory/adjustments?{$this->range}")->assertOk();
            $this->getJson("/api/v1/backoffice/reports/inventory/waste?{$this->range}")->assertOk();
            $this->getJson("/api/v1/backoffice/reports/inventory/stock-card?{$this->range}&raw_material_id={$this->materialA->id}")->assertOk();
            $this->get("/api/v1/backoffice/reports/inventory/export?type=summary&{$this->range}")->assertOk();
        }

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/v1/backoffice/reports/inventory/summary?preset=custom&date_from=2026-09-01&date_to=2026-12-24')
            ->assertUnprocessable();
        $this->getJson("/api/v1/backoffice/reports/inventory/stock-card?{$this->range}")
            ->assertUnprocessable();
    });
});

describe('summary invariant and zero-movement materials', function () {
    it('keeps opening + net = closing, matches outlet balance, and shows zero-movement materials', function () {
        ($this->makeMovement)([
            'movement_type' => 'PURCHASE_IN',
            'qty_delta' => '5.0000',
            'quantity' => '5.0000',
            'created_at' => Carbon::parse('2026-12-23 10:00:00', 'UTC'),
        ]);

        ($this->makeMovement)([
            'movement_type' => 'PURCHASE_IN',
            'qty_delta' => '10.0000',
            'quantity' => '10.0000',
        ]);
        ($this->makeMovement)([
            'movement_type' => 'SALE_OUT',
            'qty_delta' => '-3.0000',
            'quantity' => '-3.0000',
        ]);
        ($this->makeMovement)([
            'movement_type' => 'WASTE_OUT',
            'qty_delta' => '-1.0000',
            'quantity' => '-1.0000',
        ]);
        ($this->makeMovement)([
            'movement_type' => 'MANUAL_ADJUST',
            'qty_delta' => '2.0000',
            'quantity' => '2.0000',
        ]);
        ($this->makeMovement)([
            'movement_type' => 'REVERSAL',
            'qty_delta' => '1.0000',
            'quantity' => '1.0000',
        ]);

        $this->balanceA->update(['stock_qty' => '14.0000']);

        $zero = RawMaterial::factory()->create([
            'category_id' => $this->category->id,
            'sku' => 'RM-ZERO',
            'name' => 'Bahan Tanpa Mutasi',
        ]);
        OutletIngredient::factory()->create([
            'outlet_id' => $this->outletA->id,
            'raw_material_id' => $zero->id,
            'stock_qty' => '0',
        ]);

        Sanctum::actingAs($this->admin);

        $response = $this->getJson("/api/v1/backoffice/reports/inventory/summary?{$this->range}")->assertOk();
        $rows = collect($response->json('data'))->keyBy('raw_material_id');
        $row = $rows->get($this->materialA->id);

        expect($row)->not->toBeNull()
            ->and($row['opening_qty'])->toBe('5.0000')
            ->and($row['inbound_qty'])->toBe('10.0000')
            ->and($row['sale_out_qty'])->toBe('-3.0000')
            ->and($row['waste_out_qty'])->toBe('-1.0000')
            ->and($row['manual_out_qty'])->toBe('0.0000')
            ->and($row['adjustment_qty'])->toBe('2.0000')
            ->and($row['reversal_qty'])->toBe('1.0000')
            ->and($row['net_change_qty'])->toBe('9.0000')
            ->and($row['closing_qty'])->toBe('14.0000')
            ->and(bcadd($row['opening_qty'], $row['net_change_qty'], 4))->toBe($row['closing_qty'])
            ->and($row['closing_qty'])->toBe('14.0000')
            ->and($rows->has($zero->id))->toBeTrue()
            ->and($response->json('totals.opening_qty'))->toBe('5.0000')
            ->and($response->json('totals.closing_qty'))->toBe('14.0000');

        $filtered = $this->getJson("/api/v1/backoffice/reports/inventory/summary?{$this->range}&only_with_movements=1")
            ->assertOk();

        expect(collect($filtered->json('data'))->pluck('raw_material_id')->all())->toBe([$this->materialA->id])
            ->and($filtered->json('totals.material_count'))->toBe(1);
    });
});

describe('outlet and timezone isolation', function () {
    it('attributes the 16:30Z boundary to the outlet local date across all four endpoints and CSV', function () {
        $boundary = Carbon::parse('2026-12-23 16:30:00', 'UTC');

        $aIn = ($this->makeMovement)([
            'raw_material_id' => $this->materialA->id,
            'outlet_id' => $this->outletA->id,
            'movement_type' => 'PURCHASE_IN',
            'qty_delta' => '10.0000',
            'quantity' => '10.0000',
            'created_at' => $boundary,
        ]);
        ($this->makeMovement)([
            'raw_material_id' => $this->materialA->id,
            'outlet_id' => $this->outletA->id,
            'movement_type' => 'MANUAL_ADJUST',
            'qty_delta' => '2.0000',
            'quantity' => '2.0000',
            'created_at' => $boundary,
        ]);
        ($this->makeMovement)([
            'raw_material_id' => $this->materialA->id,
            'outlet_id' => $this->outletA->id,
            'movement_type' => 'WASTE_OUT',
            'qty_delta' => '-1.0000',
            'quantity' => '-1.0000',
            'created_at' => $boundary,
        ]);
        ($this->makeMovement)([
            'raw_material_id' => $this->materialA->id,
            'outlet_id' => $this->outletA->id,
            'movement_type' => 'SALE_OUT',
            'qty_delta' => '-2.0000',
            'quantity' => '-2.0000',
            'created_at' => $boundary,
        ]);
        ($this->makeMovement)([
            'raw_material_id' => $this->materialB->id,
            'outlet_id' => $this->outletB->id,
            'movement_type' => 'PURCHASE_IN',
            'qty_delta' => '7.0000',
            'quantity' => '7.0000',
            'created_at' => $boundary,
        ]);
        ($this->makeMovement)([
            'raw_material_id' => $this->materialB->id,
            'outlet_id' => $this->outletB->id,
            'movement_type' => 'MANUAL_ADJUST',
            'qty_delta' => '1.0000',
            'quantity' => '1.0000',
            'created_at' => $boundary,
        ]);
        ($this->makeMovement)([
            'raw_material_id' => $this->materialB->id,
            'outlet_id' => $this->outletB->id,
            'movement_type' => 'WASTE_OUT',
            'qty_delta' => '-2.0000',
            'quantity' => '-2.0000',
            'created_at' => $boundary,
        ]);
        ($this->makeMovement)([
            'raw_material_id' => $this->materialB->id,
            'outlet_id' => $this->outletB->id,
            'movement_type' => 'SALE_OUT',
            'qty_delta' => '-1.0000',
            'quantity' => '-1.0000',
            'created_at' => $boundary,
        ]);

        Sanctum::actingAs($this->admin);

        $headersA = ['X-Outlet-Id' => (string) $this->outletA->id];
        $summaryA = $this->getJson("/api/v1/backoffice/reports/inventory/summary?{$this->range}", $headersA)->assertOk();
        expect(collect($summaryA->json('data'))->pluck('raw_material_id')->all())->toBe([$this->materialA->id])
            ->and($summaryA->json('data.0.inbound_qty'))->toBe('10.0000');

        $adjustmentsA = $this->getJson("/api/v1/backoffice/reports/inventory/adjustments?{$this->range}", $headersA)->assertOk();
        expect(collect($adjustmentsA->json('data'))->pluck('material_name')->all())->toBe(['Beras Laporan']);

        $wasteA = $this->getJson("/api/v1/backoffice/reports/inventory/waste?{$this->range}", $headersA)->assertOk();
        expect($wasteA->json('kpis.gross_waste_qty'))->toBe('1.0000');

        $cardA = $this->getJson("/api/v1/backoffice/reports/inventory/stock-card?{$this->range}&raw_material_id={$this->materialA->id}", $headersA)->assertOk();
        expect($cardA->json('data'))->toHaveCount(4)
            ->and(collect($cardA->json('data'))->pluck('raw_material_id')->unique()->all())->toBe([$this->materialA->id]);

        // Outlet B is Asia/Jakarta: the same instant is 23:30 on the 23rd.
        $headersB = ['X-Outlet-Id' => (string) $this->outletB->id];
        $summaryB24 = $this->getJson("/api/v1/backoffice/reports/inventory/summary?{$this->range}", $headersB)->assertOk();
        $rowB24 = collect($summaryB24->json('data'))->firstWhere('raw_material_id', $this->materialB->id);
        expect($summaryB24->json('data'))->toHaveCount(1)
            ->and($summaryB24->json('data.0.raw_material_id'))->toBe($this->materialB->id)
            ->and($rowB24['opening_qty'])->toBe('5.0000')
            ->and($rowB24['movement_count'])->toBe(0);

        $adjustmentsB24 = $this->getJson("/api/v1/backoffice/reports/inventory/adjustments?{$this->range}", $headersB)->assertOk();
        expect($adjustmentsB24->json('data'))->toBe([]);

        $wasteB24 = $this->getJson("/api/v1/backoffice/reports/inventory/waste?{$this->range}", $headersB)->assertOk();
        expect($wasteB24->json('kpis.gross_waste_qty'))->toBe('0.0000');

        $rangeB23 = 'preset=custom&date_from=2026-12-23&date_to=2026-12-23';
        $summaryB23 = $this->getJson("/api/v1/backoffice/reports/inventory/summary?{$rangeB23}", $headersB)->assertOk();
        expect($summaryB23->json('data.0.raw_material_id'))->toBe($this->materialB->id)
            ->and($summaryB23->json('data.0.inbound_qty'))->toBe('7.0000');

        $wasteB23 = $this->getJson("/api/v1/backoffice/reports/inventory/waste?{$rangeB23}", $headersB)->assertOk();
        expect($wasteB23->json('kpis.gross_waste_qty'))->toBe('2.0000');

        $cardB23 = $this->getJson("/api/v1/backoffice/reports/inventory/stock-card?{$rangeB23}&raw_material_id={$this->materialB->id}", $headersB)->assertOk();
        expect($cardB23->json('data'))->toHaveCount(4);

        $csvA = $this->get("/api/v1/backoffice/reports/inventory/export?type=summary&{$this->range}", $headersA)->assertOk();
        $csvContent = $csvA->streamedContent();
        expect($csvContent)->toContain('Beras Laporan')
            ->and($csvContent)->not->toContain('Gula Cabang')
            ->and($csvA->headers->get('Content-Disposition'))->toContain('laporan-inventory-summary-OUTLET-01-2026-12-24_2026-12-24.csv');
    });
});

describe('reversal and waste calculations', function () {
    it('nets waste reversal only within the same period and keeps summary reversal bucket', function () {
        $sale = ($this->makeMovement)([
            'movement_type' => 'SALE_OUT',
            'qty_delta' => '-10.0000',
            'quantity' => '-10.0000',
        ]);
        $waste = ($this->makeMovement)([
            'movement_type' => 'WASTE_OUT',
            'qty_delta' => '-4.0000',
            'quantity' => '-4.0000',
            'value_delta' => '-4000.0000',
            'unit_cost_snapshot' => '1000.0000',
        ]);
        ($this->makeMovement)([
            'movement_type' => 'REVERSAL',
            'qty_delta' => '4.0000',
            'quantity' => '4.0000',
            'reference_movement_id' => $waste->id,
            'value_delta' => '4000.0000',
            'cost_source' => 'reversal',
        ]);
        ($this->makeMovement)([
            'movement_type' => 'WASTE_OUT',
            'qty_delta' => '-2.0000',
            'quantity' => '-2.0000',
            'value_delta' => '-2000.0000',
        ]);
        ($this->makeMovement)([
            'movement_type' => 'SALE_REVERSAL',
            'qty_delta' => '5.0000',
            'quantity' => '5.0000',
            'reference_movement_id' => $sale->id,
            'value_delta' => '5000.0000',
            'cost_source' => 'reversal',
        ]);

        Sanctum::actingAs($this->admin);

        $summary = $this->getJson("/api/v1/backoffice/reports/inventory/summary?{$this->range}")->assertOk();
        expect($summary->json('data.0.waste_out_qty'))->toBe('-6.0000')
            ->and($summary->json('data.0.sale_out_qty'))->toBe('-10.0000')
            ->and($summary->json('data.0.reversal_qty'))->toBe('9.0000');

        $wasteResponse = $this->getJson("/api/v1/backoffice/reports/inventory/waste?{$this->range}")->assertOk();
        expect($wasteResponse->json('kpis.gross_waste_qty'))->toBe('6.0000')
            ->and($wasteResponse->json('kpis.reversed_waste_qty'))->toBe('4.0000')
            ->and($wasteResponse->json('kpis.net_waste_qty'))->toBe('2.0000')
            ->and($wasteResponse->json('kpis.net_sale_out_qty'))->toBe('5.0000')
            ->and($wasteResponse->json('kpis.waste_rate_percent'))->toBe('40.00')
            ->and($wasteResponse->json('top_waste_drivers.0.raw_material_id'))->toBe($this->materialA->id)
            ->and($wasteResponse->json('top_waste_drivers.0.net_waste_qty'))->toBe('2.0000')
            ->and($wasteResponse->json('by_reason.0.reason'))->toBe('Aktivitas uji laporan');
    });

    it('ignores a reversal from a previous period so net waste never goes negative', function () {
        $oldWaste = ($this->makeMovement)([
            'movement_type' => 'WASTE_OUT',
            'qty_delta' => '-3.0000',
            'quantity' => '-3.0000',
            'created_at' => Carbon::parse('2026-12-22 09:00:00', 'Asia/Makassar')->utc(),
        ]);
        ($this->makeMovement)([
            'movement_type' => 'REVERSAL',
            'qty_delta' => '3.0000',
            'quantity' => '3.0000',
            'reference_movement_id' => $oldWaste->id,
            'created_at' => Carbon::parse('2026-12-24 09:00:00', 'Asia/Makassar')->utc(),
        ]);

        Sanctum::actingAs($this->admin);

        $wasteResponse = $this->getJson("/api/v1/backoffice/reports/inventory/waste?{$this->range}")->assertOk();
        expect($wasteResponse->json('kpis.gross_waste_qty'))->toBe('0.0000')
            ->and($wasteResponse->json('kpis.reversed_waste_qty'))->toBe('0.0000')
            ->and($wasteResponse->json('kpis.net_waste_qty'))->toBe('0.0000')
            ->and($wasteResponse->json('kpis.waste_rate_percent'))->toBeNull();

        $summary = $this->getJson("/api/v1/backoffice/reports/inventory/summary?{$this->range}")->assertOk();
        expect($summary->json('data.0.reversal_qty'))->toBe('3.0000');
    });
});

describe('RBAC projection and unvalued null-safe values', function () {
    it('never exposes financial keys or CSV columns to inventory while admin and manager receive them', function () {
        ($this->makeMovement)([
            'movement_type' => 'PURCHASE_IN',
            'qty_delta' => '5.0000',
            'quantity' => '5.0000',
            'cost_input_mode' => 'total',
            'gross_total_cost' => '5000.00',
            'discount_amount' => '500.00',
            'allocated_extra_cost' => '250.00',
            'net_total_cost' => '4750.00',
            'value_before' => '0.0000',
            'value_delta' => '4750.0000',
            'value_after' => '4750.0000',
            'unit_cost_snapshot' => '950.0000',
            'cost_source' => 'purchase',
        ]);
        ($this->makeMovement)([
            'movement_type' => 'MANUAL_ADJUST',
            'qty_delta' => '1.0000',
            'quantity' => '1.0000',
            'unit_cost_snapshot' => '950.0000',
            'value_delta' => '950.0000',
            'value_after' => '5700.0000',
            'cost_source' => 'manual',
        ]);
        ($this->makeMovement)([
            'movement_type' => 'WASTE_OUT',
            'qty_delta' => '-2.0000',
            'quantity' => '-2.0000',
            'unit_cost_snapshot' => '950.0000',
            'value_delta' => '-1900.0000',
            'value_after' => '3800.0000',
            'cost_source' => 'wac',
        ]);
        ($this->makeMovement)([
            'movement_type' => 'SALE_OUT',
            'qty_delta' => '-4.0000',
            'quantity' => '-4.0000',
            'value_delta' => '-1000.0000',
            'value_after' => '2800.0000',
        ]);

        $urls = [
            "summary?{$this->range}",
            "adjustments?{$this->range}",
            "waste?{$this->range}",
            "stock-card?{$this->range}&raw_material_id={$this->materialA->id}",
        ];

        Sanctum::actingAs($this->inventory);

        foreach ($urls as $url) {
            $response = $this->getJson("/api/v1/backoffice/reports/inventory/{$url}")->assertOk();
            assertNoInventoryFinancialKeys($response->json());
        }

        foreach (['summary', 'adjustments', 'waste', 'stock-card'] as $type) {
            $query = "type={$type}&{$this->range}";
            if ($type === 'stock-card') {
                $query .= "&raw_material_id={$this->materialA->id}";
            }

            $export = $this->get("/api/v1/backoffice/reports/inventory/export?{$query}")->assertOk();
            $content = $export->streamedContent();
            $firstLine = strtok(ltrim($content, "\xEF\xBB\xBF"), "\n");
            $headers = str_getcsv((string) $firstLine);

            expect($headers)->not->toContain('unit_cost_snapshot')
                ->and($headers)->not->toContain('value_delta')
                ->and($headers)->not->toContain('cost_source')
                ->and($content)->not->toContain('999999');
        }

        foreach ([$this->admin, $this->manager] as $user) {
            Sanctum::actingAs($user);

            $summary = $this->getJson("/api/v1/backoffice/reports/inventory/summary?{$this->range}")->assertOk();
            $summaryRow = collect($summary->json('data'))->firstWhere('raw_material_id', $this->materialA->id);
            expect($summaryRow)->toHaveKeys(['opening_value', 'value_delta', 'closing_value', 'unvalued_movements_count', 'has_legacy_unvalued'])
                ->and($summaryRow['value_delta'])->toBe('2800.00');

            $adjustments = $this->getJson("/api/v1/backoffice/reports/inventory/adjustments?{$this->range}")->assertOk();
            expect($adjustments->json('data.0'))->toHaveKeys(['unit_cost_snapshot', 'value_delta', 'cost_source', 'is_unvalued']);

            $waste = $this->getJson("/api/v1/backoffice/reports/inventory/waste?{$this->range}")->assertOk();
            expect($waste->json('kpis.net_waste_value'))->toBe('1900.00');

            $card = $this->getJson("/api/v1/backoffice/reports/inventory/stock-card?{$this->range}&raw_material_id={$this->materialA->id}")->assertOk();
            expect($card->json('data.0'))->toHaveKeys(['unit_cost_snapshot', 'value_delta', 'cost_source'])
                ->and($card->json('period_closing_value'))->toBe('2800.00');
        }

        Sanctum::actingAs($this->admin);
        $adminSummaryCsv = $this->get("/api/v1/backoffice/reports/inventory/export?type=summary&{$this->range}")->assertOk();
        $adminContent = $adminSummaryCsv->streamedContent();
        expect($adminContent)->toContain('value_delta')
            ->and($adminContent)->toContain('opening_value')
            ->and($adminSummaryCsv->headers->get('Content-Disposition'))->toContain('laporan-inventory-summary-OUTLET-01-2026-12-24_2026-12-24.csv')
            ->and($adminSummaryCsv->headers->get('Cache-Control'))->toContain('no-store')
            ->and($adminSummaryCsv->headers->get('X-Content-Type-Options'))->toBe('nosniff');
    });

    it('handles legacy_unvalued, SQL NULL cost_source, and mixed valued rows without using current WAC', function () {
        $allUnvalued = RawMaterial::factory()->create([
            'category_id' => $this->category->id,
            'sku' => 'RM-UNV-1',
            'name' => 'Bahan Semua Unvalued',
        ]);
        OutletIngredient::factory()->create([
            'outlet_id' => $this->outletA->id,
            'raw_material_id' => $allUnvalued->id,
            'stock_qty' => '4.0000',
            'wac_unit_cost' => '777777.0000',
            'inventory_value' => '777777.0000',
        ]);
        ($this->makeMovement)([
            'raw_material_id' => $allUnvalued->id,
            'movement_type' => 'PURCHASE_IN',
            'qty_delta' => '5.0000',
            'quantity' => '5.0000',
            'cost_source' => 'legacy_unvalued',
            'unit_cost_snapshot' => null,
            'value_before' => null,
            'value_delta' => null,
            'value_after' => null,
        ]);
        ($this->makeMovement)([
            'raw_material_id' => $allUnvalued->id,
            'movement_type' => 'MANUAL_ADJUST',
            'qty_delta' => '1.0000',
            'quantity' => '1.0000',
            'cost_source' => null,
            'unit_cost_snapshot' => null,
            'value_before' => null,
            'value_delta' => null,
            'value_after' => null,
        ]);
        ($this->makeMovement)([
            'raw_material_id' => $allUnvalued->id,
            'movement_type' => 'WASTE_OUT',
            'qty_delta' => '-2.0000',
            'quantity' => '-2.0000',
            'cost_source' => null,
            'unit_cost_snapshot' => null,
            'value_before' => null,
            'value_delta' => null,
            'value_after' => null,
        ]);

        $mixed = RawMaterial::factory()->create([
            'category_id' => $this->category->id,
            'sku' => 'RM-UNV-2',
            'name' => 'Bahan Campuran',
        ]);
        OutletIngredient::factory()->create([
            'outlet_id' => $this->outletA->id,
            'raw_material_id' => $mixed->id,
            'stock_qty' => '3.0000',
            'wac_unit_cost' => '999999.0000',
            'inventory_value' => '999999.0000',
        ]);
        ($this->makeMovement)([
            'raw_material_id' => $mixed->id,
            'movement_type' => 'PURCHASE_IN',
            'qty_delta' => '4.0000',
            'quantity' => '4.0000',
            'cost_source' => 'legacy_unvalued',
            'unit_cost_snapshot' => null,
            'value_before' => null,
            'value_delta' => null,
            'value_after' => null,
        ]);
        ($this->makeMovement)([
            'raw_material_id' => $mixed->id,
            'movement_type' => 'MANUAL_OUT',
            'qty_delta' => '-1.0000',
            'quantity' => '-1.0000',
            'cost_source' => 'wac',
            'unit_cost_snapshot' => '2000.0000',
            'value_before' => '8000.0000',
            'value_delta' => '-2000.0000',
            'value_after' => '6000.0000',
        ]);

        Sanctum::actingAs($this->admin);

        $summary = $this->getJson("/api/v1/backoffice/reports/inventory/summary?{$this->range}")->assertOk();
        $rows = collect($summary->json('data'))->keyBy('raw_material_id');
        $unvaluedRow = $rows->get($allUnvalued->id);
        $mixedRow = $rows->get($mixed->id);

        expect($unvaluedRow['value_delta'])->toBeNull()
            ->and($unvaluedRow['unvalued_movements_count'])->toBe(3)
            ->and($unvaluedRow['has_legacy_unvalued'])->toBeTrue()
            ->and($mixedRow['value_delta'])->toBe('-2000.00')
            ->and($mixedRow['unvalued_movements_count'])->toBe(1)
            ->and($mixedRow['has_legacy_unvalued'])->toBeTrue()
            ->and($summary->json('totals.value_delta'))->toBe('-2000.00')
            ->and($summary->json('totals.unvalued_movements_count'))->toBe(4)
            ->and($summary->json('totals.has_legacy_unvalued'))->toBeTrue()
            ->and($summary->json('totals.value_delta'))->not->toBe('0.00')
            ->and($summary->json('totals.value_delta'))->not->toContain('999999');

        $adjustments = $this->getJson("/api/v1/backoffice/reports/inventory/adjustments?{$this->range}&raw_material_id={$allUnvalued->id}")->assertOk();
        expect($adjustments->json('totals.value_delta'))->toBeNull()
            ->and($adjustments->json('data.0.value_delta'))->toBeNull()
            ->and($adjustments->json('data.0.unit_cost_snapshot'))->toBeNull();

        $waste = $this->getJson("/api/v1/backoffice/reports/inventory/waste?{$this->range}")->assertOk();
        expect($waste->json('kpis.net_waste_value'))->toBeNull()
            ->and($waste->json('kpis.has_legacy_unvalued'))->toBeTrue()
            ->and($waste->json('kpis.unvalued_movements_count'))->toBe(1);
    });
});

describe('inactive outlet behavior', function () {
    it('lets admin read and export audit data while manager and inventory get 409', function () {
        $inactive = Outlet::factory()->inactive()->create([
            'code' => 'OUTLET-OFF',
            'timezone' => 'Asia/Jakarta',
        ]);
        assignOutlet($this->manager, $inactive, false);
        assignOutlet($this->inventory, $inactive, false);

        $headers = ['X-Outlet-Id' => (string) $inactive->id];

        Sanctum::actingAs($this->admin);
        $this->getJson("/api/v1/backoffice/reports/inventory/summary?{$this->range}", $headers)->assertOk();
        $this->get("/api/v1/backoffice/reports/inventory/export?type=summary&{$this->range}", $headers)->assertOk();

        foreach ([$this->manager, $this->inventory] as $user) {
            Sanctum::actingAs($user);
            $this->getJson("/api/v1/backoffice/reports/inventory/summary?{$this->range}", $headers)
                ->assertStatus(Response::HTTP_CONFLICT);
        }
    });
});

describe('stock card and CSV guards', function () {
    it('keeps period opening and closing full while filtering stock card rows and paginating deterministically', function () {
        $opening = ($this->makeMovement)([
            'movement_type' => 'PURCHASE_IN',
            'qty_delta' => '5.0000',
            'quantity' => '5.0000',
            'balance_before' => '0.0000',
            'balance_after' => '5.0000',
            'created_at' => Carbon::parse('2026-12-23 10:00:00', 'Asia/Makassar')->utc(),
        ]);
        $sameTime = Carbon::parse('2026-12-24 08:00:00', 'Asia/Makassar')->utc();
        $first = ($this->makeMovement)([
            'movement_type' => 'MANUAL_OUT',
            'qty_delta' => '-2.0000',
            'quantity' => '-2.0000',
            'balance_before' => '5.0000',
            'balance_after' => '3.0000',
            'created_at' => $sameTime,
        ]);
        $second = ($this->makeMovement)([
            'movement_type' => 'PURCHASE_IN',
            'qty_delta' => '10.0000',
            'quantity' => '10.0000',
            'balance_before' => '3.0000',
            'balance_after' => '13.0000',
            'created_at' => $sameTime,
        ]);
        $third = ($this->makeMovement)([
            'movement_type' => 'MANUAL_OUT',
            'qty_delta' => '-1.0000',
            'quantity' => '-1.0000',
            'balance_before' => '13.0000',
            'balance_after' => '12.0000',
            'created_at' => Carbon::parse('2026-12-24 09:00:00', 'Asia/Makassar')->utc(),
        ]);
        $this->balanceA->update(['stock_qty' => '12.0000']);

        Sanctum::actingAs($this->admin);

        $page1 = $this->getJson("/api/v1/backoffice/reports/inventory/stock-card?{$this->range}&raw_material_id={$this->materialA->id}&per_page=2&page=1")
            ->assertOk();
        expect($page1->json('period_opening_qty'))->toBe('5.0000')
            ->and($page1->json('period_closing_qty'))->toBe('12.0000')
            ->and($page1->json('data'))->toHaveCount(2)
            ->and($page1->json('data.0.id'))->toBe($first->id)
            ->and($page1->json('data.1.id'))->toBe($second->id)
            ->and($page1->json('meta.total'))->toBe(3);

        $page2 = $this->getJson("/api/v1/backoffice/reports/inventory/stock-card?{$this->range}&raw_material_id={$this->materialA->id}&per_page=2&page=2")
            ->assertOk();
        expect($page2->json('data'))->toHaveCount(1)
            ->and($page2->json('data.0.id'))->toBe($third->id)
            ->and($page2->json('data.0.balance_before'))->toBe('13.0000')
            ->and($page2->json('data.0.balance_after'))->toBe('12.0000');

        $filtered = $this->getJson("/api/v1/backoffice/reports/inventory/stock-card?{$this->range}&raw_material_id={$this->materialA->id}&movement_type=MANUAL_OUT")
            ->assertOk();
        expect($filtered->json('period_opening_qty'))->toBe('5.0000')
            ->and($filtered->json('period_closing_qty'))->toBe('12.0000')
            ->and($filtered->json('data'))->toHaveCount(2)
            ->and(collect($filtered->json('data'))->pluck('movement_type')->unique()->all())->toBe(['MANUAL_OUT']);
    });

    it('escapes CSV formula injection only in text columns and preserves negative numbers', function () {
        $material = RawMaterial::factory()->create([
            'category_id' => $this->category->id,
            'sku' => '=SKU-CMD',
            'name' => '@SUM(A1)',
        ]);
        OutletIngredient::factory()->create([
            'outlet_id' => $this->outletA->id,
            'raw_material_id' => $material->id,
            'stock_qty' => '0',
        ]);
        ($this->makeMovement)([
            'raw_material_id' => $material->id,
            'movement_type' => 'MANUAL_ADJUST',
            'qty_delta' => '-3.0000',
            'quantity' => '-3.0000',
            'reason' => '=CMD',
            'reference_id' => '@REF',
        ]);

        Sanctum::actingAs($this->admin);

        $adjustments = $this->get("/api/v1/backoffice/reports/inventory/export?type=adjustments&{$this->range}")->assertOk();
        $adjustContent = $adjustments->streamedContent();
        expect($adjustContent)->toStartWith("\xEF\xBB\xBF")
            ->and($adjustContent)->toContain("'=CMD")
            ->and($adjustContent)->toContain("'@REF")
            ->and($adjustContent)->toContain('-3.0000')
            ->and($adjustContent)->not->toContain("'-3.0000");

        $summary = $this->get("/api/v1/backoffice/reports/inventory/export?type=summary&{$this->range}")->assertOk();
        $summaryContent = $summary->streamedContent();
        expect($summaryContent)->toContain("'@SUM(A1)")
            ->and($summaryContent)->toContain("'=SKU-CMD");
    });

    it('rejects exports over 10.000 rows and throttles report-export after 10 requests per minute', function () {
        $material = RawMaterial::factory()->create([
            'category_id' => $this->category->id,
            'sku' => 'RM-MANY',
            'name' => 'Bahan Banyak',
        ]);
        OutletIngredient::factory()->create([
            'outlet_id' => $this->outletA->id,
            'raw_material_id' => $material->id,
            'stock_qty' => '0',
        ]);

        $now = Carbon::parse('2026-12-24 09:00:00', 'Asia/Makassar')->utc();
        $batch = [];

        for ($i = 0; $i < 10001; $i++) {
            $batch[] = [
                'raw_material_id' => $material->id,
                'user_id' => $this->admin->id,
                'outlet_id' => $this->outletA->id,
                'movement_type' => 'MANUAL_OUT',
                'quantity' => '-1.0000',
                'balance_before' => '10001.0000',
                'balance_after' => '10000.0000',
                'reason' => 'Bulk',
                'qty_delta' => '-1.0000',
                'created_at' => $now,
            ];

            if (count($batch) === 500) {
                DB::table('stock_movements')->insert($batch);
                $batch = [];
            }
        }

        if ($batch !== []) {
            DB::table('stock_movements')->insert($batch);
        }

        Sanctum::actingAs($this->admin);

        $this->get("/api/v1/backoffice/reports/inventory/export?type=stock-card&{$this->range}&raw_material_id={$material->id}")
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonPath('code', 'export_limit_exceeded');

        $throttleAdmin = User::factory()->create([
            'role' => Role::Admin->value,
            'is_active' => true,
            'username' => 'admin_inv_throttle',
        ]);
        Sanctum::actingAs($throttleAdmin);

        for ($i = 0; $i < 10; $i++) {
            $this->get("/api/v1/backoffice/reports/inventory/export?type=summary&{$this->range}")->assertOk();
        }

        $this->get("/api/v1/backoffice/reports/inventory/export?type=summary&{$this->range}")
            ->assertStatus(Response::HTTP_TOO_MANY_REQUESTS);
    });
});
