<?php

use App\Enums\Role;
use App\Models\CashierShift;
use App\Models\CashierShiftReconciliation;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\SalesChannel;
use App\Models\Unit;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-23 12:00:00', 'Asia/Makassar'));

    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();

    $this->admin = User::factory()->create(['role' => Role::Admin->value, 'is_active' => true]);
    $this->manager = assignOutlet(User::factory()->create(['role' => Role::Manager->value, 'is_active' => true]));
    $this->cashier = assignOutlet(User::factory()->create(['role' => Role::Cashier->value, 'is_active' => true]));
    $this->inventory = assignOutlet(User::factory()->create(['role' => Role::Inventory->value, 'is_active' => true]));

    // Seeded by the sales-channel migration.
    $this->dineIn = SalesChannel::query()->where('code', 'dine_in')->firstOrFail();
    $this->gofood = SalesChannel::query()->where('code', 'gofood')->firstOrFail();

    $this->shift = CashierShift::factory()->create([
        'outlet_id' => $this->outlet->id,
        'user_id' => $this->cashier->id,
        'status' => CashierShift::STATUS_OPEN,
        'opening_balance' => '300000.00',
        'started_at' => now()->subHours(4),
    ]);

    $this->category = ProductCategory::factory()->create();
    $this->product = Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Latte']);
    $this->variant = ProductVariant::factory()->create(['product_id' => $this->product->id, 'name' => 'Large', 'sku' => 'LAT-L']);

    $this->todayAt = fn (int $hour, int $minute = 0) => Carbon::now('Asia/Makassar')->setTime($hour, $minute)->utc();

    $this->makeOrder = function (array $overrides = []): Order {
        $opts = array_merge([
            'channel' => $this->dineIn,
            'completed_at' => ($this->todayAt)(10),
            'subtotal' => '100000.00',
            'service_charge' => '5000.00',
            'item_tax' => '10000.00',
            'service_charge_tax' => '500.00',
            'tax' => '10500.00',
            'grand_total' => '115500.00',
            'commission' => '0.00',
            'net_proceeds' => '100000.00',
            'payout' => '115500.00',
            'commission_percent' => '0.00',
            'hpp_status' => 'complete',
            'total_hpp' => '32000.00',
            'payment_method' => 'cash',
            'voided_at' => null,
            'cashier_shift_id' => $this->shift->id,
            'product_name' => 'Latte',
        ], $overrides);

        $order = Order::factory()->create([
            'outlet_id' => $this->outlet->id,
            'cashier_shift_id' => $opts['cashier_shift_id'],
            'cashier_user_id' => $this->cashier->id,
            'sales_channel_id' => $opts['channel']->id,
            'status' => $opts['voided_at'] !== null ? Order::STATUS_VOIDED : Order::STATUS_COMPLETED,
            'subtotal_amount' => $opts['subtotal'],
            'service_charge_amount' => $opts['service_charge'],
            'item_tax_amount' => $opts['item_tax'],
            'service_charge_tax_amount' => $opts['service_charge_tax'],
            'tax_amount' => $opts['tax'],
            'grand_total' => $opts['grand_total'],
            'commission_amount' => $opts['commission'],
            'net_proceeds' => $opts['net_proceeds'],
            'merchant_payout_estimate' => $opts['payout'],
            'commission_percent_snapshot' => $opts['commission_percent'],
            'total_hpp_snapshot' => in_array($opts['hpp_status'], ['complete', 'not_applicable'], true) ? $opts['total_hpp'] : null,
            'hpp_status' => $opts['hpp_status'],
            'channel_code_snapshot' => $opts['channel']->code,
            'channel_name_snapshot' => $opts['channel']->name,
            'channel_type_snapshot' => $opts['channel']->channel_type,
            'completed_at' => $opts['completed_at'],
            'voided_at' => $opts['voided_at'],
            'void_reason' => $opts['voided_at'] !== null ? 'Demo void' : null,
            'version' => $opts['voided_at'] !== null ? 1 : 0,
        ]);

        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $this->product->id,
            'product_variant_id' => $this->variant->id,
            'product_name_snapshot' => $opts['product_name'],
            'variant_name_snapshot' => 'Large',
            'sku_snapshot' => 'LAT-L',
            'quantity' => 1,
            'unit_price' => '100000.00',
            'line_subtotal' => $opts['subtotal'],
            'line_hpp_snapshot' => $opts['hpp_status'] === 'complete' ? $opts['total_hpp'] : null,
            'hpp_status' => $opts['hpp_status'],
        ]);

        OrderPayment::factory()->create([
            'order_id' => $order->id,
            'payment_method' => $opts['payment_method'],
            'amount' => $opts['grand_total'],
            'cash_received' => $opts['payment_method'] === 'cash' ? bcadd($opts['grand_total'], '50000.00', 2) : null,
            'change_amount' => $opts['payment_method'] === 'cash' ? '50000.00' : '0.00',
            'external_reference' => $opts['payment_method'] === 'cash' ? null : 'AGG-1',
        ]);

        return $order;
    };

    $this->seedExampleDay = function (): void {
        // 6 dine-in: 5 complete + 1 missing_recipe.
        for ($i = 0; $i < 5; $i++) {
            ($this->makeOrder)(['completed_at' => ($this->todayAt)(9 + $i)]);
        }
        ($this->makeOrder)([
            'completed_at' => ($this->todayAt)(14),
            'hpp_status' => 'missing_recipe',
        ]);

        // 4 gofood aggregator orders.
        for ($i = 0; $i < 4; $i++) {
            ($this->makeOrder)([
                'channel' => $this->gofood,
                'completed_at' => ($this->todayAt)(15 + $i),
                'service_charge' => '0.00',
                'item_tax' => '9090.91',
                'service_charge_tax' => '0.00',
                'tax' => '9090.91',
                'grand_total' => '100000.00',
                'commission' => '20000.00',
                'net_proceeds' => '80000.00',
                'payout' => '80000.00',
                'commission_percent' => '20.00',
                'payment_method' => 'external_aggregator',
            ]);
        }

        // In-shift void on the open shift (ended_at null).
        ($this->makeOrder)([
            'completed_at' => ($this->todayAt)(11),
            'grand_total' => '57750.00',
            'voided_at' => ($this->todayAt)(13),
        ]);

        // Post-close void: completed yesterday, voided today after shift end.
        ($this->makeOrder)([
            'completed_at' => Carbon::now('Asia/Makassar')->subDay()->setTime(10, 0)->utc(),
            'grand_total' => '50000.00',
            'voided_at' => ($this->todayAt)(9),
            'cashier_shift_id' => CashierShift::factory()->closed()->create([
                'outlet_id' => $this->outlet->id,
                'user_id' => $this->cashier->id,
                'ended_at' => Carbon::now('Asia/Makassar')->subDay()->setTime(20, 0)->utc(),
            ])->id,
        ]);
    };
});

afterEach(function () {
    Carbon::setTestNow();
});

describe('report access', function () {

    it('denies cashier and inventory on financial reports but allows inventory overview', function () {
        foreach (['/api/v1/backoffice/reports/dashboard', '/api/v1/backoffice/reports/sales', '/api/v1/backoffice/reports/products', '/api/v1/backoffice/reports/shifts'] as $url) {
            Sanctum::actingAs($this->cashier);
            $this->getJson($url)->assertForbidden();

            Sanctum::actingAs($this->inventory);
            $this->getJson($url)->assertForbidden();
        }

        Sanctum::actingAs($this->inventory);
        $this->getJson('/api/v1/backoffice/reports/inventory-overview')->assertOk();

        Sanctum::actingAs($this->cashier);
        $this->getJson('/api/v1/backoffice/reports/inventory-overview')->assertForbidden();
    });

    it('allows admin and manager on the financial reports', function () {
        foreach ([$this->admin, $this->manager] as $user) {
            Sanctum::actingAs($user);
            $this->getJson('/api/v1/backoffice/reports/dashboard')->assertOk();
            $this->getJson('/api/v1/backoffice/reports/sales')->assertOk();
            $this->getJson('/api/v1/backoffice/reports/products')->assertOk();
            $this->getJson('/api/v1/backoffice/reports/shifts')->assertOk();
        }
    });
});

describe('report period', function () {

    it('rejects a range longer than 92 days and an inverted range', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/backoffice/reports/dashboard?preset=custom&date_from=2026-01-01&date_to=2026-06-01')
            ->assertUnprocessable();

        $this->getJson('/api/v1/backoffice/reports/dashboard?preset=custom&date_from=2026-12-20&date_to=2026-12-01')
            ->assertUnprocessable();
    });

    it('attributes orders at the outlet timezone boundary', function () {
        ($this->makeOrder)([
            'completed_at' => Carbon::parse('2026-12-22 23:30:00', 'UTC'), // 07:30 WITA on the 23rd
        ]);
        ($this->makeOrder)([
            'completed_at' => Carbon::parse('2026-12-22 15:30:00', 'UTC'), // 23:30 WITA on the 22nd
        ]);

        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/backoffice/reports/dashboard?preset=today')
            ->assertOk()
            ->assertJsonPath('data.kpi.completed_order_count', 1);
    });
});

describe('dashboard and sales aggregates', function () {

    it('matches the PRD example and excludes NULL HPP from margin', function () {
        ($this->seedExampleDay)();
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/backoffice/reports/dashboard?preset=today')->assertOk();
        $kpi = $response->json('data.kpi');

        expect($kpi['completed_order_count'])->toBe(10)
            ->and($kpi['subtotal_amount'])->toBe('1000000.00')
            ->and($kpi['service_charge_amount'])->toBe('30000.00')
            ->and($kpi['item_tax_amount'])->toBe('96363.64')
            ->and($kpi['service_charge_tax_amount'])->toBe('3000.00')
            ->and($kpi['tax_amount'])->toBe('99363.64')
            ->and($kpi['grand_total'])->toBe('1093000.00')
            ->and($kpi['commission_amount'])->toBe('80000.00')
            ->and($kpi['net_proceeds'])->toBe('920000.00')
            ->and($kpi['merchant_payout_estimate'])->toBe('1013000.00')
            ->and($kpi['aov'])->toBe('109300.00')
            ->and($kpi['costed_order_count'])->toBe(9)
            ->and($kpi['uncosted_order_count'])->toBe(1)
            ->and($kpi['not_applicable_order_count'])->toBe(0)
            ->and($kpi['hpp_coverage_percent'])->toBe('90.00')
            ->and($kpi['food_cost_percent'])->toBe('35.12')
            ->and($kpi['gross_margin_percent'])->toBe('64.88')
            ->and($kpi['void_rate_percent'])->toBe('9.09')
            ->and($kpi['voided_cohort_count'])->toBe(1);
    });

    it('computes per-channel food cost with commission', function () {
        ($this->seedExampleDay)();
        Sanctum::actingAs($this->manager);

        $channels = collect($this->getJson('/api/v1/backoffice/reports/sales?preset=today')->assertOk()->json('data.by_channel'))
            ->keyBy('channel_code');

        expect($channels['dine_in']['food_cost_percent'])->toBe('32.00')
            ->and($channels['gofood']['food_cost_percent'])->toBe('40.00')
            ->and($channels['gofood']['commission_amount'])->toBe('80000.00');
    });

    it('keeps in-shift voids out of the post-close activity block', function () {
        ($this->seedExampleDay)();
        Sanctum::actingAs($this->admin);

        $activity = $this->getJson('/api/v1/backoffice/reports/sales?preset=today')
            ->assertOk()
            ->json('data.post_close_void_activity');

        expect($activity['void_count'])->toBe(1)
            ->and($activity['cash_total'])->toBe('50000.00');
    });

    it('treats not_applicable orders as costed with zero HPP', function () {
        ($this->makeOrder)([
            'hpp_status' => 'not_applicable',
            'total_hpp' => '0.00',
        ]);
        Sanctum::actingAs($this->admin);

        $kpi = $this->getJson('/api/v1/backoffice/reports/dashboard?preset=today')->assertOk()->json('data.kpi');

        expect($kpi['costed_order_count'])->toBe(1)
            ->and($kpi['not_applicable_order_count'])->toBe(1)
            ->and($kpi['food_cost_percent'])->toBe('0.00')
            ->and($kpi['gross_margin_percent'])->toBe('100.00');
    });

    it('returns null ratios for an empty range', function () {
        Sanctum::actingAs($this->admin);

        $kpi = $this->getJson('/api/v1/backoffice/reports/dashboard?preset=today')->assertOk()->json('data.kpi');

        expect($kpi['grand_total'])->toBe('0.00')
            ->and($kpi['aov'])->toBeNull()
            ->and($kpi['food_cost_percent'])->toBeNull()
            ->and($kpi['gross_margin_percent'])->toBeNull()
            ->and($kpi['hpp_coverage_percent'])->toBeNull()
            ->and($kpi['void_rate_percent'])->toBeNull();
    });

    it('fills the hourly trend with zero slots', function () {
        ($this->makeOrder)(['completed_at' => ($this->todayAt)(8)]);
        Sanctum::actingAs($this->admin);

        $trend = $this->getJson('/api/v1/backoffice/reports/dashboard?preset=today')->assertOk()->json('data.trend');

        expect($trend)->toHaveCount(24)
            ->and(collect($trend)->firstWhere('order_count', 1))->not->toBeNull();
    });
});

describe('products report', function () {

    it('groups by variant and excludes missing_recipe lines from margin', function () {
        ($this->seedExampleDay)();
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/backoffice/reports/products?preset=today')->assertOk();
        $row = collect($response->json('data'))->firstWhere('group_id', $this->variant->id);

        expect($row)->not->toBeNull()
            ->and($row['quantity'])->toBe(10)
            ->and($row['costed_line_count'])->toBe(9)
            ->and($row['uncosted_line_count'])->toBe(1)
            ->and($row['hpp_coverage_percent'])->toBe('90.00')
            ->and($row['food_cost_percent'])->toBe('35.12');
    });

    it('keeps historical items when the product is soft deleted', function () {
        ($this->makeOrder)();
        $this->product->delete();

        Sanctum::actingAs($this->admin);

        expect($this->getJson('/api/v1/backoffice/reports/products?preset=today')->assertOk()->json('data'))->toHaveCount(1);
    });
});

describe('inventory overview', function () {

    it('returns non-financial warehouse data with minimum_stock', function () {
        $unit = Unit::factory()->create();
        $material = RawMaterial::factory()->create(['base_unit_id' => $unit->id, 'is_active' => true]);
        OutletIngredient::factory()->create([
            'outlet_id' => $this->outlet->id,
            'raw_material_id' => $material->id,
            'stock_qty' => '2.0000',
            'minimum_stock' => '5.0000',
        ]);

        Sanctum::actingAs($this->inventory);

        $response = $this->getJson('/api/v1/backoffice/reports/inventory-overview')->assertOk();
        $data = $response->json('data');

        expect($data['low_stock_count'])->toBe(1)
            ->and($data['low_stock_materials'][0])->toMatchArray([
                'raw_material_id' => $material->id,
                'stock_qty' => '2.0000',
                'minimum_stock' => '5.0000',
            ])
            ->and(array_keys($data['low_stock_materials'][0]))->toBe(['raw_material_id', 'name', 'stock_qty', 'minimum_stock', 'unit_code'])
            ->and($data['movements_today_counts'])->toHaveKeys(['PURCHASE_IN', 'SALE_OUT', 'SALE_REVERSAL']);
    });
});

describe('shifts report', function () {
    it('aggregates only reconciled shifts and counts excluded statuses', function () {
        CashierShiftReconciliation::factory()->create([
            'cashier_shift_id' => $this->shift->id,
            'outlet_id' => $this->outlet->id,
            'variance' => '-5000.00',
            'shift_ended_at' => now(),
        ]);
        CashierShift::factory()->create([
            'outlet_id' => $this->outlet->id,
            'status' => CashierShift::STATUS_CLOSED,
            'reconciliation_status' => CashierShift::RECONCILIATION_PENDING_COUNT,
            'ended_at' => now(),
        ]);

        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/backoffice/reports/shifts?preset=today')
            ->assertOk()
            ->assertJsonPath('summary.reconciled_count', 1)
            ->assertJsonPath('summary.total_variance', '-5000.00')
            ->assertJsonPath('summary.short_count', 1)
            ->assertJsonPath('summary.excluded_shift_counts.pending_count', 1);
    });
});

describe('CSV export', function () {

    it('streams products with a BOM and neutralises formula injection', function () {
        ($this->makeOrder)(['product_name' => '=CMD|\'x\'']);

        Sanctum::actingAs($this->admin);

        $response = $this->get('/api/v1/backoffice/reports/products/export?preset=today');
        $response->assertOk();

        $content = $response->streamedContent();

        expect($content)->toStartWith("\xEF\xBB\xBF")
            ->and($content)->toContain('product_name')
            ->and($content)->toContain("'=CMD");
    });

    it('does not escape a numeric negative variance', function () {
        CashierShiftReconciliation::factory()->create([
            'cashier_shift_id' => $this->shift->id,
            'outlet_id' => $this->outlet->id,
            'variance' => '-5000.00',
            'shift_ended_at' => now(),
        ]);

        Sanctum::actingAs($this->admin);

        $content = $this->get('/api/v1/backoffice/reports/shifts/export?preset=today')
            ->assertOk()
            ->streamedContent();

        expect($content)->toContain('-5000.00')
            ->and($content)->not->toContain("'-5000.00");
    });

    it('is refused to inventory and cashier', function () {
        foreach ([$this->inventory, $this->cashier] as $user) {
            Sanctum::actingAs($user);
            $this->get('/api/v1/backoffice/reports/sales/export?preset=today')
                ->assertStatus(Response::HTTP_FORBIDDEN);
        }
    });
});
